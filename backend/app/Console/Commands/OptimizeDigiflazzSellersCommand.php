<?php

namespace App\Console\Commands;

use App\Services\Supplier\Digiflazz\Seller\SellerOptimizer;
use Illuminate\Console\Command;

/**
 * ADR-146: the schedule queues a run; `--requested` (every minute) starts
 * the oldest queued run once a Chrome is online and ready (2026-12-10
 * addendum).
 */
class OptimizeDigiflazzSellersCommand extends Command
{
    protected $signature = 'app:optimize-digiflazz-sellers {--requested : Start the oldest queued run when a Chrome is ready}';

    protected $description = 'Queue a Digiflazz seller optimizer run, or start a queued one through the Chrome relay (ADR-146).';

    public function handle(SellerOptimizer $optimizer): int
    {
        $supplier = SellerOptimizer::supplier();

        if ($supplier === null) {
            return self::SUCCESS;
        }

        if (! $this->option('requested')) {
            $run = SellerOptimizer::queueScheduled($supplier);
            $this->info($run === null ? 'Seller optimizer is Off, or a run is already queued or running.' : "Run #{$run->id} queued.");

            return self::SUCCESS;
        }

        $run = $optimizer->runRequested($supplier);

        if ($run === null) {
            $this->info('No run started.');

            return self::SUCCESS;
        }

        $this->line("Run #{$run->id} {$run->status}: {$run->skus_read} SKUs read, {$run->switches} switches, {$run->skips} skips, {$run->price_mismatches} price mismatches.");

        if ($run->stop_reason !== null) {
            $this->warn($run->stop_reason);
        }

        // A stopped run is a recorded outcome on its page, not a failed task.
        return self::SUCCESS;
    }
}
