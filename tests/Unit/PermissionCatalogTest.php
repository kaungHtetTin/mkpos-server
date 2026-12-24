<?php
namespace Tests\Unit;

use App\Services\PermissionCatalog;
use PHPUnit\Framework\TestCase;

class PermissionCatalogTest extends TestCase
{
    public function test_view_does_not_grant_mutations_and_unknown_grants_are_discarded(): void
    {
        $this->assertSame(['products.view'], PermissionCatalog::expand(['products.view', 'products.*', 'unknown.delete']));
        $this->assertSame(['products.update'], PermissionCatalog::required('ProductController', 'update'));
        $this->assertSame(['products.delete'], PermissionCatalog::required('ProductController', 'destroyMany'));
        $this->assertSame(['products.update'], PermissionCatalog::required('ProductController', 'deletePhoto'));
        $this->assertSame(['sales.create'], PermissionCatalog::required('SaleController', 'offlineSync'));
        $this->assertSame(['customer_payments.delete'], PermissionCatalog::required('CustomerController', 'destroyPayment'));
    }

    public function test_legacy_grants_keep_cross_module_mutations(): void
    {
        $actions = PermissionCatalog::expand(['customers', 'transactions', 'sell']);
        foreach (['sales.create', 'sales.update', 'sales.delete', 'sales.receipt', 'customers.create', 'customer_payments.delete', 'supplier_payments.update', 'purchases.create', 'expenses.delete', 'products.lookup'] as $permission) {
            $this->assertContains($permission, $actions);
        }
        $this->assertNotContains('sales.view', $actions);
        $this->assertNotContains('products.delete', $actions);
        $this->assertNotContains('supplier_payments.create', PermissionCatalog::expand(['transactions']));
    }

    public function test_catalog_contains_all_legacy_actions_and_checkout_cannot_edit_inventory(): void
    {
        $this->assertSame(PermissionCatalog::all(), array_values(array_unique(PermissionCatalog::all())));
        foreach (PermissionCatalog::legacy() as $actions) $this->assertSame([], array_diff($actions, PermissionCatalog::all()));
        $this->assertContains('sales.create', PermissionCatalog::required('ProductController', 'index'));
        $this->assertNotContains('sales.create', PermissionCatalog::required('ProductController', 'update'));
        $this->assertSame(PermissionCatalog::legacy(), json_decode(file_get_contents(dirname(__DIR__, 3).'/shared/access/legacy-permissions.json'), true));
    }
}
