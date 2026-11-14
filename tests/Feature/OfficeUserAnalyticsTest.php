<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use App\Services\UserActivity;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeUserAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): void
    {
        Carbon::setTestNow(Carbon::parse('2032-11-14 12:00:00', config('app.timezone')));
        $this->actingAs(PlatformAdmin::create(['name' => 'Analyst', 'email' => Str::uuid().'@example.test', 'password' => Hash::make('password123'), 'role' => 'admin', 'is_active' => true]), 'office');
    }

    public function test_requires_office_authentication_and_validates_filters(): void
    {
        $this->getJson('/api/office/user-analytics')->assertUnauthorized();
        $this->admin();
        $this->getJson('/api/office/user-analytics?days=1000')->assertUnprocessable();
        $this->getJson('/api/office/user-analytics?audience=admins')->assertUnprocessable();
    }

    public function test_activity_is_deduplicated_and_audiences_are_separate(): void
    {
        $this->admin();
        DB::table('user_activity_days')->delete();
        Cache::flush();
        $service = app(UserActivity::class);
        $service->record('business', 900001);
        Cache::flush(); // Unique database key also protects against cache expiry/races.
        $service->record('business', 900001);
        $service->record('customers', 900001);
        Carbon::setTestNow(now()->subDay());
        $service->record('business', 900001);
        $service->record('business', 900002);
        Carbon::setTestNow(now()->addDay());
        $this->getJson('/api/office/user-analytics?days=7')->assertOk()
            ->assertJsonCount(7, 'daily')->assertJsonPath('summary.dau', 1)
            ->assertJsonPath('summary.wau', 2)->assertJsonPath('summary.mau', 2)
            ->assertJsonPath('summary.active', 2)->assertJsonPath('summary.stickiness', 50)
            ->assertJsonPath('daily.5.active', 2)->assertJsonPath('daily.6.active', 1);
        $this->getJson('/api/office/user-analytics?audience=customers')->assertOk()
            ->assertJsonPath('summary.dau', 1)->assertJsonPath('summary.active', 1);
    }

    public function test_registration_trends_fill_empty_days_and_count_local_day_boundaries(): void
    {
        $this->admin();
        DB::table('platform_customers')->insert([
            ['name' => 'One', 'email' => Str::uuid().'@example.test', 'password' => 'unused', 'is_active' => true, 'created_at' => '2032-11-14 00:00:00'],
            ['name' => 'Two', 'email' => Str::uuid().'@example.test', 'password' => 'unused', 'is_active' => false, 'created_at' => '2032-11-13 23:59:59'],
            ['name' => 'Prior', 'email' => Str::uuid().'@example.test', 'password' => 'unused', 'is_active' => true, 'created_at' => '2032-11-07 23:59:59'],
        ]);
        $this->getJson('/api/office/user-analytics?audience=customers&days=7')->assertOk()
            ->assertJsonPath('from', '2032-11-08')->assertJsonPath('to', '2032-11-14')
            ->assertJsonPath('summary.registered', 2)->assertJsonPath('summary.previous_registered', 1)
            ->assertJsonPath('daily.0.registered', 0)->assertJsonPath('daily.5.registered', 1)
            ->assertJsonPath('daily.6.registered', 1);
    }

    public function test_successful_business_and_customer_requests_capture_activity(): void
    {
        Carbon::setTestNow(Carbon::parse('2032-11-14 12:00:00', config('app.timezone')));
        Cache::flush();
        $owner = $this->postJson('/api/auth/register', [
            'business_name' => 'Analytics shop', 'owner_name' => 'Owner',
            'email' => Str::uuid().'@example.test', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->json();
        $this->getJson('/api/auth/me')->assertOk();
        $this->getJson('/api/auth/me')->assertOk();
        $this->assertDatabaseHas('user_activity_days', ['audience' => 'business', 'user_id' => $owner['user']['id'], 'day' => '2032-11-14']);
        $customer = $this->postJson('/api/ecommerce/customer/register', [
            'name' => 'Customer', 'email' => Str::uuid().'@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertSuccessful()->json();
        $this->withToken($customer['access_token'])->getJson('/api/ecommerce/customer/me')->assertOk();
        $this->assertDatabaseHas('user_activity_days', ['audience' => 'customers', 'user_id' => $customer['customer']['id'], 'day' => '2032-11-14']);
    }
}
