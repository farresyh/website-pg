<?php

namespace App\Services\Accounting\Register;

use App\Models\Affiliate;
use App\Models\Clipper;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\ResellerRebateMilestone;
use App\Models\WalletTopupAttempt;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Reseller\WalletEntryType;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Services\Voucher\AffiliateVoucherCost;
use App\Services\Withdrawal\WithdrawalStatus;
use Carbon\CarbonInterface;

/** Transaction Register rows for partners: a reseller's wallet, payouts to affiliates and clippers, and the vouchers an affiliate paid for. */
final class PartnerRows
{
    /** @return list<array<string, mixed>> */
    public function rows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        return [
            ...$this->walletTopupRows($from, $toExclusive),
            ...$this->walletManualCreditRows($from, $toExclusive),
            ...$this->walletClosureRows($from, $toExclusive),
            ...$this->walletRefundRows($from, $toExclusive),
            ...$this->walletRebateRows($from, $toExclusive),
            ...$this->withdrawalRows($from, $toExclusive),
            ...$this->affiliateVoucherRows($from, $toExclusive),
        ];
    }

    /**
     * 2026-09-28 register-completeness addendum: a completed reseller
     * wallet top-up (`WalletTopupAttempt`, ADR-073) — real cash into the
     * company bank account via CHIP, but a **liability** (usable reseller
     * spend credit), never sales revenue. CHIP Settlements already
     * matches these per-transaction; this is the first time one gets a
     * row in the "nothing is ever lost" register itself. Only `Paid`
     * attempts represent real money — a `pending`/`failed`/`expired`
     * attempt never touched the bank account.
     *
     * @return list<array<string, mixed>>
     */
    private function walletTopupRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        // Dated by the wallet credit, the same fact the wallet balance and
        // the CHIP-unsettled asset read (ADR-127 F5), not the attempt's start.
        return WalletTopupAttempt::query()
            ->with(['reseller', 'ledgerCredit'])
            ->where('status', WalletTopupAttemptStatus::Paid->value)
            ->whereHas('ledgerCredit', fn ($q) => $q
                ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
                ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive)))
            ->get()
            ->map(fn (WalletTopupAttempt $topup) => RegisterRow::of([
                'date' => $topup->ledgerCredit->created_at->toIso8601String(),
                'type' => 'reseller_wallet_topup',
                'reference' => $topup->reference,
                'description' => 'Reseller wallet top-up — '.($topup->reseller?->business_name ?? 'unknown reseller'),
                'gross_sen' => $topup->total_charged_sen,
                'fee_sen' => $topup->total_charged_sen - $topup->amount_sen,
                'net_sen' => $topup->amount_sen,
                // Decision 24: the gateway the top-up was paid on.
                'funding_source' => $topup->gateway,
                'gateway_transaction_id' => $topup->chip_payment_ref,
            ]))
            ->all();
    }

    /**
     * ADR-131 decision 17: an admin manual credit of a reseller's wallet is a bank transfer
     * that came in, with no CHIP attempt behind it, so `walletTopupRows()` never saw it.
     * A `wallet_topup` ledger row not tied to an attempt (no reference, or the proof file
     * of the credit itself) is the cash-in; a CHIP credit is never listed twice.
     *
     * @return list<array<string, mixed>>
     */
    private function walletManualCreditRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', 'wallet_topup')
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', 'wallet_topup_attempt'))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $names = Reseller::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => RegisterRow::of([
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'reseller_wallet_manual_credit',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => 'Reseller balance credited by hand (bank transfer) — '.($names[$entry->owner_id] ?? 'unknown reseller'),
                'gross_sen' => $entry->amount,
                'fee_sen' => 0,
                'net_sen' => $entry->amount,
            ]))
            ->all();
    }

    /**
     * ADR-131 decision 17: the refund sent to a reseller whose account was closed. Cash
     * leaves, dated by the debit (written the day the transfer is recorded, decision 14);
     * the bank reference is in the entry's reason.
     *
     * @return list<array<string, mixed>>
     */
    private function walletClosureRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', 'wallet_closure_refund')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $names = Reseller::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => RegisterRow::of([
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'reseller_wallet_closure',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => 'Reseller account closed, balance refunded — '.($names[$entry->owner_id] ?? 'unknown reseller').'. '.$entry->reason,
                'net_sen' => $entry->amount,
            ]))
            ->all();
    }

    /**
     * 2026-09-30 audit fix: a failed order that already drew from a
     * reseller's wallet gets refunded via a `wallet_refund` ledger entry
     * (`Order::isAlreadyRefundedToWallet()`, ADR-073) — real money moving
     * back into the reseller's usable balance. `OrderRows::orderRows()` deliberately
     * keeps the original order's `gross_sen`/`cost_sen` untouched (the
     * sale/attempt genuinely happened, same "never rewrite history in
     * place" discipline `SupplierRows::supplierTransferRows()` already follows for a
     * voided transfer) — this is the row that makes the refund itself
     * visible, mirroring `SupplierRows::supplierRefundRows()`'s own shape. Before this,
     * a failed wallet-paid order looked exactly like a normal completed
     * sale here, with no trace of the money going back.
     *
     * @return list<array<string, mixed>>
     */
    private function walletRefundRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('type', 'wallet_refund')
            ->where('reference_type', 'order')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $orderNumbersById = Order::query()
            ->whereIn('id', $entries->pluck('reference_id')->unique())
            ->pluck('order_number', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => RegisterRow::of([
                'date' => $entry->created_at->toIso8601String(),
                'type' => 'reseller_wallet_refund',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => 'Reseller wallet refund — Order '.($orderNumbersById[$entry->reference_id] ?? "#{$entry->reference_id}"),
                'net_sen' => $entry->amount,
            ]))
            ->all();
    }

    /**
     * ADR-139 (2026-11-09 review): a rebate claim credits Purchase Balance and a
     * closure forfeits the unspent part. Neither is cash, like `wallet_refund`,
     * but both move a wallet balance, so the year-end record lists them. The
     * claim's step and month come from its milestone (decision 43's wording).
     *
     * @return list<array<string, mixed>>
     */
    private function walletRebateRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->whereIn('type', [WalletEntryType::Rebate->value, WalletEntryType::RebateForfeit->value])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive))
            ->get();

        $names = Reseller::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');
        $milestones = ResellerRebateMilestone::query()->with('ladder')
            ->whereIn('id', $entries->where('type', WalletEntryType::Rebate->value)->pluck('reference_id'))->get()->keyBy('id');

        return $entries
            ->map(function (LedgerEntry $entry) use ($names, $milestones) {
                $name = $names[$entry->owner_id] ?? 'unknown reseller';
                $claim = $entry->type === WalletEntryType::Rebate->value;

                return RegisterRow::of([
                    'date' => $entry->created_at->toIso8601String(),
                    'type' => $claim ? 'reseller_rebate' : 'reseller_rebate_forfeit',
                    'reference' => 'Ledger entry #'.$entry->id,
                    'description' => $claim
                        ? 'Reseller rebate claimed — '.$name.self::rebateStep($milestones->get($entry->reference_id))
                        : 'Unspent rebate forfeited at account closure — '.$name,
                    'net_sen' => $entry->amount,
                ]);
            })
            ->all();
    }

    /** ", RM5,000.00 step (December 2026)" or ", monthly adjustment (December 2026)". */
    private static function rebateStep(?ResellerRebateMilestone $m): string
    {
        if ($m === null) {
            return '';
        }
        $month = $m->period->format('F Y');
        if ($m->kind !== ResellerRebateMilestone::KIND_STEP) {
            return ", monthly adjustment ({$month})";
        }

        return ', RM'.number_format(((int) ($m->ladder?->steps[$m->step - 1]['threshold_sen'] ?? 0)) / 100, 2)." step ({$month})";
    }

    /**
     * ADR-158 decision 29: a voucher an affiliate paid for, and its unspent
     * part coming back. Not cash: it moves what we owe between the affiliate
     * and a customer, so the year-end record lists it.
     *
     * @return list<array<string, mixed>>
     */
    private function affiliateVoucherRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $entries = AffiliateVoucherCost::entriesBetween($from, $toExclusive);
        $names = Affiliate::withTrashed()->whereIn('id', $entries->pluck('owner_id')->unique())->pluck('business_name', 'id');

        return $entries
            ->map(fn (LedgerEntry $entry) => RegisterRow::of([
                'date' => $entry->created_at->toIso8601String(),
                'type' => $entry->type === AffiliateVoucherCost::LEDGER_ISSUE ? 'affiliate_voucher_issued' : 'affiliate_voucher_returned',
                'reference' => 'Ledger entry #'.$entry->id,
                'description' => ($names[$entry->owner_id] ?? 'unknown affiliate')." — {$entry->reason}",
                'net_sen' => $entry->amount,
            ]))
            ->all();
    }

    /**
     * 2026-09-28 register-completeness addendum: a completed withdrawal
     * payout (`Withdrawal`) — real cash leaving the company bank account
     * to an affiliate. Only `Completed` (money actually sent, `processed_at`
     * set) counts; `Pending`/`Approved`/`Rejected` never moved real money.
     * Dated at `processed_at` (when the payout actually happened), not
     * `created_at` (when it was merely requested) — same "date it by the
     * real cash event" convention `OrderRows::orderRows()` uses (`paid_at`, not
     * `created_at`). The transfer day and bank reference are in the
     * description, like a voucher cash refund's (ADR-083 2026-11-25
     * addendum, decision 7); `assertTransferDate` keeps both in one month.
     * Affiliate names are batch-fetched to avoid an N+1,
     * matching `OrderRows::orderRows()`'s own realized-profit batching.
     *
     * @return list<array<string, mixed>>
     */
    private function withdrawalRows(?CarbonInterface $from, ?CarbonInterface $toExclusive): array
    {
        $withdrawals = Withdrawal::query()
            ->where('status', WithdrawalStatus::Completed->value)
            ->whereNotNull('processed_at')
            ->when($from, fn ($q) => $q->where('processed_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('processed_at', '<', $toExclusive))
            ->get();

        $affiliateNamesById = Affiliate::query()
            ->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Affiliate->value)->pluck('owner_id')->unique())
            ->pluck('business_name', 'id');
        // ADR-148 T11: a clipper payout names the clipper.
        $clipperNamesById = Clipper::query()
            ->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Clipper->value)->pluck('owner_id')->unique())
            ->pluck('display_name', 'id');

        return $withdrawals
            ->map(fn (Withdrawal $withdrawal) => RegisterRow::of([
                'date' => $withdrawal->processed_at->toIso8601String(),
                'type' => 'withdrawal_payout',
                'reference' => "Withdrawal #{$withdrawal->id}",
                'description' => 'Withdrawal payout — '.match ($withdrawal->owner_type) {
                    LedgerOwnerType::Affiliate->value => $affiliateNamesById[$withdrawal->owner_id] ?? 'unknown affiliate',
                    LedgerOwnerType::Clipper->value => 'PekanClip clipper '.($clipperNamesById[$withdrawal->owner_id] ?? "#{$withdrawal->owner_id}"),
                    default => $withdrawal->owner_type,
                }
                    .($withdrawal->transferred_on !== null ? ", bank transfer on {$withdrawal->transferred_on->toDateString()}, bank ref {$withdrawal->bank_reference}" : ''),
                'net_sen' => -$withdrawal->amount,
            ]))
            ->all();
    }
}
