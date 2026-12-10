<?php

namespace App\Services\Accounting;

use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Models\WalletTopupAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * ADR-083 2026-11-25 addendum, decision 11: the month's CHIP money for the
 * accountant, from the reconciled transaction rows (`chip_settled_transactions`),
 * never from file totals, which overlap at boundary days. Dated by the
 * transaction's Malaysia `settled_on`. What was paid but not yet settled at
 * the month end is the close's frozen `chip_unsettled_net_sen` rows.
 * One gateway at a time (ADR-022 2026-12-04 addendum, decision 24).
 */
final class SettlementReconciliationReport
{
    /**
     * @return array{transactions: list<array<string, mixed>>, payouts: list<array<string, mixed>>}
     */
    public function forMonth(int $year, int $month, string $gateway): array
    {
        $first = Carbon::create($year, $month, 1)->toDateString();
        $next = Carbon::create($year, $month, 1)->addMonthNoOverflow()->toDateString();

        $transactions = SettledTransaction::query()
            ->where('gateway', $gateway)
            ->where('settled_on', '>=', $first)->where('settled_on', '<', $next)
            ->orderBy('settled_on')->orderBy('id')
            ->get();
        $references = $this->references($transactions);

        $rows = $transactions->map(fn (SettledTransaction $t) => [
            'transaction_id' => $t->transaction_id,
            'settled_on' => Carbon::parse($t->settled_on)->toDateString(),
            'settlement_id' => $t->payment_settlement_id,
            'matched_type' => $t->matched_type?->value ?? 'unmatched',
            'matched_reference' => $t->matched_type === null ? null : ($references[$t->matched_type->value][$t->matched_id] ?? null),
            'gross_sen' => $t->amount_sen,
            'chip_fee_sen' => $t->fee_sen,
            'our_fee_sen' => $t->local_fee_sen,
            'net_sen' => $t->net_amount_sen,
            'gross_mismatch' => $t->matched_type !== null && $t->local_gross_sen !== null && $t->local_gross_sen !== $t->amount_sen,
        ])->values()->all();

        $settlements = PaymentSettlement::query()->whereIn('id', $transactions->pluck('payment_settlement_id')->unique())->get(['id', 'date_from', 'date_to', 'arrival_date', 'bank_credited_on', 'adjustment_sen', 'status', 'accept_note', 'actual_bank_amount_sen'])->keyBy('id');
        $payouts = $transactions->groupBy('payment_settlement_id')
            ->map(fn (Collection $group, $settlementId) => [
                'settlement_id' => (int) $settlementId,
                'period' => ($s = $settlements[$settlementId] ?? null) === null ? null : $s->date_from->toDateString().' to '.$s->date_to->toDateString(),
                'transactions' => $group->count(),
                'gross_sen' => (int) $group->sum('amount_sen'),
                'fee_sen' => (int) $group->sum('fee_sen'),
                // ADR-022 2026-12-10 addendum, decision 7: what reached the bank, the rows' net plus the
                // settlement's own adjustment (a waived fee), so the line ticks against the statement.
                'net_sen' => (int) $group->sum('net_amount_sen') + (int) ($s?->adjustment_sen ?? 0),
                'adjustment_sen' => (int) ($s?->adjustment_sen ?? 0),
                'arrival_date' => $s?->arrival_date?->toDateString(),
                'bank_credited_on' => $s?->bank_credited_on?->toDateString(),
                'status' => $s?->status,
                'accept_note' => $s?->accept_note,
                'bank_amount_recorded_sen' => $s?->actual_bank_amount_sen,
            ])->values()->all();

        return ['transactions' => $rows, 'payouts' => $payouts];
    }

    /** @return array<string, array<int, string>> the matched record's own reference, by type and id */
    private function references(Collection $transactions): array
    {
        $ids = fn (SettlementMatchType $type) => $transactions->where('matched_type', $type)->pluck('matched_id')->filter()->unique();

        return [
            SettlementMatchType::Order->value => Order::query()->whereIn('id', $ids(SettlementMatchType::Order))->pluck('order_number', 'id')->all(),
            SettlementMatchType::MembershipCheckoutAttempt->value => MembershipCheckoutAttempt::query()->whereIn('id', $ids(SettlementMatchType::MembershipCheckoutAttempt))->pluck('subscription_number', 'id')->all(),
            SettlementMatchType::WalletTopupAttempt->value => WalletTopupAttempt::query()->whereIn('id', $ids(SettlementMatchType::WalletTopupAttempt))->pluck('reference', 'id')->all(),
        ];
    }
}
