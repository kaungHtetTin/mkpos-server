<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationReceiptTest extends TestCase
{
    use DatabaseTransactions;

    public function test_exact_sale_after_another_checkout_and_duplicate_protection(): void
    {
        $this->registerOwner('Register', 'register@example.test');
        $product = $this->postJson('/api/products', ['name' => 'Rice', 'price' => 1000, 'cost' => 600, 'stock' => 20, 'prices' => [['name' => 'Retail', 'price' => 1000]]])->assertOk()->json();
        $key = (string) Str::uuid();
        $sale = ['items' => [['product_id' => $product['id'], 'quantity' => 1, 'unit_price' => 1000]], 'paid_amount' => 1000, 'payment_method' => 'Cash'];
        $first = $this->postJson('/api/sales', $sale + ['operation_uuid' => $key])->assertOk()->json('id');
        $this->postJson('/api/sales', $sale)->assertOk();
        $this->postJson('/api/sales', $sale + ['operation_uuid' => $key])->assertConflict()->assertJsonPath('code', 'operation_exists');
        $this->getJson('/api/operation-status/'.$key)->assertOk()->assertJsonPath('id', $first)->assertJsonPath('confirmed', true);
        $this->assertDatabaseCount('sales', 2);
        $this->registerOwner('Different business', 'other-register@example.test');
        $this->getJson('/api/operation-status/'.$key)->assertOk()->assertJsonPath('confirmed', false);
    }

    public function test_rejected_payment_does_not_consume_its_key(): void
    {
        $this->registerOwner('Payments', 'pay-register@example.test');
        $customer = $this->postJson('/api/customers', ['name' => 'Buyer'])->assertOk()->json('id');
        $url = '/api/customers/'.$customer.'/payments';
        $key = (string) Str::uuid();
        $body = ['operation_uuid' => $key, 'direction' => 'customer_to_shop', 'payment_method' => 'Cash'];
        $this->postJson($url, $body)->assertUnprocessable();
        $this->getJson('/api/operation-status/'.$key)->assertOk()->assertJsonPath('confirmed', false);
        $saved = $this->postJson($url, $body + ['amount' => 100])->assertOk()->json('id');
        $this->getJson('/api/operation-status/'.$key)->assertOk()->assertJsonPath('id', $saved)->assertJsonPath('confirmed', true);
        $this->postJson($url, $body + ['amount' => 100])->assertConflict();
    }
    private function registerOwner(string $businessName, string $email): array
    {
        $this->withHeader('Origin', 'http://localhost');

        $session = $this->postJson('/api/auth/register', [
            'business_name' => $businessName,
            'owner_name' => 'Test Owner',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonStructure([
            'user' => ['id', 'name', 'email', 'role'],
            'business' => ['id', 'name', 'slug', 'status', 'timezone', 'currency'],
        ])->json();

        $planId = DB::table('subscription_plans')->insertGetId([
            'name' => 'Test Plan', 'slug' => 'test-plan-'.uniqid(), 'price' => 1000,
            'currency' => 'Ks', 'duration_days' => 30, 'features' => '[]', 'is_active' => true,
            'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_subscriptions')->insert([
            'business_id' => $session['business']['id'], 'subscription_plan_id' => $planId,
            'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addDays(30),
            'price_paid' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $session;
    }
}
