<?php

namespace App\Http\Middleware;

use App\Services\AccessService;
use App\Services\AdminPinProtection;
use App\Services\PermissionCatalog;
use Closure;
use Illuminate\Http\Request;

class EnsureModuleAccess
{
    public function __construct(private AccessService $access) {}

    public function handle(Request $request, Closure $next, string ...$modules)
    {
        $user = $request->user('web');
        $route = $request->route();
        $controller = class_basename($route->getControllerClass() ?? '');
        $method = $route->getActionMethod();
        $required = PermissionCatalog::required($controller, $method);
        if (!$required && $request->is('api/shop-admin/*')) {
            if ($controller === 'ShopCustomerController' && in_array('customers', $modules, true)) {
                $required = [$method === 'creditOptions' ? 'customers.view' : 'customers.update'];
            }

            $resource = ['ContactController' => 'shop_contacts', 'DeliveryZoneController' => 'delivery_zones', 'PaymentMethodController' => 'shop_payment_methods', 'PromotionController' => 'promotions'][$controller] ?? null;
            if (!$required && $resource) {
                $action = ['store' => 'create', 'update' => 'update', 'destroy' => 'delete', 'destroyMany' => 'delete'][$method] ?? (in_array($method, ['index', 'show'], true) ? 'view' : '__unmapped');
                $required = ["$resource.$action"];
            } elseif (!$required && in_array('ecommerce_settings', $modules, true)) {
                $required = [$request->isMethod('GET') ? 'shop_settings.view' : 'shop_settings.update'];
            } elseif (!$required && in_array('ecommerce_catalog', $modules, true)) {
                $required = [$request->isMethod('GET') ? 'publications.view' : 'publications.update'];
            } elseif (!$required) {
                foreach ($modules as $module) {
                    $required = [...$required, ...(PermissionCatalog::legacy()[$module] ?? [])];
                }
            }
        }
        $allowed = $user && ($required ? $this->access->allows($user, $required) : ($user->role === 'owner' || array_intersect($modules, $this->access->permissions($user))));
        abort_unless($allowed, 403, 'Your role does not allow this action.');
        // Permission is checked first: knowing the PIN never grants a missing action.
        $action = explode('.', $required[0] ?? '')[1] ?? '';
        if (!$request->isMethod('GET') && in_array($action, ['update', 'delete', 'adjust_stock'], true)) {
            app(AdminPinProtection::class)->authorize($request, $request->input('admin_pin'));
        }
        return $next($request);
    }
}
