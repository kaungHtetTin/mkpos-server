<?php

namespace App\Services;

/** Business-wide actions. Legacy page grants are expanded without changing stored roles. */
class PermissionCatalog
{
    public const RESOURCES = [
        'products' => ['Products', ['view', 'create', 'update', 'delete', 'adjust_stock', 'import', 'lookup']],
        'price_types' => ['Price types', ['view', 'create', 'update', 'delete']],
        'sales' => ['Sales', ['view', 'create', 'update', 'delete', 'receipt']],
        'purchases' => ['Purchases', ['view', 'create', 'update', 'delete']],
        'customers' => ['Customers', ['view', 'create', 'update', 'delete', 'lookup']],
        'suppliers' => ['Suppliers', ['view', 'create', 'update', 'delete', 'lookup']],
        'customer_payments' => ['Customer payments', ['view', 'create', 'update', 'delete']],
        'supplier_payments' => ['Supplier payments', ['view', 'create', 'update', 'delete']],
        'expenses' => ['Expenses', ['view', 'create', 'update', 'delete']],
        'reports' => ['Reports', ['view', 'export']],
        'shop_settings' => ['Shop settings', ['view', 'update']],
        'shop_contacts' => ['Shop contacts', ['view', 'create', 'update', 'delete']],
        'delivery_zones' => ['Delivery zones', ['view', 'create', 'update', 'delete']],
        'shop_payment_methods' => ['Shop payment methods', ['view', 'create', 'update', 'delete']],
        'publications' => ['Online catalog', ['view', 'update']],
        'promotions' => ['Promotions', ['view', 'create', 'update', 'delete']],
        'online_orders' => ['Online orders', ['view', 'process', 'confirm_payment', 'refund']],
    ];

    public static function catalog(): array
    {
        $labels = ['lookup' => 'Selection lookup', 'view' => 'View', 'create' => 'Create', 'update' => 'Edit', 'delete' => 'Delete', 'adjust_stock' => 'Adjust stock', 'import' => 'Import', 'receipt' => 'Print receipt', 'export' => 'Export', 'process' => 'Process orders / reply', 'confirm_payment' => 'Confirm payment', 'refund' => 'Record refund'];
        $result = [];
        foreach (self::RESOURCES as $resource => [$label, $actions]) {
            foreach ($actions as $action) $result[] = ['id' => "$resource.$action", 'label' => $label.' - '.($labels[$action] ?? ucfirst($action)), 'resource' => $resource, 'resource_label' => $label, 'action' => $action, 'action_label' => $labels[$action] ?? ucfirst($action)];
        }
        return $result;
    }

    public static function all(): array { return array_column(self::catalog(), 'id'); }
    private static function resource(string $resource): array { return array_map(fn ($action) => "$resource.$action", self::RESOURCES[$resource][1]); }

    public static function legacy(): array
    {
        return [
            'sell' => ['products.lookup', 'customers.lookup', 'sales.create', 'sales.receipt', 'customers.create', 'price_types.view'],
            'products' => [...self::resource('products'), ...self::resource('price_types')],
            'purchases' => [...self::resource('purchases'), 'products.lookup', 'suppliers.lookup'],
            'sales' => ['sales.view', 'sales.update', 'sales.delete', 'sales.receipt'],
            'suppliers' => [...self::resource('suppliers'), ...self::resource('supplier_payments')],
            'customers' => [...self::resource('customers'), ...self::resource('customer_payments'), 'sales.update', 'sales.delete', 'sales.receipt'],
            'expenses' => self::resource('expenses'),
            'transactions' => ['customers.lookup', 'suppliers.lookup', ...self::resource('customer_payments'), 'supplier_payments.view', 'supplier_payments.update', 'supplier_payments.delete', ...self::resource('purchases'), ...self::resource('expenses')],
            'reports' => self::resource('reports'),
            'ecommerce_settings' => [...self::resource('shop_settings'), ...self::resource('shop_contacts'), ...self::resource('delivery_zones'), ...self::resource('shop_payment_methods')],
            'ecommerce_catalog' => [...self::resource('publications'), ...self::resource('promotions')],
            'ecommerce_orders' => ['online_orders.view'],
            'ecommerce_process' => ['online_orders.process'],
            'ecommerce_payments' => ['online_orders.confirm_payment'],
            'ecommerce_refunds' => ['online_orders.refund'],
        ];
    }

    public static function expand(array $permissions): array
    {
        $result = [];
        $legacy = self::legacy();
        $valid = self::all();
        foreach ($permissions as $permission) {
            if (isset($legacy[$permission])) $result = [...$result, ...$legacy[$permission]];
            elseif (in_array($permission, $valid, true)) $result[] = $permission;
        }
        return array_values(array_unique($result));
    }

    /** Returns alternatives; an empty array means this is not a core CRUD controller. */
    public static function required(string $controller, string $method): array
    {
        $resource = ['ProductController' => 'products', 'ProductImportController' => 'products', 'PriceTypeController' => 'price_types', 'SaleController' => 'sales', 'PurchaseController' => 'purchases', 'ExpenseController' => 'expenses', 'CustomerController' => 'customers', 'SupplierController' => 'suppliers', 'ReportController' => 'reports'][$controller] ?? null;
        if (!$resource) return [];
        if ($controller === 'ProductImportController') return ['products.import'];
        if (in_array($controller, ['CustomerController', 'SupplierController'], true)) {
            $prefix = $controller === 'CustomerController' ? 'customer_payments' : 'supplier_payments';
            $payment = ['storePayment' => 'create', 'updatePayment' => 'update', 'destroyPayment' => 'delete', 'showPayment' => 'view', 'allPayments' => 'view', 'payments' => 'view'];
            if (isset($payment[$method])) return ["$prefix.{$payment[$method]}"];
        }
        $read = ['index', 'categories', 'marketplaceCategories', 'lowStock', 'summary', 'barcode', 'photo', 'show', 'movements', 'detail', 'statement', 'sales', 'payments', 'allPayments', 'showPayment', 'products', 'today'];
        $action = ['store' => 'create', 'offlineSync' => 'create', 'internalBarcode' => 'create', 'update' => 'update', 'uploadPhoto' => 'update', 'deletePhoto' => 'update', 'destroy' => 'delete', 'destroyMany' => 'delete', 'adjustStock' => 'adjust_stock', 'receipt' => 'receipt', 'lastReceipt' => 'receipt', 'print' => 'receipt', 'csv' => 'export'][$method] ?? (in_array($method, $read, true) ? 'view' : '__unmapped');
        $required = ["$resource.$action"];
        if ($resource === 'products' && $action === 'view') $required[] = 'products.lookup';
        // Shared selection endpoints support checkout without granting a directory page.
        if ($resource === 'products' && in_array($method, ['index', 'show', 'photo', 'barcode', 'categories', 'marketplaceCategories'], true)) $required = [...$required, 'sales.create', 'sales.update', 'purchases.create', 'purchases.update', 'publications.view', 'publications.update'];
        if ($resource === 'products' && $method === 'internalBarcode') $required[] = 'products.update';
        if ($resource === 'price_types' && $action === 'view') $required = [...$required, 'sales.create', 'sales.update'];
        if ($resource === 'customers' && $method === 'index') $required = [...$required, 'customers.lookup', 'sales.create', 'sales.update', 'customer_payments.view', 'customer_payments.create'];
        if ($resource === 'suppliers' && $method === 'index') $required = [...$required, 'suppliers.lookup', 'purchases.create', 'purchases.update', 'supplier_payments.view', 'supplier_payments.create'];
        if ($resource === 'sales' && $method === 'show') $required = [...$required, 'sales.update', 'sales.delete', 'customers.view'];
        if ($resource === 'customers' && in_array($method, ['detail', 'statement', 'sales'], true)) $required[] = 'customer_payments.view';
        return $required;
    }
}
