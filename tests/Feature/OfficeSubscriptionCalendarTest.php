<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeSubscriptionCalendarTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): void
    {
        Carbon::setTestNow(Carbon::parse('2030-11-10 10:00:00', config('app.timezone')));
        $this->actingAs(PlatformAdmin::create(['name' => 'Calendar admin', 'email' => Str::uuid().'@example.test', 'role' => 'admin', 'password' => Hash::make('password123'), 'is_active' => true]), 'office');
    }

    private function business(string $name): int
    {
        $id = DB::table('businesses')->insertGetId(['name' => $name, 'slug' => Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->insert(['business_id' => $id, 'name' => $name.' owner', 'email' => Str::uuid().'@example.test', 'password' => Hash::make('password123'), 'role' => 'owner', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    private function period(int $business, string $type, ?string $end, string $start = '2030-11-01 00:00:00'): void
    {
        $plan = DB::table('subscription_plans')->insertGetId(['name' => 'Calendar '.$type, 'slug' => Str::uuid(), 'price' => 1000, 'currency' => 'Ks', 'duration_days' => 30, 'features' => '[]', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('business_subscriptions')->insert(['business_id' => $business, 'subscription_plan_id' => $plan, 'access_type' => $type, 'status' => 'active', 'starts_at' => $start, 'ends_at' => $end, 'price_paid' => 1000, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_calendar_and_day_details_require_office_authentication(): void
    {
        $this->getJson('/api/office/subscription-calendar?month=2030-11')->assertUnauthorized();
        $this->getJson('/api/office/subscription-calendar/day?day=2030-11-13')->assertUnauthorized();
    }

    public function test_calendar_counts_current_periods_once_and_preserves_trial_paid_and_expired_totals(): void
    {
        $this->admin(); $prefix = 'Calendar-'.Str::uuid();
        $trial = $this->business($prefix.' Trial'); $this->period($trial, 'trial', '2030-11-13 00:00:00');
        $paid = $this->business($prefix.' Paid'); $this->period($paid, 'paid', '2030-11-13 23:59:59');
        $expired = $this->business($prefix.' Expired'); $this->period($expired, 'paid', '2030-11-09 00:00:00', '2030-10-01 00:00:00');
        $lifetime = $this->business($prefix.' Lifetime'); $this->period($lifetime, 'paid', null);
        $renewed = $this->business($prefix.' Renewed'); $this->period($renewed, 'paid', '2030-11-13 10:00:00'); $this->period($renewed, 'paid', '2030-12-13 10:00:00');
        $upgraded = $this->business($prefix.' Upgraded'); $this->period($upgraded, 'trial', '2030-11-13 10:00:00'); $this->period($upgraded, 'paid', '2030-11-14 10:00:00');
        $this->business($prefix.' No plan');
        DB::table('users')->insert(['business_id' => $trial, 'name' => 'Extra owner', 'email' => Str::uuid().'@example.test', 'password' => Hash::make('password123'), 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $response = $this->getJson('/api/office/subscription-calendar?month=2030-11&q='.$prefix)->assertOk()
            ->assertJsonPath('summary', ['trial' => 1, 'paid' => 4, 'expired' => 1])->assertJsonPath('today', '2030-11-10');
        $days = collect($response->json('days'))->keyBy('day');
        $this->assertSame(['day' => '2030-11-13', 'trial' => 1, 'paid' => 1, 'total' => 2], $days['2030-11-13']);
        $this->assertSame(1, $days['2030-11-09']['paid']); $this->assertSame(1, $days['2030-11-14']['paid']);
        $this->getJson('/api/office/subscription-calendar?month=2030-11&q='.$prefix.'&kind=trial')->assertOk()
            ->assertJsonCount(1, 'days')->assertJsonPath('days.0.total', 1)->assertJsonPath('days.0.paid', 0);
        $this->getJson('/api/office/subscription-calendar/day?day=2030-11-13&q='.$prefix)->assertOk()->assertJsonPath('total', 2)->assertJsonCount(2, 'items');
        $this->getJson('/api/office/subscription-calendar/day?day=2030-11-13&q='.$prefix.'&kind=trial')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $trial)->assertJsonPath('items.0.ends_at', '2030-11-12T17:30:00.000000Z');
    }

    public function test_month_and_day_boundaries_follow_office_storage_timezone_and_validate_inputs(): void
    {
        $this->admin(); $prefix = 'Boundary-'.Str::uuid();
        $last = $this->business($prefix.' Last'); $this->period($last, 'paid', '2030-11-30 23:59:59');
        $next = $this->business($prefix.' Next'); $this->period($next, 'trial', '2030-12-01 00:00:00');
        $this->getJson('/api/office/subscription-calendar?month=2030-11&q='.$prefix)->assertOk()->assertJsonCount(1, 'days')->assertJsonPath('days.0.day', '2030-11-30');
        $this->getJson('/api/office/subscription-calendar/day?day=2030-11-30&q='.$prefix)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $last);
        $this->getJson('/api/office/subscription-calendar?month=2030-11&q=NoSuch'.Str::uuid())->assertOk()->assertJsonPath('summary', ['trial' => 0, 'paid' => 0, 'expired' => 0])->assertJsonCount(0, 'days');
        foreach (['month=2030-13', 'month=1899-12', 'month=2101-01', 'month=2030-11&kind=invalid', 'month=2030-11&q='.str_repeat('x', 201)] as $params) $this->getJson('/api/office/subscription-calendar?'.$params)->assertUnprocessable();
        foreach (['day=2030-02-30', 'day=2030-11-13&limit=101', 'day=2030-11-13&offset=-1'] as $params) $this->getJson('/api/office/subscription-calendar/day?'.$params)->assertUnprocessable();
    }

    public function test_selected_day_details_are_paginated_and_searchable_without_duplicates(): void
    {
        $this->admin(); $prefix = 'Daypage-'.Str::uuid();
        for ($i = 0; $i < 26; $i++) { $id = $this->business($prefix.' '.$i); $this->period($id, 'paid', '2030-11-13 12:00:00'); }
        $this->getJson('/api/office/subscription-calendar/day?day=2030-11-13&q='.$prefix)->assertOk()->assertJsonCount(25, 'items')->assertJsonPath('total', 26)->assertJsonPath('has_more', true);
        $this->getJson('/api/office/subscription-calendar/day?day=2030-11-13&q='.$prefix.'&offset=25')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('has_more', false);
        $owner = DB::table('users')->where('business_id', $id)->where('role', 'owner')->value('email');
        $this->getJson('/api/office/subscription-calendar?month=2030-11&q='.urlencode($owner))->assertOk()->assertJsonPath('days.0.paid', 1);
    }
}
