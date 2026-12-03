<?php

namespace App\Console\Commands;

use App\Services\Clipper\ClipperPayoutService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ADR-148 decision 38: opens this Malaysia month's payout ticket for every clipper that
 * qualifies. Daily like the affiliate opener: the `payout_period` unique index makes a repeat a
 * no-op, so a missed 1st is repaired the next day. Exits non-zero if any clipper failed.
 */
#[Signature('clip:open-payouts')]
#[Description('Open this month\'s payout ticket for every PekanClip clipper with a payable balance (ADR-148).')]
class ClipOpenPayoutsCommand extends Command
{
    public function handle(ClipperPayoutService $service): int
    {
        $result = $service->openAll();

        $this->info("Clipper payouts: {$result['opened']} opened, {$result['failed']} failed.");
        Log::info('Opened clipper payouts', $result);

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
