<?php

namespace App\Services\Checkout;

use App\Services\Pricing\CheckoutTotal;
use App\Services\Region\RegionBooking;
use App\Services\Voucher\VoucherPreview;

/**
 * One priced checkout, the same for preview and initiate (ADR-154
 * 2026-12-14 addendum, decision 1): the customer's total in the region's
 * minor units, and the MYR book an order would be written with. A total a
 * voucher fully covers carries no fee and charges 0 (ADR-024 decision 5).
 */
final readonly class CheckoutPrice
{
    public function __construct(
        public ?VoucherPreview $voucherPreview,
        public CheckoutTotal $total,
        public bool $fullyCoveredByVoucher,
        public RegionBooking $booking,
    ) {}
}
