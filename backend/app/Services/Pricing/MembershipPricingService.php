<?php

namespace App\Services\Pricing;

use App\Models\Affiliate;
use App\Models\AffiliateGame;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlatformSettings;
use Illuminate\Support\Collection;

/**
 * ADR-027 decision 5, narrowed by its 2026-08-29 addendum decision 16:
 * a member price is a package's own markup_percent reduced by a
 * membership tier's discount_percent, floored at 0% — never a flat
 * member-wide markup override, and never sold below cost_price.
 * Deliberately a separate seam from PricingService (the cost ->
 * standard-selling-price -> selling-price chain, ADR-013) — membership discount
 * is a distinct concern layered on top of a package's own markup, not
 * an affiliate-tier concept. Reuses PackageMarkupService's calculation
 * shape (cost x (1 + markup%)) rather than sharing its instance.
 */
final class MembershipPricingService
{
    public function __construct(private readonly PricingService $pricing) {}

    /**
     * Exposed as its own method, not just an inline step of
     * calculateMemberPrice(): the admin preview (founder ask, 2026-08-29)
     * shows this exact number to explain "package markup -> tier
     * discount -> effective markup" before a discount% is saved.
     */
    public function effectiveMarkupPercent(float $packageMarkupPercent, float $discountPercent): float
    {
        // Rounded to 2dp — matches markup_percent/discount_percent's own
        // decimal(*, 2) DB precision, and avoids float noise (e.g.
        // 15.0 * (1 - 0.8) landing on 2.999999999999999, not 3.0).
        return round(max(0.0, $packageMarkupPercent * (1 - $discountPercent / 100)), 2);
    }

    public function calculateMemberPrice(int $costPriceSen, float $packageMarkupPercent, float $discountPercent): int
    {
        $effectiveMarkupPercent = $this->effectiveMarkupPercent($packageMarkupPercent, $discountPercent);

        return (int) round($costPriceSen * (1 + $effectiveMarkupPercent / 100));
    }

    /**
     * ADR-027 2026-12-07 addendum, decisions 1–2: the one place a member
     * price meets the quota. Quota is member-price sen (decision 7). Enough
     * quota: the member price, debiting it. Less: the saving on the quota's
     * share only, floored (rounding stays with the platform), debiting all
     * that is left; never below the member price. No saving: null, a plain
     * Standard order.
     *
     * @return array{price_sen: int, quota_sen: int}|null
     */
    public function priceWithinQuota(int $standardSen, int $memberSen, int $quotaRemainingSen): ?array
    {
        if ($memberSen >= $standardSen || $memberSen <= 0) {
            return null;
        }

        if ($memberSen <= $quotaRemainingSen) {
            return ['price_sen' => $memberSen, 'quota_sen' => $memberSen];
        }

        $savingSen = $quotaRemainingSen > 0 ? intdiv(($standardSen - $memberSen) * $quotaRemainingSen, $memberSen) : 0;

        return $savingSen > 0 ? ['price_sen' => $standardSen - $savingSen, 'quota_sen' => $quotaRemainingSen] : null;
    }

    /**
     * 2026-09-20 addendum — the one representative package a hypothetical
     * discount_percent is evaluated against, both for the admin preview
     * (`MembershipPlanController::preview()`, extracted here so it's no
     * longer duplicated) and the public `GET /api/membership/subscribe-
     * options` real-savings badge. The median-priced active package
     * (not cheapest/priciest), same "one worked example, not an edge
     * case" reasoning the admin preview was already built with.
     */
    public function representativePackage(): ?Package
    {
        // ADR-125 decision 35: a game with member pricing off never
        // gives a member price, so it can't be the savings example.
        $active = Package::query()
            ->where('is_active', true)
            ->whereHas('game', fn ($q) => $q->where('member_pricing_enabled', true))
            ->orderBy('cost_price')
            ->get();

        if ($active->isEmpty()) {
            return null;
        }

        return $active[intdiv($active->count(), 2)];
    }

    /**
     * 2026-09-20 addendum — the real, price-level savings percent a
     * hypothetical discount_percent works out to on a real package,
     * relative to what a guest actually pays (`PricingService::calculate()`
     * — the same call `CatalogController::sellingPriceSen()` makes, so
     * this can never drift from the real guest price). This is the
     * number customer-facing copy must show, never `discount_percent`
     * itself (a "% cut off markup" config value, not a price-level
     * savings figure — the mismatch that started this addendum).
     */
    public function realSavingsPercent(Package $package, float $discountPercent): float
    {
        $normalPriceSen = $this->regularPriceSen($package);

        if ($normalPriceSen <= 0) {
            return 0.0;
        }

        $memberPriceSen = $this->calculateMemberPrice($package->cost_price, (float) $package->markup_percent, $discountPercent);

        return round((1 - $memberPriceSen / $normalPriceSen) * 100, 1);
    }

    /** What a guest pays for this package: the price a member's saving is measured against. */
    public function regularPriceSen(Package $package): int
    {
        return $this->pricing->calculate(
            $package->cost_price,
            $package->standard_selling_price,
            Affiliate::primary()->storefrontPriceTerms()['markup'],
        )->sellingPrice;
    }

    /**
     * The v3.1 /membership comparison says a saving is "≈ N free diamonds":
     * the reference game's plain "{N} {unit}" packages (no passes, bundles
     * or first-top-up offers), one per amount at its lowest regular price,
     * dearest first. Null when no game is set, or it is off or hidden here.
     *
     * @return array{unit: string, packages: list<array{amount: int, regular_sen: int}>}|null
     */
    public function rewardPackages(int $brandId): ?array
    {
        $gameId = PlatformSettings::current()->membership_reward_game_id;
        if ($gameId === null || in_array($gameId, AffiliateGame::hiddenGameIdsFor($brandId), true)) {
            return null;
        }

        $unit = null;
        $packages = Package::query()
            ->where('game_id', $gameId)
            ->where('is_active', true)
            ->whereHas('game', fn ($q) => $q->where('is_active', true))
            ->get()
            ->map(function (Package $package) use (&$unit) {
                if (preg_match('/^(\d[\d,]*)\s+(\p{L}[\p{L} ]*)$/u', trim($package->name), $m) !== 1) {
                    return null;
                }
                $unit ??= $m[2];

                return ['amount' => (int) str_replace(',', '', $m[1]), 'regular_sen' => $this->regularPriceSen($package)];
            })
            ->filter()
            ->groupBy('amount')
            ->map(fn ($same) => $same->sortBy('regular_sen')->first())
            ->sortByDesc('amount')
            ->values()
            ->all();

        return $packages === [] ? null : ['unit' => $unit, 'packages' => $packages];
    }

    /**
     * ADR-055 2026-11-07 addendum: the packages the signed-out /membership
     * page compares, the best sellers of the last 90 days a visitor can
     * really buy. The price band keeps out the RM1 packages whose saving
     * is a few sen. First Topup is left out: one purchase per account, so
     * it says nothing about what a member keeps saving.
     *
     * ponytail: First Topup is matched by name, the only mark it has; a package flag if another one-time kind appears.
     *
     * @return Collection<int, Package>
     */
    public function examplePackages(int $brandId, int $limit = 4): Collection
    {
        $sold = Order::query()
            ->paidAndReal()
            ->where('paid_at', '>=', now()->subDays(90))
            ->whereNotNull('package_id')
            ->selectRaw('package_id, count(*) as sold')
            ->groupBy('package_id')
            ->pluck('sold', 'package_id');

        return Package::query()
            ->whereIn('id', $sold->keys())
            ->where('is_active', true)
            ->whereBetween('standard_selling_price', [1_000, 6_000])
            ->where('name', 'not like', 'First Topup%')
            ->whereNotIn('game_id', AffiliateGame::hiddenGameIdsFor($brandId))
            ->whereHas('game', fn ($q) => $q->where('is_active', true)->where('member_pricing_enabled', true))
            ->with('game:id,name')
            ->get()
            ->sortByDesc(fn (Package $package) => $sold[$package->id])
            ->unique(fn (Package $package) => "{$package->game_id}|{$package->name}")
            ->take($limit)
            ->values();
    }
}
