<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OfficeBusinessShopActivityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.shop_activity_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('shop_activity_test');
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(12, 0));
        Schema::create('businesses', fn (Blueprint $t) => $t->id());
        Schema::create('products', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->integer('stock'); });
        Schema::create('ecommerce_product_settings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->unsignedBigInteger('product_id'); $t->boolean('published'); $t->timestamp('updated_at')->nullable(); });
        Schema::create('storefront_settings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->boolean('accepting_orders'); $t->timestamp('updated_at')->nullable(); });
        Schema::create('ecommerce_orders', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->string('reference'); $t->string('status'); $t->string('payment_status'); $t->integer('total'); $t->string('currency'); $t->timestamps(); });
        Schema::create('shop_reviews', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->integer('rating'); $t->timestamps(); });
        Schema::create('shop_reports', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->string('status'); $t->timestamps(); });
        Schema::create('shop_chat_threads', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); });
        Schema::create('shop_chat_messages', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('thread_id'); $t->string('sender'); $t->timestamp('created_at'); });
        DB::table('businesses')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
    }

    private function office(): void
    {
        $this->actingAs((new PlatformAdmin())->forceFill(['id' => 1, 'name' => 'Admin', 'is_active' => true, 'role' => 'admin']), 'office');
    }

    private function order(int $businessId, string $status, string $payment, int $age): void
    {
        DB::table('ecommerce_orders')->insert(['business_id' => $businessId, 'reference' => 'O-'.uniqid(), 'status' => $status, 'payment_status' => $payment, 'total' => 5000, 'currency' => 'Ks', 'created_at' => now()->subDays($age), 'updated_at' => now()]);
    }

    public function test_activity_is_business_scoped_and_current_backlog_is_not_limited_to_the_period(): void
    {
        $this->office();
        $this->order(1, 'pending', 'proof_submitted', 1);
        $this->order(1, 'completed', 'paid', 3);
        $this->order(1, 'cancelled', 'refund_pending', 4);
        $this->order(1, 'accepted', 'unpaid', 45);
        $this->order(2, 'completed', 'paid', 1);
        foreach ([[1, 5, 1], [1, 3, 2], [1, 1, 60], [2, 1, 1]] as [$business, $rating, $age]) DB::table('shop_reviews')->insert(['business_id' => $business, 'rating' => $rating, 'created_at' => now()->subDays($age), 'updated_at' => now()]);
        foreach ([[1, 'open', 1], [1, 'in_review', 60], [2, 'open', 1]] as [$business, $status, $age]) DB::table('shop_reports')->insert(['business_id' => $business, 'status' => $status, 'created_at' => now()->subDays($age), 'updated_at' => now()]);
        DB::table('shop_chat_threads')->insert([['id' => 1, 'business_id' => 1], ['id' => 2, 'business_id' => 2]]);
        foreach ([[1, 'customer', 1], [1, 'owner', 1], [1, 'customer', 60], [2, 'customer', 1]] as [$thread, $sender, $age]) DB::table('shop_chat_messages')->insert(['thread_id' => $thread, 'sender' => $sender, 'created_at' => now()->subDays($age)]);
        DB::table('products')->insert([['id' => 1, 'business_id' => 1, 'stock' => 5], ['id' => 2, 'business_id' => 1, 'stock' => 0], ['id' => 3, 'business_id' => 2, 'stock' => 5]]);
        foreach ([[1, 1], [1, 2], [2, 3], [1, 3]] as [$business, $product]) DB::table('ecommerce_product_settings')->insert(['business_id' => $business, 'product_id' => $product, 'published' => true, 'updated_at' => now()]);
        $this->getJson('/api/office/businesses/1/shop-activity')->assertOk()
            ->assertJsonPath('period_summary.orders', 3)->assertJsonPath('period_summary.completed', 1)
            ->assertJsonPath('period_summary.cancelled', 1)->assertJsonPath('period_summary.customer_messages', 1)
            ->assertJsonPath('period_summary.shop_replies', 1)->assertJsonPath('period_summary.reviews', 2)
            ->assertJsonPath('period_summary.average_rating', 4)->assertJsonPath('period_summary.reports', 1)
            ->assertJsonPath('current.open_orders', 2)->assertJsonPath('current.payment_review', 1)
            ->assertJsonPath('current.refund_pending', 1)->assertJsonPath('current.unresolved_reports', 2)
            ->assertJsonPath('current.published_products', 2)->assertJsonPath('current.published_with_stock', 1)
            ->assertJsonCount(3, 'orders.items')->assertJsonMissingPath('orders.items.0.customer_name');
        $this->getJson('/api/office/businesses/1/shop-activity?days=90')->assertOk()->assertJsonPath('period_summary.orders', 4)->assertJsonPath('period_summary.reviews', 3);
    }

    public function test_empty_activity_is_zero_with_unknown_latest_dates(): void
    {
        $this->office();
        $this->getJson('/api/office/businesses/3/shop-activity')->assertOk()->assertJsonPath('period_summary.orders', 0)
            ->assertJsonPath('period_summary.average_rating', null)->assertJsonPath('current.accepting_orders', false)
            ->assertJsonPath('latest.order_at', null)->assertJsonPath('orders.last_page', 1)->assertJsonCount(0, 'orders.items');
    }

    public function test_pagination_is_bounded_and_dates_use_the_requested_window(): void
    {
        $this->office();
        for ($i = 0; $i < 13; $i++) $this->order(1, 'completed', 'paid', 1);
        $this->order(1, 'completed', 'paid', 8);
        $this->getJson('/api/office/businesses/1/shop-activity?days=7&page=2&per_page=10')->assertOk()
            ->assertJsonPath('orders.total', 13)->assertJsonPath('orders.page', 2)->assertJsonPath('orders.last_page', 2)->assertJsonCount(3, 'orders.items');
        $this->getJson('/api/office/businesses/1/shop-activity?days=7&page=999&per_page=10')->assertOk()->assertJsonPath('orders.page', 2);
        $this->getJson('/api/office/businesses/1/shop-activity?days=3&per_page=999')->assertUnprocessable()->assertJsonValidationErrors(['days', 'per_page']);
        $this->getJson('/api/office/businesses/999/shop-activity')->assertNotFound();
    }

    public function test_office_authentication_is_required(): void
    {
        $this->getJson('/api/office/businesses/1/shop-activity')->assertUnauthorized();
    }
}
