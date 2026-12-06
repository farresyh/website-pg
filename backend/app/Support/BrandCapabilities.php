<?php

namespace App\Support;

use App\Models\Affiliate;
use App\Models\MembershipPlan;
use App\Models\PlatformSettings;
use App\Services\Joki\JokiCatalog;
use App\Services\PlayerCheck\PublicPlayerCheckService;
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
 * answers 404 without one), the price list is an owned brand with a tier on
 * it (`PublicResellerPriceListController`), and the Game ID Checker is a
 * family this brand sells (`PlayerCheckController::families()`). Night
 * Market is `nightMarketEnabledEffective()` (`NightMarketController`).
 * PekanClip is the primary brand only, after its launch (ADR-148 SEO/GEO addendum G8; ADR-140:
 * another brand never names the primary).
 * `BrandCapabilitiesTest` holds every flag equal to its endpoint.
 */
final readonly class BrandCapabilities
{
    public function __construct(
        private PublicPlayerCheckService $playerChecks,
        private PublicResellerPriceListService $priceList,
        private JokiCatalog $joki,
    ) {}

    /** @return array{membership: bool, joki: bool, night_market: bool, price_list: bool, check_id: bool, pekanclip: bool} */
    public function of(Affiliate $brand): array
    {
        return [
            'membership' => $brand->membershipEnabledEffective() && MembershipPlan::query()->exists(),
            'joki' => $brand->jokiEnabledEffective() && $this->joki->calculator() !== null,
            // ADR-141 decision 3: the same gate as NightMarketController.
            'night_market' => $brand->nightMarketEnabledEffective(),
            'price_list' => $brand->is_owned && $this->priceList->summary()['tiers'] !== [],
            'check_id' => $this->playerChecks->families($brand) !== [],
            'pekanclip' => $brand->is_primary === true && PlatformSettings::current()->pekanClipLaunched(),
        ];
    }
}
