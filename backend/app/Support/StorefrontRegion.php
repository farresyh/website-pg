<?php

namespace App\Support;

use App\Services\Region\Region;
use App\Services\Region\RegionClosedException;
use App\Services\Region\RegionPrice;

/**
 * ADR-154 2026-12-16 PR 7 addendum, point 1: the region a storefront request
 * is for, beside `StorefrontBrand`. `ResolveStorefrontBrand` sets it from
 * `X-Storefront-Region` once the brand is known; with no header (Malaysia at
 * the root, console, jobs, tests) it is Malaysia. Bound `scoped`. Anything
 * that runs after an order or attempt exists reads the record's region, never
 * this.
 */
class StorefrontRegion
{
    private Region $region = Region::MY;

    /** The region priced at the current quote, or false once found closed. */
    private RegionPrice|false|null $price = null;

    public function set(Region $region): void
    {
        $this->region = $region;
        $this->price = null;
    }

    public function clear(): void
    {
        $this->set(Region::MY);
    }

    public function region(): Region
    {
        return $this->region;
    }

    public function currency(): string
    {
        return $this->region->currency();
    }

    /** Whether the region can be priced now: Malaysia always, abroad with a valid quote. */
    public function isOpen(): bool
    {
        return $this->resolve() !== false;
    }

    /** @throws RegionClosedException a foreign region with no valid quote */
    public function price(): RegionPrice
    {
        return $this->resolve() ?: throw RegionClosedException::noQuote($this->region);
    }

    /**
     * `RegionPrice::withMoney()` at the current quote; with the region closed,
     * each `*_money` is null, so a page shows no price rather than a wrong one
     * (2026-12-16 PR 7 addendum, point 4).
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $senKeys
     * @return array<string, mixed>
     */
    public function withMoney(array $row, array $senKeys): array
    {
        $price = $this->resolve();
        if ($price !== false) {
            return $price->withMoney($row, $senKeys);
        }

        foreach ($senKeys as $key) {
            if (array_key_exists($key, $row)) {
                $row[substr($key, 0, -4).'_money'] = null;
                unset($row[$key]);
            }
        }

        return $row;
    }

    private function resolve(): RegionPrice|false
    {
        if ($this->price === null) {
            try {
                $this->price = RegionPrice::at($this->region, now());
            } catch (RegionClosedException) {
                $this->price = false;
            }
        }

        return $this->price;
    }
}
