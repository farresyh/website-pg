<?php

namespace App\Services\Pricing;

/**
 * The single output of OrderPricingResolver — every price/profit/basis
 * value an Order needs, resolved from one place instead of the
 * `standard`-vs-`member` (and, from ADR-060, `affiliate-tier`-vs-
 * `affiliate-lapsed`-vs-`reseller-wallet`) ternaries that were scattered
 * through CheckoutService and hand-rolled again in the wallet channel.
 *
 * All amounts are integer sen (backend/AGENTS.md — never float ringgit).
 *
 *  - `sellingPriceSen`     what the buyer is charged, before voucher/fee.
 *  - `platformProfitSen`   the platform's cut (standard markup, member
 *                          margin, or wholesale-tier markup).
 *  - `affiliateProfitSen`  a third-party affiliate's own margin — 0 for
 *                          every non-affiliate basis.
 *  - `normalSellingPriceSen`  the Standard counterfactual for a
 *                          discounted basis — Member and NightMarket (the
 *                          `orders.normal_selling_price` column); null
 *                          otherwise. Its readers tell the two apart by
 *                          `membership_id` / `pricing_basis` (ADR-141
 *                          decision 14).
 *  - `membershipId` / `memberDiscountPercent`  set only for the Member
 *                          basis — the values stamped onto the Order and
 *                          used by the locked quota decrement.
 *  - `wholesaleMarkupPct`  the wholesale tier markup this order was priced
 *                          against — set for the Affiliate and
 *                          ResellerWallet bases (the `orders.
 *                          wholesale_markup_pct` snapshot, ORD-9, read
 *                          back by OrderResendService); null for Standard
 *                          and Member.
 *  - `markupPercent`      the *package's own* `markup_percent` this order
 *                          was priced against — set only for the Member
 *                          basis (the `orders.markup_percent` snapshot,
 *                          ADR-105 decision 3, read back by
 *                          OrderResendService instead of re-fetching the
 *                          package's current, possibly-since-changed
 *                          markup_percent); null for every other basis.
 *  - `nightMarketCardId`  the card a NightMarket order was priced with
 *                          (ADR-141 decision 15, `orders.night_market_card_id`,
 *                          reserved as a checkout instrument); null otherwise.
 */
final readonly class PricingResolution
{
    public function __construct(
        public int $costPriceSen,
        public int $standardSellingPriceSen,
        public int $sellingPriceSen,
        public int $platformProfitSen,
        public int $affiliateProfitSen,
        public PricingBasis $basis,
        public ?int $normalSellingPriceSen = null,
        public ?int $membershipId = null,
        public ?float $memberDiscountPercent = null,
        public ?float $wholesaleMarkupPct = null,
        public ?float $markupPercent = null,
        public ?int $nightMarketCardId = null,
        // ADR-027 2026-12-07 addendum, decision 3: what a Member order debits from the quota.
        public ?int $memberQuotaSen = null,
    ) {}

    /**
     * ADR-118 V7, ADR-158 decisions 10 and 11: the price after a promo, the
     * discount taken off whoever pays for it. An affiliate's own profit may
     * go below zero; the platform's cut then stays what it would have been.
     */
    public function withPromoDiscount(int $discountSen, bool $paidByAffiliate = false): self
    {
        return new self(
            costPriceSen: $this->costPriceSen,
            standardSellingPriceSen: $this->standardSellingPriceSen,
            sellingPriceSen: $this->sellingPriceSen - $discountSen,
            platformProfitSen: $this->platformProfitSen - ($paidByAffiliate ? 0 : $discountSen),
            affiliateProfitSen: $this->affiliateProfitSen - ($paidByAffiliate ? $discountSen : 0),
            basis: $this->basis,
            normalSellingPriceSen: $this->normalSellingPriceSen,
            membershipId: $this->membershipId,
            memberDiscountPercent: $this->memberDiscountPercent,
            wholesaleMarkupPct: $this->wholesaleMarkupPct,
            markupPercent: $this->markupPercent,
            nightMarketCardId: $this->nightMarketCardId,
            memberQuotaSen: $this->memberQuotaSen,
        );
    }

    /**
     * ADR-154 2026-12-14 addendum, decision 2: a foreign order's selling price
     * is booked from its charge, and the profit follows the booked price,
     * never the one before conversion. The difference (the buffer and the
     * rounding) is the platform's: an affiliate's earnings stay in MYR as
     * priced (decision 2), and the cost does not move.
     */
    public function withBookedSellingPrice(int $sellingSen): self
    {
        return new self(
            costPriceSen: $this->costPriceSen,
            standardSellingPriceSen: $this->standardSellingPriceSen,
            sellingPriceSen: $sellingSen,
            platformProfitSen: $this->platformProfitSen + ($sellingSen - $this->sellingPriceSen),
            affiliateProfitSen: $this->affiliateProfitSen,
            basis: $this->basis,
            normalSellingPriceSen: $this->normalSellingPriceSen,
            membershipId: $this->membershipId,
            memberDiscountPercent: $this->memberDiscountPercent,
            wholesaleMarkupPct: $this->wholesaleMarkupPct,
            markupPercent: $this->markupPercent,
            nightMarketCardId: $this->nightMarketCardId,
            memberQuotaSen: $this->memberQuotaSen,
        );
    }
}
