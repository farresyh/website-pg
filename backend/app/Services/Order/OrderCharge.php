<?php

namespace App\Services\Order;

/**
 * ADR-154 decision 12 (PR 4b): what a foreign order's customer is charged,
 * in their currency's minor units, beside the MYR book the order's existing
 * columns keep. `amountMinor = sellingMinor − voucherMinor + feeMinor`, the
 * same identity as the MYR set; `promoMinor` is information only (the promo
 * is already inside `sellingMinor`, ADR-118 R1). Built only by `RegionPrice`.
 */
final readonly class OrderCharge
{
    public function __construct(
        public string $region,
        public string $currency,
        public int $fxQuoteId,
        public string $fxRate,
        public int $sellingMinor,
        public int $promoMinor,
        public int $voucherMinor,
        public int $feeMinor,
        public int $amountMinor,
        // ADR-154 2026-12-15 PR 5 addendum, point 7: in the membership's currency.
        public ?int $memberQuotaMinor = null,
    ) {
        if ($amountMinor !== $sellingMinor - $voucherMinor + $feeMinor) {
            throw new \LogicException("A charge of {$amountMinor} is not selling {$sellingMinor} − voucher {$voucherMinor} + fee {$feeMinor}.");
        }
    }

    /** @return array<string, int|string> the `orders` columns this charge fills. */
    public function columns(): array
    {
        return [
            'region' => $this->region,
            'currency' => $this->currency,
            'fx_quote_id' => $this->fxQuoteId,
            'fx_rate' => $this->fxRate,
            'charge_selling_minor' => $this->sellingMinor,
            'charge_promo_minor' => $this->promoMinor,
            'charge_voucher_minor' => $this->voucherMinor,
            'charge_fee_minor' => $this->feeMinor,
            'charge_amount_minor' => $this->amountMinor,
            'member_quota_minor' => $this->memberQuotaMinor,
        ];
    }
}
