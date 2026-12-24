<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OfficeBusinessProductsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.business_products_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::setDefaultConnection('business_products_test');
        Schema::create('businesses', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('currency'); });
        Schema::create('products', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('business_id'); $t->string('name'); $t->string('sku')->default(''); $t->string('barcode')->default(''); $t->string('category')->default('');
            $t->decimal('stock')->default(0); $t->integer('price')->default(0); $t->integer('cost')->default(0); $t->integer('base_cost')->default(0); $t->decimal('low_stock_threshold')->default(0);
            $t->string('base_unit')->default('Unit'); $t->string('purchase_unit')->nullable(); $t->decimal('purchase_conversion_factor')->default(1); $t->string('photo_path')->nullable();
            $t->boolean('is_active')->default(true); $t->string('active_barcode')->nullable(); $t->string('extra_note')->nullable(); $t->timestamps();
        });
        Schema::create('sales', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->string('status'); $t->string('source')->nullable(); $t->timestamp('voided_at')->nullable(); $t->timestamp('created_at'); });
        Schema::create('sale_items', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->unsignedBigInteger('sale_id'); $t->unsignedBigInteger('product_id'); $t->decimal('quantity'); $t->decimal('foc_quantity')->default(0); });
        Schema::create('product_prices', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->unsignedBigInteger('product_id'); $t->string('name'); $t->integer('price'); $t->boolean('is_manual'); });
        Schema::create('ecommerce_product_settings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->unsignedBigInteger('product_id'); $t->boolean('published'); $t->text('description')->nullable(); });
        Schema::create('marketplace_product_categories', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('business_id'); $t->unsignedBigInteger('product_id'); $t->integer('category_id'); $t->integer('version'); });
        DB::table('businesses')->insert([['id' => 1, 'name' => 'First shop', 'currency' => 'Ks'], ['id' => 2, 'name' => 'Second shop', 'currency' => 'USD'], ['id' => 3, 'name' => 'Empty shop', 'currency' => 'Ks']]);
        foreach ([[1, 1, 'Rice', true], [2, 1, 'Archived bread', false], [3, 1, 'Unsold flour', true], [4, 2, 'Other business rice', true]] as [$id, $business, $name, $active]) {
            DB::table('products')->insert(['id' => $id, 'business_id' => $business, 'name' => $name, 'sku' => "SKU-$id", 'category' => 'Food', 'is_active' => $active, 'extra_note' => 'Preserve every field', 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([[1, 1, 'completed', null, null], [2, 1, 'completed', null, 'ecommerce'], [3, 1, 'voided', now(), null], [4, 1, 'completed', now(), null], [5, 1, 'pending', null, null], [6, 2, 'completed', null, null], [7, 1, 'completed', null, null]] as [$id, $business, $status, $voided, $source]) {
            DB::table('sales')->insert(['id' => $id, 'business_id' => $business, 'status' => $status, 'source' => $source, 'voided_at' => $voided, 'created_at' => $id === 1 ? '2020-01-01 00:00:00' : now()]);
        }
        foreach ([[1, 1, 1, 2, 1], [1, 1, 1, 3, 1], [1, 2, 1, 4, 0], [1, 3, 1, 100, 0], [1, 4, 1, 100, 0], [1, 5, 1, 100, 0], [1, 6, 1, 100, 0], [1, 7, 2, 1, 0], [2, 6, 4, 22, 0]] as [$business, $sale, $product, $quantity, $foc]) {
            DB::table('sale_items')->insert(['business_id' => $business, 'sale_id' => $sale, 'product_id' => $product, 'quantity' => $quantity, 'foc_quantity' => $foc]);
        }
        DB::table('product_prices')->insert(['business_id' => 1, 'product_id' => 2, 'name' => 'Retail', 'price' => 500, 'is_manual' => true]);
        DB::table('ecommerce_product_settings')->insert(['business_id' => 1, 'product_id' => 2, 'published' => false, 'description' => 'Archived description']);
        DB::table('marketplace_product_categories')->insert(['business_id' => 1, 'product_id' => 2, 'category_id' => 4, 'version' => 2]);
    }

    private function office(): void
    {
        $this->actingAs((new PlatformAdmin())->forceFill(['id' => 1, 'name' => 'Admin', 'is_active' => true, 'role' => 'admin']), 'office');
    }

    public function test_all_products_and_fields_include_inactive_records_and_distinct_all_time_completed_sales(): void
    {
        $this->office();
        $result = $this->getJson('/api/office/businesses/1/products')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonPath('summary.active', 2)->assertJsonPath('summary.inactive', 1)->json();
        $rows = collect($result['items'])->keyBy('id');
        $this->assertSame(2, $rows[1]['all_time_sale_count']);
        $this->assertEquals(9, $rows[1]['all_time_quantity_sold']);
        $this->assertEquals(2, $rows[1]['all_time_foc_quantity']);
        $this->assertSame(1, $rows[2]['all_time_sale_count']);
        $this->assertFalse($rows[2]['is_active']);
        $this->assertSame(500, $rows[2]['prices'][0]['price']);
        $this->assertSame('Archived description', $rows[2]['online_settings']['description']);
        $this->assertSame(4, $rows[2]['marketplace_category_link']['category_id']);
        $this->assertSame(0, $rows[3]['all_time_sale_count']);
        $this->assertNull($rows[3]['last_sold_at']);
        $this->assertContains('extra_note', $result['product_fields']);
        $this->assertSame('Preserve every field', $rows[2]['extra_note']);
        $this->assertArrayNotHasKey(4, $rows->all());
        $this->getJson('/api/office/businesses/2/products')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', 4)->assertJsonPath('items.0.all_time_sale_count', 1);
    }

    public function test_search_status_and_sales_sort_preserve_inactive_sales_history(): void
    {
        $this->office();
        $this->getJson('/api/office/businesses/1/products?status=inactive&q=SKU-2')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', 2)->assertJsonPath('items.0.all_time_sale_count', 1);
        $this->getJson('/api/office/businesses/1/products?status=active&sort=sales_desc')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.id', 1);
        $this->getJson('/api/office/businesses/1/products?q=Other%20business')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_pagination_empty_business_validation_and_authentication(): void
    {
        $this->getJson('/api/office/businesses/1/products')->assertUnauthorized();
        $this->office();
        for ($i = 0; $i < 12; $i++) DB::table('products')->insert(['business_id' => 1, 'name' => "Product $i", 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/office/businesses/1/products?page=2&per_page=10')->assertOk()->assertJsonPath('total', 15)->assertJsonCount(5, 'items');
        $this->getJson('/api/office/businesses/1/products?page=999&per_page=10')->assertOk()->assertJsonPath('page', 2);
        $this->getJson('/api/office/businesses/3/products')->assertOk()->assertJsonPath('total', 0)->assertJsonCount(0, 'items');
        $this->getJson('/api/office/businesses/999/products')->assertNotFound();
        $this->getJson('/api/office/businesses/1/products?status=deleted&sort=unsafe&per_page=999&page=0')->assertUnprocessable()->assertJsonValidationErrors(['status', 'sort', 'per_page', 'page']);
    }
}
