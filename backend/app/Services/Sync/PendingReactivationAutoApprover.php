<?php

namespace App\Services\Sync;

use App\Http\Controllers\GameController;
use App\Models\Package;
use App\Models\PackageReactivationLog;
use App\Models\PriceSyncRun;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Catalog\PackageActivation;
use App\Services\Pricing\ComboPricingService;
use Illuminate\Support\Carbon;

/**
 * ADR-147 decision 15 (replacing ADR-100's two triggers): a package off for
 * `supplier_sync` goes back on sale at the first successful sync that sees
 * its product active after the deactivation (PendingReactivationFinder's
 * stale-evidence rule), once the product has been active for the supplier's
 * minimum wait (`resale_min_wait_minutes`, default 0, read from
 * `status_since`). A supplier-wide comeback goes through the status breaker
 * (decision 17).
 *
 * The data behind the decision: with ADR-100's 3-hour streak, 8% of
 * reactivations still went off again within 3 hours, and the 18 orders
 * placed within 3 hours of one had no failures; every off spell cost at
 * least 3 hours of sales.
 *
 * Runs once per supplier after PackagePriceSyncService::apply(), in
 * SyncSupplierCatalogJob. Every approval writes a `PackageReactivationLog`
 * row (`supplier_confirmed`); a manual Approve never does.
 */
final class PendingReactivationAutoApprover
{
    public const TRIGGER = 'supplier_confirmed';

    public function __construct(
        private readonly PendingReactivationFinder $finder,
        private readonly ComboPricingService $comboPricing,
        private readonly PackageActivation $activation,
    ) {}

    public function run(Supplier $supplier, ?int $priceSyncRunId, Carbon $syncedAt): int
    {
        $pending = $this->finder->find($supplier->id);

        if ($pending->isEmpty()) {
            return 0;
        }

        $policy = SupplierSyncPolicy::for($supplier);
        $products = SupplierProduct::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('external_ref', $pending->pluck('supplier_package_ref'))
            ->get()
            ->keyBy('external_ref');
        $since = fn (Package $package) => $products->get($package->supplier_package_ref)?->status_since;
        $waitedFrom = Carbon::now()->subMinutes($policy->resaleMinWaitMinutes);

        $ready = $pending->filter(fn (Package $package) => $since($package) === null || $since($package)->lte($waitedFrom))->values();
        $sellable = Package::query()->where('supplier_id', $supplier->id)->where('is_active', true)->where('is_combo', false)->count();
        $applied = $policy->throughStatusBreaker($ready, $sellable, fn (Package $package) => $since($package) !== null && $since($package)->timestamp < $syncedAt->timestamp);

        if ($applied->count() < $ready->count() && $priceSyncRunId !== null) {
            PriceSyncRun::query()->find($priceSyncRunId)?->recordStatusBreaker($supplier->slug, 'on', $ready->count(), $applied->count());
        }

        return $applied->filter(fn (Package $package) => $this->approve($package, $priceSyncRunId))->count();
    }

    private function approve(Package $package, ?int $priceSyncRunId): bool
    {
        if (! $this->activation->activate($package, PackageActivation::SUPPLIER_SYNC)) {
            return false;
        }

        PackageReactivationLog::query()->create([
            'package_id' => $package->id,
            'price_sync_run_id' => $priceSyncRunId,
            'trigger' => self::TRIGGER,
        ]);

        // ADR-094 addendum (2026-09-24) — this component may complete
        // a combo that's been sitting cascade-deactivated.
        $this->comboPricing->cascadeReactivate($package, $priceSyncRunId);

        // Matches PendingReactivationController::forgetCaches()'s own
        // per-package pattern exactly — default `withIndex=true`
        // purges both in one call.
        GameController::forgetPackagesCache($package->game_id);

        return true;
    }
}
