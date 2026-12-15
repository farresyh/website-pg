<?php

namespace App\Services\Pricing;

use App\Models\Membership;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\NightMarket\NightMarketPrice;
use App\Services\Region\RegionPrice;
use InvalidArgumentException;

/**
 * Decides which price an Order is charged at across every product-sale
 * channel, and returns one PricingResolution the caller consumes whole —
 * CheckoutService (initiate + previewTotal) and ResellerOrderPlacementService
 * no longer branch on the pricing basis themselves, and the three inline
 * `PricingService::calculateForAffiliate(…, 0.0)` copies in the wallet /
 * bot / API channels are gone.
 *
 * Two channel-explicit entry points, mirroring `PricingService`'s own
 * `calculate()` vs `calculateForAffiliate()` split (ADR-060 PR-4b):
 *
 *  - resolveStorefront()      the guest storefront 2×2 —
 *       · Member          a valid, in-quota membership was resolved. Member
 *                         price overrides everything; `affiliateProfit` is
 *                         0 and `normalSellingPrice` records the non-member
 *                         price.
 *       · Affiliate        `$tierMarkupPct` is non-null — a third-party
 *                         affiliate storefront order priced against an
 *                         active/grace wholesale tier (ADR-056).
 *       · Standard         no membership, no tier — the plain guest chain.
 *       · Affiliate-lapsed `$tierMarkupPct` comes through null, so this
 *                         resolves to the exact same Standard path a guest
 *                         order uses (ADR-060 2026-09-05 addendum §3) — not
 *                         its own basis.
 *       · NightMarket      a card was offered (ADR-141 decision 14) and its
 *                         price is lower than the member price, or than
 *                         Standard for a non-member. Owned brands only: a
 *                         card is refused when a tier or a brand markup
 *                         applies.
 *
 *  - resolveResellerWallet()  the prepaid-wallet channel (Reseller API +
 *       Bot, ADR-073) — wholesale base `cost × (1 + tier%)`, no affiliate
 *       margin layered on, `basis = ResellerWallet`.
 *
 * Membership subscription is deliberately NOT a channel here — it is a
 * subscription fee, not a product sale (`MembershipCheckoutAttempt`,
 * `membership_fee` ledger credit), and shares only the ledger + gateway.
 *
 * This is an unlocked read that only *decides* the price. The locked
 * commits (membership quota decrement, voucher redemption) stay in
 * CheckoutService at the trust points VoucherService::redeem() already
 * uses.
 */
final class OrderPricingResolver
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly MembershipPricingService $membershipPricing,
    ) {}

    /**
     * @param  float|null  $tierMarkupPct  the storefront brand's active
     *                                     wholesale tier markup (`Affiliate::storefrontPriceTerms()`),
     *                                     or null when the brand has no tier / the tier lapsed. Null is
     *                                     behaviourally identical to the pre-ADR-060 guest chain.
     */
    public function resolveStorefront(
        int $costPriceSen,
        int $standardSellingPriceSen,
        float $packageMarkupPercent,
        float $affiliateMarkupPct,
        ?float $tierMarkupPct,
        ?int $membershipId,
        ?NightMarketOffer $nightMarket = null,
        // ADR-154 2026-12-15 PR 5 addendum, points 7–8: the order's region, for the member's.
        ?RegionPrice $region = null,
    ): PricingResolution {
        if ($nightMarket !== null && ($tierMarkupPct !== null || $affiliateMarkupPct != 0.0)) {
            throw new InvalidArgumentException("A Night Market card is for an owned brand's Standard price only; this brand prices with a tier or its own markup (card {$nightMarket->cardId}).");
        }

        $breakdown = $this->pricing->calculateForAffiliate(
            $costPriceSen,
            $standardSellingPriceSen,
            $tierMarkupPct,
            $affiliateMarkupPct,
        );

        $member = $this->resolveMember($membershipId, $costPriceSen, $packageMarkupPercent, $breakdown->sellingPrice, $region ?? RegionPrice::malaysia());

        // ADR-141 decision 14: the lower of the member price (or Standard) and the card wins.
        // A tie keeps the member/Standard price, so the card stays unused.
        $card = $nightMarket === null ? null : NightMarketPrice::quote($costPriceSen, $standardSellingPriceSen, $nightMarket->cutPermille, $nightMarket->isCombo, $nightMarket->terms);

        if ($card !== null && $card->priceSen < ($member['memberPriceSen'] ?? $breakdown->sellingPrice)) {
            return new PricingResolution(
                costPriceSen: $costPriceSen,
                standardSellingPriceSen: $standardSellingPriceSen,
                sellingPriceSen: $card->priceSen,
                platformProfitSen: $card->priceSen - $costPriceSen,
                affiliateProfitSen: 0,
                basis: PricingBasis::NightMarket,
                normalSellingPriceSen: $breakdown->sellingPrice,
                nightMarketCardId: $nightMarket->cardId,
            );
        }

        if ($member !== null) {
            return new PricingResolution(
                costPriceSen: $costPriceSen,
                standardSellingPriceSen: $standardSellingPriceSen,
                sellingPriceSen: $member['memberPriceSen'],
                platformProfitSen: $member['memberPriceSen'] - $costPriceSen,
                affiliateProfitSen: 0,
                basis: PricingBasis::Member,
                normalSellingPriceSen: $breakdown->sellingPrice,
                membershipId: $member['membershipId'],
                memberDiscountPercent: $member['discountPercent'],
                memberQuotaSen: $member['quotaSen'],
                // ADR-105 decision 3 — freeze the package's own
                // markup_percent at this moment, so a later resend
                // reconciles against what this order was actually priced
                // on, not whatever the package's markup_percent happens
                // to be by then.
                markupPercent: $packageMarkupPercent,
            );
        }

        return new PricingResolution(
            costPriceSen: $breakdown->costPrice,
            standardSellingPriceSen: $breakdown->standardSellingPrice,
            sellingPriceSen: $breakdown->sellingPrice,
            platformProfitSen: $breakdown->platformProfit,
            affiliateProfitSen: $breakdown->affiliateProfit,
            basis: $tierMarkupPct !== null ? PricingBasis::Affiliate : PricingBasis::Standard,
            wholesaleMarkupPct: $tierMarkupPct,
        );
    }

    /**
     * The prepaid-wallet channel. `$tierMarkupPct` is never null here — a
     * Reseller with no assigned tier is rejected upstream
     * (`NoResellerTierAssignedException`), it never reaches pricing.
     * `calculateForAffiliate(…, 0.0)` yields `affiliateProfit = 0` by
     * construction — ADR-073 decision 6's "no reseller_profit line" is not
     * a branch to remember.
     */
    public function resolveResellerWallet(
        int $costPriceSen,
        int $standardSellingPriceSen,
        float $tierMarkupPct,
    ): PricingResolution {
        $breakdown = $this->pricing->calculateForAffiliate(
            $costPriceSen,
            $standardSellingPriceSen,
            $tierMarkupPct,
            0.0,
        );

        return new PricingResolution(
            costPriceSen: $breakdown->costPrice,
            standardSellingPriceSen: $breakdown->standardSellingPrice,
            sellingPriceSen: $breakdown->sellingPrice,
            platformProfitSen: $breakdown->platformProfit,
            affiliateProfitSen: $breakdown->affiliateProfit,
            basis: PricingBasis::ResellerWallet,
            wholesaleMarkupPct: $tierMarkupPct,
        );
    }

    /**
     * ADR-126 decisions 2 and 7: a joki order. The selling price is fixed
     * (JokiPricingService's table price) and the payout is derived from
     * it: `round(selling × share%)` to the sen, never to the ringgit. The
     * platform keeps the rest; at a 100% share that is RM0 by design.
     */
    public function resolveFixed(int $sellingPriceSen, float $payoutSharePct): PricingResolution
    {
        if ($sellingPriceSen <= 0 || $payoutSharePct <= 0 || $payoutSharePct > 100) {
            throw new InvalidArgumentException("A fixed price needs a positive price and a payout share in (0, 100]; got {$sellingPriceSen} sen at {$payoutSharePct}%.");
        }

        $payoutSen = (int) round($sellingPriceSen * $payoutSharePct / 100);

        return new PricingResolution(
            costPriceSen: $payoutSen,
            standardSellingPriceSen: $sellingPriceSen,
            sellingPriceSen: $sellingPriceSen,
            platformProfitSen: $sellingPriceSen - $payoutSen,
            affiliateProfitSen: 0,
            basis: PricingBasis::Fixed,
        );
    }

    /**
     * Returns null (standard pricing applies) for three reasons treated
     * identically — no membership, plan missing (defensive only), or no
     * saving left within the quota. Short quota prices the order with the
     * saving on the quota's share only (ADR-027 2026-12-07 addendum,
     * replacing the 2026-09-20 all-or-nothing fallback); checkout is never
     * blocked over it.
     *
     * @return array{membershipId: int, memberPriceSen: int, discountPercent: float, quotaSen: int}|null
     */
    private function resolveMember(?int $membershipId, int $costPriceSen, float $packageMarkupPercent, int $standardPriceSen, RegionPrice $region): ?array
    {
        if ($membershipId === null) {
            return null;
        }

        $membership = Membership::query()->with('membershipPlan')->find($membershipId);

        // ADR-154 2026-12-15 PR 5 addendum, point 8: a member price only in the region the membership was bought in.
        if ($membership === null || $membership->membershipPlan === null || $membership->regionEnum() !== $region->region) {
            return null;
        }

        $discountPercent = (float) $membership->membershipPlan->discount_percent;
        $memberPriceSen = $this->membershipPricing->calculateMemberPrice(
            $costPriceSen,
            $packageMarkupPercent,
            $discountPercent,
        );

        // Point 7: the price stays MYR; the quota, held in the membership's currency, is read into MYR.
        $quote = $this->membershipPricing->priceWithinQuota($standardPriceSen, $memberPriceSen, $region->quotaInMyr($membership->quota_remaining_sen));

        return $quote === null ? null : [
            'membershipId' => $membership->id,
            'memberPriceSen' => $quote['price_sen'],
            'discountPercent' => $discountPercent,
            'quotaSen' => $quote['quota_sen'],
        ];
    }
}
