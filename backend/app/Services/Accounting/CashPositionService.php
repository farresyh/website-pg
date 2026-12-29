<?php

namespace App\Services\Accounting;

use App\Models\Affiliate;
use App\Models\BudgetEnvelope;
use App\Models\BudgetEnvelopeEntry;
use App\Models\BudgetEnvelopePosting;
use App\Models\Clipper;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Reseller;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Models\Voucher;
use App\Models\Withdrawal;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Rebate\RebateLiability;
use App\Services\Withdrawal\WithdrawalStatus;
use App\Support\Keyset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * ADR-083 2026-10-10 addendum, decision 13 — "where is the money", as of
 * the end of one KL month: every asset and claim except the cash-account
 * balances, which the founder types in at the close. Not double-entry: each
 * figure is owned by another module and only read here, rebuilt as of the
 * month end from dated rows.
 *
 * Gap = cash accounts + Σ assets − Σ claims. A healthy month is near zero;
 * a remaining gap is timing (an order paid but drawn from the supplier only
 * next month, a transfer in transit) and gets a written note at the close.
 *
 * ADR-083 2026-11-25 addendum, decision 3: each figure is built from its
 * rows and is their sum, so the month-end pack's listing can never disagree
 * with the total it explains. `lines()` returns both; `asOf()` the totals.
 */
final class CashPositionService
{
    /** The claims, in the order the snapshot has always stored them. */
    private const CLAIM_KEYS = [
        'envelopes_sen',
        'reseller_wallets_sen',
        'affiliate_earnings_sen',
        'affiliate_withdrawals_unpaid_sen',
        'vouchers_outstanding_sen',
        'orders_undelivered_sen',
        'supplier_payable_sen',
        'reseller_rebates_payable_sen',
    ];

    public function __construct(
        private readonly FundedCostOfSales $costOfSales,
        private readonly SettlementReconciliationService $settlements,
        private readonly RebateLiability $rebates,
        private readonly PaymentGatewayFactory $gateways,
    ) {}

    /** ADR-022 2026-12-04 addendum, decision 24: one asset per gateway; CHIP's frozen key is `chip_unsettled_net_sen`. */
    public static function unsettledKey(string $gateway): string
    {
        return "{$gateway}_unsettled_net_sen";
    }

    /**
     * @param  int  $pendingAllocationSen  a profit allocation not posted yet (the close preview), counted as if it were
     * @return array{assets: array<string, int>, claims: array<string, int>, envelope_identity_sen: int, chip_unsettled_count: int, unsettled_counts: array<string, int>}
     */
    public function asOf(int $year, int $month, int $pendingAllocationSen = 0): array
    {
        // Added up as they are read: only a close and its pack keep the rows (2026-12-29 addendum, decision 12).
        return $this->position(array_map(self::total(...), $this->sources($year, $month, $pendingAllocationSen)), $year, $month, $pendingAllocationSen);
    }

    /**
     * The position and the rows behind every figure in it: `lines[$key]` sums
     * to `position[assets|claims][$key]` exactly.
     *
     * @return array{position: array{assets: array<string, int>, claims: array<string, int>, envelope_identity_sen: int, chip_unsettled_count: int, unsettled_counts: array<string, int>}, lines: array<string, list<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>>}
     */
    public function lines(int $year, int $month, int $pendingAllocationSen = 0): array
    {
        $lines = array_map(fn (iterable $rows) => is_array($rows) ? $rows : iterator_to_array($rows, false), $this->sources($year, $month, $pendingAllocationSen));

        return ['position' => $this->position(array_map(self::total(...), $lines), $year, $month, $pendingAllocationSen), 'lines' => $lines];
    }

    /**
     * Where each figure's rows come from. A set with a row per payment or
     * order is read as it is walked.
     *
     * @return array<string, iterable<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>>
     */
    private function sources(int $year, int $month, int $pendingAllocationSen): array
    {
        [, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($year, $month);
        $lastDay = self::lastDay($year, $month);
        $suppliers = $this->supplierLines($toExclusive, $lastDay);
        $envelopes = $this->envelopeLines($lastDay);

        if ($pendingAllocationSen !== 0) {
            $envelopes[] = AccountingLine::make('Profit allocation of this close (not posted yet)', null, $pendingAllocationSen);
        }

        $sources = ['supplier_prepaid_sen' => $suppliers['prepaid']];
        foreach ($this->gateways->keys() as $gateway) {
            // Each payment less the processing fee its customer paid: what the books assume the gateway takes until its settlement lands (was a flat RM1 estimate).
            $sources[self::unsettledKey($gateway)] = $this->settlements->paidButNotSettledBefore($toExclusive, $gateway)
                ->map(fn (array $p) => AccountingLine::make($p['reference'], $p['reference'], $p['amount_sen'] - $p['fee_sen'], ['gross_sen' => $p['amount_sen'], 'fee_sen' => $p['fee_sen']]));
        }

        return $sources + [
            'envelopes_sen' => $envelopes,
            'reseller_wallets_sen' => $this->ledgerLines(LedgerOwnerType::ResellerWallet, $toExclusive),
            'affiliate_earnings_sen' => $this->ledgerLines(LedgerOwnerType::Affiliate, $toExclusive),
            'affiliate_withdrawals_unpaid_sen' => $this->withdrawalsApprovedNotPaid($toExclusive),
            'vouchers_outstanding_sen' => $this->vouchersOutstanding($toExclusive),
            'orders_undelivered_sen' => $this->ordersUndelivered($toExclusive),
            // ADR-125 decision 20: what a pay-after supplier is owed. A
            // month closed before this key existed reads it as 0.
            'supplier_payable_sen' => $suppliers['payable'],
            // ADR-139 decision 21: rebate earned but neither claimed nor expired. A month closed before this key existed reads it as 0.
            'reseller_rebates_payable_sen' => $this->rebates->payableLines($toExclusive),
        ];
    }

    /** @return array{0: int, 1: int} what the rows add up to, and how many there are */
    private static function total(iterable $rows): array
    {
        [$sen, $count] = [0, 0];
        foreach ($rows as $row) {
            $sen += $row['amount_sen'];
            $count++;
        }

        return [$sen, $count];
    }

    /**
     * @param  array<string, array{0: int, 1: int}>  $totals  total() of every source
     * @return array{assets: array<string, int>, claims: array<string, int>, envelope_identity_sen: int, chip_unsettled_count: int, unsettled_counts: array<string, int>}
     */
    private function position(array $totals, int $year, int $month, int $pendingAllocationSen): array
    {
        $sum = fn (string $key) => $totals[$key][0];
        $gateways = $this->gateways->keys();
        $assetKeys = ['supplier_prepaid_sen', ...array_map(self::unsettledKey(...), $gateways)];
        $counts = array_combine($gateways, array_map(fn (string $gateway) => $totals[self::unsettledKey($gateway)][1], $gateways));

        return [
            'assets' => array_combine($assetKeys, array_map($sum, $assetKeys)),
            'claims' => array_combine(self::CLAIM_KEYS, array_map($sum, self::CLAIM_KEYS)),
            'envelope_identity_sen' => $this->envelopeIdentity(self::lastDay($year, $month)) + $pendingAllocationSen,
            // Frozen in every close since ADR-083's 2026-10-10 addendum; `unsettled_counts` has every gateway's.
            'chip_unsettled_count' => $counts[ChipGateway::KEY] ?? 0,
            'unsettled_counts' => $counts,
        ];
    }

    private static function lastDay(int $year, int $month): string
    {
        return Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
    }

    /** @param array{assets: array<string, int>, claims: array<string, int>} $position */
    public static function gapSen(array $position, int $cashAccountsSen): int
    {
        return $cashAccountsSen + array_sum($position['assets']) - array_sum($position['claims']);
    }

    /** One row per envelope with a balance. */
    private function envelopeLines(string $lastDay): array
    {
        $balances = BudgetEnvelopeEntry::query()
            ->whereHas('posting', fn ($q) => $q->whereDate('transaction_date', '<=', $lastDay))
            ->selectRaw('budget_envelope_id, SUM(amount_sen) as balance')
            ->groupBy('budget_envelope_id')
            ->pluck('balance', 'budget_envelope_id');
        $names = BudgetEnvelope::query()->whereIn('id', $balances->keys())->pluck('name', 'id');

        return $balances->filter(fn ($b) => (int) $b !== 0)
            ->map(fn ($b, $id) => AccountingLine::make((string) ($names[$id] ?? "Envelope #{$id}"), "envelope:{$id}", (int) $b))
            ->values()->all();
    }

    /**
     * Decision 13's internal check: what the envelopes should hold, built
     * from posting headers by type rather than from their lines — loans +
     * share capital + allocated profit − expenses − repayments −
     * distributions. A director-paid expense adds its loan and its expense,
     * netting to zero. Differs from `envelopes()` only if a posting's lines
     * disagree with its own header.
     */
    private function envelopeIdentity(string $lastDay): int
    {
        return (int) BudgetEnvelopePosting::query()
            ->whereDate('transaction_date', '<=', $lastDay)
            ->groupBy('type')
            ->selectRaw('type, SUM(amount_sen) as amount_sen')
            ->get()
            ->sum(fn (BudgetEnvelopePosting $p) => match ($p->type) {
                // ADR-153: signed already — a charge is negative, a return positive.
                EnvelopePostingType::Funding, EnvelopePostingType::ProfitAllocation, EnvelopePostingType::MarketingVoucher => $p->amount_sen,
                EnvelopePostingType::Expense, EnvelopePostingType::Repayment, EnvelopePostingType::Distribution => -$p->amount_sen,
                EnvelopePostingType::Transfer, EnvelopePostingType::DirectorPaidExpense => 0,
            });
    }

    /**
     * Each supplier's balance in its own currency as of the month end, in MYR
     * at the month-end blended rate; from October 2026, a prepaid
     * supplier's at its moving-average pool (2026-10-25 addendum; any
     * currency since ADR-134 decision 3). A top-up counts from the day the money
     * left the bank (`transferred_on`, decision 15), every other movement
     * from when it was recorded. ADR-125 decision 20: split by sign per
     * supplier before summing, so a pay-after supplier's debt is a payable
     * and never nets against another supplier's prepaid asset; the gap is
     * the same either way.
     *
     * One row per supplier, valued per supplier and then summed, so the rows
     * add up to the totals exactly; the pooled value can't be split into
     * entries (`MovingAveragePool::replay`).
     *
     * @return array{prepaid: list<array<string, mixed>>, payable: list<array<string, mixed>>}
     */
    private function supplierLines(Carbon $toExclusive, string $lastDay): array
    {
        $balances = SupplierLedgerEntry::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('type', '!=', SupplierLedgerEntryType::Topup->value)->where('created_at', '<', $toExclusive))
                ->orWhere(fn ($q) => $q->where('type', SupplierLedgerEntryType::Topup->value)
                    ->whereIn('reference_id', SupplierTransfer::query()->where('transferred_on', '<=', $lastDay)->select('id'))))
            ->selectRaw('supplier_id, SUM(amount) as balance')
            ->groupBy('supplier_id')
            ->get();

        $pooled = $toExclusive > MovingAveragePool::opensAt()
            ? Supplier::query()->whereIn('id', $balances->pluck('supplier_id'))->pooled()->pluck('id')->all()
            : [];
        $suppliers = Supplier::query()->whereIn('id', $balances->pluck('supplier_id'))->get(['id', 'name', 'currency'])->keyBy('id');

        // ponytail: a foreign-currency supplier with no transfer by the month end has no rate; its balance is then only drawdowns, valued at 0.
        $rows = $balances->map(function ($row) use ($pooled, $suppliers, $toExclusive, $lastDay) {
            $id = (int) $row->supplier_id;
            $sen = in_array($id, $pooled, true)
                ? MovingAveragePool::replay($id, $this->costOfSales, $toExclusive)->sen
                : (int) round(((float) $row->balance) * ($this->costOfSales->weightedAverageRate($id, $lastDay) ?? 0.0) * 100);

            return ['sen' => $sen, 'label' => (string) ($suppliers[$id]->name ?? "Supplier #{$id}"), 'reference' => "supplier:{$id}",
                'detail' => ['currency' => $suppliers[$id]->currency ?? null, 'balance_in_currency' => (string) $row->balance, 'valued_at' => in_array($id, $pooled, true) ? 'moving_average_pool' : 'weighted_average_rate']];
        });

        $as = fn (Collection $rows, int $sign) => $rows->map(fn (array $r) => AccountingLine::make($r['label'], $r['reference'], $sign * $r['sen'], $r['detail']))->values()->all();

        return [
            'prepaid' => $as($rows->filter(fn (array $r) => $r['sen'] > 0), 1),
            'payable' => $as($rows->filter(fn (array $r) => $r['sen'] < 0), -1),
        ];
    }

    /**
     * One row per account (reseller wallet, affiliate earnings or clipper earnings) with a
     * balance. Public for the Monthly Summary's PekanClip payable (ADR-148 S20, W9).
     */
    public function ledgerLines(LedgerOwnerType $owner, Carbon $toExclusive): array
    {
        $balances = LedgerEntry::query()
            ->where('owner_type', $owner->value)
            ->where('created_at', '<', $toExclusive)
            ->selectRaw('owner_id, SUM(amount) as balance')
            ->groupBy('owner_id')
            ->pluck('balance', 'owner_id');
        $names = self::ownerNames($owner, $balances->keys()->filter()->all());

        return $balances->filter(fn ($b) => (int) $b !== 0)
            ->map(fn ($b, $id) => AccountingLine::make((string) ($names[$id] ?? "{$owner->value} #{$id}"), "{$owner->value}:{$id}", (int) $b))
            ->values()->all();
    }

    /**
     * Debited from the owner's ledger at approval; the cash leaves only when the payout is
     * marked completed. Affiliates are a cash claim here; clippers are the PekanClip payable
     * (ADR-148 S20), never a claim (T9).
     */
    public function withdrawalsApprovedNotPaid(Carbon $toExclusive, LedgerOwnerType $owner = LedgerOwnerType::Affiliate): array
    {
        return Withdrawal::query()
            ->where('owner_type', $owner->value)
            ->whereIn('status', [WithdrawalStatus::Approved->value, WithdrawalStatus::Completed->value])
            ->where(fn ($q) => $q->whereNull('processed_at')->orWhere('processed_at', '>=', $toExclusive))
            ->whereIn('id', LedgerEntry::query()
                ->where('type', 'withdrawal')
                ->where('reference_type', 'withdrawal')
                ->where('created_at', '<', $toExclusive)
                ->select('reference_id'))
            ->get()
            ->map(fn (Withdrawal $w) => AccountingLine::make("Payout #{$w->id} to {$w->bank_account_holder}", "withdrawal:{$w->id}", (int) $w->amount))
            ->values()->all();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, string>
     */
    private static function ownerNames(LedgerOwnerType $owner, array $ids): Collection
    {
        return match ($owner) {
            LedgerOwnerType::ResellerWallet => Reseller::withTrashed()->whereIn('id', $ids)->pluck('business_name', 'id'),
            LedgerOwnerType::Clipper => Clipper::query()->whereIn('id', $ids)->pluck('display_name', 'id'),
            default => Affiliate::withTrashed()->whereIn('id', $ids)->pluck('business_name', 'id'),
        };
    }

    /**
     * Every voucher balance a customer could still spend at the month end,
     * rebuilt from its redemptions (`remaining` is only today's figure). An
     * expired voucher is breakage, no longer a claim; a merged-away source
     * lives on in its merge target.
     */
    private function vouchersOutstanding(Carbon $toExclusive): LazyCollection
    {
        return Voucher::query()
            ->outstandingAt($toExclusive)
            ->lazyById()
            ->map(fn (Voucher $voucher) => AccountingLine::make($voucher->code, "voucher:{$voucher->id}", $voucher->owedAt($toExclusive), ['customer_email' => $voucher->customer_email]))
            ->filter(fn (array $l) => $l['amount_sen'] !== 0)
            ->values();
    }

    /**
     * Orders paid by the month end that were neither recognised as revenue
     * (`recognised_at`, ADR-127) nor compensated by then: the customer is owed the selling price (a voucher
     * or wallet balance spent on it moved into this claim when it was
     * spent). A partial delivery stays here until it is compensated.
     */
    private function ordersUndelivered(Carbon $toExclusive): LazyCollection
    {
        $orders = Order::query()
            ->where('is_test', false)
            ->where('payment_status', PaymentStatus::Paid->value)
            ->where('paid_at', '<', $toExclusive)
            ->where(fn ($q) => $q->whereNull('recognised_at')->orWhere('recognised_at', '>=', $toExclusive))
            ->select(['id', 'order_number', 'selling_price', 'delivery_status', 'wallet_reseller_id', 'paid_at']);

        return Keyset::lazy($orders, 'paid_at', fn ($batch) => $batch->load(['voucher', 'voucherRedemption', 'walletRefunds']))
            ->reject(fn (Order $o) => ($o->voucher !== null && $o->voucher->created_at < $toExclusive)
                || ($o->voucherRedemption?->status === 'restored' && $o->voucherRedemption->restored_at < $toExclusive)
                || (($refund = $o->walletRefundLedgerEntry()) !== null && $refund->created_at < $toExclusive))
            ->map(fn (Order $o) => AccountingLine::make($o->order_number, "order:{$o->id}", (int) $o->selling_price, ['delivery_status' => $o->delivery_status?->value ?? $o->delivery_status]))
            ->values();
    }
}
