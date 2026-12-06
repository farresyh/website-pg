<?php

namespace App\Console\Commands;

use App\Services\Clipper\ClipperAccountService;
use Illuminate\Console\Command;

/** ADR-148 2026-12-06 addendum: free the email and phone of sign-ups nobody verified in 24 hours. */
class ClipperDiscardUnverifiedCommand extends Command
{
    protected $signature = 'clipper:discard-unverified';

    protected $description = 'Delete PekanClip sign-ups whose set-password link expired unverified';

    public function handle(ClipperAccountService $accounts): int
    {
        $this->info($accounts->discardExpiredPending().' discarded');

        return self::SUCCESS;
    }
}
