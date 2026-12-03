<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Raised only by quote checks, before an order can be inserted. The checkout
// HTTP handler renders it after the transaction has rolled back. Retry identity
// conflicts deliberately retain their ordinary HttpException response.
class CheckoutQuoteException extends HttpException
{
    public function __construct(public readonly string $reason, int $status, string $message)
    {
        parent::__construct($status, $message);
    }

    public static function require(bool $condition, string $reason, int $status, string $message): void
    {
        if (! $condition) throw new self($reason, $status, $message);
    }

    public function render(Request $request): JsonResponse|false
    {
        if (! $request->isMethod('POST')) return false;
        if ($request->is('api/ecommerce/stores/*/checkout')) {
            return response()->json(['message' => $this->getMessage(), 'code' => 'checkout_review_required', 'reason' => $this->reason, 'order_placed' => false], $this->getStatusCode());
        }
        if ($request->is('api/ecommerce/stores/*/quote')) {
            return response()->json(['message' => $this->getMessage(), 'code' => 'quote_review_required', 'reason' => $this->reason], $this->getStatusCode());
        }
        // AI/Telegram call controllers internally and still need exceptions,
        // not a response object mistaken for an order/quote array.
        return false;
    }
}
