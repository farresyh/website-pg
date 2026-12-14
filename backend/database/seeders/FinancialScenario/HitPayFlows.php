<?php

namespace Database\Seeders\FinancialScenario;

use App\Models\GatewayPayout;
use App\Models\Order;
use App\Models\SettledTransaction;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\ReportedPayout;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\HitPay\HitPayGateway;
use Illuminate\Support\Carbon;

/**
 * ADR-022 2026-12-10 addendum: Touch 'n Go through HitPay, and its payouts.
 * HitPay pays each sales day out as one payout; the bank shows it on its
 * arrival date, or a day early when two are sent together.
 */
trait HitPayFlows
{
    private ScenarioPayoutSource $hitPayPayouts;

    /** @var list<string> payment refs already in a scripted payout */
    private array $paidOut = [];

    /**
     * HitPay creates a payout now for every Touch 'n Go payment not yet in
     * one, arriving on `$arrival`; the bank shows it on `$bankDate`.
     * `$paid` is HitPay's own status at the time (it turns about a day late).
     * `$myrPaid` is what HitPay pays in MYR for a foreign order, by order
     * number: its charge stays in the order's currency (ADR-154 decision 15).
     *
     * @param  array<string, int>  $myrPaid
     */
    public function hitPayPaysOut(string $arrival, string $bankDate, bool $paid = true, array $myrPaid = []): string
    {
        $orders = Order::query()->where('payment_gateway', HitPayGateway::KEY)->where('payment_status', PaymentStatus::Paid->value)
            ->where('final_amount', '>', 0)->where('paid_at', '<=', now())->whereNotIn('payment_ref', $this->paidOut)->get();
        $charges = $orders->map(fn (Order $o) => ['id' => 'ch-'.$o->id, 'ref' => $o->payment_ref, 'reference' => $o->order_number,
            'amount_sen' => $myrPaid[$o->order_number] ?? $o->final_amount, 'fee_sen' => $o->gateway_fee_sen, 'charged' => $o->expectedCharge()])->values()->all();
        $this->paidOut = [...$this->paidOut, ...$orders->pluck('payment_ref')->all()];
        $amount = array_sum(array_map(fn (array $c) => $c['amount_sen'] - $c['fee_sen'], $charges));
        $id = 'po-'.(count($this->paidOut)).'-'.now()->format('Ymd');

        $this->hitPayPayouts->add(new ReportedPayout($id, 'MYR', $amount, $paid ? 'paid' : 'request_pending', $paid, Carbon::parse($arrival), now()), $charges);
        $this->bankFlows[] = [$bankDate, $amount];

        return $id;
    }

    public function hitPayMarksPaid(string $payoutId): void
    {
        $this->hitPayPayouts->markPaid($payoutId);
    }

    /** The daily sync. */
    public function syncHitPay(): void
    {
        app(GatewayPayoutSyncService::class)->sync(HitPayGateway::KEY);
    }

    /** The founder records a boundary payout on its bank statement date (decision 3). */
    public function confirmHitPayBankDate(string $payoutId, string $bankDate): void
    {
        app(GatewayPayoutSyncService::class)->confirmBankDate(
            GatewayPayout::query()->where('external_id', $payoutId)->firstOrFail(),
            Carbon::parse($bankDate),
            $this->admin->id,
        );
    }

    /** @return int how many HitPay rows are settled */
    public function hitPaySettledCount(): int
    {
        return SettledTransaction::query()->where('gateway', HitPayGateway::KEY)->count();
    }
}
