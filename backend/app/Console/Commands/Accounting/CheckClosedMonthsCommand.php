<?php

namespace App\Console\Commands\Accounting;

use App\Services\Accounting\ClosedMonthCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-083 2026-11-25 (Monthly Summary speed) addendum, decision 3, and 2026-12-29 second addendum, decision 4: nightly (TaskSchedule). */
#[Signature('app:check-closed-months')]
#[Description('Recompute what every closed month stands on, store it, and email if a figure moved.')]
class CheckClosedMonthsCommand extends Command
{
    public function handle(ClosedMonthCheck $check): int
    {
        $this->info($check->run().' closed month(s) checked.');

        return self::SUCCESS;
    }
}
