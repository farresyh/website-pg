<?php

namespace App\Services\Region;

use App\Models\FxQuote;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Services\Currency\Presentment;
use App\Services\Order\OrderCharge;
use App\Services\Payment\Charge;
use App\Services\Pricing\CheckoutTotal;
use App\Services\Pricing\PricingResolution;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

/**
 * ADR-154 2026-12-14 addendum, decisions 1–2 (PR 4b): one region priced with
 * one quote. It converts a MYR price into the customer's currency and books
 * the customer's total back into MYR. Checkout goes through it for every
 * order; Malaysia is the identity, so a Malaysian order is priced and booked
 * exactly as before.
 *
 * The book (decision 2): the fee and total are each the charge at the
 * quote's mid, rounded half up; the voucher is the MYR its use takes off the
 * voucher's own book (2026-12-15 PR 5 addendum, point 4: IFRIC 22, so no
 * voucher FX arises); `selling_price` is the remainder, so
 * `final_amount = selling_price − voucher_discount + transaction_fee` holds
 * to the sen. The fee is never the remainder: it is unsigned.
 */
final readonly class RegionPrice
{
    private function __construct(
        public Region $region,
        private ?FxQuote $quote,
    ) {}

    public static function malaysia(): self
    {
        return new self(Region::MY, null);
    }

    /**
     * The current quote prices every order, preview and checkout alike; no
     * quote id ever comes from the client (decision 5).
     *
     * @throws RegionClosedException a foreign region with no valid quote
     */
    public static function at(Region $region, CarbonInterface $at): self
    {
        if ($region === Region::MY) {
            return self::malaysia();
        }

        return new self($region, FxQuote::current($region->currency(), $at) ?? throw RegionClosedException::noQuote($region));
    }

    /**
     * The region an order was priced in, at its own quote (expired or not):
     * for reading an order's MYR figures in the currency it was charged.
     */
    public static function ofOrder(Order $order): self
    {
        return $order->isForeign()
            ? new self(Region::from($order->region), FxQuote::query()->findOrFail($order->fx_quote_id))
            : self::malaysia();
    }

    public function currency(): string
    {
        return $this->region->currency();
    }

    public function isForeign(): bool
    {
        return $this->quote !== null;
    }

    /** A MYR price in the customer's minor units (`Presentment`, the only conversion). */
    public function convert(int $myrSen): int
    {
        return $this->quote === null
            ? $myrSen
            : Presentment::convert($myrSen, $this->region, (string) $this->quote->local_per_myr, $this->quote->buffer_bps);
    }

    /**
     * ADR-154 2026-12-15 PR 5 addendum, point 7: a member's quota, held in
     * this region's currency, read into MYR for the MYR member pricing
     * (the inverse of convert(), rounded down).
     */
    public function quotaInMyr(int $localMinor): int
    {
        return $this->quote === null
            ? $localMinor
            : Presentment::inverse($localMinor, $this->region, (string) $this->quote->local_per_myr, $this->quote->buffer_bps);
    }

    /**
     * ADR-154 2026-12-15 PR 5 addendum, points 7–8: the one rule for a
     * member's quota, read by the catalog and by checkout alike. The quota
     * held in the membership's currency, read into MYR; null when the
     * membership was bought in another region (no member price here).
     */
    public function memberQuotaInMyr(Membership $membership): ?int
    {
        return $membership->regionEnum() === $this->region ? $this->quotaInMyr((int) $membership->quota_remaining_minor) : null;
    }

    /** A visitor's anchor: the plan's full quota in this region, read into MYR; null when the plan has no price here. */
    public function planQuotaInMyr(MembershipPlan $plan): ?int
    {
        $price = $plan->priceIn($this->currency());

        return $price === null ? null : $this->quotaInMyr($price['quota_minor']);
    }

    /**
     * Point 11: a membership checkout attempt's money, the charge in this
     * region's currency beside its MYR book at the quote's mid. Malaysia is
     * its MYR columns alone.
     *
     * @param  int  $feeMinor  the plan's listed fee here (`MembershipPlan::priceIn()`)
     * @param  int  $totalMinor  the fee plus the payment method's fee, in the same units
     * @return array<string, int|string|null> the `membership_checkout_attempts` columns
     */
    public function bookFee(int $feeMinor, int $totalMinor): array
    {
        if ($this->quote === null) {
            return ['region' => 'MY', 'currency' => 'MYR', 'fee_sen' => $feeMinor, 'total_charged_sen' => $totalMinor];
        }

        return [
            'region' => $this->region->value,
            'currency' => $this->currency(),
            'fx_quote_id' => $this->quote->id,
            'fx_rate' => (string) $this->quote->local_per_myr,
            'fee_sen' => $this->toSen($feeMinor),
            'total_charged_sen' => $this->toSen($totalMinor),
            'charge_fee_minor' => $feeMinor,
            'charge_amount_minor' => $totalMinor,
        ];
    }

    /**
     * A public MYR price as the API's money object in this region's currency
     * (ADR-154 2026-12-14 4c addendum, decision 3). Called after a cache, so
     * the caches stay MYR.
     *
     * @return array{minor: int, currency: string, display: string}
     */
    public function money(int $myrSen): array
    {
        return Money::json(new Charge($this->currency(), $this->convert($myrSen)));
    }

    /**
     * In place of every `*_sen` price in a public row, its `*_money` object,
     * in this region's currency. Keys missing from the row are skipped; a null
     * price stays null. The
     * `*_sen` key goes: it is MYR even abroad, and no client reads it
     * (ADR-154 PRD item 117, the catalog and hero contract step).
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $senKeys
     * @return array<string, mixed>
     */
    public function withMoney(array $row, array $senKeys): array
    {
        return self::renameToMoney($row, $senKeys, $this);
    }

    /**
     * The one `*_sen` → `*_money` rule: each key present is replaced by its
     * money object at `$price`, or by null when there is no price (a closed
     * region, `StorefrontRegion::withMoney()`) or no amount (a game with no
     * active package). A missing key stays missing.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $senKeys
     * @return array<string, mixed>
     */
    public static function renameToMoney(array $row, array $senKeys, ?self $price): array
    {
        foreach ($senKeys as $key) {
            if (! array_key_exists($key, $row)) {
                continue;
            }
            $row[substr($key, 0, -4).'_money'] = $price !== null && is_int($row[$key]) ? $price->money($row[$key]) : null;
            unset($row[$key]);
        }

        return $row;
    }

    /**
     * @param  PricingResolution  $pricing  the MYR pricing the charge was converted from (after the promo)
     * @param  CheckoutTotal  $charge  the customer's total in this region's minor units
     * @param  int  $listedMyrSen  the selling price before the promo, for the charge's promo line
     * @param  int  $voucherMyrSen  the voucher use's MYR (`VoucherPreview::$discountMyrSen`); 0 without a voucher
     */
    public function book(PricingResolution $pricing, CheckoutTotal $charge, int $listedMyrSen, int $voucherMyrSen = 0): RegionBooking
    {
        if ($this->quote === null) {
            return new RegionBooking($pricing, $charge->voucherDiscount, $charge->transactionFee, $charge->finalAmount, null);
        }

        // MYR 0 with local units is legitimate: the use that took a voucher's
        // last sen can leave a few local units behind (PR 7-prep A1).
        if ($charge->voucherDiscount === 0 && $voucherMyrSen !== 0) {
            throw new \LogicException('A foreign voucher is booked at the MYR it carries, and only with a voucher.');
        }

        $finalSen = $this->toSen($charge->finalAmount);
        $feeSen = $this->toSen($charge->transactionFee);
        $voucherSen = $voucherMyrSen;

        return new RegionBooking(
            pricing: $pricing->withBookedSellingPrice($finalSen - $feeSen + $voucherSen),
            voucherDiscountSen: $voucherSen,
            transactionFeeSen: $feeSen,
            finalAmountSen: $finalSen,
            charge: new OrderCharge(
                region: $this->region->value,
                currency: $this->currency(),
                fxQuoteId: $this->quote->id,
                fxRate: (string) $this->quote->local_per_myr,
                sellingMinor: $charge->sellingPrice,
                promoMinor: $this->convert($listedMyrSen) - $charge->sellingPrice,
                voucherMinor: $charge->voucherDiscount,
                feeMinor: $charge->transactionFee,
                amountMinor: $charge->finalAmount,
                // Point 7: the member quota this order debits, booked once on its own quote.
                memberQuotaMinor: $pricing->memberQuotaSen === null ? null : $this->convert($pricing->memberQuotaSen),
            ),
        );
    }

    /** Local minor units at the quote's mid, in sen: MPERS 30.7, the spot rate on the day (decision 13). */
    private function toSen(int $localMinor): int
    {
        return BigDecimal::of($localMinor)
            ->multipliedBy(100)
            ->dividedBy(
                BigDecimal::of((string) $this->quote->local_per_myr)->multipliedBy(BigDecimal::ten()->power($this->region->exponent())),
                0,
                RoundingMode::HalfUp,
            )
            ->toInt();
    }
}
