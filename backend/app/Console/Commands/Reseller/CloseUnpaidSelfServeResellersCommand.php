<?php

namespace App\Console\Commands\Reseller;

use App\Models\Reseller;
use App\Services\Reseller\ResellerClosureService;
use Illuminate\Console\Command;

/**
 * ADR-133 2026-12-23 addendum, decision 10: a self-serve account that never paid and has been
 * deactivated for 30 days is closed (nothing to refund), so the 90-day prune removes its documents.
 * Accounts made any other way are never touched. Each candidate is re-checked under its lock.
 */
final class CloseUnpaidSelfServeResellersCommand extends Command
{
    protected $signature = 'app:close-unpaid-self-serve-resellers';

    protected $description = 'Close self-serve reseller accounts that never paid and were deactivated 30 days ago';

    public function handle(ResellerClosureService $closure): int
    {
        $closed = Reseller::query()->onboarding()->where('is_active', false)
            ->where('deactivated_at', '<=', now()->subDays(ResellerClosureService::CLOSE_UNPAID_AFTER_DAYS))
            ->orderBy('id')->get()
            ->filter(fn (Reseller $r) => $closure->closeNeverFunded($r))
            ->count();

        $this->info("Closed {$closed} unpaid self-serve reseller account(s).");

        return self::SUCCESS;
    }
}
