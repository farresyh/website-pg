<?php

namespace App\Services\Accounting;

use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Models\WalletTopupAttempt;
use App\Support\Keyset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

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
     * @return array{transactions: LazyCollection<int, array<string, mixed>>, payouts: list<array<string, mixed>>} the transactions are read as they are walked
     */
    public function forMonth(int $year, int $month, string $gateway): array
    {
        $first = Carbon::create($year, $month, 1)->toDateString();
        $next = Carbon::create($year, $month, 1)->addMonthNoOverflow()->toDateString();
        $settled = SettledTransaction::query()
            ->where('gateway', $gateway)
            ->where('settled_on', '>=', $first)->where('settled_on', '<', $next);

        $references = [];
        $rows = Keyset::lazy(clone $settled, 'settled_on', function (Collection $batch) use (&$references) {
            $references = $this->references($batch);
        })->map(function (SettledTransaction $t) use (&$references) {
            return [
                'transaction_id' => $t->transaction_id,
                'settled_on' => Carbon::parse($t->settled_on)->toDateString(),
                'settlement_id' => $t->payment_settlement_id,
                'matched_type' => $t->matched_type?->value ?? 'unmatched',
                'matched_reference' => $t->matched_type === null ? null : ($references[$t->matched_type->value][$t->matched_id] ?? null),
                'gross_sen' => $t->amount_sen,
                'chip_fee_sen' => $t->fee_sen,
                'our_fee_sen' => $t->local_fee_sen,
                'net_sen' => $t->net_amount_sen,
                'gross_mismatch' => $t->hasGrossMismatch(),
            ];
        });

        $groups = $settled->toBase()->groupBy('payment_settlement_id')
            // In the order their first transaction settled.
            ->orderByRaw('MIN(settled_on), MIN(id)')
            ->selectRaw('payment_settlement_id, COUNT(*) as transactions, SUM(amount_sen) as gross_sen, SUM(fee_sen) as fee_sen, SUM(net_amount_sen) as net_sen')
            ->get();

        $settlements = PaymentSettlement::query()->whereIn('id', $groups->pluck('payment_settlement_id'))->get(['id', 'date_from', 'date_to', 'arrival_date', 'bank_credited_on', 'adjustment_sen', 'status', 'accept_note', 'actual_bank_amount_sen'])->keyBy('id');
        $payouts = $groups
            ->map(fn (object $group) => [
                'settlement_id' => (int) $group->payment_settlement_id,
                'period' => ($s = $settlements[$group->payment_settlement_id] ?? null) === null ? null : $s->date_from->toDateString().' to '.$s->date_to->toDateString(),
                'transactions' => (int) $group->transactions,
                'gross_sen' => (int) $group->gross_sen,
                'fee_sen' => (int) $group->fee_sen,
                // ADR-022 2026-12-10 addendum, decision 7: what reached the bank, the rows' net plus the
                // settlement's own adjustment (a waived fee), so the line ticks against the statement.
                'net_sen' => (int) $group->net_sen + (int) ($s?->adjustment_sen ?? 0),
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
            SettlementMatchType::Order->value => Order::query()->whereIntegerInRaw('id', $ids(SettlementMatchType::Order))->pluck('order_number', 'id')->all(),
            SettlementMatchType::MembershipCheckoutAttempt->value => MembershipCheckoutAttempt::query()->whereIntegerInRaw('id', $ids(SettlementMatchType::MembershipCheckoutAttempt))->pluck('subscription_number', 'id')->all(),
            SettlementMatchType::WalletTopupAttempt->value => WalletTopupAttempt::query()->whereIntegerInRaw('id', $ids(SettlementMatchType::WalletTopupAttempt))->pluck('reference', 'id')->all(),
        ];
    }
}
