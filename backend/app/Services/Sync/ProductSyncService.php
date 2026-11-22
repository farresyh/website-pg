<?php

namespace App\Services\Sync;

use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Currency\CurrencyRateService;
use App\Services\Currency\CurrencyRateUnavailableException;
use App\Services\Currency\LandedCostRate;
use App\Services\Supplier\SupplierAdapter;
use App\Services\Supplier\SupplierPackageStatusService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stage 1 of Price Sync (MID-1/MID-6, SYNC-4): pulls a supplier's raw
 * catalog via its Adapter and mirrors it into `supplier_products`,
 * idempotently by (supplier_id, external_ref). Deliberately does not
 * touch `Package` — promoting a raw listing into real, customer-facing
 * inventory is a separate, explicit admin action (SUPP-3/MID-5), not
 * something a sync ever does automatically.
 */
final class ProductSyncService
{
    public function __construct(
        private readonly CurrencyRateService $currencyRates,
        private readonly LandedCostRate $landedCost,
        private readonly SupplierPackageStatusService $packageStatus,
    ) {}

    public function sync(Supplier $supplier, SupplierAdapter $adapter): ProductSyncResult
    {
        $startedAt = microtime(true);

        $response = $adapter->listProducts();

        if (! $response->success) {
            throw new ProductSyncFailedException(
                "Supplier '{$supplier->slug}' product sync failed: [{$response->errorCode}] {$response->errorMessage}",
            );
        }

        $items = $this->applyCategoryWhitelist($supplier, $response->data);

        // ADR-033 decision 3: the single conversion boundary — every
        // downstream consumer (PackagePriceSyncService, PricingService,
        // catalog, checkout) stays MYR-sen and is untouched. ADR-134: the
        // rate is what the supplier's deposit cost (its landed cost rate),
        // read once for the run; the market mid-rate is only shown beside
        // it. A foreign supplier with no deposit has no cost to price by,
        // so the run writes nothing rather than pricing at a guess.
        $averageSen = $this->landedCost->averageSen($supplier);

        if ($averageSen === null) {
            // Its live prices would rest on a stale cost: stop selling them, under a reason only a funded run undoes (decision 4).
            $this->packageStatus->deactivate($supplier, null, 'No deposit recorded for this supplier (ADR-134).', code: SupplierPackageStatusService::UNFUNDED);

            throw new ProductSyncFailedException(
                "Supplier '{$supplier->slug}' product sync failed: no deposit is recorded for it, so its {$supplier->currency} prices have no landed cost. Record a transfer first.",
            );
        }

        $fxRateUsed = $supplier->currency === 'MYR' && $averageSen === 100.0 ? null : $this->rateUsed($supplier, $averageSen / 100);

        $syncedAt = Carbon::now();
        $existing = SupplierProduct::query()
            ->where('supplier_id', $supplier->id)
            ->get(['external_ref', 'status_raw', 'status_since'])
            ->keyBy('external_ref');

        $rows = [];
        foreach ($items as $item) {
            $before = $existing->get($item->productRef);

            $rows[$item->productRef] = [
                'supplier_id' => $supplier->id,
                'external_ref' => $item->productRef,
                'name' => $item->name ?? $item->productRef,
                'category_raw' => $item->category,
                // ADR-067 decision 4: the adapter sets groupLabel from
                // whichever of its fields is the real "which game"
                // identity; fall back to category when it has no opinion.
                'group_label' => $item->groupLabel ?? $item->category ?? '',
                'type' => $item->type,
                'price_sen' => $this->landedCost->toCatalogSenAt($averageSen, $item->price),
                // ADR-069 decision 10 — the supplier's pre-conversion figure, display-only.
                'raw_price' => $item->rawPrice,
                'raw_currency' => $item->rawCurrency,
                'status_raw' => $item->status,
                // ADR-147 decision 15: moves only when the status does.
                'status_since' => $before !== null && $before->status_raw === $item->status ? $before->status_since : $syncedAt,
                // ADR-147 decision 1: raw for display, minutes for every reader.
                'cutoff_start' => $item->cutOffStart,
                'cutoff_end' => $item->cutOffEnd,
                'cutoff_start_min' => $item->cutoff?->startMin,
                'cutoff_end_min' => $item->cutoff?->endMin,
                'last_synced_at' => $syncedAt,
            ];
        }

        // ADR-147 decision 16: the snapshot changes all at once or not at
        // all, so a failure partway never leaves half a catalog stamped new.
        $pruned = DB::transaction(function () use ($supplier, $rows, $existing, $syncedAt) {
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                SupplierProduct::query()->upsert($chunk, ['supplier_id', 'external_ref'], array_keys(array_diff_key($chunk[0], ['supplier_id' => 0, 'external_ref' => 0])));
            }

            $this->markMissingInactive($supplier, $existing->keys()->diff(array_keys($rows))->values()->all(), $syncedAt, $rows !== []);

            return $this->pruneVanishedRows($supplier, array_keys($rows));
        });

        $created = count(array_diff_key($rows, $existing->all()));
        $updated = count($rows) - $created;

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        return new ProductSyncResult(
            total: count($items),
            created: $created,
            updated: $updated,
            pruned: $pruned,
            durationMs: $durationMs,
            syncedAt: $syncedAt,
            fxRateUsed: $fxRateUsed,
        );
    }

    /**
     * ADR-134 decision 15: the rate every item was priced at, with the
     * market mid-rate and the spread beside it for the Price Sync Center.
     * The market rate is display-only, so an FX API outage leaves it null
     * and the run goes on (decision 7).
     *
     * @return array{from: string, to: string, rate: float, source: string, market_rate: ?float, spread_pct: ?float}
     */
    private function rateUsed(Supplier $supplier, float $landed): array
    {
        try {
            $market = $supplier->currency === 'MYR' ? 1.0 : $this->currencyRates->rate($supplier->currency, 'MYR');
        } catch (CurrencyRateUnavailableException) {
            $market = null;
        }

        return [
            'from' => $supplier->currency,
            'to' => 'MYR',
            'rate' => $landed,
            'source' => 'deposit pool',
            'market_rate' => $market,
            'spread_pct' => $market ? round(($landed / $market - 1) * 100, 2) : null,
        ];
    }

    /**
     * ADR-147 decision 16: a row a successful run did not see is not on sale
     * at the supplier. It turns inactive with `status_since` now, so its
     * return starts a fresh spell instead of passing the minimum wait on old
     * evidence. `last_synced_at` is left alone: PackagePriceSyncService reads
     * its staleness as "vanished". A promoted row is the only kind kept
     * (pruneVanishedRows drops the rest).
     *
     * @param  list<string>  $missingRefs
     */
    private function markMissingInactive(Supplier $supplier, array $missingRefs, Carbon $syncedAt, bool $sawAny): void
    {
        // Same guard as pruneVanishedRows: an empty list is a whitelist typo or a blank catalog, not "everything is off".
        if ($missingRefs === [] || ! $sawAny) {
            return;
        }

        SupplierProduct::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('external_ref', $missingRefs)
            ->where('status_raw', '!=', 'inactive')
            ->update(['status_raw' => 'inactive', 'status_since' => $syncedAt]);
    }

    /**
     * ADR-067: a raw row this run did not see is one the supplier no
     * longer returns — a category now excluded by `category_whitelist`,
     * or a product removed from the Digiflazz buyer area. Delete it, so
     * a stale group stops lingering in Product Manager forever (a re-sync
     * never prunes on its own — `updateOrCreate` only ever adds/updates).
     *
     * Two guards keep this safe:
     *  - A **promoted** row is always KEPT. Its Package is real
     *    inventory, and PackagePriceSyncService (which runs right after
     *    this, in the same job) needs the row's now-stale
     *    `last_synced_at` to detect the vanished item and deactivate the
     *    Package the proper soft, logged way.
     *  - Nothing is pruned when `$seenRefs` is **empty**. `listProducts()`
     *    fails hard before the write loop on any adapter error, so a run
     *    that reaches here with zero items means either a genuinely empty
     *    catalog or a `category_whitelist` that matches nothing (a typo) —
     *    deleting every unpromoted row in either case is not worth the
     *    blast radius.
     *
     * @param  list<string>  $seenRefs  every external_ref written this run
     */
    private function pruneVanishedRows(Supplier $supplier, array $seenRefs): int
    {
        if ($seenRefs === []) {
            return 0;
        }

        $promotedRefs = Package::query()
            ->where('supplier_id', $supplier->id)
            ->pluck('supplier_package_ref')
            ->all();

        return SupplierProduct::query()
            ->where('supplier_id', $supplier->id)
            ->whereNotIn('external_ref', $seenRefs)
            ->whereNotIn('external_ref', $promotedRefs)
            ->delete();
    }

    /**
     * ADR-030 decision 2: the "games only" business filter — deliberately
     * lives here, not in any SupplierAdapter, so a protocol-faithful
     * adapter (Digiflazz's real catalog spans PLN/pulsa/hotel/etc., not
     * just games) never has to know this platform's own business
     * policy. No whitelist configured (Gamevion today: `api_config`
     * carries none) means no filtering — mirrors everything, unchanged
     * from this method's pre-ADR-030 behavior.
     *
     * @param  SupplierCatalogItem[]  $items
     * @return SupplierCatalogItem[]
     */
    private function applyCategoryWhitelist(Supplier $supplier, array $items): array
    {
        $whitelist = $supplier->api_config['category_whitelist'] ?? null;

        if (! is_array($whitelist) || $whitelist === []) {
            return $items;
        }

        return array_values(array_filter(
            $items,
            fn ($item) => in_array($item->category, $whitelist, true),
        ));
    }
}
