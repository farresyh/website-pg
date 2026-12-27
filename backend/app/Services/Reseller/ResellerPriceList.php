<?php

namespace App\Services\Reseller;

use App\Models\Game;
use App\Models\Package;
use App\Services\Pricing\OrderPricingResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What a tier can order and at what price, grouped by game: the Reseller API's
 * `GET /v1/catalog` (ADR-074/084) and the portal's order page (ADR-159). Only
 * the caller's own price, never another tier's, `markup_percent` or cost.
 *
 * A1 hardening (2026-09-10 reseller-family audit, `docs/build-log.md`): pricing
 * ~486 rows on every request is pure CPU, so each tier's list is kept 60s.
 * Tagged, so every tier's entry goes at once from either write choke point: a
 * package/game change (`CatalogController::forgetIndexCache()`) or a tier's own
 * `markup_percent` (`Admin\ResellerTierController::update()`).
 */
final class ResellerPriceList
{
    public const CACHE_TAG = 'reseller.catalog.priced';

    public function __construct(
        private readonly ResellerCatalogService $catalog,
        private readonly OrderPricingResolver $pricingResolver,
    ) {}

    public static function forget(): void
    {
        Cache::tags([self::CACHE_TAG])->flush();
    }

    /**
     * @return array<int, array{code: string, name: string, checkout_input: array{field: ?string, options: ?array<int, string>, player_id_format: string}, packages: array<int, array{code: string, name: string, price_sen: int, available_at: ?string}>}>
     */
    public function forTier(int $tierId, float $markupPercent): array
    {
        return Cache::tags([self::CACHE_TAG])->remember(
            self::CACHE_TAG.".{$tierId}",
            60,
            function () use ($markupPercent): array {
                $rows = $this->catalog->listAvailable();
                $rowsByGameId = $rows->groupBy(fn (array $row): int => $row['package']->game_id);

                // ADR-097 decision 12/17 — 'validation_rules' must be in
                // this explicit column list or checkout_input silently
                // resolves to null for every row.
                $games = Game::query()
                    ->whereIn('id', $rowsByGameId->keys())
                    ->orderBy('name')
                    ->get(['id', 'reseller_code', 'name', 'validation_rules']);

                return $games->map(fn (Game $game): array => [
                    'code' => $game->reseller_code,
                    'name' => $game->name,
                    'checkout_input' => [
                        'field' => $game->validation_rules['extra_field'] ?? null,
                        'options' => $game->zoneOptions(),
                        'player_id_format' => $game->playerIdFormat(),
                    ],
                    'packages' => $this->packagesFor($rowsByGameId->get($game->id, collect()), $markupPercent),
                ])->values()->all();
            },
        );
    }

    /**
     * ADR-060 PR-4b: prices through `OrderPricingResolver::resolveResellerWallet()`
     * — the same seam `ResellerOrderPlacementService` charges through, so the
     * quoted price and the debited price can never drift.
     *
     * @param  Collection<int, array{code: string, package: Package, available_at: ?string}>  $rows
     * @return array<int, array{code: string, name: string, price_sen: int, available_at: ?string}>
     */
    private function packagesFor(Collection $rows, float $markupPercent): array
    {
        return $rows->map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['package']->name,
            'price_sen' => (int) $this->pricingResolver->resolveResellerWallet(
                $row['package']->cost_price,
                $row['package']->standard_selling_price,
                $markupPercent,
            )->sellingPriceSen,
            /** `null`, or when (UTC) a scheduled supplier cutoff on this package ends. It can still be ordered. */
            'available_at' => $row['available_at'] !== null ? (string) $row['available_at'] : null,
        ])->values()->all();
    }
}
