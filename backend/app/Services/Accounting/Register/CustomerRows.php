<?php

namespace App\Services\Accounting\Register;

use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipFeeRecord;
use App\Models\Voucher;
use App\Models\VoucherCashRefund;
use Carbon\CarbonInterface;

/** Transaction Register rows for customers outside an order: vouchers, their cash refunds, membership fees. */
final class CustomerRows
{
    /** @return list<array<string, mixed>> */
    public function rows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return [
            ...$this->voucherRows($from, $toExclusive),
            ...$this->voucherCashRefundRows($from, $toExclusive),
            ...$this->membershipRows($from, $toExclusive),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function voucherRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return Voucher::query()
            // ADR-004 Path B only — a compensation voucher IS a
            // money-moving liability event; a standalone admin-issued
            // (Path A) voucher is a business decision, not a
            // checkout-generated one.
            ->compensation()
            ->whereHas('sourceOrder', fn ($o) => $o->where('is_test', false))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get()
            ->map(fn (Voucher $voucher) => RegisterRow::of([
                'date' => $voucher->created_at->toIso8601String(),
                'type' => 'voucher_issued',
                'reference' => $voucher->code,
                'description' => 'Voucher issued'.($voucher->reason ? " — {$voucher->reason}" : ''),
                'net_sen' => -$voucher->amount,
            ]))
            ->all();
    }

    /**
     * ADR-004 2026-11-12 addendum, decision 7: a customer-cash voucher paid
     * out by bank transfer — cash out, like a reseller closure refund. The
     * voucher's own `voucher_issued` row stays; this one settles it.
     *
     * @return list<array<string, mixed>>
     */
    private function voucherCashRefundRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return VoucherCashRefund::query()
            ->with('voucher:id,code')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get()
            ->map(fn (VoucherCashRefund $refund) => RegisterRow::of([
                'date' => $refund->created_at->toIso8601String(),
                'type' => 'voucher_cash_refund',
                'reference' => $refund->voucher->code,
                'description' => "Voucher refunded by bank transfer on {$refund->transferred_on->toDateString()}, bank ref {$refund->bank_reference} — {$refund->reason}",
                'net_sen' => -$refund->amount_sen,
            ]))
            ->all();
    }

    /**
     * 2026-09-28 register-completeness addendum: a real customer-membership
     * fee payment (`MembershipFeeRecord`, ADR-027) — the Monthly Summary
     * already sums these into "Membership revenue" (decision 8), but no
     * row for one ever existed here.
     *
     * 2026-09-30 audit fix: `net_sen` used to just equal `gross_sen`
     * (`amount_sen` — the plan price, e.g. RM19.90) because no fee was
     * tracked here at all. The real CHIP transaction fee (e.g. RM1.00,
     * making the customer's actual charge RM20.90) already exists on
     * `MembershipCheckoutAttempt.total_charged_sen`/`fee_sen` (confusingly
     * named — `fee_sen` there is the *plan* fee, not CHIP's fee; the real
     * CHIP fee is `total_charged_sen - fee_sen`, exactly the computation
     * `SettlementReconciliationService::resolveMatch()` already does).
     * `MembershipFeeService::recordFeePaid()` writes the attempt's own
     * `subscription_number` into `MembershipFeeRecord.idempotency_key`
     * (see `MembershipSubscriptionService::completePaidAttempt()`) — the
     * reliable join key between the two tables. An admin-issued/free fee
     * record (no real CHIP checkout, e.g. a comped membership) has no
     * matching attempt — `gross_sen`/`fee_sen` fall back to the
     * fee-less shape rather than guessing.
     *
     * @return list<array<string, mixed>>
     */
    private function membershipRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $records = MembershipFeeRecord::query()
            ->with(['membership', 'membershipPlan'])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $attemptsBySubscriptionNumber = MembershipCheckoutAttempt::query()
            ->whereIn('subscription_number', $records->pluck('idempotency_key')->filter()->unique())
            ->get(['subscription_number', 'gateway', 'payment_ref', 'total_charged_sen', 'fee_sen'])
            ->keyBy('subscription_number');

        return $records
            ->map(function (MembershipFeeRecord $record) use ($attemptsBySubscriptionNumber) {
                $attempt = $attemptsBySubscriptionNumber->get($record->idempotency_key);
                $grossSen = $attempt?->total_charged_sen ?? $record->amount_sen;
                $chipFeeSen = $attempt !== null ? $attempt->total_charged_sen - $attempt->fee_sen : null;

                return RegisterRow::of([
                    'date' => $record->created_at->toIso8601String(),
                    'type' => 'membership_payment',
                    'reference' => "Membership Fee #{$record->id}",
                    'description' => 'Membership fee — '.($record->membership?->email ?? 'unknown member').' ('.($record->membershipPlan?->name ?? 'unknown plan').')'.($record->reason ? " — {$record->reason}" : ''),
                    'gross_sen' => $grossSen,
                    'fee_sen' => $chipFeeSen,
                    'net_sen' => $record->amount_sen,
                    'funding_source' => $attempt?->gateway,
                    'gateway_transaction_id' => $attempt?->payment_ref,
                ]);
            })
            ->all();
    }
}
