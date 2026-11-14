<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeBusinessIndexTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pagination_filters_signals_and_global_totals(): void
    {
        $prefix = 'IndexQA-'.Str::uuid();
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = DB::table('businesses')->insertGetId(['name' => $prefix.'-'.$i, 'slug' => Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
        for ($i = 0; $i < 5; $i++) {
            DB::table('products')->insert(['business_id' => $ids[1], 'name' => 'Product '.$i, 'price' => 100, 'cost' => 50, 'stock' => 10, 'is_active' => true]);
            DB::table('sales')->insert(['business_id' => $ids[2], 'receipt_no' => Str::uuid(), 'payment_type' => 'cash', 'subtotal' => 100, 'total' => 100, 'status' => 'completed', 'created_at' => now()->subDays($i % 2 + 1)]);
        }
        DB::table('sales')->insert(['business_id' => $ids[2], 'receipt_no' => Str::uuid(), 'payment_type' => 'cash', 'subtotal' => 100, 'total' => 100, 'status' => 'completed', 'created_at' => now()->subDays(40)]);
        $planId = DB::table('subscription_plans')->insertGetId(['name' => 'QA', 'slug' => Str::uuid(), 'price' => 100, 'duration_days' => 30]);
        DB::table('subscription_requests')->insert(['business_id' => $ids[3], 'subscription_plan_id' => $planId, 'status' => 'pending']);
        $admin = PlatformAdmin::create(['name' => 'QA', 'email' => Str::uuid().'@example.com', 'password' => Hash::make('password123'), 'is_active' => true]);
        $base = '/api/office/businesses?q='.$prefix.'&sort=potential&per_page=2';
        $first = $this->actingAs($admin, 'office')->getJson($base)->assertOk()->assertJsonPath('total', 4)->assertJsonPath('last_page', 2)
            ->assertJsonPath('items.0.id', $ids[3])->assertJsonPath('items.0.prospect', 'requested')
            ->assertJsonPath('items.1.id', $ids[2])->assertJsonPath('items.1.prospect', 'engaged');
        $this->assertSame(5, (int) $first->json('items.1.sales_30d'));
        $this->assertGreaterThanOrEqual(4, $first->json('summary.total'));
        $this->getJson($base.'&page=2')->assertOk()->assertJsonPath('items.0.id', $ids[1])->assertJsonPath('items.0.prospect', 'setup')->assertJsonPath('items.1.id', $ids[0]);
        $this->getJson($base.'&page=999')->assertOk()->assertJsonPath('page', 2);
        $this->getJson($base.'&prospect=engaged')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $ids[2]);
        $this->getJson('/api/office/businesses?per_page=101')->assertUnprocessable();
        $this->getJson('/api/office/businesses?sort=unsafe')->assertUnprocessable();
        DB::table('business_subscriptions')->insert(['business_id' => $ids[2], 'subscription_plan_id' => $planId, 'access_type' => 'paid', 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10)]);
        $this->getJson($base.'&access=paid')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.prospect', 'paid')->assertJsonPath('items.0.subscription.is_valid', true);
        $this->getJson($base.'&prospect=engaged')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('items', []);
    }

    public function test_business_index_requires_office_authentication(): void
    {
        $this->getJson('/api/office/businesses')->assertUnauthorized();
    }

    public function test_previously_paid_expired_filter_uses_purchase_history_and_current_access(): void
    {
        $prefix = 'Winback-'.Str::uuid();
        $plan = DB::table('subscription_plans')->insertGetId(['name' => 'Paid', 'slug' => Str::uuid(), 'price' => 100, 'duration_days' => 30]);
        $trial = DB::table('subscription_plans')->where('slug', config('mkpos.trial.plan_slug', 'free-trial'))->value('id')
            ?? DB::table('subscription_plans')->insertGetId(['name' => 'Trial', 'slug' => config('mkpos.trial.plan_slug', 'free-trial'), 'price' => 0, 'duration_days' => 7]);
        $ids = [];
        foreach (['purchased', 'trial_only', 'free_grant', 'renewed', 'suspended', 'scheduled', 'never', 'legacy', 'active_trial'] as $name) {
            $ids[$name] = DB::table('businesses')->insertGetId(['name' => $prefix.' '.$name, 'slug' => Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $period = function ($name, $type = 'paid', $amount = 100, $status = 'active', $starts = -40, $ends = -10, $planId = null) use ($ids, $plan) {
            DB::table('business_subscriptions')->insert(['business_id' => $ids[$name], 'subscription_plan_id' => $planId ?? $plan,
                'access_type' => $type, 'price_paid' => $amount, 'status' => $status,
                'starts_at' => now()->addDays($starts), 'ends_at' => now()->addDays($ends)]);
        };
        $period('purchased'); $period('purchased', 'paid', 150, 'active', -80, -50);
        $period('trial_only', 'trial', 0, 'active', -40, -10, $trial);
        $period('free_grant', 'paid', 0);
        $period('renewed'); $period('renewed', 'paid', 100, 'active', -1, 29);
        $period('suspended', 'paid', 100, 'cancelled');
        $period('scheduled', 'paid', 100, 'active', 1, 31);
        $period('legacy', 'paid', 100, 'expired');
        $period('active_trial'); $period('active_trial', 'trial', 0, 'active', -1, 6, $trial);
        $ownerEmail = Str::uuid().'@example.test';
        DB::table('users')->insert(['business_id' => $ids['purchased'], 'name' => 'Winback owner', 'email' => $ownerEmail, 'password' => Hash::make('password123'), 'role' => 'owner', 'is_active' => true]);
        $admin = PlatformAdmin::create(['name' => 'QA', 'email' => Str::uuid().'@example.test', 'password' => Hash::make('password123'), 'is_active' => true]);
        $this->actingAs($admin, 'office');
        $url = '/api/office/businesses?access=paid_expired&q='.$prefix;
        $response = $this->getJson($url)->assertOk()->assertJsonPath('total', 2)->assertJsonCount(2, 'items');
        $this->assertEqualsCanonicalizing([$ids['purchased'], $ids['legacy']], array_column($response->json('items'), 'id'));
        $this->getJson($url.'&per_page=1&page=999')->assertOk()->assertJsonPath('page', 2)->assertJsonPath('last_page', 2)->assertJsonCount(1, 'items');
        $this->getJson('/api/office/businesses?access=paid_expired&q='.urlencode($ownerEmail))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $ids['purchased']);
        $this->getJson('/api/office/businesses?access=paid_expired&q=Winback%20owner')->assertOk()->assertJsonPath('total', 1);
        $this->getJson($url.'&prospect=paid')->assertOk()->assertJsonPath('total', 0);
    }
}
