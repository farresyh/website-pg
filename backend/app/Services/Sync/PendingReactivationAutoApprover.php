<?php

namespace App\Services\Sync;

use App\Http\Controllers\GameController;
use App\Models\Package;
use App\Models\PackageReactivationLog;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Catalog\PackageActivation;
use App\Services\Pricing\ComboPricingService;

/**
 * ADR-100 — the automated half of Pending Reactivation, running once
 * per supplier immediately after PackagePriceSyncService::apply() in
 * SyncSupplierPricesJob, right after that run's own writes to
 * `supplier_products` (cutoff/streak included) have landed. Off by
 * default (`config('packages.pending_reactivation_auto_approve')`) —
 * ADR-015 decision #3's manual queue is the only thing that happens
 * until a founder explicitly turns this on.
 *
 * One trigger since ADR-147 (2026-11-22) removed the cutoff window
 * (a cutoff is now a ranking input, never a reason to resell):
 *
 * - **Stability confirmed**: requires
 *   `consecutive_active_syncs` (ProductSyncService's own per-row
 *   streak) to reach `reactivation_stability_syncs` — a sustained
 *   run of confirmed-active syncs, reset to 0 the instant a row goes
 *   inactive again, so a single lucky tick can never pass this gate
 *   on its own.
 *
 * ADR-100 addendum (2026-09-24) dropped the original flap-count gate
 * (`deactivation_logs` count over a trailing window, capped at a
 * configurable limit): live data showed it permanently locking out
 * exactly the popular SKUs it was meant to protect (Valorant Singapore
 * VP packages confirmed continuously active for ~20 hours straight,
 * per the founder's own Digiflazz dashboard, still blocked because
 * their flap history a few days back sat over the limit — a rolling
 * count with no way to age back under the limit while a package kept
 * legitimately flapping). Streak length alone is now the only signal:
 * long enough, it auto-approves regardless of how many times the
 * package flapped before this streak started.
 *
 * Every approval this class makes writes a `PackageReactivationLog`
 * row (audit trail, decision Q10) — a manual Approve via
 * PendingReactivationController never does, by design; that table is
 * scoped to exactly what this class decided on its own.
 */
final class PendingReactivationAutoApprover
{
    public function __construct(
        private readonly PendingReactivationFinder $finder,
        private readonly ComboPricingService $comboPricing,
        private readonly PackageActivation $activation,
    ) {}

    public function run(Supplier $supplier, ?int $priceSyncRunId): int
    {
        if (! (bool) config('packages.pending_reactivation_auto_approve')) {
            return 0;
        }

        $pending = $this->finder->find($supplier->id);

        if ($pending->isEmpty()) {
            return 0;
        }

        $supplierProducts = SupplierProduct::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('external_ref', $pending->pluck('supplier_package_ref'))
            ->get()
            ->keyBy('external_ref');

        $approved = 0;

        foreach ($pending as $package) {
            $product = $supplierProducts->get($package->supplier_package_ref);

            if (! $product) {
                continue;
            }

            // ADR-147: the cutoff_window trigger is gone (it read unpadded times as
            // strings and resold packages inside their cutoff). PR 2 replaces this streak too.
            if (! $this->stabilityConfirmed($product)) {
                continue;
            }

            $trigger = 'stability_confirmed';

            if ($this->approve($package, $priceSyncRunId, $trigger)) {
                $approved++;
            }
        }

        return $approved;
    }

    private function stabilityConfirmed(SupplierProduct $product): bool
    {
        return $product->consecutive_active_syncs >= (int) config('packages.reactivation_stability_syncs');
    }

    private function approve(Package $package, ?int $priceSyncRunId, string $trigger): bool
    {
        if (! $this->activation->activate($package, PackageActivation::SUPPLIER_SYNC)) {
            return false;
        }

        PackageReactivationLog::query()->create([
            'package_id' => $package->id,
            'price_sync_run_id' => $priceSyncRunId,
            'trigger' => $trigger,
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
