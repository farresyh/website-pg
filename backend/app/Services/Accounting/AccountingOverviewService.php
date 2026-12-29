<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopeEntry;
use App\Models\PaymentSettlement;
use App\Support\MalaysiaTime;
use Illuminate\Support\Carbon;

/**
 * ADR-083 2026-12-07 addendum — the Accounting Overview, one month at a
 * time. Read-only, and it computes nothing of its own: the month comes
 * from the month close preview, earlier months from closes' stored
 * figures (decision 8), and the money position from the latest close's
 * stored equation (decision 7).
 */
final class AccountingOverviewService
{
    private const TREND_MONTHS = 6;

    public function __construct(
        private readonly MonthCloseService $closes,
        private readonly BudgetEnvelopeService $envelopes,
        private readonly GatewayPayoutSyncService $payouts,
    ) {}

    /** @return array<string, mixed> */
    public function forMonth(int $year, int $month): array
    {
        $preview = $this->closes->preview($year, $month, returnExpired: false);
        $start = Carbon::create($year, $month, 1)->subMonthsNoOverflow(self::TREND_MONTHS - 1);
        $stored = AccountingPeriodClose::query()->active()
            ->whereBetween('period_month', [$start->toDateString(), Carbon::create($year, $month, 1)->toDateString()])
            ->get(['id', 'period_month', 'operating_profit_sen', 'profit_lines'])
            ->keyBy(fn (AccountingPeriodClose $c) => $c->period_month->format('Y-m'));

        $period = sprintf('%04d-%02d', $year, $month);
        $trend = [];
        for ($i = 0; $i < self::TREND_MONTHS; $i++) {
            $at = $start->copy()->addMonthsNoOverflow($i);
            $key = $at->format('Y-m');
            $close = $stored->get($key);
            $live = $close === null && $key === $period;
            $trend[] = [
                'period' => $key,
                'label' => $at->format('M Y'),
                'closed' => $close !== null,
                // Decision 8: a close's own figures, so the chart agrees with what it allocated.
                'revenue_sen' => $close !== null ? MonthlyAccountingSummaryService::revenueSen($close->profit_lines) : ($live ? $preview['revenue_sen'] : null),
                'operating_profit_sen' => $close?->operating_profit_sen ?? ($live ? $preview['operating_profit_sen'] : null),
            ];
        }

        $current = $trend[self::TREND_MONTHS - 1];
        $before = $trend[self::TREND_MONTHS - 2];
        $now = now(MalaysiaTime::TIMEZONE);
        $isCurrentMonth = $now->year === $year && $now->month === $month;

        return [
            'period' => $period,
            'label' => $preview['label'],
            'is_closed' => $current['closed'],
            // Decision 6: an open month is "so far"; only the running month has a day count.
            'days_elapsed' => ! $current['closed'] && $isCurrentMonth ? $now->day : null,
            'days_in_month' => Carbon::create($year, $month, 1)->daysInMonth,
            'revenue_sen' => $current['revenue_sen'],
            'operating_profit_sen' => $current['operating_profit_sen'],
            // ADR-083 2026-12-29 addendum, decision 4: from the same figures as the operating profit beside it.
            'net_sen' => $stored->get($period) !== null ? MonthlyAccountingSummaryService::netProfit($stored->get($period)->profit_lines) : $preview['net_sen'],
            // Decision 6: a comparison only between two closed months.
            'previous' => $current['closed'] && $before['closed'] ? $before : null,
            'trend' => $trend,
            'position' => $this->position($year, $month),
            'close' => $preview['close'] === null ? null : [
                'closed_at' => $preview['close']['closed_at'],
                'closed_by' => $preview['close']['closed_by'],
                'pack' => $preview['close']['pack'],
            ],
            'blocked_reason' => $preview['blocked_reason'],
            'proof_gap_count' => count($preview['proof_gaps']),
            'warnings' => $preview['warnings'],
            'envelopes' => $this->envelopeRows($year, $month),
            'loan_balances' => $this->envelopes->loanBalanceRows(),
            'settlements' => $this->settlements(),
        ];
    }

    /**
     * Decision 7: as of the latest close up to this month, from its stored
     * equation; null before the first close.
     *
     * @return array<string, mixed>|null
     */
    private function position(int $year, int $month): ?array
    {
        $close = AccountingPeriodClose::query()->active()
            ->where('period_month', '<=', Carbon::create($year, $month, 1)->toDateString())
            ->orderByDesc('period_month')
            ->first();
        if ($close === null) {
            return null;
        }

        $equation = $close->equation;
        $row = fn (string $key, int $sen) => ['key' => $key, 'label' => MonthEndPackLabels::position($key), 'amount_sen' => $sen];
        $holds = [
            ['key' => 'cash_accounts_sen', 'label' => 'Cash accounts (as entered at the close)', 'amount_sen' => (int) $equation['cash_accounts_sen']],
            ...collect(MonthEndPackLabels::ordered($equation['assets'], MonthEndPackLabels::POSITION))->map(fn ($sen, $key) => $row($key, (int) $sen))->values(),
        ];
        $owes = collect(MonthEndPackLabels::ordered($equation['claims'], MonthEndPackLabels::POSITION))->map(fn ($sen, $key) => $row($key, (int) $sen))->values()->all();

        return [
            'period' => $close->period_month->format('Y-m'),
            'label' => $close->period_month->format('F Y'),
            'holds' => $holds,
            'owes' => $owes,
            'holds_sen' => array_sum(array_column($holds, 'amount_sen')),
            'owes_sen' => array_sum(array_column($owes, 'amount_sen')),
            'gap_sen' => $close->gap_sen,
            'gap_note' => $close->gap_note,
        ];
    }

    /** @return list<array{id: int, name: string, balance_sen: int, month_change_sen: int}> */
    private function envelopeRows(int $year, int $month): array
    {
        $from = Carbon::create($year, $month, 1);
        // Postings are dated by their KL transaction_date; a void carries its original's date, so it nets out.
        $changes = BudgetEnvelopeEntry::query()
            ->join('budget_envelope_postings', 'budget_envelope_postings.id', '=', 'budget_envelope_entries.budget_envelope_posting_id')
            ->whereBetween('budget_envelope_postings.transaction_date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->groupBy('budget_envelope_entries.budget_envelope_id')
            ->selectRaw('budget_envelope_entries.budget_envelope_id as id, SUM(budget_envelope_entries.amount_sen) as change_sen')
            ->pluck('change_sen', 'id');

        return BudgetEnvelope::query()->where('is_active', true)->orderBy('id')->get()
            ->map(fn (BudgetEnvelope $e) => [
                'id' => $e->id,
                'name' => $e->name,
                'balance_sen' => $e->balanceSen(),
                'month_change_sen' => (int) ($changes[$e->id] ?? 0),
            ])->all();
    }

    /** @return array<string, array{name: string, matched: int, variance: int, pending: int, latest_to: ?string}> */
    private function settlements(): array
    {
        $out = [];
        $rows = PaymentSettlement::query()->selectRaw('gateway, status, COUNT(*) as n, MAX(date_to) as latest_to')->groupBy('gateway', 'status')->get();
        foreach ($rows as $r) {
            $g = $out[$r->gateway] ??= ['name' => MonthEndPackLabels::gatewayName($r->gateway), 'matched' => 0, 'variance' => 0, 'unrecorded_payouts' => 0, 'latest_to' => null];
            $g[$r->status] = (int) $r->n;
            $latest = substr((string) $r->latest_to, 0, 10);
            $g['latest_to'] = max($g['latest_to'] ?? '', $latest);
            $out[$r->gateway] = $g;
        }
        // A settlement is matched as it is recorded, so what can wait is a payout the gateway reports and nobody recorded.
        foreach ($this->payouts->unrecordedBefore(now())->countBy('gateway') as $gateway => $count) {
            $out[$gateway] ??= ['name' => MonthEndPackLabels::gatewayName($gateway), 'matched' => 0, 'variance' => 0, 'latest_to' => null];
            $out[$gateway]['unrecorded_payouts'] = $count;
        }

        return $out;
    }
}
