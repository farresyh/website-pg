<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\PaymentGateway as PaymentGatewayRecord;
use App\Support\MalaysiaTime;
use Illuminate\Support\Carbon;

/**
 * ADR-022 2026-12-11 Curlec addendum, decision 15: a gateway whose orders were
 * paid on a Malaysia day while no paid webhook of its own arrived that day
 * was confirmed by the poll alone, so its webhook is probably off (Curlec
 * switches it off after 24 h of failures) or misconfigured.
 *
 * ponytail: orders only. Membership and top-up payments are a few a day and
 * share the gateway's one webhook, so orders are the signal.
 */
final class WebhookSilence
{
    public function __construct(private readonly PaymentGatewayFactory $gateways) {}

    /** @return list<string> one line per silent gateway, for the Malaysia day before `$now` */
    public function lines(?Carbon $now = null): array
    {
        $day = ($now ?? now())->copy()->setTimezone(MalaysiaTime::TIMEZONE)->subDay()->startOfDay();
        $from = $day->copy()->utc();
        $to = $day->copy()->addDay()->utc();

        $lines = [];
        foreach ($this->gateways->keys() as $gateway) {
            $paid = Order::query()->where('payment_gateway', $gateway)->where('is_test', false)
                ->where('paid_at', '>=', $from)->where('paid_at', '<', $to)->count();
            if ($paid === 0) {
                continue;
            }

            $last = PaymentGatewayRecord::query()->where('gateway_key', $gateway)->value('last_paid_webhook_at');
            if ($last === null || Carbon::parse($last)->lt($from)) {
                $lines[] = sprintf('%s: %d order(s) paid on %s, none confirmed by its webhook (only by the status poll). Check the webhook in the gateway dashboard: it may be switched off or failing.', $this->gateways->displayName($gateway), $paid, $day->toDateString());
            }
        }

        return $lines;
    }
}
