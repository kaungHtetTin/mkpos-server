<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AccountDeletion
{
    public static function key(int $id): string
    {
        return hash_hmac('sha256', 'account-delete:'.$id, config('app.key'));
    }

    /** The controller holds the tenant, user and OTP locks until commit. */
    public function erase(User $user): void
    {
        abort_unless(DB::transactionLevel() > 0 && in_array($user->role, ['owner', 'staff'], true), 403);
        $id = (int) $user->business_id;
        $owner = $user->role === 'owner';
        $members = DB::table('users')->where('business_id', $id)
            ->when(! $owner, fn ($q) => $q->where('id', $user->id))->lockForUpdate()->get();
        $ids = $members->pluck('id');
        $records = fn ($table) => DB::table($table)->where('business_id', $id)
            ->when(! $owner, fn ($q) => $q->where('user_id', $user->id));
        abort_if($records('ai_runs')->where('status', 'processing')->lockForUpdate()->first(), 409,
            'Wyne Wyne is preparing a reply. Try again when it finishes.');

        $files = [];
        if ($owner) {
            // Location and refund rows have restrictive foreign keys. Other
            // storefront rows cascade from the business, including order history.
            foreach (['shop_owner_locations', 'subscription_refund_requests', 'owner_payment_validations'] as $table) {
                DB::table($table)->where('business_id', $id)->delete();
            }
            $support = fn ($table) => DB::table($table)->where('actor_type', 'owner')->whereIn('actor_id', $ids);
            foreach ($support('mcp_support_evidence')->pluck('file_path') as $path) {
                if (preg_match('#^mcp-payment-evidence/[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9]+)?$#D', $path)) $files[] = $path;
            }
            foreach (['mcp_support_tokens', 'mcp_support_evidence', 'mcp_support_actions'] as $table) {
                $support($table)->delete();
            }
            DB::table('system_agent_reviews')->whereIn('payment_request_id',
                DB::table('subscription_requests')->where('business_id', $id)->select('id'))->delete();
            DB::table('marketplace_product_category_audits')->where('business_id', $id)->delete();
            DB::table('marketplace_product_categories')->where('business_id', $id)->delete();
            DB::table('password_reset_otps')->where('key',
                hash_hmac('sha256', 'owner:'.strtolower(trim($user->email)), config('app.key')))->delete();
        } else {
            // Only this staff member's private attachments. Business documents
            // and ledger rows are retained without a link to the former user.
            foreach ($records('ai_conversations')->pluck('id') as $conversation) {
                if (Str::isUuid($conversation)) $files[] = "ai-chat-images/$id/$conversation/";
            }
            foreach ($records('error_reports')->pluck('screenshots') as $images) {
                foreach (json_decode($images ?? '[]', true) ?: [] as $image) {
                    $path = $image['_path'] ?? '';
                    if (preg_match("#^error-report-images/$id/[a-zA-Z0-9_-]+$#D", $path)) $files[] = $path;
                }
            }
            $records('marketplace_product_category_audits')->update(['user_id' => null]);
            DB::table('marketplace_product_categories')->where('business_id', $id)
                ->where('updated_by_user_id', $user->id)->update(['updated_by_user_id' => null]);
            $records('product_imports')->delete();
        }
        foreach ($records('ai_billing_drafts')->whereNull('subscription_request_id')->pluck('proof_path') as $path) {
            if (preg_match('#^subscription-payment-screenshots/[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9]+)?$#D', $path ?? '')) $files[] = $path;
        }
        $records('ai_balance_entries')->update($owner ? ['user_id' => null, 'business_id' => null] : ['user_id' => null]);
        foreach (['error_report_drafts', 'error_reports', 'ai_management_audits', 'ai_purchase_drafts',
            'ai_billing_drafts', 'ai_business_actions', 'ai_runs'] as $table) {
            $records($table)->delete();
        }
        DB::table('user_activity_days')->where('audience', 'business')->whereIn('user_id', $ids)->delete();
        DB::table('password_reset_otps')->whereIn('key', $ids->map(fn ($uid) => self::key($uid)))->delete();
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $ids)->delete();
        if (config('session.driver') === 'database' && ! config('session.connection')) {
            DB::table(config('session.table', 'sessions'))->whereIn('user_id', $ids)->delete();
        }
        if ($owner) {
            app(OfficeBusinessDeletion::class)->deleteForOwner($user);
        } else {
            abort_unless(DB::table('users')->where('business_id', $id)->where('id', $user->id)
                ->where('role', 'staff')->delete() === 1, 409);
        }

        DB::afterCommit(function () use ($files) {
            foreach ($files as $path) {
                try {
                    $disk = Storage::disk('local');
                    $ok = str_ends_with($path, '/') ? $disk->deleteDirectory($path) : $disk->delete($path);
                    if (! $ok) Log::warning('Account file cleanup failed', ['path' => $path]);
                } catch (Throwable) {
                    Log::warning('Account file cleanup failed', ['path' => $path]);
                }
            }
        });
    }
}
