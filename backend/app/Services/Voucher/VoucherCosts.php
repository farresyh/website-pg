<?php

namespace App\Services\Voucher;

use App\Models\Voucher;
use App\Models\VoucherRedemption;

/**
 * Every payer a voucher can be charged to. A voucher has at most one; the
 * others ignore it, so a caller never asks who paid. A new payer is one
 * more VoucherCost here.
 */
final class VoucherCosts
{
    public function __construct(
        public readonly MarketingVoucherCost $marketing,
        public readonly AffiliateVoucherCost $affiliate,
    ) {}

    /** @return list<VoucherCost> */
    private function all(): array
    {
        return [$this->marketing, $this->affiliate];
    }

    /** Before a revoke is saved: the unspent part goes back to whoever paid. */
    public function closeOut(Voucher $voucher, int $by): void
    {
        foreach ($this->all() as $cost) {
            $cost->closeOut($voucher, null, $by);
        }
    }

    /** After a restore is saved. */
    public function returnRestored(VoucherRedemption $redemption, Voucher $voucher): void
    {
        foreach ($this->all() as $cost) {
            $cost->returnRestored($redemption, $voucher);
        }
    }

    /** @return int how many expired vouchers returned something */
    public function sweepExpired(): int
    {
        return array_sum(array_map(fn (VoucherCost $cost) => $cost->sweepExpired(), $this->all()));
    }
}
