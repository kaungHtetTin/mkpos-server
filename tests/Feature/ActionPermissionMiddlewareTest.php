<?php
namespace Tests\Feature;

use App\Http\Middleware\EnsureModuleAccess;
use App\Models\User;
use App\Services\AccessService;
use App\Services\AdminPinProtection;
use App\Services\PermissionCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ActionPermissionMiddlewareTest extends TestCase
{
    public function test_every_registered_core_action_has_a_permission_mapping(): void
    {
        $checked = 0;
        foreach ($this->app['router']->getRoutes() as $route) {
            if (!array_filter($route->middleware(), fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'module:'))) continue;
            $required = PermissionCatalog::required(class_basename($route->getControllerClass() ?? ''), $route->getActionMethod());
            if (!$required) continue;
            $this->assertContains($required[0], PermissionCatalog::all(), $route->uri());
            $checked++;
        }
        $this->assertGreaterThan(60, $checked);
    }

    public function test_staff_action_lookup_is_scoped_to_the_current_business(): void
    {
        $query = Mockery::mock();
        DB::shouldReceive('table')->with('access_roles')->once()->andReturn($query);
        $query->shouldReceive('where')->with('id', 9)->once()->andReturnSelf();
        $query->shouldReceive('where')->with('business_id', 42)->once()->andReturnSelf();
        $query->shouldReceive('value')->with('permissions')->once()->andReturn(null);
        $user = (new User())->forceFill(['role' => 'staff', 'access_role_id' => 9, 'business_id' => 42]);
        $this->assertSame([], (new AccessService())->actionPermissions($user));
    }

    private function actionRequest(string $controller, string $action, string $verb = 'PUT', string $path = '/api/products/1'): Request
    {
        $request = Request::create($path, $verb);
        $route = new Route($verb, ltrim($path, '/'), ['uses' => 'App\\Http\\Controllers\\Api\\'.$controller.'@'.$action, 'controller' => 'App\\Http\\Controllers\\Api\\'.$controller.'@'.$action]);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => new User(['role' => 'staff', 'business_id' => 1]));
        return $request;
    }

    public function test_missing_update_permission_is_denied_before_pin_or_controller(): void
    {
        $access = Mockery::mock(AccessService::class);
        $access->shouldReceive('allows')->withArgs(fn ($user, $required) => $required === ['products.update'])->once()->andReturn(false);
        $pin = Mockery::mock(AdminPinProtection::class);
        $pin->shouldNotReceive('authorize');
        $this->app->instance(AdminPinProtection::class, $pin);
        $request = $this->actionRequest('ProductController', 'update');
        $request->merge(['admin_pin' => '1234']);
        $this->expectException(HttpException::class);
        (new EnsureModuleAccess($access))->handle($request, fn () => $this->fail('Forbidden controller executed.'), 'products');
    }

    public function test_update_permission_still_checks_pin(): void
    {
        $access = Mockery::mock(AccessService::class);
        $access->shouldReceive('allows')->once()->andReturn(true);
        $request = $this->actionRequest('CustomerController', 'updatePayment', 'PUT', '/api/customer-payments/1');
        $pin = Mockery::mock(AdminPinProtection::class);
        $pin->shouldReceive('authorize')->with($request, null)->once();
        $this->app->instance(AdminPinProtection::class, $pin);
        $this->assertSame('saved', (new EnsureModuleAccess($access))->handle($request, fn () => 'saved', 'customers', 'transactions'));
    }

    public function test_view_does_not_request_pin(): void
    {
        $access = Mockery::mock(AccessService::class);
        $access->shouldReceive('allows')->once()->andReturn(true);
        $pin = Mockery::mock(AdminPinProtection::class);
        $pin->shouldNotReceive('authorize');
        $this->app->instance(AdminPinProtection::class, $pin);
        $this->assertSame('read', (new EnsureModuleAccess($access))->handle($this->actionRequest('ExpenseController', 'index', 'GET', '/api/expenses'), fn () => 'read', 'expenses'));
    }

    public function test_offline_sync_requires_sale_create_and_bulk_delete_requires_product_delete(): void
    {
        foreach ([['SaleController', 'offlineSync', 'sales.create'], ['ProductController', 'destroyMany', 'products.delete'], ['ProductController', 'adjustStock', 'products.adjust_stock']] as [$controller, $action, $permission]) {
            $access = Mockery::mock(AccessService::class);
            $access->shouldReceive('allows')->withArgs(fn ($user, $required) => $required === [$permission])->once()->andReturn(false);
            try {
                (new EnsureModuleAccess($access))->handle($this->actionRequest($controller, $action, 'POST'), fn () => $this->fail('Mutation ran.'), 'sell', 'products');
                $this->fail('Expected a permission denial.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
    }
}
