<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfficeStorefrontToggleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_an_active_office_admin_can_toggle_a_storefront(): void
    {
        $this->putJson('/api/office/businesses/1/storefront', ['storefront_enabled' => false])->assertUnauthorized();
        $id = $this->register();
        $this->putJson('/api/office/businesses/'.$id.'/storefront', ['storefront_enabled' => false])->assertUnauthorized();
        $this->admin(false);
        $this->putJson('/api/office/businesses/'.$id.'/storefront', ['storefront_enabled' => false])->assertUnauthorized();
    }

    public function test_toggle_persists_only_storefront_enabled_and_is_audited(): void
    {
        $id = $this->register();
        $other = $this->register();
        $slug = $this->store($id);
        $this->store($other);
        $this->admin();
        $path = '/api/office/businesses/'.$id.'/storefront';
        $this->getJson('/api/ecommerce/stores/'.$slug)->assertOk();
        $this->putJson($path, ['storefront_enabled' => false, 'marketplace_suspended' => false, 'marketplace_enabled' => false])
            ->assertOk()->assertJsonPath('storefront.storefront_enabled', false)
            ->assertJsonPath('storefront.marketplace_enabled', true)->assertJsonPath('storefront.marketplace_suspended', true)
            ->assertJsonPath('storefront.marketplace_suspension_reason', 'Keep marketplace decision');
        $this->getJson('/api/ecommerce/stores/'.$slug)->assertNotFound();
        $this->assertDatabaseHas('storefront_settings', ['business_id' => $id, 'storefront_enabled' => false, 'accepting_orders' => true]);
        $this->assertDatabaseHas('storefront_settings', ['business_id' => $other, 'storefront_enabled' => true]);
        $log = DB::table('office_activity_logs')->where('path', ltrim($path, '/'))->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(false, json_decode($log->details, true)['storefront_enabled']);
        $this->putJson($path, ['storefront_enabled' => true])->assertOk()->assertJsonPath('storefront.storefront_enabled', true)
            ->assertJsonPath('storefront.marketplace_suspended', true);
        $this->getJson('/api/ecommerce/stores/'.$slug)->assertOk();
        $this->getJson('/api/office/businesses/'.$id)->assertOk()->assertJsonPath('storefront.storefront_enabled', 1);
    }

    public function test_validation_and_missing_storefront_do_not_mutate_or_create_settings(): void
    {
        $id = $this->register();
        $this->admin();
        $path = '/api/office/businesses/'.$id.'/storefront';
        $this->putJson($path, [])->assertUnprocessable();
        $this->putJson($path, ['storefront_enabled' => 'invalid'])->assertUnprocessable();
        $this->putJson($path, ['storefront_enabled' => true])->assertNotFound();
        $this->assertDatabaseMissing('storefront_settings', ['business_id' => $id]);
        $this->assertDatabaseMissing('office_activity_logs', ['path' => ltrim($path, '/')]);
    }

    private function register(): int
    {
        return (int) $this->withHeader('Origin', 'http://localhost')->postJson('/api/auth/register', [
            'business_name' => 'Storefront toggle shop', 'owner_name' => 'Fixture owner', 'email' => Str::uuid().'@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->json('business.id');
    }

    private function store(int $business): string
    {
        $slug = 'toggle-'.Str::uuid();
        DB::table('storefront_settings')->insert(['business_id' => $business, 'slug' => $slug, 'display_name' => 'Toggle shop',
            'storefront_enabled' => true, 'marketplace_enabled' => true, 'marketplace_suspended' => true,
            'marketplace_suspension_reason' => 'Keep marketplace decision', 'accepting_orders' => true,
            'delivery_zones' => '[]', 'payment_methods' => '[]', 'created_at' => now(), 'updated_at' => now()]);

        return $slug;
    }

    private function admin(bool $active = true): void
    {
        $this->actingAs(PlatformAdmin::create(['name' => 'Toggle reviewer', 'email' => Str::uuid().'@example.test',
            'password' => Hash::make('password123'), 'role' => 'admin', 'is_active' => $active]), 'office');
    }
}
