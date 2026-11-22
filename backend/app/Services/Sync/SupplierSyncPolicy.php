<?php

namespace App\Services\Sync;

use App\Models\Supplier;
use Closure;
use Illuminate\Support\Collection;

/**
 * One supplier's Price Sync settings, set in `/middleware` (ADR-138
 * decision 15, ADR-147 decision 18). The only reader of these
 * `api_config` keys. A blank value is the default.
 *
 * - Swing (ADR-138): `price_drop_hold_pct`, `price_hold_hours`,
 *   `mass_swing_limit`. A non-positive value is the default too.
 * - ADR-147: `cutoff_buffer_minutes` (5), `resale_min_wait_minutes` (0),
 *   `status_breaker_pct` (10; 0 turns the breaker off). Zero is a real value.
 */
final class SupplierSyncPolicy
{
    private function __construct(
        public readonly float $holdPercent,
        public readonly int $holdHours,
        public readonly int $massLimit,
        public readonly int $cutoffBufferMinutes,
        public readonly int $resaleMinWaitMinutes,
        public readonly float $statusBreakerPct,
    ) {}

    public static function for(Supplier $supplier): self
    {
        $config = $supplier->api_config ?? [];
        $value = fn (string $key) => is_numeric($config[$key] ?? null) ? (float) $config[$key] : null;
        $positive = fn (string $key, float $default) => ($v = $value($key)) !== null && $v > 0 ? $v : $default;
        $zeroOrMore = fn (string $key, float $default) => ($v = $value($key)) !== null && $v >= 0 ? $v : $default;

        return new self(
            $positive('price_drop_hold_pct', 30),
            (int) $positive('price_hold_hours', 24),
            (int) $positive('mass_swing_limit', 10),
            (int) $zeroOrMore('cutoff_buffer_minutes', 5),
            (int) $zeroOrMore('resale_min_wait_minutes', 0),
            $zeroOrMore('status_breaker_pct', 10),
        );
    }

    /** Compared in whole numbers, so exactly 30% never falls short on rounding. */
    public function isSwing(int $costSen, int $priceSen): bool
    {
        return $costSen > 0 && abs($priceSen - $costSen) * 100 >= $this->holdPercent * $costSen;
    }

    /**
     * Decision 17: when a run would switch more than the breaker's share of
     * the supplier's sellable packages in one direction, only the changes
     * the previous successful sync already saw go through; the rest wait one
     * run. Returns the changes to apply.
     *
     * @template T
     *
     * @param  Collection<int, T>  $changes
     * @param  Closure(T): bool  $seenBeforeThisRun
     * @return Collection<int, T>
     */
    public function throughStatusBreaker(Collection $changes, int $sellablePackages, Closure $seenBeforeThisRun): Collection
    {
        // At least 1: a single change is never "supplier-wide", even when nothing is on sale.
        $limit = $this->statusBreakerPct > 0 ? max(1, (int) ceil($sellablePackages * $this->statusBreakerPct / 100)) : null;

        return $limit === null || $changes->count() <= $limit ? $changes : $changes->filter($seenBeforeThisRun)->values();
    }
}
