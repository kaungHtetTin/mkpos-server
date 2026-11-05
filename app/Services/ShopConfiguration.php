<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ShopConfiguration
{
    /** Business contact details and the generated cash option are not shop configuration. */
    public function exists(int $businessId): bool
    {
        $business = DB::table('businesses')->where('id', $businessId)->firstOrFail();
        $store = DB::table('storefront_settings')->where('business_id', $businessId)->first();
        if ($store && self::hasStorefrontData((array) $store, $business->slug.'-'.$businessId)) return true;
        return DB::table('shop_contacts')->where('business_id', $businessId)->exists()
            || DB::table('ecommerce_orders')->where('business_id', $businessId)->exists()
            || DB::table('ecommerce_product_settings')->where('business_id', $businessId)->where(function ($query) {
                $query->where('published', true)->orWhereNotNull('description')->where('description', '<>', '');
            })->exists()
            || DB::table('sales_ai_settings')->where('business_id', $businessId)->exists()
            || DB::table('settings')->where('business_id', $businessId)->where('key', 'shop_cover_path')->where('value', '<>', '')->exists();
    }

    public static function hasStorefrontData(array $store, string $defaultSlug): bool
    {
        foreach (['description', 'pickup_address', 'pickup_hours', 'pickup_instructions', 'announcement', 'closed_until'] as $field) {
            if (trim((string) ($store[$field] ?? '')) !== '') return true;
        }
        foreach (['storefront_enabled', 'accepting_orders', 'marketplace_enabled'] as $field) {
            if (!empty($store[$field])) return true;
        }
        if (($store['slug'] ?? $defaultSlug) !== $defaultSlug || ($store['price_type'] ?? 'Retail') !== 'Retail') return true;
        foreach (['delivery_zones', 'opening_hours'] as $field) {
            if (self::rows($store[$field] ?? null)) return true;
        }
        foreach (self::rows($store['payment_methods'] ?? null) as $method) {
            if (($method['type'] ?? '') !== 'cash'
                || !in_array(strtolower(trim($method['name'] ?? '')), ['cash', 'cash on delivery'], true)
                || !in_array(trim($method['instructions'] ?? ''), ['', 'Pay on delivery or pickup.'], true)
                || !($method['is_active'] ?? true)
                || ($method['provider'] ?? 'manual') !== 'manual') return true;
        }
        return false;
    }

    private static function rows(mixed $value): array
    {
        return is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
    }
}
