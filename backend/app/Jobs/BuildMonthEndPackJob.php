<?php

namespace App\Jobs;

use App\Models\MonthEndPack;
use App\Services\Accounting\MonthEndPackService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * ADR-083 2026-11-25 addendum, decision 1: builds one pack version on the
 * long-timeout `backups` lane (PDFs and a few dozen proof files). Tried
 * once: a failure is recorded on the pack, alerted, and retried from Month
 * Close as a new version, never silently.
 */
final class BuildMonthEndPackJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;

    public function __construct(public readonly int $packId)
    {
        $this->onQueue('backups');
    }

    public function handle(MonthEndPackService $packs): void
    {
        $packs->build(MonthEndPack::query()->findOrFail($this->packId));
    }
}
