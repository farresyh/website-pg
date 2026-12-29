<?php

namespace App\Console\Commands\Accounting;

use App\Models\Order;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\MonthEndPackLabels;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\PaymentStatus;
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
            [$count, $named] = [0, []];
            foreach ($payments as $payment) {
                if (++$count <= SettlementReconciliationService::LISTED) {
                    $named[] = $payment['reference'];
                }
            }
            if ($count > 0) {
                $lines[] = sprintf('%s: %d payment(s) not settled: %s%s', MonthEndPackLabels::gatewayName($gateway), $count, implode(', ', $named), $count > count($named) ? ' and '.($count - count($named)).' more, listed on the settlement\'s page in Accounting' : '');
            }
        }

        // ADR-022 2026-12-10 addendum, decision 10: a synced gateway's payouts, from its last sync.
        foreach ($payouts->attentionLines() as $line) {
            $lines[] = $line;
        }

        // ADR-022 2026-12-11 Curlec addendum, decision 15: a gateway paid only through the poll yesterday.
        $silent = $webhooks->lines();
        // Decision 10: a payment the gateway never answered for good (Curlec: `authorized` but never captured).
        $stuck = Order::query()->where('payment_status', PaymentStatus::Pending->value)->whereNotNull('payment_ref')
            ->where('created_at', '<=', now()->subHours((int) config('services.payment_reconciliation.flag_after_hours')))
            ->orderBy('created_at')->pluck('order_number');
        if ($stuck->isNotEmpty()) {
            $silent[] = sprintf('%d order(s) still pending after %d hours: %s. Check each in its gateway; an authorised payment that is never captured is refunded by the gateway.', $stuck->count(), config('services.payment_reconciliation.flag_after_hours'), $stuck->implode(', '));
        }
        if ($silent !== []) {
            $alerter->alert('Payments need attention', implode("\n", $silent), 'Payments');
        }

        if ($lines !== []) {
            $alerter->alert('Payments not settled', implode("\n", $lines).' Find each in the gateway\'s own dashboard: settled under another reference, held, never paid out, or a payout stuck or returned.', 'Accounting');
        }
        $this->info(count($lines).' gateway(s) with late settlements.');

        return self::SUCCESS;
    }
}
