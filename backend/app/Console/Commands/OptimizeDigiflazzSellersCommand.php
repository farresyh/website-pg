<?php

namespace App\Console\Commands;

use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Console\Command;

/** ADR-146: one optimizer run (Phase 1: Dry run). Off reads nothing. */
class OptimizeDigiflazzSellersCommand extends Command
{
    protected $signature = 'app:optimize-digiflazz-sellers {--requested : Run only a run an admin queued with Run now}';

    protected $description = 'Read every Digiflazz seller for our SKUs and record what the optimizer would switch (ADR-146, Dry run).';

    public function handle(SellerOptimizer $optimizer): int
    {
        $supplier = SellerOptimizer::supplier();
        $requested = (bool) $this->option('requested');
        $run = $supplier === null ? null : ($requested ? $optimizer->runRequested($supplier) : $optimizer->run($supplier));

        if ($run === null) {
            $this->info($requested ? 'No run queued.' : 'Seller optimizer is Off, or a run is already going.');

            return self::SUCCESS;
        }

        $this->line("Run #{$run->id} {$run->status}: {$run->skus_read} SKUs read, {$run->switches} switches, {$run->skips} skips, {$run->price_mismatches} price mismatches.");

        if ($run->stop_reason !== null) {
            $this->warn($run->stop_reason);
        }

        // A stopped run is a recorded outcome on its page, not a failed task; an expired session is the founder's to renew.
        return self::SUCCESS;
    }
}
