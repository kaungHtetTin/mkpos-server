<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\CustomerAccountDeletion;
use App\Services\AccountDeletion;
use App\Services\AccountDeletionMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class AccountDeletionController
{
    private function identity(Request $request): object
    {
        // Customer tokens and business sessions belong to independent account spaces.
        if ($request->is('api/ecommerce/customer/*')) {
            $customer = $request->attributes->get('platform_customer');
            abort_unless($customer && $request->input('scope') === 'customer', 403);
            return $customer;
        }
        $user = $request->user('web');
        abort_unless(in_array($user->role, ['owner', 'staff'], true)
            && $request->input('scope') === ($user->role === 'owner' ? 'business' : 'account'), 409,
            'Account access changed. Reopen account settings.');
        return $user;
    }

    private function key(object $user): string
    {
        return $user instanceof User ? AccountDeletion::key($user->id) : CustomerAccountDeletion::key($user->id);
    }

    private function lockedAccount(object $actor): object
    {
        if ($actor instanceof User) {
            $user = User::whereKey($actor->id)->where('business_id', $actor->business_id)->lockForUpdate()->first();
            abort_unless($user && $actor->role === $user->role, 409);
        } else {
            $user = DB::table('platform_customers')->where('id', $actor->id)->lockForUpdate()->first();
        }
        abort_unless($user && $user->is_active && $actor->email === $user->email && $actor->password === $user->password, 409,
            'Account access changed. Reopen account settings.');
        return $user;
    }

    // The random challenge is only returned after password verification. A change
    // of email, credentials, tenant or role invalidates even a delivered code.
    private function digest(object $user, string $challenge, string $code): string
    {
        return hash_hmac('sha256', json_encode([$this->key($user), $user->business_id ?? null,
            $user->role ?? 'customer', $user->email, $user->password, $challenge, $code], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function code(Request $request, AccountDeletionMailer $mailer): array
    {
        $user = $this->identity($request);
        $data = $request->validate(['current_password' => 'required|string|max:1024']);
        abort_unless(Hash::check($data['current_password'], $user->password), 422, 'Incorrect current password.');
        $mailer->assertConfigured();
        $key = $this->key($user);
        $challenge = Str::random(64);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $digest = $this->digest($user, $challenge, $code);
        DB::transaction(function () use ($key, $digest, $user) {
            $this->lockedAccount($user);
            DB::table('password_reset_otps')->insertOrIgnore(['key' => $key]);
            $query = DB::table('password_reset_otps')->where('key', $key);
            $row = $query->lockForUpdate()->first();
            abort_if($row->sent_at && $row->sent_at > now()->subMinute()->toDateTimeString(), 429,
                'Wait one minute before requesting another code.');
            $query->update(['sent_at' => now(), 'expires_at' => now()->addMinutes(10),
                'attempts' => 0, 'code_hash' => $digest]);
        });
        try {
            $mailer->send($user->email, $user->name, $code, $request->input('scope'));
        } catch (Throwable) {
            DB::table('password_reset_otps')->where('key', $key)->where('code_hash', $digest)->delete();
            abort(503, 'Email delivery is temporarily unavailable. Please try again later.');
        }

        return ['challenge' => $challenge, 'email' => $user->email];
    }

    public function confirm(Request $request, AccountDeletion $deletion): array
    {
        $actor = $this->identity($request);
        $data = $request->validate(['challenge' => 'required|string|size:64', 'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
        $deleted = DB::transaction(function () use ($actor, $data, $deletion) {
            if ($actor instanceof User) {
                $id = $actor->business_id;
                if ($actor->role === 'owner') {
                    DB::table('storefront_settings')->where('business_id', $id)->lockForUpdate()->get();
                }
                abort_unless(DB::table('businesses')->where('id', $id)->lockForUpdate()->first(), 409);
            }
            $user = $this->lockedAccount($actor);
            $query = DB::table('password_reset_otps')->where('key', $this->key($user));
            $row = $query->lockForUpdate()->first();
            if (! $row?->code_hash || $row->attempts >= 5 || $row->expires_at <= now()->toDateTimeString()) {
                return false;
            }
            if (! hash_equals($row->code_hash, $this->digest($user, $data['challenge'], $data['code']))) {
                // Return instead of throwing so that the failed attempt is committed.
                $query->increment('attempts');
                return false;
            }
            if ($user instanceof User) {
                $deletion->erase($user);
            } else {
                app(CustomerAccountDeletion::class)->erase($user);
            }
            return true;
        }, 3);
        abort_unless($deleted, 422, 'Invalid or expired deletion code. Check your email or request a new code.');
        if (! $request->bearerToken() && $request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        Auth::forgetGuards();

        return ['deleted' => true, 'scope' => $request->input('scope')];
    }
}
