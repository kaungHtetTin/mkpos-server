<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountDeletion;
use App\Services\AccountDeletionMailer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use DatabaseTransactions;

    private const CODE = '/api/auth/account-deletion/code';
    private const CONFIRM = '/api/auth/account-deletion/confirm';
    private User $owner;
    private User $staff;
    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mkpos_testing', DB::connection()->getDatabaseName());
        Storage::fake('local');
        $this->withHeaders(['X-MKPOS-Auth' => 'token', 'Accept' => 'application/json']);
        $data = $this->registerShop();
        $this->owner = User::findOrFail($data['user']['id']);
        $this->staff = User::create(['name' => 'Staff', 'email' => Str::uuid().'@example.test',
            'role' => 'staff', 'business_id' => $this->owner->business_id, 'is_active' => true,
            'password' => Hash::make('password123')]);
        $this->withToken($data['access_token']);
        $mailer = $this->mock(AccountDeletionMailer::class);
        $mailer->shouldReceive('assertConfigured')->byDefault();
        $mailer->shouldReceive('send')->andReturnUsing(function ($email, $name, $code, $scope) {
            $this->assertSame(($scope === 'business' ? $this->owner : $this->staff)->email, $email);
            $this->code = $code;
        });
    }

    private function registerShop(): array
    {
        return $this->postJson('/api/auth/register', ['business_name' => 'Deletion Test', 'owner_name' => 'Owner',
            'email' => Str::uuid().'@example.test', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertCreated()->json();
    }

    private function challenge(string $scope = 'business'): array
    {
        $challenge = $this->postJson(self::CODE, ['current_password' => 'password123', 'scope' => $scope,
            'email' => 'untrusted@example.test'])->assertOk()->assertJsonMissingPath('code')->json('challenge');
        return ['challenge' => $challenge, 'scope' => $scope, 'code' => $this->code];
    }

    public function test_password_checks_are_rate_limited_before_any_email_is_sent(): void
    {
        $bad = ['scope' => 'business', 'current_password' => 'wrong'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::CODE, $bad)->assertStatus(422);
        }
        $this->postJson(self::CODE, $bad)->assertStatus(429);
        $this->assertDatabaseMissing('password_reset_otps', ['key' => AccountDeletion::key($this->owner->id)]);
        $this->assertFalse(isset($this->code));
    }

    public function test_password_scope_attempt_limit_expiry_and_credential_change(): void
    {
        $this->postJson(self::CODE, ['current_password' => 'bad', 'scope' => 'business'])->assertStatus(422);
        $this->postJson(self::CODE, ['current_password' => 'password123', 'scope' => 'account'])->assertStatus(409);
        $payload = $this->challenge();
        $this->postJson(self::CODE, ['current_password' => 'password123', 'scope' => 'business'])->assertStatus(429);
        $wrong = $payload['code'] === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::CONFIRM, ['code' => $wrong] + $payload)->assertStatus(422);
        }
        $this->postJson(self::CONFIRM, $payload)->assertStatus(422);
        $this->travel(2)->minutes();
        $payload = $this->challenge();
        $this->travel(11)->minutes();
        $this->postJson(self::CONFIRM, $payload)->assertStatus(422);
        $payload = $this->challenge();
        $this->owner->update(['email' => Str::uuid().'@example.test']);
        $this->postJson(self::CONFIRM, $payload)->assertStatus(422);
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);
    }

    public function test_staff_only_deletes_their_own_account_and_revokes_every_token(): void
    {
        $this->staff->createToken('other-device');
        $this->withToken($this->staff->createToken('device')->plainTextToken);
        $id = $this->staff->business_id;
        $sale = DB::table('sales')->insertGetId(['business_id' => $id, 'receipt_no' => Str::uuid(),
            'payment_type' => 'cash', 'subtotal' => 100, 'total' => 100]);
        $mine = (string) Str::uuid();
        $other = (string) Str::uuid();
        foreach ([$mine => $this->staff, $other => $this->owner] as $uuid => $member) {
            DB::table('ai_conversations')->insert(['id' => $uuid, 'business_id' => $id, 'user_id' => $member->id]);
            Storage::disk('local')->put("ai-chat-images/$id/$uuid/image.png", 'test');
        }
        $payload = $this->challenge('account');
        $this->postJson(self::CONFIRM, ['scope' => 'business'] + $payload)->assertStatus(409);
        $this->postJson(self::CONFIRM, $payload + ['user_id' => $this->owner->id])->assertOk()->assertJson(['deleted' => true]);
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);
        $this->assertDatabaseHas('sales', ['id' => $sale]);
        $this->assertErased($this->staff);
        Storage::disk('local')->assertMissing("ai-chat-images/$id/$mine/image.png");
        Storage::disk('local')->assertExists("ai-chat-images/$id/$other/image.png");
        $this->postJson(self::CONFIRM, $payload)->assertUnauthorized();
    }

    public function test_owner_purge_includes_shop_history_and_staff_but_not_another_business(): void
    {
        $payload = $this->challenge();
        $other = $this->registerShop();
        Auth::forgetGuards();
        $id = $this->owner->business_id;
        Storage::disk('local')->put("shop-covers/$id/cover.png", 'test');
        $otherPath = 'shop-covers/'.$other['business']['id'].'/cover.png';
        Storage::disk('local')->put($otherPath, 'other');
        DB::table('shop_owner_locations')->insert(['business_id' => $id, 'owner_id' => $this->owner->id,
            'latitude' => 16, 'longitude' => 96, 'accuracy' => 10]);
        DB::table('ecommerce_orders')->insert(['business_id' => $id, 'reference' => Str::uuid(),
            'origin' => 'shop', 'customer_name' => 'Customer', 'phone' => '123', 'fulfillment' => 'pickup',
            'payment_method' => '{}', 'currency' => 'MMK', 'subtotal' => 100, 'total' => 100,
            'tracking_hash' => Str::random(64), 'idempotency_key' => Str::uuid(), 'request_hash' => Str::random(64)]);
        $this->staff->createToken('device');
        $this->postJson(self::CONFIRM, $payload + ['business_id' => $other['business']['id']])
            ->assertOk()->assertJson(['deleted' => true, 'scope' => 'business']);
        $this->assertDatabaseMissing('businesses', ['id' => $id]);
        $this->assertDatabaseMissing('ecommerce_orders', ['business_id' => $id]);
        $this->assertDatabaseHas('businesses', ['id' => $other['business']['id']]);
        Storage::disk('local')->assertMissing("shop-covers/$id/cover.png");
        Storage::disk('local')->assertExists($otherPath);
        $this->assertErased($this->owner);
        $this->assertErased($this->staff);
    }

    public function test_busy_business_rolls_back_and_allows_retry_without_sending_a_second_code(): void
    {
        $payload = $this->challenge();
        $id = $this->owner->business_id;
        DB::table('sales_ai_runs')->insert(['id' => Str::uuid(), 'business_id' => $id, 'status' => 'processing',
            'thread_id' => 0, 'trigger_message_id' => 0, 'thread_version' => 1, 'settings_version' => 1, 'agent_name' => 'Test']);
        DB::table('error_reports')->insert(['business_id' => $id, 'user_id' => $this->owner->id, 'title' => 'Test', 'description' => 'Test']);
        Storage::disk('local')->put("product-photos/$id/item.png", 'abc');
        $this->postJson(self::CONFIRM, $payload)->assertStatus(409);
        $this->assertDatabaseHas('error_reports', ['business_id' => $id]);
        Storage::disk('local')->assertExists("product-photos/$id/item.png");
        DB::table('sales_ai_runs')->where('business_id', $id)->update(['status' => 'failed']);
        $this->postJson(self::CONFIRM, $payload)->assertOk();
        $this->assertDatabaseMissing('error_reports', ['business_id' => $id]);
        Storage::disk('local')->assertMissing("product-photos/$id/item.png");
    }

    public function test_delivery_failure_clears_the_unusable_challenge(): void
    {
        $this->mock(AccountDeletionMailer::class, function ($mailer) {
            $mailer->shouldReceive('assertConfigured')->once();
            $mailer->shouldReceive('send')->once()->andThrow(new \RuntimeException('private'));
        });
        $this->postJson(self::CODE, ['current_password' => 'password123', 'scope' => 'business'])
            ->assertStatus(503)->assertDontSee('private');
        $this->assertDatabaseMissing('password_reset_otps', ['key' => AccountDeletion::key($this->owner->id)]);
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);
    }

    public function test_shopper_and_business_with_same_email_are_isolated_and_orders_remain(): void
    {
        $businessCode = $this->challenge();
        $ownerToken = $this->owner->createToken('other-device')->plainTextToken;
        $customerId = DB::table('platform_customers')->insertGetId(['name' => 'Buyer', 'email' => $this->owner->email,
            'password' => Hash::make('buyer-password'), 'avatar_path' => 'platform-customer-avatars/aa-bb.jpg']);
        $customer = DB::table('platform_customers')->where('id', $customerId)->first();
        Storage::disk('local')->put($customer->avatar_path, 'avatar');
        $sessions = app(\App\Services\PlatformCustomerSessions::class);
        $token = $sessions->issue($customer)['access_token'];
        $otherDevice = $sessions->issue($customer)['access_token'];
        $orderId = DB::table('ecommerce_orders')->insertGetId(['business_id' => $this->owner->business_id,
            'reference' => Str::uuid(), 'platform_customer_id' => $customerId, 'origin' => 'shop',
            'customer_name' => 'Buyer', 'phone' => '123', 'fulfillment' => 'pickup', 'payment_method' => '{}',
            'currency' => 'MMK', 'subtotal' => 100, 'total' => 100, 'tracking_hash' => Str::random(64),
            'idempotency_key' => Str::uuid(), 'request_hash' => Str::random(64)]);
        $thread = DB::table('shop_chat_threads')->insertGetId(['business_id' => $this->owner->business_id,
            'uuid' => Str::uuid(), 'platform_customer_id' => $customerId, 'customer_name' => 'Buyer', 'phone' => '123']);
        $base = '/api/ecommerce/customer/account-deletion/';
        $this->withToken($ownerToken)->postJson($base.'code', ['scope' => 'customer'])->assertUnauthorized();
        $this->withToken($token);
        $this->postJson($base.'code', ['scope' => 'business'])->assertForbidden();
        $this->postJson($base.'code', ['scope' => 'customer', 'current_password' => 'password123'])->assertStatus(422);
        $this->mock(AccountDeletionMailer::class, function ($mailer) use ($customer) {
            $mailer->shouldReceive('assertConfigured')->once();
            $mailer->shouldReceive('send')->once()->andReturnUsing(function ($email, $name, $code, $scope) use ($customer) {
                $this->assertSame('customer', $scope);
                $this->assertSame($customer->email, $email);
                $this->code = $code;
            });
        });
        $challenge = $this->postJson($base.'code', ['scope' => 'customer', 'current_password' => 'buyer-password'])
            ->assertOk()->json('challenge');
        $this->postJson($base.'confirm', ['scope' => 'customer'] + $businessCode)->assertStatus(422);
        $this->postJson($base.'confirm', ['scope' => 'customer', 'challenge' => $challenge, 'code' => $this->code])
            ->assertOk()->assertJson(['deleted' => true, 'scope' => 'customer']);
        $this->assertDatabaseMissing('platform_customers', ['id' => $customerId]);
        $this->assertDatabaseMissing('shop_chat_threads', ['id' => $thread]);
        $this->assertDatabaseMissing('user_activity_days', ['audience' => 'customers', 'user_id' => $customerId]);
        $this->assertDatabaseHas('ecommerce_orders', ['id' => $orderId, 'platform_customer_id' => null]);
        Storage::disk('local')->assertMissing($customer->avatar_path);
        $this->assertNull($sessions->resolve($otherDevice));
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);
        $this->assertDatabaseHas('password_reset_otps', ['key' => AccountDeletion::key($this->owner->id)]);
    }

    private function assertErased(User $user): void
    {
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_type' => User::class, 'tokenable_id' => $user->id]);
        $this->assertDatabaseMissing('password_reset_otps', ['key' => AccountDeletion::key($user->id)]);
        $this->assertDatabaseMissing('user_activity_days', ['audience' => 'business', 'user_id' => $user->id]);
    }
}
