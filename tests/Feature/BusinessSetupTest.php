<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BusinessSetupController;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessSetupTest extends TestCase
{
    use DatabaseTransactions;

    private function owner(string $email): array
    {
        $this->withHeaders(['Origin' => 'http://127.0.0.1:5174', 'Referer' => 'http://127.0.0.1:5174/']);
        $session = $this->postJson('/api/auth/register', [
            'business_name' => 'Setup Fixture', 'owner_name' => 'Setup Owner', 'email' => $email,
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->json();
        $plan = DB::table('subscription_plans')->insertGetId([
            'name' => 'Setup Plan', 'slug' => 'setup-'.uniqid(), 'price' => 1000, 'currency' => 'Ks',
            'duration_days' => 30, 'features' => '[]', 'is_active' => true, 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_subscriptions')->insert([
            'business_id' => $session['business']['id'], 'subscription_plan_id' => $plan,
            'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addDays(30),
            'price_paid' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $session;
    }

    public function test_new_owner_can_resume_setup_and_create_the_first_product_once(): void
    {
        $session = $this->owner('setup-first@example.com');
        $this->getJson('/api/business-setup')->assertOk()->assertJsonPath('progress.step', 1)->assertJsonPath('payment_methods', ['Cash']);
        $this->putJson('/api/business-setup', ['action' => 'finish'])->assertStatus(409);
        $this->putJson('/api/business-setup', ['action' => 'basics', 'name' => 'My Store', 'currency' => 'Ks', 'timezone' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->putJson('/api/business-setup', ['action' => 'basics', 'name' => 'My Store', 'currency' => 'Ks', 'timezone' => 'Asia/Yangon'])
            ->assertOk()->assertJsonPath('progress.step', 2)->assertJsonPath('business.name', 'My Store');
        $this->getJson('/api/business-setup')->assertOk()->assertJsonPath('progress.step', 2);
        $this->putJson('/api/business-setup', ['action' => 'payments', 'payment_methods' => ['KPay']])->assertUnprocessable();
        $this->putJson('/api/business-setup', ['action' => 'payments', 'payment_methods' => ['Cash', 'KPay']])->assertOk()->assertJsonPath('progress.step', 3);
        $product = ['name' => 'Water', 'base_unit' => 'Piece', 'purchase_unit' => 'Carton', 'purchase_conversion_factor' => 12,
            'price' => 1500, 'cost' => 1000, 'stock' => 24, 'prices' => [['name' => 'Retail', 'price' => 1500, 'is_manual' => true]]];
        $first = $this->postJson('/api/business-setup/product', $product)->assertOk()->assertJsonPath('product_count', 1)->json();
        $this->postJson('/api/business-setup/product', $product)->assertOk()->assertJsonPath('product_count', 1)->assertJsonPath('progress.product_id', $first['progress']['product_id']);
        $this->assertDatabaseHas('products', ['id' => $first['progress']['product_id'], 'business_id' => $session['business']['id'], 'stock' => 24, 'cost' => 1000]);
        $this->assertSame(1, DB::table('stock_movements')->where('product_id', $first['progress']['product_id'])->count());
        $this->putJson('/api/business-setup', ['action' => 'finish', 'product_choice' => 'add'])->assertOk()->assertJsonPath('progress.status', 'complete');
    }

    public function test_existing_businesses_opt_in_and_can_finish_without_products(): void
    {
        $this->owner('setup-existing@example.com');
        DB::table('settings')->where('key', BusinessSetupController::KEY)->delete();
        $this->getJson('/api/business-setup')->assertOk()->assertJsonPath('progress', null);
        $this->putJson('/api/business-setup', ['action' => 'start'])->assertOk()->assertJsonPath('progress.step', 1);
        $this->putJson('/api/business-setup', ['action' => 'basics', 'name' => 'Existing Fixture', 'currency' => 'Ks', 'timezone' => 'Asia/Yangon'])->assertOk();
        $this->putJson('/api/business-setup', ['action' => 'payments', 'payment_methods' => ['Cash']])->assertOk();
        $this->putJson('/api/business-setup', ['action' => 'finish', 'product_choice' => 'later'])->assertOk()->assertJsonPath('product_count', 0)->assertJsonPath('progress.status', 'complete');
    }

    public function test_basics_save_contact_settings_and_preserve_them_for_older_clients(): void
    {
        $session = $this->owner('setup-contact@example.com');
        $basics = ['action' => 'basics', 'name' => 'Contact Store', 'currency' => 'Ks', 'timezone' => 'Asia/Yangon'];
        $this->putJson('/api/business-setup', $basics + ['phone' => str_repeat('1', 51), 'address' => str_repeat('a', 1001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['phone', 'address']);
        $address = "No. 12, Market Road\nYangon";
        $this->putJson('/api/business-setup', $basics + ['phone' => '09123456789', 'address' => $address])
            ->assertOk()->assertJsonPath('basics.phone', '09123456789')->assertJsonPath('basics.address', $address);
        $this->assertDatabaseHas('settings', ['business_id' => $session['business']['id'], 'key' => 'shop_phone', 'value' => '09123456789']);
        $this->assertDatabaseHas('settings', ['business_id' => $session['business']['id'], 'key' => 'shop_address', 'value' => $address]);
        $this->getJson('/api/business-setup')->assertOk()->assertJsonPath('basics.phone', '09123456789')->assertJsonPath('basics.address', $address);
        $this->putJson('/api/business-setup', $basics)->assertOk()->assertJsonPath('basics.phone', '09123456789')->assertJsonPath('basics.address', $address);
        $this->putJson('/api/business-setup', $basics + ['phone' => '', 'address' => ''])->assertOk()->assertJsonPath('basics.phone', '')->assertJsonPath('basics.address', '');
    }

    public function test_setup_is_owner_only_and_scoped_to_the_business(): void
    {
        $first = $this->owner('setup-one@example.com');
        $this->putJson('/api/business-setup', ['action' => 'basics', 'name' => 'First Business', 'currency' => 'Ks', 'timezone' => 'Asia/Yangon'])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        $second = $this->owner('setup-two@example.com');
        $this->getJson('/api/business-setup')->assertOk()->assertJsonPath('progress.step', 1)->assertJsonPath('business.id', $second['business']['id']);
        $this->assertDatabaseHas('businesses', ['id' => $first['business']['id'], 'name' => 'First Business']);
        $staff = User::findOrFail($second['user']['id']);
        $staff->role = 'staff'; $staff->save();
        $this->actingAs($staff, 'web')->getJson('/api/business-setup')->assertForbidden();
        $this->putJson('/api/business-setup', ['action' => 'start'])->assertForbidden();
    }
}
