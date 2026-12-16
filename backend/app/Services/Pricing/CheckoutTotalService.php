<?php

namespace App\Services\Pricing;

final class CheckoutTotalService
{
    public function calculate(
        int $sellingPrice,
        int $voucherDiscount,
        PaymentMethodFeeConfig $fee,
    ): CheckoutTotal {
        if ($voucherDiscount < 0) {
            throw new InvalidPricingConfigException(
                "voucher_discount ({$voucherDiscount}) cannot be negative",
            );
        }

        if ($voucherDiscount > $sellingPrice) {
            throw new InvalidPricingConfigException(
                "voucher_discount ({$voucherDiscount}) exceeds selling_price ({$sellingPrice})",
            );
        }

        if ($fee->percentageRate >= 100) {
            throw new InvalidPricingConfigException("percentage_rate ({$fee->percentageRate}) must be below 100");
        }

        $feeBase = $sellingPrice - $voucherDiscount;

        if (! $fee->allowsAmount($feeBase)) {
            throw new PaymentAmountOutsideLimitsException($fee->minOrderMinor, currency: $fee->currency);
        }
        $transactionFee = $this->grossedUpFee($feeBase, $fee);
        $finalAmount = $feeBase + $transactionFee;

        // ADR-154 2026-12-14 addendum, decision 4: the gateway's own ceiling is on what it charges, fee included.
        if ($feeBase > 0 && $fee->maxOrderMinor !== null && $finalAmount > $fee->maxOrderMinor) {
            throw new PaymentAmountOutsideLimitsException($fee->maxOrderMinor, aboveMaximum: true, currency: $fee->currency);
        }

        return new CheckoutTotal(
            sellingPrice: $sellingPrice,
            voucherDiscount: $voucherDiscount,
            feeBase: $feeBase,
            transactionFee: $transactionFee,
            finalAmount: $finalAmount,
        );
    }

    /**
     * ADR-024 2026-11-01 addendum: the customer pays the gateway's fee, and
     * the gateway takes its percentage of what the customer pays — fee
     * included — so the fee is grossed up rather than taken of the base.
     * The fee is the fixed point "fee == the gateway's cut of base + fee",
     * with the cut rounded the way that gateway rounds it (CHIP half up,
     * HitPay down, Curlec up; build-log 2026-12-11). One always exists: the
     * cut grows by at most 1 sen per sen of fee, since the rate is below 100%.
     * A band and a minimum fee (ADR-154 2026-12-14 addendum, decision 4) are
     * part of the cut, so the fixed point is always in the band its own
     * total falls in.
     *
     * More than one fee can be a fixed point (a rounding tie, or just below a
     * band: S$99.10 pays S$0.89 or S$0.95). Walking up from 0 on the
     * monotonic cut reaches the least one, so the customer pays the lowest
     * fee that still covers the cut (PR 7-prep A4).
     */
    private function grossedUpFee(int $feeBase, PaymentMethodFeeConfig $fee): int
    {
        $cut = $fee->cutOf(...);

        $transactionFee = 0;

        // Each step adds at most the rate times the last step, so this settles in a few rounds.
        for ($i = 0; $i < 50; $i++) {
            $next = $cut($feeBase + $transactionFee);
            if ($next === $transactionFee) {
                return $transactionFee;
            }
            $transactionFee = $next;
        }

        throw new InvalidPricingConfigException("transaction fee did not settle for base {$feeBase}");
    }
}
