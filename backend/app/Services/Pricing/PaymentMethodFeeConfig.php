<?php

namespace App\Services\Pricing;

/**
 * A payment method's fee is a percentage + flat fee (SET-11). For
 * flat-only methods (CHIP's FPX / DuitNow QR), set percentageRate to
 * 0.0. Rates must come from Settings, never hardcoded in application
 * code — this value object is just the shape, not the source of truth.
 */
final readonly class PaymentMethodFeeConfig
{
    public function __construct(
        public float $percentageRate,
        public int $flatFeeSen,
        public FeeRounding $rounding = FeeRounding::HalfUp,
        // ADR-022 2026-12-11 PayLater addendum, decisions 6–8: the least fee base this method takes; 0 = none.
        public int $minOrderSen = 0,
    ) {}

    /**
     * The one rule for a method's order limit (decision 8), on the fee base:
     * the price after every discount, before the fee (decision 7). A fee base
     * of 0 never reaches a gateway (a full voucher cover), so it always passes.
     */
    public function allowsAmount(int $feeBaseSen): bool
    {
        return $feeBaseSen === 0 || $feeBaseSen >= $this->minOrderSen;
    }
}
