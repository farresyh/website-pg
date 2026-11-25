<?php

namespace App\Console\Commands\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\MonthEndPack;
use App\Services\Accounting\MonthEndPackService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * ADR-083 2026-11-25 addendum, decision 13: a pack for every month closed
 * before packs existed (September and October 2026), queued like any other.
 * Run once, by hand, on the founder's go-ahead: it writes to the accounting
 * bucket. A month that already has a pack is skipped, so a rerun does nothing.
 */
#[Signature('app:build-missing-month-end-packs {--dry-run : List the months without queueing anything}')]
#[Description('Queue a month-end pack for every closed month that has none.')]
class BuildMissingMonthEndPacksCommand extends Command
{
    public function handle(MonthEndPackService $packs): int
    {
        $closes = AccountingPeriodClose::query()->active()
            ->whereNotIn('id', MonthEndPack::query()->whereNull('voided_at')->select('accounting_period_close_id'))
            ->orderBy('period_month')->get();

        foreach ($closes as $close) {
            $label = $close->period_month->format('F Y');
            if ($this->option('dry-run')) {
                $this->line("Would queue: {$label}");

                continue;
            }
            $pack = $packs->request($close, 'Built for a month closed before packs existed');
            $this->info("Queued: {$label} (version {$pack->version})");
        }

        if ($closes->isEmpty()) {
            $this->info('Every closed month already has a pack.');
        }

        return self::SUCCESS;
    }
}
