<?php

namespace App\Console\Commands\Accounting;

use App\Services\Accounting\GatewayPayoutSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * ADR-022 2026-12-10 addendum, decision 5: the daily payout sync. Any API
 * failure fails the run, so the task heartbeat shows it on the Dashboard.
 */
#[Signature('app:sync-gateway-payouts')]
#[Description('Read every synced gateway\'s payouts and record the paid ones (HitPay).')]
class SyncGatewayPayoutsCommand extends Command
{
    public function handle(GatewayPayoutSyncService $payouts): int
    {
        foreach ($payouts->syncedGateways() as $gateway) {
            try {
                $result = $payouts->sync($gateway);
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$gateway}: {$e->getMessage()}");

                return self::FAILURE;
            }
            $this->info("{$gateway}: {$result['seen']} payout(s) read, {$result['recorded']} recorded.");
        }

        return self::SUCCESS;
    }
}
