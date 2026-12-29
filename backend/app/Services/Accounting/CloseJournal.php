<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelopePosting;
use App\Models\Campaign;
use App\Models\Withdrawal;
use App\Services\Campaign\CampaignFeeSchedule;
use App\Services\Ledger\LedgerOwnerType;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * ADR-083 2026-12-09 addendum, decisions 3–7, 28: one summary journal per
 * closed month, for the accountant. It only reads: the close's frozen
 * `profit_lines`, `equation`, `cash_balances` and `position_lines`, plus the
 * figures a closed month can no longer change (envelope postings and KOL
 * schedules refuse a closed month, `AccountingPeriod::assertOpen()`).
 *
 * A balance-sheet account posts its movement: its balance at this close
 * minus the sum of every earlier journal's lines for it (the books start at
 * zero in September 2026, decision 25). A profit-and-loss account posts the
 * month's figure. Whatever is left over goes to suspense on the balance sheet
 * (2026-12-29 second addendum), never to profit, and it must equal the change
 * in the close's gap; the close refuses otherwise (decision 28).
 *
 * A row: account (a `ChartOfAccounts` key), ref (which counterparty inside
 * the account, so its movement is tracked per supplier, campaign or
 * gateway), memo, debit_sen, credit_sen.
 */
final class CloseJournal
{
    private const DEBIT = 1;

    private const CREDIT = -1;

    /**
     * Decision 11: each `profit_lines` key posts to these accounts (a negative
     * figure flips the side), or is listed in INFORMATION_ONLY. Gross sales
     * are sales_revenue + promo_discounts, the discount posted as its contra.
     *
     * @var array<string, list<array{0: string, 1: int}>>
     */
    public const PROFIT_LINE_ACCOUNTS = [
        'sales_revenue_sen' => [['sales', self::CREDIT]],
        'promo_discounts_sen' => [['sales', self::CREDIT], ['kol_promo_discounts', self::DEBIT]],
        'membership_revenue_sen' => [['membership_revenue', self::CREDIT]],
        'cogs_sen' => [['supplier_cost', self::DEBIT]],
        'payment_processing_gain_loss_sen' => [['payment_processing', self::CREDIT]],
        'foreign_exchange_gain_loss_sen' => [['foreign_exchange', self::CREDIT]],
        'bank_transfer_fees_sen' => [['bank_charges', self::DEBIT]],
        'affiliate_commission_expense_sen' => [['affiliate_commission', self::DEBIT]],
        'affiliate_tier_fees_sen' => [['affiliate_tier_fees', self::CREDIT]],
        'voucher_breakage_sen' => [['breakage', self::CREDIT]],
        'supplier_manual_adjustments_sen' => [['supplier_balance_corrections', self::CREDIT]],
        'reseller_rebates_sen' => [['reseller_rebates', self::DEBIT]],
        'reseller_rebate_breakage_sen' => [['breakage', self::CREDIT]],
        // Decision 21: contra-revenue at issue, net of balances returned.
        'marketing_vouchers_envelope_sen' => [['marketing_voucher_incentives', self::DEBIT]],
        'kol_fees_accrued_sen' => [['advertising_kol', self::DEBIT]],
        'clip_fees_accrued_sen' => [['advertising_pekanclip', self::DEBIT]],
    ];

    /**
     * `profit_lines` keys posted by a rule of their own, not the table above:
     * the envelope expenses by category, and the KOL and PekanClip balances
     * split by sign per counterparty (decision 18).
     */
    public const PROFIT_LINES_POSTED_ELSEWHERE = [
        'envelope_manual_expenses_sen', 'kol_prepaid_balance_sen', 'clip_fees_payable_sen',
    ];

    /**
     * Decision 11: lines that only inform; their effect is already in a
     * balance movement or a total. Per-gateway processing lines
     * (`payment_processing_gain_loss_{gateway}_sen`) are matched by pattern.
     */
    public const INFORMATION_ONLY = [
        'gross_sales_sen', 'cogs_at_order_cost_sen', 'cogs_funding_difference_sen', 'cogs_fallback_order_count',
        'drawdowns_not_in_cogs_sen', 'supplier_prepaid_topup_sen', 'pay_after_supplier_payments_sen',
        'failed_order_credit_issued_sen', 'failed_order_credit_refunded_sen', 'reseller_wallet_balance_sen',
        'kol_fees_paid_sen', 'clip_fees_paid_sen', 'operating_profit_sen',
    ];

    /** Position claims => liability account. `envelopes_sen` is the equity side, rebuilt from its parts (decision 10). */
    public const CLAIM_ACCOUNTS = [
        'reseller_wallets_sen' => 'reseller_purchase_balance',
        'affiliate_earnings_sen' => 'affiliate_earnings_payable',
        'affiliate_withdrawals_unpaid_sen' => 'affiliate_withdrawals_unpaid',
        'vouchers_outstanding_sen' => 'customer_vouchers',
        'orders_undelivered_sen' => 'orders_paid_undelivered',
        'supplier_payable_sen' => 'supplier_payable',
        'reseller_rebates_payable_sen' => 'reseller_rebates_payable',
    ];

    /** Position assets: `supplier_prepaid_sen`, and every `{gateway}_unsettled_net_sen` (one account, a line per gateway). */
    public const ASSET_ACCOUNTS = ['supplier_prepaid_sen' => 'supplier_prepaid'];

    public const EXPENSE_CATEGORY_ACCOUNTS = [
        'advertising' => 'advertising_other',
        'software' => 'software',
        'professional_fees' => 'professional_fees',
        'salary' => 'salary',
        'other' => 'other_expenses',
    ];

    /** Decision 29: what each envelope posting type becomes in the journal. */
    public const POSTING_TYPES = [
        'funding' => 'director_loan / share_capital',
        'expense' => 'by expense category, or KOL / PekanClip',
        'director_paid_expense' => 'by expense category, and director_loan',
        'repayment' => 'director_loan',
        'distribution' => 'distributions',
        'marketing_voucher' => 'marketing_voucher_incentives',
        // Decision 10: allocations between envelopes, never journalled.
        'profit_allocation' => null,
        'transfer' => null,
    ];

    /** @var array<int, array{lines: list<array<string, mixed>>, retro: bool, warning: ?string}> */
    private array $built = [];

    public function __construct(
        private readonly MonthlyAccountingSummaryService $summary,
        private readonly BudgetEnvelopeService $envelopes,
        private readonly CampaignFeeSchedule $campaignFees,
    ) {}

    /**
     * Decision 5: inside the close's transaction, once the close row and its
     * allocation exist. Refuses the whole close when the journal's residual
     * is not the change in the gap (decision 28): no override.
     */
    public function freeze(AccountingPeriodClose $close): void
    {
        $lines = $this->checked($close);
        $close->update(['journal' => $lines]);
        $this->built[$close->id] = ['lines' => $lines, 'retro' => false, 'warning' => null];
    }

    /**
     * The lines `freeze()` stores, once both guards pass. Writes nothing.
     *
     * @return list<array{account: string, ref: ?string, memo: string, debit_sen: int, credit_sen: int}>
     */
    public function checked(AccountingPeriodClose $close): array
    {
        $built = $this->build($close);
        if ($built['mismatch_sen'] !== 0) {
            throw ValidationException::withMessages(['journal' => [sprintf(
                'The accountant\'s journal is out by RM%s against the cash equation. This is a system fault, not a figure to fix: tell the developer. Nothing was saved.',
                number_format(abs($built['mismatch_sen']) / 100, 2),
            )]]);
        }
        // ADR-083 2026-12-29 addendum, decision 4: the profit the accountant reads is the one the page shows.
        $journalNet = array_sum(array_map(fn (array $r) => ChartOfAccounts::isBalanceSheet($r['account']) ? 0 : $r['credit_sen'] - $r['debit_sen'], $built['lines']));
        $net = MonthlyAccountingSummaryService::netProfit($close->profit_lines);
        if ($journalNet !== $net) {
            throw ValidationException::withMessages(['journal' => [sprintf(
                'The accountant\'s journal and the Monthly Summary disagree on the month\'s profit by RM%s. This is a system fault, not a figure to fix: tell the developer. Nothing was saved.',
                number_format(abs($journalNet - $net) / 100, 2),
            )]]);
        }

        return $built['lines'];
    }

    /**
     * The journal of a close: frozen, or for a close made before the journal
     * existed, built on read and marked retro (decision 7).
     *
     * @return array{lines: list<array{account: string, ref: ?string, memo: string, debit_sen: int, credit_sen: int}>, retro: bool, warning: ?string}
     */
    public function for(AccountingPeriodClose $close): array
    {
        if (isset($this->built[$close->id])) {
            return $this->built[$close->id];
        }
        if ($close->journal !== null) {
            return $this->built[$close->id] = ['lines' => $close->journal, 'retro' => false, 'warning' => null];
        }
        $built = $this->build($close);

        return $this->built[$close->id] = [
            'lines' => $built['lines'],
            'retro' => true,
            'warning' => $built['mismatch_sen'] === 0 ? null : sprintf(
                'Built after the close: its unexplained difference is RM%s away from the change in the gap.',
                number_format(abs($built['mismatch_sen']) / 100, 2),
            ),
        ];
    }

    /** @return array{lines: list<array<string, mixed>>, mismatch_sen: int} */
    private function build(AccountingPeriodClose $close): array
    {
        $year = $close->period_month->year;
        $month = $close->period_month->month;
        $earlier = AccountingPeriodClose::query()->active()
            ->where('period_month', '<', $close->period_month->toDateString())
            ->orderBy('period_month')->get();

        $opening = [];
        foreach ($earlier as $previous) {
            foreach ($this->for($previous)['lines'] as $row) {
                // Suspense is posted below as the month's own movement, so it has no balance to subtract here.
                if (ChartOfAccounts::isBalanceSheet($row['account']) && $row['account'] !== ChartOfAccounts::SUSPENSE) {
                    $key = $row['account'].'|'.$row['ref'];
                    $opening[$key] = ['account' => $row['account'], 'ref' => $row['ref'], 'memo' => $row['memo'], 'sen' => ($opening[$key]['sen'] ?? 0) + $row['debit_sen'] - $row['credit_sen']];
                }
            }
        }

        $rows = [];
        $closing = $this->balances($close);
        foreach ($closing + $opening as $key => $balance) {
            $movement = ($closing[$key]['sen'] ?? 0) - ($opening[$key]['sen'] ?? 0);
            $rows[] = self::row($balance['account'], $balance['ref'], $closing[$key]['memo'] ?? $balance['memo'], $movement);
        }
        foreach ($this->profitAndLoss($close, $year, $month) as [$account, $memo, $sen]) {
            $rows[] = self::row($account, null, $memo, $sen);
        }
        // Decision 24: an earlier closed month's profit that moved since its close.
        $rows[] = self::row('retained_earnings', null, 'Prior-period adjustment', -$close->prior_adjustment_sen);

        $rows = array_values(array_filter($rows));
        $residual = array_sum(array_map(fn (array $r) => $r['debit_sen'] - $r['credit_sen'], $rows));
        $gapChange = $close->gap_sen - (int) ($earlier->last()?->gap_sen ?? 0);
        $rows = array_values(array_filter([...$rows, self::row(ChartOfAccounts::SUSPENSE, null, 'Change in the unexplained difference', -$residual)]));

        return ['lines' => $rows, 'mismatch_sen' => $residual - $gapChange];
    }

    /**
     * Every balance-sheet account's balance at the close, debit positive.
     *
     * @return array<string, array{account: string, ref: ?string, memo: string, sen: int}>
     */
    private function balances(AccountingPeriodClose $close): array
    {
        $year = $close->period_month->year;
        $month = $close->period_month->month;
        $period = sprintf('%04d-%02d', $year, $month);
        [, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($year, $month);
        $lastDay = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $out = [];
        $add = function (string $account, ?string $ref, string $memo, int $sen) use (&$out) {
            $key = $account.'|'.$ref;
            $out[$key] = ['account' => $account, 'ref' => $ref, 'memo' => $memo, 'sen' => ($out[$key]['sen'] ?? 0) + $sen];
        };

        foreach ($close->cash_balances as $b) {
            $add("bank.{$b['cash_account_id']}", null, $b['name'], (int) $b['balance_sen']);
        }

        foreach ($close->equation['assets'] ?? [] as $key => $sen) {
            if (preg_match('/^(.+)_unsettled_net_sen$/', $key, $m)) {
                $add('payments_in_transit', "gateway:{$m[1]}", MonthEndPackLabels::gatewayName($m[1]).' paid, not settled', (int) $sen);
            } else {
                $this->positionRows($close, $key, fn (?string $ref, string $memo, int $sen) => $add(self::ASSET_ACCOUNTS[$key], $ref, $memo, $sen));
            }
        }
        foreach ($close->equation['claims'] ?? [] as $key => $sen) {
            if ($key !== 'envelopes_sen') {
                $this->positionRows($close, $key, fn (?string $ref, string $memo, int $sen) => $add(self::CLAIM_ACCOUNTS[$key], $ref, $memo, -$sen));
            }
        }

        // Decision 18: split by sign per campaign, never netted across KOLs.
        foreach (Campaign::query()->with('fees')->orderBy('id')->get() as $campaign) {
            $sen = $this->campaignFees->balanceSen($campaign, $period);
            $add($sen > 0 ? 'prepaid_kol_fees' : 'kol_fees_payable', "campaign:{$campaign->id}", $campaign->name, $sen);
        }
        foreach ($this->clipperBalances($toExclusive) as $ref => [$memo, $owed]) {
            $add($owed < 0 ? 'pekanclip_receivable' : 'pekanclip_fees_payable', $ref, $memo, -$owed);
        }

        $directors = PaidFrom::directors();
        foreach ($this->envelopes->directorAccounts($year, $month) as $i => $account) {
            $add("director_loan.{$directors[$i]->value}", null, $account['director'], -$account['closing_sen']);
        }

        $postings = fn (EnvelopePostingType $type) => BudgetEnvelopePosting::query()->where('type', $type->value)->whereDate('transaction_date', '<=', $lastDay);
        $add('share_capital', null, 'Share capital', -(int) $postings(EnvelopePostingType::Funding)->where('fund_type', FundType::ShareCapital->value)->sum('amount_sen'));
        $add('distributions', null, 'Dividends', (int) $postings(EnvelopePostingType::Distribution)->sum('amount_sen'));

        return $out;
    }

    /**
     * One position figure's rows (per supplier), from the close's frozen
     * `position_lines`; a close made before those were stored gives its total.
     *
     * @param  callable(?string, string, int): void  $add
     */
    private function positionRows(AccountingPeriodClose $close, string $key, callable $add): void
    {
        $lines = $close->position_lines[$key] ?? null;
        $total = (int) ($close->equation['assets'][$key] ?? $close->equation['claims'][$key]);
        if (! in_array($key, ['supplier_prepaid_sen', 'supplier_payable_sen'], true) || $lines === null) {
            $add(null, ChartOfAccounts::ACCOUNTS[self::ASSET_ACCOUNTS[$key] ?? self::CLAIM_ACCOUNTS[$key]][2], $total);

            return;
        }
        foreach ($lines as $line) {
            $add($line['reference'], $line['label'], (int) $line['amount_sen']);
        }
    }

    /**
     * Decision 18: what each clipper is owed at the instant (negative: owes
     * the company after a clawback), their ledger balance plus their payouts
     * approved but unpaid.
     *
     * @return array<string, array{0: string, 1: int}> "clipper:{id}" => [name, owed]
     */
    private function clipperBalances(Carbon $toExclusive): array
    {
        $position = app(CashPositionService::class);
        $out = [];
        foreach ($position->ledgerLines(LedgerOwnerType::Clipper, $toExclusive) as $line) {
            $out[$line['reference']] = [$line['label'], $line['amount_sen']];
        }
        $unpaid = $position->withdrawalsApprovedNotPaid($toExclusive, LedgerOwnerType::Clipper);
        $owners = Withdrawal::query()->whereIn('id', array_map(fn (array $l) => (int) substr($l['reference'], strlen('withdrawal:')), $unpaid))->pluck('owner_id', 'id');
        foreach ($unpaid as $line) {
            $ref = LedgerOwnerType::Clipper->value.':'.$owners[(int) substr($line['reference'], strlen('withdrawal:'))];
            $out[$ref] = [$out[$ref][0] ?? $line['label'], ($out[$ref][1] ?? 0) + $line['amount_sen']];
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string, 2: int}> [account, memo, debit-positive sen] */
    private function profitAndLoss(AccountingPeriodClose $close, int $year, int $month): array
    {
        $lines = $close->profit_lines;
        $out = [];
        foreach (self::PROFIT_LINE_ACCOUNTS as $key => $postings) {
            foreach ($postings as [$account, $side]) {
                $out[] = [$account, ChartOfAccounts::ACCOUNTS[$account][2], $side * (int) ($lines[$key] ?? 0)];
            }
        }
        foreach ($this->summary->envelopeExpensesByCategory($year, $month) as $category => $sen) {
            $out[] = [self::EXPENSE_CATEGORY_ACCOUNTS[$category], ExpenseCategory::from($category)->label(), $sen];
        }

        // One row per account: sales gets the net figure and the discount in one line.
        $merged = [];
        foreach ($out as [$account, $memo, $sen]) {
            $merged[$account] = [$account, $merged[$account][1] ?? $memo, ($merged[$account][2] ?? 0) + $sen];
        }

        return array_values($merged);
    }

    /** @return ?array{account: string, ref: ?string, memo: string, debit_sen: int, credit_sen: int} */
    private static function row(string $account, ?string $ref, string $memo, int $debitPositive): ?array
    {
        ChartOfAccounts::base($account);

        return $debitPositive === 0 ? null : [
            'account' => $account, 'ref' => $ref, 'memo' => $memo,
            'debit_sen' => max(0, $debitPositive), 'credit_sen' => max(0, -$debitPositive),
        ];
    }
}
