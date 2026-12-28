<?php

namespace App\Services\Accounting;

use App\Models\BudgetEnvelopePosting;
use App\Models\Campaign;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Models\Voucher;
use App\Models\VoucherCashRefund;
use App\Models\VoucherRedemption;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Clip\ClipCreditService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Rebate\RebateLiability;
use App\Services\Report\ReportService;
use App\Support\MalaysiaTime;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;

/**
 * ADR-083 decision 8, fills ADR-110 PR-B — the read-only journal lines
 * Farres copies into the external accounting SaaS (Bukku) each month.
 * Every figure here is a plain derived query for one closed period —
 * no persistence, nothing cached, always computed fresh from the
 * underlying tables (`orders`/`ledger_entries`/`supplier_transfers`/
 * `supplier_ledger_entries`/`membership_fee_records`/`vouchers`/
 * `payment_settlements`).
 *
 * Revenue/COGS recognition follows the same `orders.is_test = false`
 * discipline `ReportService` already established (ADR-086), and the
 * same "profit is ledger-sourced, never `Order.affiliate_profit`
 * directly" rule (that column is checkout-time-stamped, before the
 * delivery outcome is known) — see `ReportService`'s own doc comment.
 */
final class MonthlyAccountingSummaryService
{
    public function __construct(
        private readonly RecognisedRevenue $revenue = new RecognisedRevenue,
        private readonly FundedCostOfSales $costOfSales = new FundedCostOfSales,
    ) {}

    /**
     * Every value is sen except `cogs_fallback_order_count`.
     *
     * @return array<string, int>
     */
    public function forPeriod(int $year, int $month): array
    {
        // Add the month in KL time, then convert: adding it after the UTC
        // shift ended the period one KL day early whenever the previous
        // month is shorter (31 Oct KL fell into no month at all).
        [$from, $toExclusive] = self::monthBounds($year, $month);

        $profitLines = $this->profitLinesBefore($from, $toExclusive);
        $promo = $this->revenue->promoDiscountSen($from, $toExclusive);

        $lines = [
            // ADR-118 V13 (the accountant): gross − promo discount = net, the recognised revenue below.
            'gross_sales_sen' => $profitLines['sales_revenue_sen'] + $promo,
            'promo_discounts_sen' => $promo,
            ...$profitLines,
            'reseller_wallet_balance_sen' => $this->resellerWalletBalance($toExclusive),
            'envelope_manual_expenses_sen' => array_sum($this->envelopeExpensesByCategory($year, $month)),
            // ADR-153 decision 9: information only, like the line above — the envelope already bore it.
            'marketing_vouchers_envelope_sen' => AccountingLine::sum($this->marketingVoucherLines($year, $month)),
            ...$this->kolFeeLines($year, $month),
            ...$this->clipFeeLines($from, $toExclusive),
        ];

        return [...$lines, 'operating_profit_sen' => self::operatingProfit($lines)];
    }

    /**
     * ADR-083 2026-11-25 addendum, decision 2: the rows behind the month's
     * profit lines that no other export lists (orders, membership, CHIP and
     * supplier transfers are in the Register and the CHIP report). Each set
     * sums to its line in `forPeriod()` exactly. A set with a row per order is
     * read as it is walked.
     *
     * @return array<string, iterable<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>>
     */
    public function detailLines(int $year, int $month): array
    {
        [$from, $toExclusive] = self::monthBounds($year, $month);
        $rebates = app(RebateLiability::class);

        return [
            'affiliate_commission_expense_sen' => $this->affiliateCommissionLines($from, $toExclusive),
            'affiliate_tier_fees_sen' => $this->affiliateTierFeeLines($from, $toExclusive),
            'voucher_breakage_sen' => $this->voucherBreakageLines($from, $toExclusive),
            'marketing_vouchers_envelope_sen' => $this->marketingVoucherLines($year, $month),
            'reseller_rebates_sen' => $rebates->reductionLines($from, $toExclusive),
            'reseller_rebate_breakage_sen' => $rebates->breakageLines($from, $toExclusive),
            'clip_fees_payable_sen' => $this->clipPayableLines($toExclusive),
        ];
    }

    /**
     * The profit-and-loss lines for any range (the Reports profit Bridge,
     * ADR-127 decision 9), with the operating profit they make. Same lines,
     * same order, as a month's summary, minus its two non-P&L lines.
     *
     * @return array<string, int>
     */
    public function profitLines(Carbon $from, Carbon $toExclusive): array
    {
        $lines = $this->profitLinesBefore($from, $toExclusive);

        return [...$lines, 'operating_profit_sen' => self::operatingProfit($lines)];
    }

    /**
     * Several months' figures in one read-only piece of work: see FundedCostOfSales::sharingPools().
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function together(Closure $work): mixed
    {
        return $this->costOfSales->sharingPools($work);
    }

    /** @return array<string, int> */
    private function profitLinesBefore(Carbon $from, Carbon $toExclusive): array
    {
        return $this->together(fn () => $this->computeProfitLines($from, $toExclusive));
    }

    /** @return array<string, int> */
    private function computeProfitLines(Carbon $from, Carbon $toExclusive): array
    {
        // Resolved here, like kolFeeLines()'s schedule: the constructor's defaults let tests build this service with `new`.
        $rebates = app(RebateLiability::class);

        return [
            'sales_revenue_sen' => $this->salesRevenue($from, $toExclusive),
            'membership_revenue_sen' => $this->membershipRevenue($from, $toExclusive),
            ...$this->costOfSales->forPeriod($from, $toExclusive),
            'payment_processing_gain_loss_sen' => array_sum($byGateway = ($settled = $this->settlementGainLoss($from, $toExclusive))['processing']),
            // ADR-022 2026-12-04 addendum, decision 24: the same total by gateway, information only.
            ...array_combine(array_map(fn (string $g) => "payment_processing_gain_loss_{$g}_sen", array_keys($byGateway)), $byGateway),
            // ADR-154 decision 15: what a gateway paid in MYR for a foreign charge, less its book.
            'foreign_exchange_gain_loss_sen' => $settled['fx'],
            'supplier_prepaid_topup_sen' => $this->supplierTransfersSent($from, $toExclusive, payAfter: false),
            'pay_after_supplier_payments_sen' => $this->supplierTransfersSent($from, $toExclusive, payAfter: true),
            'bank_transfer_fees_sen' => $this->bankTransferFees($from, $toExclusive),
            'affiliate_commission_expense_sen' => $this->affiliateCommissionExpense($from, $toExclusive),
            'affiliate_tier_fees_sen' => $this->affiliateTierFees($from, $toExclusive),
            'voucher_breakage_sen' => $this->voucherBreakage($from, $toExclusive),
            'supplier_manual_adjustments_sen' => $this->supplierManualAdjustments($from, $toExclusive),
            'failed_order_credit_issued_sen' => $this->failedOrderCreditIssued($from, $toExclusive),
            // ADR-004 2026-11-12 addendum, decision 7: information only, like the line above.
            'failed_order_credit_refunded_sen' => $this->failedOrderCreditRefunded($from, $toExclusive),
            // ADR-139 decisions 20 and 22: a revenue reduction (subtracted below) and its breakage (added).
            'reseller_rebates_sen' => $rebates->reductionSen($from, $toExclusive),
            'reseller_rebate_breakage_sen' => $rebates->breakageSen($from, $toExclusive),
        ];
    }

    /**
     * ADR-083 2026-10-10 addendum, decision 11 — what a month close
     * allocates. A new line above must say which side it falls on.
     * COGS is at funded cost (2026-10-17 addendum), so no FX true-up is
     * added back; the COGS bridge lines and drawdowns not in COGS are
     * information only. Deliberately left out: compensation vouchers (a liability — the cash
     * was received and kept), envelope expenses (they already reduced
     * their envelope; subtracting here again counts them twice) and, for the
     * same reason, marketing vouchers and their breakage (ADR-153 decision 9). Capital
     * movements (supplier top-up, pay-after supplier payments, wallet
     * balance) are not P&L at all. ADR-139: the reseller rebate reduces
     * revenue (IFRS 15.70, consideration payable to a customer), so it is
     * subtracted; rebate breakage (credit forfeited at closure) is added.
     *
     * @param  array<string, int>  $lines
     */
    public static function operatingProfit(array $lines): int
    {
        $sum = 0;
        foreach (self::PROFIT_TERMS as $key => $sign) {
            $sum += $sign * $lines[$key];
        }

        return $sum;
    }

    /**
     * ADR-083 2026-12-07 addendum, decision 5: what operating profit adds (+1)
     * or subtracts (−1). The one list `operatingProfit()` sums and the
     * Monthly Summary draws its profit-and-loss signs from.
     */
    public const PROFIT_TERMS = [
        'sales_revenue_sen' => 1,
        'membership_revenue_sen' => 1,
        'cogs_sen' => -1,
        'payment_processing_gain_loss_sen' => 1,
        'foreign_exchange_gain_loss_sen' => 1,
        'bank_transfer_fees_sen' => -1,
        'affiliate_commission_expense_sen' => -1,
        'affiliate_tier_fees_sen' => 1,
        'voucher_breakage_sen' => 1,
        'supplier_manual_adjustments_sen' => 1,
        'reseller_rebates_sen' => -1,
        'reseller_rebate_breakage_sen' => 1,
    ];

    /**
     * ADR-083 2026-12-29 addendum, decision 4: what the month spent from its
     * envelopes or owes from them, after operating profit. Never part of the
     * allocation (each already left its envelope), always part of the profit.
     */
    public const AFTER_PROFIT_TERMS = [
        'envelope_manual_expenses_sen' => -1,
        // Net of the balances expired and revoked vouchers gave back this month.
        'marketing_vouchers_envelope_sen' => -1,
        'kol_fees_accrued_sen' => -1,
        'clip_fees_accrued_sen' => -1,
    ];

    /**
     * What the month earned after all of it: the accountant's profit before
     * tax, less any change in the unexplained gap (`CloseJournal::freeze()`
     * refuses a close where the two differ).
     *
     * @param  array<string, int>  $lines  a month's lines, live or a close's stored `profit_lines` (an old close may lack a later line)
     */
    public static function netProfit(array $lines): int
    {
        $sum = $lines['operating_profit_sen'];
        foreach (self::AFTER_PROFIT_TERMS as $key => $sign) {
            $sum += $sign * (int) ($lines[$key] ?? 0);
        }

        return $sum;
    }

    /**
     * The same decision: every line the Summary shows, in display order, by
     * section. Only `profit` lines can be profit terms; a new line above
     * must be placed here too (MonthlySummarySectionsTest).
     */
    public const SECTIONS = [
        'profit' => [
            // A detail line follows the term it explains (DETAIL_OF).
            'sales_revenue_sen', 'gross_sales_sen', 'promo_discounts_sen', 'membership_revenue_sen',
            'cogs_sen', 'cogs_at_order_cost_sen', 'cogs_funding_difference_sen',
            'payment_processing_gain_loss_sen', 'foreign_exchange_gain_loss_sen', 'bank_transfer_fees_sen', 'affiliate_commission_expense_sen',
            'affiliate_tier_fees_sen', 'voucher_breakage_sen', 'supplier_manual_adjustments_sen',
            'reseller_rebates_sen', 'reseller_rebate_breakage_sen',
        ],
        'moved' => [
            'supplier_prepaid_topup_sen', 'pay_after_supplier_payments_sen', 'failed_order_credit_issued_sen',
            'failed_order_credit_refunded_sen', 'drawdowns_not_in_cogs_sen',
        ],
        'envelopes' => [
            'envelope_manual_expenses_sen', 'marketing_vouchers_envelope_sen', 'kol_fees_accrued_sen',
            'kol_fees_paid_sen', 'clip_fees_accrued_sen', 'clip_fees_paid_sen',
        ],
        'balances' => ['reseller_wallet_balance_sen', 'kol_prepaid_balance_sen', 'clip_fees_payable_sen'],
    ];

    /** Lines that explain a profit term, drawn under it without a sign of their own. */
    public const DETAIL_OF = [
        'gross_sales_sen' => 'sales_revenue_sen',
        'promo_discounts_sen' => 'sales_revenue_sen',
        'cogs_at_order_cost_sen' => 'cogs_sen',
        'cogs_funding_difference_sen' => 'cogs_sen',
    ];

    /** @param  array<string, int>  $lines  a month's lines, live or a close's stored `profit_lines` */
    public static function revenueSen(array $lines): int
    {
        return $lines['sales_revenue_sen'] + $lines['membership_revenue_sen'];
    }

    /**
     * The whole KL month as UTC instants. Add the month in KL time, then
     * convert: adding it after the UTC shift ended the period one KL day
     * early whenever the previous month is shorter (31 Oct KL fell into no
     * month at all).
     *
     * @return array{0: Carbon, 1: Carbon} [from, toExclusive]
     */
    public static function monthBounds(int $year, int $month): array
    {
        $monthStart = Carbon::create($year, $month, 1, 0, 0, 0, MalaysiaTime::TIMEZONE);

        return [$monthStart->copy()->setTimezone('UTC'), $monthStart->copy()->addMonthNoOverflow()->setTimezone('UTC')];
    }

    /**
     * Decision 11 (Q19) — the month's Envelope Ledger expenses (plain and
     * director-paid) by sub-category, an information line only. Scoped by
     * the posting's KL `transaction_date`; a void is dated with its
     * original, so a voided expense nets to nothing.
     *
     * @return array<string, int> expense_category value => sen, positive
     */
    public function envelopeExpensesByCategory(int $year, int $month): array
    {
        $first = Carbon::create($year, $month, 1)->toDateString();
        $last = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        return BudgetEnvelopePosting::query()
            ->whereIn('type', [EnvelopePostingType::Expense->value, EnvelopePostingType::DirectorPaidExpense->value])
            // ADR-118 V13: a KOL fee payment is its own line (kolFeeLines()), expensed by its schedule.
            ->whereNull('campaign_id')
            // ADR-148 T8: a clipper payout is the clip "paid" line (clipFeeLines()); here it would count twice.
            ->whereNull('withdrawal_id')
            ->whereDate('transaction_date', '>=', $first)
            ->whereDate('transaction_date', '<=', $last)
            ->toBase()
            ->groupBy('expense_category')
            ->selectRaw('expense_category, SUM(amount_sen) as total')
            ->pluck('total', 'expense_category')
            ->map(fn ($sen) => (int) $sen)
            ->filter()
            ->sortKeys()
            ->all();
    }

    /**
     * ADR-118 V12/V13, the accountant's rule: a KOL fee is an advertising
     * expense in its month of service. Journal and information lines only,
     * like envelope expenses: never in operatingProfit() or the allocation,
     * because the payment already came out of its envelope.
     *
     * @return array{kol_fees_accrued_sen: int, kol_fees_paid_sen: int, kol_prepaid_balance_sen: int}
     */
    private function kolFeeLines(int $year, int $month): array
    {
        $schedule = app(CampaignFeeSchedule::class);
        $campaigns = Campaign::query()->with('fees')->get();
        $period = sprintf('%04d-%02d', $year, $month);

        return [
            'kol_fees_accrued_sen' => (int) $campaigns->sum(fn (Campaign $c) => $schedule->feeForMonth($c, $period)),
            'kol_fees_paid_sen' => (int) BudgetEnvelopePosting::query()
                ->whereNotNull('campaign_id')
                ->whereIn('type', [EnvelopePostingType::Expense->value, EnvelopePostingType::DirectorPaidExpense->value])
                ->whereDate('transaction_date', '>=', Carbon::create($year, $month, 1)->toDateString())
                ->whereDate('transaction_date', '<=', Carbon::create($year, $month, 1)->endOfMonth()->toDateString())
                ->sum('amount_sen'),
            // Positive: paid ahead (prepayment, an asset). Negative: owed to the KOL (accrued expense).
            'kol_prepaid_balance_sen' => (int) $campaigns->sum(fn (Campaign $c) => $schedule->balanceSen($c, $period)),
        ];
    }

    /**
     * ADR-148 decisions 36, 41, T9, S17, S20: PekanClip is a marketing cost of the company
     * (Advertising), a section of its own beside the KOL fees, and like them never in
     * operatingProfit() or the allocation: the payout already came out of its envelope.
     * - accrued: clip credits net of reversals written in the KL month (a reversal of an
     *   earlier month's credit lowers this month; a closed month is never touched);
     * - paid: the payout postings, dated the day the transfer went out;
     * - payable: what is owed to clippers at the month end, their ledger balances plus tickets
     *   approved (debited) but not yet paid. Negative = owed by clippers after a clawback.
     * So `payable_end = payable_start + accrued − paid` (checked by the month-end pack).
     *
     * @return array{clip_fees_accrued_sen: int, clip_fees_paid_sen: int, clip_fees_payable_sen: int}
     */
    private function clipFeeLines(Carbon $from, Carbon $toExclusive): array
    {
        $kl = fn (Carbon $at) => $at->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();

        return [
            'clip_fees_accrued_sen' => (int) LedgerEntry::query()
                ->where('owner_type', LedgerOwnerType::Clipper->value)
                ->whereIn('type', [ClipCreditService::CREDIT, ClipCreditService::REVERSAL])
                ->where('created_at', '>=', $from)->where('created_at', '<', $toExclusive)
                ->sum('amount'),
            'clip_fees_paid_sen' => (int) BudgetEnvelopePosting::query()
                ->whereNotNull('withdrawal_id')
                ->whereDate('transaction_date', '>=', $kl($from))
                ->whereDate('transaction_date', '<', $kl($toExclusive))
                ->sum('amount_sen'),
            'clip_fees_payable_sen' => AccountingLine::sum($this->clipPayableLines($toExclusive)),
        ];
    }

    /**
     * What is owed to clippers at an instant, one row per clipper balance and per approved,
     * unpaid ticket. Public for the month-end pack's roll-forward (S20).
     *
     * @return list<array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}>
     */
    public function clipPayableLines(Carbon $toExclusive): array
    {
        $cash = app(CashPositionService::class);

        return [
            ...$cash->ledgerLines(LedgerOwnerType::Clipper, $toExclusive),
            ...$cash->withdrawalsApprovedNotPaid($toExclusive, LedgerOwnerType::Clipper),
        ];
    }

    /**
     * Decision 11 (Q21) — a voucher that expired this month keeps its
     * remaining balance as income. Expiry is lazy (the status never flips),
     * so `expires_at` alone decides. A sandbox order's voucher was never
     * customer cash.
     *
     * ADR-127 P1: also a revoked voucher's balance at the moment it was
     * revoked, in that month. And the balance at the moment it expired, not today's
     * `remaining`; a redemption restored onto it after it expired is
     * breakage of the month of the restore. So a later restore never
     * changes an earlier month.
     */
    private function voucherBreakage(Carbon $from, Carbon $toExclusive): int
    {
        return AccountingLine::sum($this->voucherBreakageLines($from, $toExclusive));
    }

    /** One row per voucher that expired or was revoked with a balance, and per restore after expiry. */
    private function voucherBreakageLines(Carbon $from, Carbon $toExclusive): LazyCollection
    {
        $notSandbox = fn ($q) => $q->whereNull('order_id')->orWhereHas('sourceOrder', fn ($o) => $o->where('is_test', false));
        // ADR-153 decision 9, ADR-158 decision 20: an admin-issued voucher's unspent part goes back to its
        // payer (our envelope or the affiliate) instead.
        $notAdminIssued = fn ($q) => $q->where('source', '!=', Voucher::SOURCE_GIFT)->orWhereNotNull('order_id');

        $atExpiry = Voucher::query()
            ->where('expires_at', '>=', $from)
            ->where('expires_at', '<', $toExclusive)
            ->where($notSandbox)
            ->where($notAdminIssued)
            ->with(['redemptions', 'mergeAsSource', 'cashRefund'])
            ->lazyById()
            ->map(fn (Voucher $v) => AccountingLine::make("Voucher {$v->code} expired", "voucher:{$v->id}", $v->balanceAsOf($v->expires_at)));

        $restoredAfterExpiry = VoucherRedemption::query()
            ->where('status', 'restored')
            ->where('restored_at', '>=', $from)
            ->where('restored_at', '<', $toExclusive)
            ->whereHas('voucher', fn ($v) => $v->whereColumn('vouchers.expires_at', '<', 'voucher_redemptions.restored_at')->where($notSandbox)->where($notAdminIssued))
            ->with('voucher:id,code')
            ->lazyById()
            ->map(fn (VoucherRedemption $r) => AccountingLine::make("Voucher {$r->voucher->code}: restored after it expired", "voucher_redemption:{$r->id}", (int) $r->restored_amount));

        // A revoked voucher's unspent balance, in the month it was revoked.
        $revoked = Voucher::query()
            ->where('revoked_at', '>=', $from)
            ->where('revoked_at', '<', $toExclusive)
            ->where($notSandbox)
            ->where($notAdminIssued)
            ->with(['redemptions', 'mergeAsSource', 'cashRefund'])
            ->lazyById()
            ->map(fn (Voucher $v) => AccountingLine::make("Voucher {$v->code} revoked", "voucher:{$v->id}", $v->balanceAsOf($v->revoked_at)));

        return $atExpiry->concat($restoredAfterExpiry)->concat($revoked)->filter(fn (array $l) => $l['amount_sen'] !== 0)->values();
    }

    /**
     * ADR-153 decision 9: what marketing vouchers cost their envelope this
     * month — charges less what came back — one row per posting, positive
     * as a cost. Information only: never in operating profit.
     */
    private function marketingVoucherLines(int $year, int $month): array
    {
        return BudgetEnvelopePosting::query()
            ->where('type', EnvelopePostingType::MarketingVoucher->value)
            ->whereDate('transaction_date', '>=', Carbon::create($year, $month, 1)->toDateString())
            ->whereDate('transaction_date', '<=', Carbon::create($year, $month, 1)->endOfMonth()->toDateString())
            ->orderBy('id')
            ->get(['id', 'description', 'amount_sen', 'voucher_id'])
            ->map(fn (BudgetEnvelopePosting $p) => AccountingLine::make($p->description, "voucher:{$p->voucher_id}", -$p->amount_sen))
            ->all();
    }

    /**
     * Decision 11 (Q26) — a partial supplier-balance correction recorded
     * this month, in MYR at the month-end rate, or from the pool's opening
     * at the pool's average when it was made (2026-10-25 addendum, Q6). A
     * voided transfer's adjustments are reversed by its void, so they are
     * skipped.
     */
    private function supplierManualAdjustments(Carbon $from, Carbon $toExclusive): int
    {
        $valuer = $this->costOfSales->valuer(self::klLastDay($toExclusive));
        SupplierLedgerEntry::query()
            ->where('type', SupplierLedgerEntryType::ManualAdjustment->value)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->whereIn('reference_id', SupplierTransfer::query()->whereNull('voided_at')->select('id'))
            ->get(['id', 'supplier_id', 'amount', 'created_at'])
            ->each(fn (SupplierLedgerEntry $row) => $valuer->add($row));

        return $valuer->sen();
    }

    /** The KL calendar date of the last day before an exclusive UTC bound. */
    private static function klLastDay(Carbon $toExclusive): string
    {
        return $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->subDay()->toDateString();
    }

    /**
     * 2026-09-30 addendum (Bucket C, decision 9) — "money you hold for
     * resellers, which isn't yours." The balance at the month end, from
     * the append-only wallet ledger (ADR-127 P1). It used to be today's
     * balance, which moved a closed month's figure with every later top-up
     * or order. For the current month it is today's balance.
     */
    private function resellerWalletBalance(Carbon $toExclusive): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::ResellerWallet->value)
            ->where('created_at', '<', $toExclusive)
            ->sum('amount');
    }

    /**
     * ADR-083 decision 8 — "Sales revenue (Σ selling_price delivered)",
     * plus settled partial orders net of compensation (ADR-094 decision
     * 41). One definition, shared with the Reports Bridge to Accounting
     * (ADR-104 2026-10-08 addendum R7).
     */
    private function salesRevenue(Carbon $from, Carbon $toExclusive): int
    {
        return $this->revenue->revenueSen($from, $toExclusive);
    }

    /**
     * ADR-127 decision 7: one source, the platform's `membership_fee` ledger
     * rows, which Reports and the Report Assistant already read. A waived
     * (RM0) fee record writes no ledger row, so the totals are equal.
     */
    private function membershipRevenue(Carbon $from, Carbon $toExclusive): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Platform->value)
            ->where('type', 'membership_fee')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->sum('amount');
    }

    /**
     * ADR-083 decision 7 — "Σ transaction_fee charged − Σ CHIP Fee
     * actual", per settled row in the month of its `settled_on` (ADR-022
     * 2026-12-10 addendum, decision 13; it was keyed on the batch's
     * `date_to`, which put a file's rows across a month end in the later
     * month), plus each settlement's accepted-or-not `adjustment_sen` by
     * its date (decision 7).
     * Both sides come from the transactions each settlement itself
     * reconciled (`chip_settled_transactions`, one row per CHIP transaction
     * by its unique `transaction_id`), never from the file's own totals:
     * consecutive exports share their boundary day, the shared transaction
     * belongs to the first upload only, and the later file's
     * `file_fee_sen` still includes it (ADR-110 2026-11-19 addendum; it
     * showed November 2026 at -RM14.81 for a real -RM0.03). An unmatched
     * transaction was never held in transit, so its whole net is a gain
     * (it used to count only its fee, as a loss, leaving its net as a gap).
     * Per gateway (ADR-022 2026-12-04 addendum, decision 24): every declared
     * gateway, plus any gateway a settled row carries, so the total never
     * drops a row.
     *
     * ADR-154 decision 15: a matched foreign row's gain splits in two in
     * the same query, so the two always add up to the one figure above.
     * Its MYR received less its MYR book is the conversion, the `fx` line
     * (MPERS 30.10, a realised exchange difference); its fee less the fee
     * the customer paid stays processing. An unmatched row, which the
     * books never held, is all processing: it has no book to convert from.
     *
     * @return array{processing: array<string, int>, fx: int}
     */
    private function settlementGainLoss(Carbon $from, Carbon $toExclusive): array
    {
        // ADR-022 2026-12-10 addendum, decision 13: each row in the month it settled (its `settled_on`, the bank
        // statement's date), so a file across a month end puts each row's difference where the row left
        // in-transit. Per row: what reached the bank (amount less the gateway's fee) less what the books held
        // in transit for it (our gross less the fee the customer paid). A matched row at its own gross is
        // `local_fee − fee`, as before; an unmatched row, which the books never held, is its whole net.
        $fromDay = $from->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
        $toDay = $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString();
        $fx = SettledTransaction::FX_DIFFERENCE_SQL;
        $rows = SettledTransaction::query()
            ->settledIn($from, $toExclusive)
            ->groupBy('gateway')
            ->selectRaw("gateway, SUM(amount_sen - fee_sen - COALESCE(local_gross_sen, 0) + COALESCE(local_fee_sen, 0) - {$fx}) as processing, SUM({$fx}) as fx")
            ->get()
            ->keyBy('gateway');

        // Decision 7: what a settlement paid beyond (or short of) its own gross less its fee (a waived fee, say),
        // in the month of its date.
        $adjustments = PaymentSettlement::query()
            ->where('date_to', '>=', $fromDay)
            ->where('date_to', '<', $toDay)
            ->where('adjustment_sen', '!=', 0)
            ->groupBy('gateway')
            ->selectRaw('gateway, SUM(adjustment_sen) as adjustment')
            ->pluck('adjustment', 'gateway');

        $keys = array_values(array_unique([...app(PaymentGatewayFactory::class)->keys(), ...$rows->keys()->all(), ...$adjustments->keys()->all()]));

        return [
            'processing' => array_combine($keys, array_map(fn (string $g) => (int) ($rows[$g]->processing ?? 0) + (int) ($adjustments[$g] ?? 0), $keys)),
            // ponytail: one FX line for all gateways; per-gateway keys when a second gateway charges abroad.
            'fx' => (int) $rows->sum(fn ($r) => (int) $r->fx),
        ];
    }

    /**
     * 2026-09-30 audit fix: used to be `SUM(amount_myr_sent) +
     * SUM(fee_myr)` — capital sent to the supplier bundled with our own
     * Wise/Airwallex fee for moving it. Now capital-only; the fee gets
     * its own line (`bankTransferFees()`) so a founder manually copying
     * these two lines into the external accounting SaaS each month adds
     * two genuinely distinct amounts, never double-counts the fee
     * portion by summing a line that already includes it plus a second
     * line for the same fee.
     */
    /**
     * Capital sent to suppliers, split by funding mode (ADR-127 PR E): a
     * prepaid supplier's is a top-up (an asset), a pay-after supplier's
     * (a penjoki, a manual supplier) settles what we owe it. Neither is
     * profit and loss. A pooled transfer's fee is part of the top-up, as
     * it is part of the stock's cost (ADR-134 decision 9); every other fee
     * is `bankTransferFees()`.
     */
    private function supplierTransfersSent(Carbon $from, Carbon $toExclusive, bool $payAfter): int
    {
        $transfers = $this->transfersIn($from, $toExclusive)
            ->whereHas('supplier', fn ($q) => $payAfter ? $q->whereNot(fn ($q) => $q->pooled()) : $q->pooled());

        return (int) (clone $transfers)->sum('amount_myr_sent') + ($payAfter ? 0 : (int) $this->pooledFee($transfers)->sum('fee_myr'));
    }

    /**
     * 2026-09-30 audit fix — split out of `supplierPrepaidTopup()`: our
     * own Wise/Airwallex fee for sending capital to a supplier, a real
     * bank-charge expense distinct from the capital movement itself. Since
     * ADR-134 decision 9, only a fee that is not in a pool's unit cost: a
     * pay-after supplier's, or one sent before the pool opened.
     */
    private function bankTransferFees(Carbon $from, Carbon $toExclusive): int
    {
        $all = $this->transfersIn($from, $toExclusive);

        return (int) (clone $all)->sum('fee_myr') - (int) $this->pooledFee($all->whereHas('supplier', fn ($q) => $q->pooled()))->sum('fee_myr');
    }

    private function transfersIn(Carbon $from, Carbon $toExclusive): Builder
    {
        return SupplierTransfer::query()
            ->whereNull('voided_at')
            ->where('transferred_on', '>=', $from->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString())
            ->where('transferred_on', '<', $toExclusive->copy()->setTimezone(MalaysiaTime::TIMEZONE)->toDateString());
    }

    /** The transfers whose fee `MovingAveragePool` puts in unit cost: from its opening on. */
    private function pooledFee(Builder $transfers): Builder
    {
        return (clone $transfers)->where('transferred_on', '>=', MovingAveragePool::OPENS_ON);
    }

    /**
     * ADR-086's "profit is ledger-sourced, never `Order.affiliate_profit`
     * directly" rule — same join shape as `ReportQuery::profitTotals()`.
     * Filed by `recognised_at`, with the revenue it is earned on (ADR-127).
     */
    private function affiliateCommissionExpense(Carbon $from, Carbon $toExclusive): int
    {
        return AccountingLine::sum($this->affiliateCommissionLines($from, $toExclusive));
    }

    /** One row per affiliate earnings credit recognised in the range. */
    private function affiliateCommissionLines(Carbon $from, Carbon $toExclusive): LazyCollection
    {
        return LedgerEntry::query()
            ->join('orders', function ($join) {
                $join->on('orders.id', '=', 'ledger_entries.reference_id')
                    ->where('ledger_entries.reference_type', '=', 'order');
            })
            ->where('ledger_entries.type', 'order_profit')
            ->where('ledger_entries.owner_type', 'affiliate')
            ->where('orders.is_test', false)
            ->whereRaw(LedgerEntry::orderProfitDateSql().' >= ?', [$from])
            ->whereRaw(LedgerEntry::orderProfitDateSql().' < ?', [$toExclusive])
            ->select(['ledger_entries.id', 'ledger_entries.owner_id', 'ledger_entries.amount', 'orders.order_number'])
            ->lazyById(1000, 'ledger_entries.id', 'id')
            ->map(fn ($e) => AccountingLine::make("Order {$e->order_number}, affiliate #{$e->owner_id}", "ledger_entry:{$e->id}", (int) $e->amount));
    }

    /**
     * ADR-083 2026-10-08 addendum — tier fees deducted from affiliates'
     * earnings (ADR-056). No cash moves, so neither the bank statement nor
     * any other line here shows them. Neutral on purpose: revenue vs
     * contra-commission is the external reviewer's call (PRD §16).
     */
    private function affiliateTierFees(Carbon $from, Carbon $toExclusive): int
    {
        return AccountingLine::sum($this->affiliateTierFeeLines($from, $toExclusive));
    }

    /** One row per tier fee charged in the range, as income (the ledger debit, negated). */
    private function affiliateTierFeeLines(Carbon $from, Carbon $toExclusive): array
    {
        return LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->where('type', 'affiliate_tier_fee')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->orderBy('id')->get(['id', 'owner_id', 'amount'])
            ->map(fn (LedgerEntry $e) => AccountingLine::make("Tier fee, affiliate #{$e->owner_id}", "ledger_entry:{$e->id}", -(int) $e->amount))
            ->all();
    }

    /**
     * Store credit issued for a failed or partial order (ADR-004 Path B):
     * the customer already paid, so this is a liability, not an expense.
     * Tied to an order, which a merge result never is, so a merge is not
     * counted as new credit.
     */
    private function failedOrderCreditIssued(Carbon $from, Carbon $toExclusive): int
    {
        return (int) Voucher::query()
            ->whereHas('sourceOrder', fn ($o) => $o->where('is_test', false))
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->sum('amount');
    }

    /**
     * ADR-004 2026-11-12 addendum: customer-cash vouchers paid out by bank
     * transfer this month. It settles the liability above with cash, so it
     * is never income, never breakage and never in operating profit.
     */
    private function failedOrderCreditRefunded(Carbon $from, Carbon $toExclusive): int
    {
        return (int) VoucherCashRefund::query()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->sum('amount_sen');
    }
}
