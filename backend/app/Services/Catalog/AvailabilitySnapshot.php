<?php

namespace App\Services\Catalog;

use App\Models\Package;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;

/**
 * ADR-147: one instant's cutoff answers for a set of packages, from
 * PackageAvailability::snapshot(). The single cheapest-pick every channel
 * uses (decision 6): outside-cutoff first, then the caller's price, then id.
 * The price is the caller's (cost for the reseller channels, the brand's
 * selling price for the storefront), so each keeps its own order.
 */
final class AvailabilitySnapshot
{
    /** @param  array<int, ?CarbonImmutable>  $endsAt  per package id; null when outside any cutoff */
    public function __construct(private readonly array $endsAt) {}

    public function inCutoff(Package $package): bool
    {
        return ($this->endsAt[$package->id] ?? null) !== null;
    }

    /** When the cutoff holding this package ends (UTC); null when it is outside one. */
    public function availableAt(Package $package): ?CarbonImmutable
    {
        return $this->endsAt[$package->id] ?? null;
    }

    /**
     * @param  Collection<int, Package>  $group  siblings of one product, non-empty
     * @param  Closure(Package): int  $priceSen
     */
    public function cheapest(Collection $group, Closure $priceSen): Package
    {
        return $group
            ->sortBy([
                fn (Package $a, Package $b) => $this->inCutoff($a) <=> $this->inCutoff($b),
                fn (Package $a, Package $b) => $priceSen($a) <=> $priceSen($b),
                fn (Package $a, Package $b) => $a->id <=> $b->id,
            ])
            ->first();
    }
}
