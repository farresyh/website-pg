<?php

namespace App\Console\Commands\Accounting;

use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\MonthEndPackLabels;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Payment\WebhookSilence;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** ADR-022 2026-12-04 addendum, decision 25: daily (TaskSchedule); the Dashboard shows the same count. */
#[Signature('app:check-late-settlements')]
#[Description('Email when a payment is past its gateway\'s "alert if not settled after N days".')]
class CheckLateSettlementsCommand extends Command
{
    public function handle(SettlementReconciliationService $settlements, GatewayPayoutSyncService $payouts, WebhookSilence $webhooks, BackupFailureAlerter $alerter): int
    {
        $lines = [];
        foreach ($settlements->overdueByGateway() as $gateway => $payments) {
            if ($payments !== []) {
                $lines[] = sprintf('%s: %d payment(s) not settled: %s', MonthEndPackLabels::gatewayName($gateway), count($payments), implode(', ', array_column($payments, 'reference')));
            }
        }

        // ADR-022 2026-12-10 addendum, decision 10: a synced gateway's payouts, from its last sync.
        foreach ($payouts->attentionLines() as $line) {
            $lines[] = $line;
        }

        // ADR-022 2026-12-11 Curlec addendum, decision 15: a gateway paid only through the poll yesterday.
        if (($silent = $webhooks->lines()) !== []) {
            $alerter->alert('Payment webhook silent', implode("\n", $silent), 'Payments');
        }

        if ($lines !== []) {
            $alerter->alert('Payments not settled', implode("\n", $lines).' Find each in the gateway\'s own dashboard: settled under another reference, held, never paid out, or a payout stuck or returned.', 'Accounting');
        }
        $this->info(count($lines).' gateway(s) with late settlements.');

        return self::SUCCESS;
    }
}
