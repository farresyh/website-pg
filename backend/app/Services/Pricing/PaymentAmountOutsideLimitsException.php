<?php

namespace App\Services\Pricing;

use App\Services\Payment\Charge;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A charge outside its payment method's limits: below its minimum order
 * (ADR-022 2026-12-11 PayLater addendum, decision 8) or above its maximum
 * (ADR-154 2026-12-14 addendum, decision 4). Thrown by CheckoutTotalService
 * before any order or attempt exists, so nothing is held; renders as the
 * form's own validation error on the method.
 */
final class PaymentAmountOutsideLimitsException extends RuntimeException
{
    public function __construct(public readonly int $limitMinor, public readonly bool $aboveMaximum = false, string $currency = 'MYR')
    {
        $amount = Money::format(new Charge($currency, $limitMinor));

        parent::__construct($aboveMaximum
            ? "This payment method takes at most {$amount}. Please choose another method."
            : "This payment method needs at least {$amount} after discounts. Please choose another method.");
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'errors' => ['channel_code' => [$this->getMessage()]]], 422);
    }
}
