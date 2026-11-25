<?php

namespace App\Console\Commands\Accounting;

use App\Services\Accounting\SupplierBalanceSnapshotService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-083 2026-11-25 addendum, decision 9: runs at 00:00 KL on the 1st (TaskSchedule). */
#[Signature('app:snapshot-supplier-balances')]
#[Description("Keep each API supplier's balance at the instant the month ends, beside our ledger's, for the month-end pack.")]
class SnapshotSupplierBalancesCommand extends Command
{
    public function handle(SupplierBalanceSnapshotService $snapshots): int
    {
        $this->info($snapshots->takeMonthEnd().' supplier balance(s) snapshotted (only ever on the 1st, KL).');

        return self::SUCCESS;
    }
}
