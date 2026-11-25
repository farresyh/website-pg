<?php

namespace App\Console\Commands\Accounting;

use App\Services\Accounting\MonthCloseService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-083 2026-11-25 (Monthly Summary speed) addendum, decision 3: nightly (TaskSchedule). */
#[Signature('app:check-closed-months')]
#[Description("Recompute every closed month's operating profit, store it for the Monthly Summary, and email if one moved.")]
class CheckClosedMonthsCommand extends Command
{
    public function handle(MonthCloseService $closes): int
    {
        $this->info($closes->checkClosedMonths().' closed month(s) checked.');

        return self::SUCCESS;
    }
}
