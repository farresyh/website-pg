<?php

namespace App\Console\Commands;

use App\Services\Clip\ClipPlatformAccessCheck;
use Illuminate\Console\Command;

/** ADR-148 Y4: prove each connected clipper platform account's access at least daily. */
class ClipCheckPlatformAccessCommand extends Command
{
    protected $signature = 'clip:check-platform-access';

    protected $description = 'Refresh PekanClip platform accounts not checked in 24 hours; disconnect revoked ones';

    public function handle(ClipPlatformAccessCheck $check): int
    {
        $r = $check->run();
        $this->info("{$r['checked']} checked, {$r['gone']} revoked".($r['held'] ? ' (held)' : ' (disconnected)').", {$r['failed']} failed");

        return self::SUCCESS;
    }
}
