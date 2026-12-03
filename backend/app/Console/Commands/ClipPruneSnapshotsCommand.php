<?php

namespace App\Console\Commands;

use App\Services\Clip\ClipTrackingService;
use Illuminate\Console\Command;

/** ADR-148 decision 43, consent addendum C3: delete clip checks older than 30 days. */
class ClipPruneSnapshotsCommand extends Command
{
    protected $signature = 'clip:prune-snapshots';

    protected $description = 'Delete PekanClip view checks older than 30 days';

    public function handle(ClipTrackingService $tracking): int
    {
        $this->info($tracking->pruneSnapshots().' deleted');

        return self::SUCCESS;
    }
}
