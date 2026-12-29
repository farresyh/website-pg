<?php

namespace App\Services\Accounting;

use App\Models\SupplierLedgerEntry;

/**
 * Supplier ledger rows in sen, signed like their amounts, built by
 * `FundedCostOfSales::valuer()`. A prepaid supplier's row from the pool's
 * opening on costs what the pool gave it (ADR-134 decision 3); any other
 * row, its units at the supplier's rate (1.0 for MYR), rounded once per
 * supplier. A supplier's rate and pool are read when its first row is.
 */
final class SupplierRowValuer
{
    /** The ledger holds four decimals, so units are added up as whole ten-thousandths: the same total in any order. */
    private const UNIT = 10_000;

    /** @var array<int, array{0: ?float, 1: ?MovingAveragePool}> supplier_id => MYR per unit, and its pool when it is prepaid */
    private array $suppliers = [];

    private int $pooledSen = 0;

    /** @var array<int, int> supplier_id => units not in a pool, in ten-thousandths */
    private array $ratedUnits = [];

    private readonly string $poolOpens;

    public function __construct(private readonly FundedCostOfSales $rates, private readonly string $rateDay)
    {
        $this->poolOpens = MovingAveragePool::opensAt()->toDateTimeString();
    }

    public function canValue(SupplierLedgerEntry $row): bool
    {
        [$rate, $pool] = $this->supplier($row);

        return $pool !== null ? $pool->costOf($row) !== null : $rate !== null;
    }

    /** Adds a row to what `sen()` returns: call it row by row, whatever the number of rows. */
    public function add(SupplierLedgerEntry $row): void
    {
        [, $pool] = $this->supplier($row);
        if ($pool !== null) {
            $this->pooledSen += $pool->costOf($row) ?? 0;

            return;
        }

        $id = (int) $row->supplier_id;
        $this->ratedUnits[$id] = ($this->ratedUnits[$id] ?? 0) + (int) round((float) $row->amount * self::UNIT);
    }

    /** What the rows added so far cost; the count starts again after it. */
    public function sen(): int
    {
        $sen = $this->pooledSen;
        // Rounded once per supplier, never per row: per-row rounding would drift a sen per order from the true total.
        foreach ($this->ratedUnits as $id => $units) {
            $sen += (int) round($units / self::UNIT * ($this->suppliers[$id][0] ?? 0.0) * 100);
        }
        $this->pooledSen = 0;
        $this->ratedUnits = [];

        return $sen;
    }

    /** @return array{0: ?float, 1: ?MovingAveragePool} the pool is null for a row before it opened (read as stored text: a date object per row was a quarter of a month's cost) */
    private function supplier(SupplierLedgerEntry $row): array
    {
        $id = (int) $row->supplier_id;
        $this->suppliers[$id] ??= [$this->rates->weightedAverageRate($id, $this->rateDay), $this->rates->pool($id)];
        [$rate, $pool] = $this->suppliers[$id];

        return [$rate, $pool !== null && $row->getRawOriginal('created_at') >= $this->poolOpens ? $pool : null];
    }
}
