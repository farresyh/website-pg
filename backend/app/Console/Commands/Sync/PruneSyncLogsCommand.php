<?php

namespace App\Console\Commands\Sync;

use App\Models\DeactivationLog;
use App\Models\PackageReactivationLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ADR-147 decision 19: package on/off history is kept 180 days. Only these
 * two tables: `price_sync_runs` is tiny and three tables point at it, and
 * `price_change_logs` is cost history, never pruned.
 */
#[Signature('app:prune-sync-logs')]
#[Description('Delete deactivation_logs and package_reactivation_logs rows older than 180 days.')]
class PruneSyncLogsCommand extends Command
{
    private const RETENTION_DAYS = 180;

    public function handle(): int
    {
        $before = now()->subDays(self::RETENTION_DAYS);
        $deactivations = DeactivationLog::query()->where('created_at', '<', $before)->delete();
        $reactivations = PackageReactivationLog::query()->where('created_at', '<', $before)->delete();

        $this->info("Pruned {$deactivations} deactivation and {$reactivations} reactivation log row(s) older than ".self::RETENTION_DAYS.' days.');
        Log::info('Pruned package on/off logs', ['deactivation_logs' => $deactivations, 'package_reactivation_logs' => $reactivations]);

        return self::SUCCESS;
    }
}
