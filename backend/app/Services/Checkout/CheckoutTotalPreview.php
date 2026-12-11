<?php

namespace App\Services\Checkout;

/**
 * CheckoutService::previewTotal()'s return shape — everything the
 * storefront needs to render a Package Price / Transaction Fee /
 * Voucher Discount / Total breakdown before payment. All amounts in
 * integer sen, same convention as CheckoutTotal/PricingBreakdown.
 */
final readonly class CheckoutTotalPreview
{
    public function __construct(
        public int $sellingPriceSen,
        public ?float $memberDiscountPercent,
        public int $voucherDiscountSen,
        public int $transactionFeeSen,
        public int $finalAmountSen,
        // ADR-118 V4: `sellingPriceSen` is before the promo; this is the RM saved.
        public int $promoDiscountSen = 0,
        // ADR-141 decision 22: normal price − card price; 0 when no card priced the order.
        public int $nightMarketSavingSen = 0,
        // ADR-022 2026-12-11 PayLater addendum, decisions 7 and 9: the amount a method's limit
        // is compared with (after every discount, before the fee), and whether the chosen one allows it.
        public int $feeBaseSen = 0,
        public bool $channelAllowed = true,
    ) {}
}
