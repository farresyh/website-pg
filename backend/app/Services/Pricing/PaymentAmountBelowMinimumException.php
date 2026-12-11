<?php

namespace App\Services\Pricing;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A charge below its payment method's minimum order (ADR-022 2026-12-11
 * PayLater addendum, decision 8). Thrown by CheckoutTotalService before any
 * order or attempt exists, so nothing is held; renders as the form's own
 * validation error on the method.
 */
final class PaymentAmountBelowMinimumException extends RuntimeException
{
    public function __construct(public readonly int $minOrderSen)
    {
        parent::__construct('This payment method needs at least RM'.number_format($minOrderSen / 100, 2).' after discounts. Please choose another method.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => ['channel_code' => [$this->getMessage()]]], 422);
    }
}
