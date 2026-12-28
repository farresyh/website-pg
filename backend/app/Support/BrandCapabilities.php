<?php

namespace App\Support;

use App\Models\Affiliate;
use App\Models\PlatformSettings;
use App\Models\ResellerTier;
use App\Services\Joki\JokiCatalog;
use App\Services\Membership\SellableMembershipPlans;
use App\Services\PlayerCheck\PublicPlayerCheckService;
use App\Services\Region\RegionalProduct;
use App\Services\Reseller\PublicResellerPriceListService;

/**
 * ADR-140 2026-11-22 addendum (2): what a brand's storefront offers, in one
 * answer. The storefront used to infer each feature from a different
 * endpoint's shape, in each place that needed it, so a new surface (the home
 * page's "Why Choose" cards) could forget to ask and promise a feature the
 * brand does not have.
 *
 * Each flag calls the same rule the feature's own endpoint uses, never a copy
 * of it: Membership is `membershipEnabledEffective()` plus a plan to sell
 * (`MembershipController::plans()`), Joki is `jokiEnabledEffective()`
 * (`EnsureBrandJokiEnabled`) plus a calculator set up (`JokiCatalogController`
 * answers 404 without one), the price list is the primary brand with a tier on
 * it (`Affiliate::recruitsResellersIn()`, `PublicResellerPriceListController`), and the Game ID Checker is a
 * family this brand sells (`PlayerCheckController::families()`). Night
 * Market is `nightMarketEnabledEffective()` (`NightMarketController`).
 * The partnership page is the primary brand with a tier offered at sign-up
 * (`PartnershipController`).
 * PekanClip is the primary brand only, after its launch (ADR-148 SEO/GEO addendum G8; ADR-140:
 * another brand never names the primary).
 * Each also asks the request's region (ADR-154 2026-12-16 PR 7 addendum,
 * points 7–8): Joki, Night Market and the price list are Malaysia's, and
 * Membership shows where a plan is sold in the region's currency: priced there
 * and payable by a method offered on Membership (`SellableMembershipPlans`).
 * `BrandCapabilitiesTest` holds every flag equal to its endpoint.
 */
final readonly class BrandCapabilities
{
    public function __construct(
        private PublicPlayerCheckService $playerChecks,
        private PublicResellerPriceListService $priceList,
        private JokiCatalog $joki,
        private StorefrontRegion $region,
        private SellableMembershipPlans $membershipPlans,
    ) {}

    /** @return array{membership: bool, joki: bool, night_market: bool, price_list: bool, check_id: bool, partnership: bool, pekanclip: bool} */
    public function of(Affiliate $brand): array
    {
        $region = $this->region->region();

        return [
            'membership' => $brand->membershipEnabledEffective() && $this->membershipPlans->in($region->currency())->isNotEmpty(),
            'joki' => $brand->jokiEnabledEffective() && $region->sells(RegionalProduct::Joki) && $this->joki->calculator() !== null,
            // ADR-141 decision 3: the same gate as NightMarketController.
            'night_market' => $brand->nightMarketEnabledEffective() && $region->sells(RegionalProduct::NightMarket),
            'price_list' => $brand->recruitsResellersIn($region) && $this->priceList->summary()['tiers'] !== [],
            'check_id' => $this->playerChecks->families($brand) !== [],
            'partnership' => $brand->recruitsResellersIn($region) && ResellerTier::query()->offeredAtSignUp()->exists(),
            'pekanclip' => $brand->is_primary === true && PlatformSettings::current()->pekanClipLaunched(),
        ];
    }
}
