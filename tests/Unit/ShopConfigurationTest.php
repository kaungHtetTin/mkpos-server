<?php

namespace Tests\Unit;

use App\Services\ShopConfiguration;
use PHPUnit\Framework\TestCase;

class ShopConfigurationTest extends TestCase
{
    public function test_generated_defaults_and_shared_business_fields_do_not_count_as_shop_data(): void
    {
        $this->assertFalse(ShopConfiguration::hasStorefrontData([
            'slug' => 'tea-91', 'display_name' => 'Business name', 'phone' => '09123', 'address' => 'Business address', 'currency' => 'Ks',
            'price_type' => 'Retail', 'delivery_zones' => '[]', 'opening_hours' => null,
            'payment_methods' => json_encode([['id' => 'cash', 'type' => 'cash', 'name' => 'Cash on delivery', 'provider' => 'manual', 'is_active' => true, 'instructions' => 'Pay on delivery or pickup.']]),
        ], 'tea-91'));
    }

    public function test_custom_shop_fields_count_as_configuration(): void
    {
        foreach ([
            ['description' => 'Our online shop'], ['pickup_instructions' => 'Collect at counter'], ['pickup_address' => 'Market road'],
            ['pickup_hours' => '9 to 5'], ['announcement' => 'Welcome'], ['closed_until' => '2026-11-05'],
            ['storefront_enabled' => true], ['accepting_orders' => true], ['marketplace_enabled' => true],
            ['slug' => 'custom-shop'], ['price_type' => 'Wholesale'], ['delivery_zones' => '[{"name":"City","fee":1000}]'],
            ['opening_hours' => [['closed' => false, 'opens' => '09:00', 'closes' => '17:00']]],
            ['payment_methods' => [['type' => 'transfer', 'name' => 'KPay']]],
            ['payment_methods' => [['type' => 'cash', 'name' => 'Custom cash']]],
        ] as $store) $this->assertTrue(ShopConfiguration::hasStorefrontData($store, 'tea-91'), json_encode($store));
    }
}
