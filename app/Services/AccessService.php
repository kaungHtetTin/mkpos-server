<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccessService
{
    public const ASSIGNABLE_MODULES = [
        'sell' => 'Sell',
        'products' => 'Products',
        'purchases' => 'Purchases',
        'sales' => 'Sales',
        'suppliers' => 'Suppliers',
        'customers' => 'Customers',
        'expenses' => 'Expenses',
        'transactions' => 'Transactions',
        'reports' => 'Reports',
        'ecommerce_settings' => 'Shop settings',
        'ecommerce_catalog' => 'Online catalog',
        'ecommerce_orders' => 'Online orders',
        'ecommerce_process' => 'Process online orders',
        'ecommerce_payments' => 'Confirm online payments',
        'ecommerce_refunds' => 'Record online refunds',
    ];

    public function permissions(User $user): array
    {
        if ($user->role === 'owner') {
            return array_values(array_unique([...config('mkpos.enabled_modules', []),
                ...array_filter(array_keys(self::ASSIGNABLE_MODULES), fn ($p) => str_starts_with($p, 'ecommerce_')), 'access']));
        }

        if ($user->role !== 'staff' || ! $user->access_role_id) {
            return [];
        }

        $role = DB::table('access_roles')
            ->where('id', $user->access_role_id)
            ->where('business_id', $user->business_id)
            ->first();
        $permissions = $role ? json_decode($role->permissions, true) : [];

        $stored = is_array($permissions) ? $permissions : [];
        $permissions = array_values(array_intersect($stored, array_keys(self::ASSIGNABLE_MODULES)));
        $navigation = [
            'sell' => ['sales.create'], 'products' => ['products.view'], 'sales' => ['sales.view'],
            'purchases' => ['purchases.view'], 'customers' => ['customers.view'], 'suppliers' => ['suppliers.view'],
            'expenses' => ['expenses.view'], 'transactions' => ['customer_payments.view', 'supplier_payments.view'],
            'reports' => ['reports.view'],
            'ecommerce_settings' => ['shop_settings.view', 'shop_contacts.view', 'delivery_zones.view', 'shop_payment_methods.view'],
            'ecommerce_catalog' => ['publications.view', 'promotions.view'], 'ecommerce_orders' => ['online_orders.view'],
            'ecommerce_process' => ['online_orders.process'], 'ecommerce_payments' => ['online_orders.confirm_payment'], 'ecommerce_refunds' => ['online_orders.refund'],
        ];
        // Legacy roles retain exactly their previous navigation. New grants derive pages from View.
        foreach ($navigation as $module => $requirements) {
            if (array_intersect($stored, $requirements)) $permissions[] = $module;
        }
        $permissions = array_values(array_unique($permissions));
        if (array_filter($permissions, fn ($p) => str_starts_with($p, 'ecommerce_'))) $permissions[] = 'shop';
        return $permissions;
    }

    public function actionPermissions(User $user): array
    {
        if ($user->role === 'owner') return PermissionCatalog::all();
        if ($user->role !== 'staff' || !$user->access_role_id) return [];
        $stored = DB::table('access_roles')->where('id', $user->access_role_id)->where('business_id', $user->business_id)->value('permissions');
        return PermissionCatalog::expand(json_decode($stored ?? '[]', true) ?: []);
    }

    public function allows(User $user, array $alternatives): bool
    {
        return $user->role === 'owner' || (bool) array_intersect($alternatives, $this->actionPermissions($user));
    }

    public function roleName(User $user): string
    {
        if ($user->role === 'owner') {
            return 'Owner';
        }

        return (string) (DB::table('access_roles')
            ->where('id', $user->access_role_id)
            ->where('business_id', $user->business_id)
            ->value('name') ?: 'Staff');
    }
}
