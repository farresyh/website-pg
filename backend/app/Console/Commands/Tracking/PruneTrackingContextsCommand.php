<?php

namespace App\Console\Commands\Tracking;

use App\Models\TrackingContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ADR-151 decision 12: attribution context (IP, user agent, vendor cookie
 * IDs) is personal data in breach scope and is only useful while the
 * purchase is being sent, so it lives 30 days.
 */
#[Signature('app:prune-tracking-contexts')]
#[Description('Delete tracking_contexts rows older than 30 days.')]
class PruneTrackingContextsCommand extends Command
{
    public function handle(): int
    {
        $deleted = TrackingContext::query()
            ->where('created_at', '<=', now()->subDays(TrackingContext::RETENTION_DAYS))
            ->delete();

        $this->info("Pruned {$deleted} tracking_contexts row(s).");
        Log::info('Pruned tracking_contexts rows', ['deleted' => $deleted]);

        return self::SUCCESS;
    }
}
