<?php

namespace App\Services\Catalog;

use App\Models\Package;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\Supplier\SupplierCutoff;
use App\Services\Sync\SupplierSyncPolicy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ADR-147 decision 3: the one place that knows whether a package is inside
 * its supplier product's cutoff right now. A cutoff is a preference, never a
 * ban (decision 4): `cheapest()` ranks a sibling outside its cutoff first,
 * and a package inside one still sells when nothing else can. It never
 * touches `is_active`; `PackageActivation` owns that.
 *
 * A snapshot loads every cutoff it needs in two queries, so a bulk listing
 * pays the same as one package. A combo is in cutoff when any component is.
 */
final class PackageAvailability
{
    /** @param  Collection<int, Package>  $packages */
    public function snapshot(Collection $packages, ?CarbonInterface $at = null): AvailabilitySnapshot
    {
        $at = CarbonImmutable::instance($at ?? now());

        $componentsByCombo = $this->componentsByCombo($packages);
        $all = $packages->concat($componentsByCombo->flatten(1));
        $cutoffs = $this->cutoffs($all);
        // Decision 5: each supplier's own buffer (SupplierSyncPolicy, default 5 minutes).
        $buffers = $cutoffs === [] ? collect() : Supplier::query()->whereIn('id', collect(array_keys($cutoffs))->map(fn (string $key) => (int) strstr($key, '|', true))->unique())->get()
            ->mapWithKeys(fn (Supplier $supplier) => [$supplier->id => SupplierSyncPolicy::for($supplier)->cutoffBufferMinutes]);

        $endsAt = [];
        foreach ($packages as $package) {
            $legs = $package->is_combo ? $componentsByCombo->get($package->id, collect()) : collect([$package]);
            $ends = $legs->filter(fn (Package $leg) => ($cutoffs[self::key($leg)] ?? null)?->contains($at, $buffers[$leg->supplier_id] ?? 0) ?? false)
                ->map(fn (Package $leg) => $cutoffs[self::key($leg)]->endsAfter($at));

            $endsAt[$package->id] = $ends->isEmpty() ? null : $ends->max();
        }

        return new AvailabilitySnapshot($endsAt);
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @return Collection<int, Collection<int, Package>> components keyed by combo id
     */
    private function componentsByCombo(Collection $packages): Collection
    {
        $comboIds = $packages->where('is_combo', true)->pluck('id');

        if ($comboIds->isEmpty()) {
            return collect();
        }

        $pivot = DB::table('package_components')->whereIn('combo_package_id', $comboIds)->get(['combo_package_id', 'component_package_id']);
        $components = Package::query()->whereIn('id', $pivot->pluck('component_package_id'))->get(['id', 'supplier_id', 'supplier_package_ref'])->keyBy('id');

        return $pivot->groupBy('combo_package_id')
            ->map(fn (Collection $rows) => $rows->map(fn ($row) => $components->get($row->component_package_id))->filter()->values());
    }

    /**
     * @param  Collection<int, Package>  $packages
     * @return array<string, SupplierCutoff> only the products that have one
     */
    private function cutoffs(Collection $packages): array
    {
        $wanted = $packages->filter(fn (Package $p) => $p->supplier_id !== null && $p->supplier_package_ref !== null);

        if ($wanted->isEmpty()) {
            return [];
        }

        $keys = $wanted->mapWithKeys(fn (Package $p) => [self::key($p) => true]);

        return SupplierProduct::query()
            ->whereIn('supplier_id', $wanted->pluck('supplier_id')->unique())
            ->whereIn('external_ref', $wanted->pluck('supplier_package_ref')->unique())
            ->whereNotNull('cutoff_start_min')
            ->get(['supplier_id', 'external_ref', 'cutoff_start_min', 'cutoff_end_min'])
            ->filter(fn (SupplierProduct $row) => isset($keys["{$row->supplier_id}|{$row->external_ref}"]))
            ->mapWithKeys(fn (SupplierProduct $row) => ["{$row->supplier_id}|{$row->external_ref}" => $row->cutoff()])
            ->filter()
            ->all();
    }

    private static function key(Package $package): string
    {
        return "{$package->supplier_id}|{$package->supplier_package_ref}";
    }
}
