<?php

namespace App\Console\Commands;

use App\Services\Clip\ClipTrackingService;
use Illuminate\Console\Command;

/** ADR-148 decision 32: the PekanClip 12-hour view check (scheduled hourly, TaskSchedule). */
class ClipTrackCommand extends Command
{
    protected $signature = 'clip:track';

    protected $description = 'Check PekanClip clips due for their 12-hour view check and credit what they earned';

    public function handle(ClipTrackingService $tracking): int
    {
        $result = $tracking->run();
        $this->info(sprintf('%d checked, %d finalised, %d accounts skipped', $result['checked'], $result['finalised'], $result['skipped_accounts']));

        return self::SUCCESS;
    }
}
