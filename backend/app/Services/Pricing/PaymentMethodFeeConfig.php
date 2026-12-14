<?php

namespace App\Services\Pricing;

/**
 * A payment method's fee is a percentage + flat fee (SET-11), optionally
 * with a minimum fee and bands that change the rate from a charged total
 * up (ADR-154 2026-12-14 addendum, decision 4: PayNow 0.9% below S$100,
 * 0.65% + S$0.30 from it; QR Ph 1% or ₱20). Amounts are in the method's
 * currency's minor units. Rates must come from Settings, never hardcoded
 * in application code — this value object is just the shape.
 */
final readonly class PaymentMethodFeeConfig
{
    /**
     * @param  list<array{from_minor: int, percentage_rate: float|int|string, flat_fee_minor: int}>  $bands
     */
    public function __construct(
        public float $percentageRate,
        public int $flatFeeMinor,
        public FeeRounding $rounding = FeeRounding::HalfUp,
        // ADR-022 2026-12-11 PayLater addendum, decisions 6–8: the least fee base this method takes; 0 = none.
        public int $minOrderMinor = 0,
        public int $minFeeMinor = 0,
        // The most the method's gateway takes in one charge, fee included; null = no limit.
        public ?int $maxOrderMinor = null,
        public array $bands = [],
        public string $currency = 'MYR',
    ) {}

    /**
     * The one rule for a method's order limit (decision 8), on the fee base:
     * the price after every discount, before the fee (decision 7). A fee base
     * of 0 never reaches a gateway (a full voucher cover), so it always passes.
     */
    public function allowsAmount(int $feeBaseMinor): bool
    {
        return $feeBaseMinor === 0 || $feeBaseMinor >= $this->minOrderMinor;
    }

    /** The gateway's cut of a charged total: the band the total falls in, rounded its way, never below the minimum fee. */
    public function cutOf(int $totalMinor): int
    {
        [$rate, $flat] = [$this->percentageRate, $this->flatFeeMinor];
        foreach ($this->bands as $band) {
            if ($totalMinor >= (int) $band['from_minor']) {
                [$rate, $flat] = [(float) $band['percentage_rate'], (int) $band['flat_fee_minor']];
            }
        }

        return max($this->rounding->of($totalMinor * (int) round($rate * 100), 10000) + $flat, $this->minFeeMinor);
    }
}
