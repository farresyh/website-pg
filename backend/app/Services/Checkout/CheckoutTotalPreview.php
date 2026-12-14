<?php

namespace App\Services\Checkout;

/**
 * CheckoutService::previewTotal()'s return shape — everything the
 * storefront needs to render a Package Price / Transaction Fee /
 * Voucher Discount / Total breakdown before payment. Amounts are integer
 * minor units of `currency`, the region's (ADR-154 PR 4b); MYR is sen.
 */
final readonly class CheckoutTotalPreview
{
    public function __construct(
        public string $currency,
        public int $sellingPriceMinor,
        public ?float $memberDiscountPercent,
        public int $voucherDiscountMinor,
        public int $transactionFeeMinor,
        public int $finalAmountMinor,
        // ADR-118 V4: `sellingPriceMinor` is before the promo; this is what it saves.
        public int $promoDiscountMinor = 0,
        // ADR-141 decision 22: normal price − card price; 0 when no card priced the order.
        public int $nightMarketSavingMinor = 0,
        // ADR-022 2026-12-11 PayLater addendum, decisions 7 and 9: the amount a method's limit
        // is compared with (after every discount, before the fee), and whether the chosen one allows it.
        public int $feeBaseMinor = 0,
        public bool $channelAllowed = true,
        // ADR-024 decision 1's Apply button: the voucher's balance after this order; null without one.
        public ?int $voucherRemainingAfterMinor = null,
    ) {}
}
