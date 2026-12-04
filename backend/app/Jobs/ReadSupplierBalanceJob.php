<?php

namespace App\Jobs;

use App\Models\Supplier;
use App\Models\SupplierBalanceReading;
use App\Services\Supplier\SupplierBalanceReader;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * ADR-083 2026-12-04 addendum, decision 3 (Q13): a recorded, adjusted or
 * voided Supplier Funding transfer reads the supplier's balance at once, so
 * the polled side (and the low-balance chip, which takes the lower of the
 * two) never lags a top-up the ledger already has. Only suppliers the
 * scheduled reading covers.
 */
class ReadSupplierBalanceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function __construct(public readonly int $supplierId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->supplierId;
    }

    public function handle(SupplierBalanceReader $reader): void
    {
        $supplier = Supplier::balanceReadable()->firstWhere('id', $this->supplierId);

        if ($supplier !== null) {
            $reader->read($supplier, SupplierBalanceReading::SOURCE_TRANSFER);
        }
    }
}
