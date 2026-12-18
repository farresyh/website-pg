<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\Middleware\BulkOffAtSupplierRequest;
use App\Models\Package;
use App\Models\SupplierProduct;
use App\Services\Catalog\PackageActivation;
use App\Services\Supplier\Digiflazz\DigiflazzAdapter;
use App\Services\Supplier\SupplierPackageStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * ADR-147 decision 20: "Off at supplier", which replaces Pending
 * Reactivation. Since decision 15 a package off for `supplier_sync` goes
 * back on sale by itself at the first sync that sees its product active, so
 * there is nothing left to approve. This lists every package off for a
 * supplier reason (the supplier no longer lists it, the supplier is
 * switched off, or unfunded) with why, since when, and its product's
 * status and cutoff at the supplier. Dismiss stays: an admin's "never
 * sell this on its own again" (the reason becomes `admin`, restorable from
 * Manually Dismissed Packages).
 *
 * ADR-147 2026-12-18 addendum: a product we switched off in our own
 * supplier panel is flagged `off_in_panel` and left out of the stat card.
 * It keeps `supplier_sync`, so switching it on there resells it.
 */
class OffAtSupplierController extends Controller
{
    /** The stored reasons whose own supplier path brings a package back. */
    public const REASONS = [
        PackageActivation::SUPPLIER_SYNC,
        SupplierPackageStatusService::REASON,
        SupplierPackageStatusService::UNFUNDED,
    ];

    private const LABELS = [
        PackageActivation::SUPPLIER_SYNC => 'Not listed as available',
        SupplierPackageStatusService::REASON => 'Supplier switched off',
        SupplierPackageStatusService::UNFUNDED => 'Supplier has no deposit',
    ];

    public static function query(): Builder
    {
        return Package::query()->where('is_active', false)->whereIn('deactivated_reason', self::REASONS);
    }

    /** The stat card: off because of the supplier, not because we switched the product off in its panel. */
    public static function countAtSupplier(): int
    {
        return self::query()->whereNotExists(fn ($q) => $q->from('supplier_products')
            ->whereColumn('supplier_products.supplier_id', 'packages.supplier_id')
            ->whereColumn('supplier_products.external_ref', 'packages.supplier_package_ref')
            ->where('supplier_products.status_raw', DigiflazzAdapter::OFF_IN_PANEL))->count();
    }

    public function index(): JsonResponse
    {
        $packages = self::query()->with('game:id,name', 'supplier:id,name')->orderByDesc('deactivated_at')->get();

        $products = SupplierProduct::query()
            ->whereIn('supplier_id', $packages->pluck('supplier_id')->unique())
            ->whereIn('external_ref', $packages->pluck('supplier_package_ref')->unique())
            ->get(['supplier_id', 'external_ref', 'status_raw', 'status_since', 'cutoff_start_min', 'cutoff_end_min'])
            ->keyBy(fn (SupplierProduct $p) => "{$p->supplier_id}|{$p->external_ref}");

        return response()->json($packages->map(function (Package $package) use ($products) {
            $product = $products->get("{$package->supplier_id}|{$package->supplier_package_ref}");
            $offInPanel = $product?->status_raw === DigiflazzAdapter::OFF_IN_PANEL;

            return [
                'id' => $package->id,
                'name' => $package->name,
                'supplier_package_ref' => $package->supplier_package_ref,
                'game' => $package->game?->only(['id', 'name']),
                'supplier' => $package->supplier?->only(['id', 'name']),
                'deactivated_reason' => $package->deactivated_reason,
                'reason_label' => $offInPanel ? 'Switched off in your supplier panel' : (self::LABELS[$package->deactivated_reason] ?? $package->deactivated_reason),
                'off_in_panel' => $offInPanel,
                'deactivated_at' => $package->deactivated_at?->toIso8601String(),
                // The supplier's own word on the product, from the last sync that saw it.
                'supplier_status' => $product?->status_raw,
                'supplier_status_since' => $product?->status_since?->toIso8601String(),
                // WIB, the supplier's own zone; null when it has none (ADR-147 decision 1).
                'cutoff' => $product?->cutoff()?->label(),
            ];
        })->values());
    }

    public function dismiss(Package $package): JsonResponse
    {
        abort_unless($package->is_active === false && in_array($package->deactivated_reason, self::REASONS, true), 422, 'This package is not off at its supplier.');

        $package->update(['deactivated_reason' => PackageActivation::ADMIN]);

        return response()->json(['id' => $package->id]);
    }

    public function bulkDismiss(BulkOffAtSupplierRequest $request): JsonResponse
    {
        $processed = self::query()->whereIn('id', $request->validated('package_ids'))->update(['deactivated_reason' => PackageActivation::ADMIN]);

        return response()->json(['processed' => $processed]);
    }
}
