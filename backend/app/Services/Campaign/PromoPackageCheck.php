<?php

namespace App\Services\Campaign;

use App\Models\Affiliate;
use App\Models\AffiliateGame;
use App\Models\Package;
use App\Models\PromoCode;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Region\Region;
use App\Services\Region\RegionPrice;
use Illuminate\Support\Collection;

/**
 * ADR-118 V10, ADR-158 decision 11: an unsaved code tried on every package
 * a brand sells, at the price its customers pay, by the same rules as the
 * checkout (CampaignService). Stores nothing. Prices are Malaysia's.
 */
final class PromoPackageCheck
{
    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly OrderPricingResolver $resolver,
    ) {}

    /** @return Collection<int, array{package: Package, price_sen: int, quote: ?PromoQuote}> a null quote is a refusal */
    public function run(Affiliate $brand, PromoCode $probe): Collection
    {
        // Id 0 only so the quote can be built; the probe is never saved.
        $probe->forceFill(['id' => 0]);
        $terms = $brand->storefrontPriceTerms();

        return Package::query()
            ->where('is_active', true)
            ->whereNotIn('game_id', AffiliateGame::hiddenGameIdsFor($brand->id, Region::MY))
            ->whereHas('game', fn ($q) => $q->where('is_active', true))
            ->with('game:id,name')
            ->orderBy('game_id')->orderBy('standard_selling_price')
            ->get()
            ->map(function (Package $package) use ($probe, $terms) {
                $pricing = $this->resolver->resolveStorefront(
                    $package->cost_price, $package->standard_selling_price, (float) $package->markup_percent,
                    $terms['markup'], $terms['tier'], null, RegionPrice::malaysia(),
                );

                return ['package' => $package, 'price_sen' => $pricing->sellingPriceSen, 'quote' => $this->campaigns->preview($probe, $pricing)];
            });
    }
}
