<?php

namespace Tests\Unit;

use App\Exceptions\CheckoutQuoteException;
use App\Http\Controllers\Ecommerce\ShopController;
use App\Services\EcommerceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CheckoutRecoveryResponseTest extends TestCase
{
    private function request(): Request
    {
        return Request::create('/api/ecommerce/stores/fixture/checkout', 'POST', [
            'items' => [['product_id' => 1, 'quantity' => 2]], 'fulfillment' => 'pickup',
            'payment_method_id' => 'cash', 'customer_name' => 'Fixture recipient', 'phone' => '0912345678',
            'idempotency_key' => 'c1d923ee-fd3d-40c1-93be-c8c48ed9570e', 'quote_hash' => str_repeat('a', 64),
        ]);
    }

    private function checkoutController(\Throwable $failure): ShopController
    {
        $store = (object) ['id' => 1];
        $query = Mockery::mock();
        $query->shouldReceive('where')->once()->with('slug', 'fixture')->andReturnSelf();
        $query->shouldReceive('first')->once()->andReturn($store);
        DB::shouldReceive('table')->once()->with('storefront_settings')->andReturn($query);
        $service = Mockery::mock(EcommerceService::class);
        $service->shouldReceive('checkout')->once()->with($store, Mockery::type('array'), null)->andThrow($failure);
        return new ShopController($service);
    }

    public function test_only_a_domain_quote_rejection_emits_the_unplaced_order_contract(): void
    {
        $controller = $this->checkoutController(new CheckoutQuoteException('stock_changed', 409, 'Stock changed.'));
        $request = $this->request();
        try {
            $controller->checkout($request, 'fixture');
            $this->fail('A rejected checkout must throw until the HTTP boundary.');
        } catch (CheckoutQuoteException $error) {
            $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $error);
        }
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(['message' => 'Stock changed.', 'code' => 'checkout_review_required', 'reason' => 'stock_changed', 'order_placed' => false], $response->getData(true));
    }

    public function test_an_existing_key_conflict_is_not_converted_to_an_unplaced_order_signal(): void
    {
        $failure = new HttpException(409, 'This checkout key was already used with different details.');
        $controller = $this->checkoutController($failure);
        $this->expectExceptionObject($failure);
        $controller->checkout($this->request(), 'fixture');
    }

    public function test_quote_only_failure_does_not_make_a_claim_about_order_placement(): void
    {
        $store = (object) ['id' => 1];
        $service = Mockery::mock(EcommerceService::class);
        $service->shouldReceive('store')->once()->with('fixture')->andReturn($store);
        $service->shouldReceive('quote')->once()->with($store, Mockery::type('array'))->andThrow(new CheckoutQuoteException('payment_changed', 422, 'Payment method changed.'));
        $request = Request::create('/api/ecommerce/stores/fixture/quote', 'POST', $this->request()->all());
        try {
            (new ShopController($service))->quote($request, 'fixture');
            $this->fail('A rejected quote must throw until the HTTP boundary.');
        } catch (CheckoutQuoteException $error) {
            $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $error);
        }
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['message' => 'Payment method changed.', 'code' => 'quote_review_required', 'reason' => 'payment_changed'], $response->getData(true));
    }

    public function test_internal_quote_callers_keep_the_existing_exception_contract(): void
    {
        $request = Request::create('/', 'POST', $this->request()->all());
        $failure = new CheckoutQuoteException('payment_changed', 422, 'Payment method changed.');
        $this->assertFalse($failure->render($request));
        $store = (object) ['id' => 1];
        $service = Mockery::mock(EcommerceService::class);
        $service->shouldReceive('store')->once()->with('fixture')->andReturn($store);
        $service->shouldReceive('quote')->once()->with($store, Mockery::type('array'))->andThrow($failure);
        $this->expectExceptionObject($failure);
        (new ShopController($service))->quote($request, 'fixture');
    }
}
