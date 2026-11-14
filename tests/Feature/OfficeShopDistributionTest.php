<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeShopDistributionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_locations_require_an_authenticated_office_admin(): void
    {
        $this->getJson('/api/office/shop-distribution')->assertUnauthorized();
        $this->register('Private shop');
        $this->getJson('/api/office/shop-distribution')->assertUnauthorized();
    }

    public function test_distribution_includes_all_businesses_but_only_valid_saved_locations_become_markers(): void
    {
        $prefix = 'Distribution-'.Str::uuid();
        $zero = $this->register($prefix.' A');
        $missing = $this->register($prefix.' B');
        $invalid = $this->register($prefix.' C');
        $this->location($zero, 0, 0);
        $this->location($invalid, 91, 96);
        DB::table('businesses')->where('id', $zero)->update(['status' => 'suspended']);
        $this->admin();
        $response = $this->getJson('/api/office/shop-distribution?q='.$prefix)->assertOk()
            ->assertJsonPath('summary', ['total' => 3, 'located' => 1, 'missing' => 2])
            ->assertJsonPath('total', 3)->assertJsonCount(1, 'points')
            ->assertJsonPath('points.0.id', $zero)->assertJsonPath('points.0.status', 'suspended');
        $this->assertEquals(0, $response->json('points.0.latitude'));
        $this->assertEquals(0, $response->json('points.0.longitude'));
        $this->assertArrayNotHasKey('owner_id', $response->json('points.0'));
        $this->assertArrayNotHasKey('owner_email', $response->json('points.0'));
        $this->getJson('/api/office/shop-distribution?q='.$prefix.'&location=missing')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonCount(0, 'points')->assertJsonPath('items.0.id', $missing)
            ->assertJsonPath('items.1.latitude', null);
        $this->getJson('/api/office/shop-distribution?q='.$prefix.'&location=located&page=9&per_page=1')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('page', 1)->assertJsonPath('last_page', 1);
    }

    public function test_search_pagination_and_validation_are_bounded(): void
    {
        $prefix = 'Mapsearch-'.Str::uuid();
        $a = $this->register($prefix.' A');
        $this->register($prefix.' B');
        foreach (['shop_name' => 'River Supplies', 'shop_address' => 'Unique Jetty 789', 'shop_phone' => '099876501234'] as $key => $value) {
            DB::table('settings')->updateOrInsert(['business_id' => $a, 'key' => $key], ['value' => $value]);
        }
        $this->admin();
        $this->getJson('/api/office/shop-distribution?q='.$prefix.'&per_page=1&page=2')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonPath('page', 2)->assertJsonPath('last_page', 2)->assertJsonCount(1, 'items');
        foreach (['River Supplies', 'Unique Jetty 789', '099876501234'] as $query) {
            $this->getJson('/api/office/shop-distribution?q='.urlencode($query))->assertOk()->assertJsonPath('items.0.id', $a);
        }
        $this->getJson('/api/office/shop-distribution?q=NoSuchShop'.Str::uuid())->assertOk()
            ->assertJsonPath('total', 0)->assertJsonPath('last_page', 1)->assertJsonCount(0, 'points');
        foreach (['per_page=101', 'page=0', 'location=invalid', 'q='.str_repeat('x', 201)] as $query) {
            $this->getJson('/api/office/shop-distribution?'.$query)->assertUnprocessable();
        }
    }

    public function test_map_markers_are_capped_without_hiding_list_records(): void
    {
        $prefix = 'Maplimit-'.Str::uuid();
        $business = $this->register($prefix.' owner');
        $owner = DB::table('users')->where('business_id', $business)->value('id');
        $rows = [];
        for ($i = 0; $i < 1001; $i++) {
            $rows[] = ['name' => $prefix.' '.$i, 'slug' => Str::uuid(), 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('businesses')->insert($rows);
        $locations = DB::table('businesses')->where('name', 'like', $prefix.'%')->pluck('id')->map(fn ($id) => [
            'business_id' => $id, 'owner_id' => $owner, 'latitude' => 16.8, 'longitude' => 96.1, 'accuracy' => 10,
            'captured_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ])->all();
        DB::table('shop_owner_locations')->insert($locations);
        $this->admin();
        $this->getJson('/api/office/shop-distribution?q='.$prefix.'&per_page=100&page=11')->assertOk()
            ->assertJsonPath('total', 1002)->assertJsonPath('map_total', 1002)->assertJsonPath('map_limit', 1000)
            ->assertJsonCount(1000, 'points')->assertJsonCount(2, 'items');
    }

    public function test_shop_marketplace_order_and_current_paid_filters_combine_consistently(): void
    {
        $prefix = 'Mapfilters-'.Str::uuid();
        $ids = [];
        foreach (['paid', 'trial', 'expired', 'none', 'temporary', 'scheduled', 'cancelled'] as $label) {
            $ids[$label] = $this->register($prefix.' '.$label);
            DB::table('business_subscriptions')->where('business_id', $ids[$label])->delete();
            if ($label !== 'none') {
                $this->location($ids[$label], 16.8, 96.1);
                DB::table('storefront_settings')->insert([
                    'business_id' => $ids[$label], 'slug' => Str::uuid(), 'display_name' => $label,
                    'storefront_enabled' => true, 'marketplace_enabled' => $label !== 'scheduled',
                    'marketplace_suspended' => $label === 'expired', 'accepting_orders' => in_array($label, ['paid', 'expired', 'temporary']),
                    'closed_until' => $label === 'temporary' ? now('UTC')->addHour() : null,
                    'delivery_zones' => '[]', 'payment_methods' => '[]', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $paidPlan = DB::table('subscription_plans')->insertGetId(['name' => 'Map paid plan', 'slug' => Str::uuid(),
            'price' => 1000, 'currency' => 'Ks', 'duration_days' => 30, 'features' => '[]', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $trialPlan = DB::table('subscription_plans')->where('slug', config('mkpos.trial.plan_slug', 'free-trial'))->value('id');
        foreach ($ids as $label => $id) {
            if ($label === 'none') continue;
            DB::table('business_subscriptions')->insert([
                'business_id' => $id, 'subscription_plan_id' => $label === 'trial' ? $trialPlan : $paidPlan,
                'access_type' => $label === 'trial' ? 'trial' : 'paid', 'status' => $label === 'cancelled' ? 'cancelled' : 'active',
                'starts_at' => $label === 'scheduled' ? now()->addDay() : now()->subDays(30),
                'ends_at' => $label === 'expired' ? now()->subSecond() : now()->addDays(7),
                'price_paid' => 1000, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // A former paid plan must not make a current trial count as currently paid.
        DB::table('business_subscriptions')->insert(['business_id' => $ids['trial'], 'subscription_plan_id' => $paidPlan,
            'access_type' => 'paid', 'status' => 'active', 'starts_at' => now()->subDays(60), 'ends_at' => now()->subDays(30),
            'price_paid' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $this->admin();
        $base = '/api/office/shop-distribution?q='.$prefix;
        foreach ([
            'shop=enabled' => ['paid', 'trial', 'expired', 'temporary', 'scheduled', 'cancelled'],
            'shop=disabled' => ['none'],
            'marketplace=enabled' => ['paid', 'trial', 'temporary', 'cancelled'],
            'marketplace=disabled' => ['none', 'scheduled'],
            'marketplace=suspended' => ['expired'],
            'orders=open' => ['paid', 'expired'],
            'orders=closed' => ['trial', 'none', 'temporary', 'scheduled', 'cancelled'],
            'access=paid' => ['paid', 'temporary'],
            'access=unpaid' => ['trial', 'expired', 'none', 'scheduled', 'cancelled'],
            'access=trial' => ['trial'], 'access=expired' => ['expired'], 'access=none' => ['none'],
            'access=scheduled' => ['scheduled'], 'access=cancelled' => ['cancelled'],
            'shop=enabled&marketplace=enabled&orders=open&access=paid' => ['paid'],
            'shop=disabled&access=paid' => [],
        ] as $filters => $expected) {
            $response = $this->getJson($base.'&'.$filters)->assertOk()->assertJsonPath('total', count($expected))
                ->assertJsonPath('summary.total', count($expected));
            $expectedIds = array_map(fn ($key) => $ids[$key], $expected);
            $this->assertEqualsCanonicalizing($expectedIds, array_column($response->json('items'), 'id'), $filters);
            $this->assertEqualsCanonicalizing(array_values(array_diff($expectedIds, [$ids['none']])), array_column($response->json('points'), 'id'), $filters);
        }
        $this->getJson($base.'&access=paid&orders=open')->assertOk()->assertJsonPath('items.0.shop_enabled', true)
            ->assertJsonPath('items.0.marketplace_status', 'enabled')->assertJsonPath('items.0.orders_open', true)->assertJsonPath('items.0.access_state', 'paid');
        DB::table('storefront_settings')->where('business_id', $ids['temporary'])->update(['closed_until' => now('UTC')->subSecond()]);
        $this->getJson($base.'&access=paid&orders=open')->assertOk()->assertJsonPath('total', 2);
        foreach (['shop', 'marketplace', 'orders', 'access'] as $key) {
            $this->getJson($base.'&'.$key.'=invalid')->assertUnprocessable();
        }
    }

    private function admin(): void
    {
        $this->actingAs(PlatformAdmin::create(['name' => 'Map reviewer', 'email' => Str::uuid().'@example.test',
            'password' => Hash::make('password123'), 'role' => 'admin', 'is_active' => true]), 'office');
    }

    private function register(string $name): int
    {
        return (int) $this->withHeader('Origin', 'http://localhost')->postJson('/api/auth/register', [
            'business_name' => $name, 'owner_name' => 'Map owner', 'email' => Str::uuid().'@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->json('business.id');
    }

    private function location(int $business, float $lat, float $lng): void
    {
        DB::table('shop_owner_locations')->insert(['business_id' => $business,
            'owner_id' => DB::table('users')->where('business_id', $business)->value('id'),
            'latitude' => $lat, 'longitude' => $lng, 'accuracy' => 10, 'captured_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
