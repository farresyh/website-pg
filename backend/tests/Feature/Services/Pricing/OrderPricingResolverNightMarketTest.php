<?php

namespace Tests\Feature\Services\Pricing;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\NightMarket\NightMarketTerms;
use App\Services\Pricing\MembershipPricingService;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Pricing\PricingBasis;
use App\Services\Pricing\PricingService;
use App\Services\Region\RegionPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * ADR-141 decision 14: a Night Market card is decided only inside
 * resolveStorefront. The lower of the member price (or Standard) and the
 * card price wins; when the card wins the order is basis NightMarket, with
 * no membership (so no quota debit) and the Standard counterfactual in
 * normalSellingPrice. Refused on a brand that prices with a tier or its
 * own markup (a third-party affiliate).
 */
class OrderPricingResolverNightMarketTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): OrderPricingResolver
    {
        return new OrderPricingResolver(new PricingService, new MembershipPricingService(new PricingService));
    }

    private function offer(int $cutPermille = 750, bool $combo = false): NightMarketOffer
    {
        return new NightMarketOffer(
            cardId: 42,
            email: 'buyer@example.com',
            cutPermille: $cutPermille,
            isCombo: $combo,
            terms: new NightMarketTerms(600, 900, 800, 150, 50),
        );
    }

    public function test_the_card_price_wins_over_standard(): void
    {
        $r = $this->resolver()->resolveStorefront(2000, 2300, 15.0, 0.0, null, null, RegionPrice::malaysia(), $this->offer());

        $this->assertSame(PricingBasis::NightMarket, $r->basis);
        $this->assertSame(2075, $r->sellingPriceSen);
        $this->assertSame(75, $r->platformProfitSen);
        $this->assertSame(0, $r->affiliateProfitSen);
        $this->assertSame(2300, $r->normalSellingPriceSen);
        $this->assertNull($r->membershipId);
        $this->assertNull($r->memberDiscountPercent);
        $this->assertSame(42, $r->nightMarketCardId);
    }

    public function test_a_cheaper_member_price_wins_and_the_card_is_not_used(): void
    {
        $plan = MembershipPlan::query()->create(['name' => 'Tier 9', 'fee_sen' => 690, 'quota_sen' => 100000, 'discount_percent' => 100]);
        $membership = Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'buyer@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'quota_remaining_minor' => 100000,
            'cycle_started_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);

        // A 100% member discount prices at cost: cheaper than any card (which keeps the floor).
        $r = $this->resolver()->resolveStorefront(2000, 2300, 15.0, 0.0, null, $membership->id, RegionPrice::malaysia(), $this->offer());

        $this->assertSame(PricingBasis::Member, $r->basis);
        $this->assertNull($r->nightMarketCardId);
    }

    public function test_the_card_beats_a_dearer_member_price_and_leaves_the_quota_alone(): void
    {
        $plan = MembershipPlan::query()->create(['name' => 'Tier 1', 'fee_sen' => 690, 'quota_sen' => 33500, 'discount_percent' => 10]);
        $membership = Membership::query()->create([
            'affiliate_id' => $this->primaryAffiliate()->id,
            'email' => 'buyer@example.com',
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'quota_remaining_minor' => 33500,
            'cycle_started_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);

        $r = $this->resolver()->resolveStorefront(2000, 2300, 15.0, 0.0, null, $membership->id, RegionPrice::malaysia(), $this->offer(900));

        $this->assertSame(PricingBasis::NightMarket, $r->basis);
        $this->assertNull($r->membershipId, 'a Night Market order never debits the member quota');
        $this->assertSame(2300, $r->normalSellingPriceSen);
    }

    public function test_a_package_the_card_cannot_discount_falls_back_to_standard(): void
    {
        // Margin 40 sen: under the RM0.50 minimum saving, so no card price.
        $r = $this->resolver()->resolveStorefront(2000, 2040, 2.0, 0.0, null, null, RegionPrice::malaysia(), $this->offer());

        $this->assertSame(PricingBasis::Standard, $r->basis);
        $this->assertNull($r->nightMarketCardId);
    }

    public function test_a_card_is_refused_on_a_brand_with_a_tier_or_its_own_markup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolveStorefront(2000, 2300, 15.0, 0.0, 10.0, null, RegionPrice::malaysia(), $this->offer());
    }

    public function test_a_card_is_refused_on_a_brand_with_its_own_markup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver()->resolveStorefront(2000, 2300, 15.0, 5.0, null, null, RegionPrice::malaysia(), $this->offer());
    }
}
