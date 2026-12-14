<?php

namespace App\Services\Region;

use App\Services\Order\OrderCharge;
use App\Services\Pricing\PricingResolution;

/**
 * What `RegionPrice::book()` hands to the order: the MYR book (pricing with
 * its booked selling price and profit, and the voucher, fee and total in
 * sen) and, for a foreign order, the customer's charge set. A Malaysian
 * order's book is its total as computed, and its charge is null.
 */
final readonly class RegionBooking
{
    public function __construct(
        public PricingResolution $pricing,
        public int $voucherDiscountSen,
        public int $transactionFeeSen,
        public int $finalAmountSen,
        public ?OrderCharge $charge,
    ) {}
}
