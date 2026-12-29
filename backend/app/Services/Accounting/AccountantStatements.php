<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Models\BudgetEnvelopePosting;
use App\Services\Voucher\AffiliateVoucherCost;
use Illuminate\Support\Collection;

/**
 * ADR-083 2026-12-09 addendum, decisions 4, 25, 27: the trial balance,
 * profit and loss and balance sheet, all drawn from the closes' journals,
 * so they cannot disagree with each other or with the close.
 *
 * Balance-sheet accounts carry from the first close (September 2026). Profit
 * and loss accounts and dividends count from the start of the financial
 * year; an earlier year's are folded into retained earnings, as the
 * accountant's year end would.
 */
final class AccountantStatements
{
    /**
     * Decision 17: the cash flow line each account's movement belongs to
     * (direct method). Every account but Bank has one; the statement is the
     * journal's non-cash lines, so it adds up to the change in cash by
     * construction. Investing has no account yet (no fixed assets).
     */
    public const CASH_FLOW = [
        'sales' => 'customers', 'kol_promo_discounts' => 'customers', 'marketing_voucher_incentives' => 'customers',
        'reseller_rebates' => 'customers', 'membership_revenue' => 'customers', 'breakage' => 'customers',
        'payments_in_transit' => 'customers', 'orders_paid_undelivered' => 'customers', 'customer_vouchers' => 'customers',
        'reseller_purchase_balance' => 'customers', 'reseller_rebates_payable' => 'customers', 'payment_processing' => 'customers',
        'foreign_exchange' => 'customers',
        'supplier_cost' => 'suppliers', 'supplier_balance_corrections' => 'suppliers', 'supplier_prepaid' => 'suppliers', 'supplier_payable' => 'suppliers',
        'affiliate_commission' => 'affiliates', 'affiliate_tier_fees' => 'affiliates', 'affiliate_earnings_payable' => 'affiliates', 'affiliate_withdrawals_unpaid' => 'affiliates',
        'advertising_kol' => 'marketing', 'advertising_pekanclip' => 'marketing', 'advertising_other' => 'marketing',
        'prepaid_kol_fees' => 'marketing', 'kol_fees_payable' => 'marketing', 'pekanclip_receivable' => 'marketing', 'pekanclip_fees_payable' => 'marketing',
        'bank_charges' => 'expenses', 'software' => 'expenses', 'professional_fees' => 'expenses', 'salary' => 'expenses', 'other_expenses' => 'expenses',
        'retained_earnings' => 'prior_period', 'reconciliation_difference' => 'unexplained',
        'share_capital' => 'share_capital', 'director_loan' => 'director_loans', 'distributions' => 'dividends',
    ];

    /** [section, label] per cash flow line, in the order printed. */
    public const CASH_FLOW_LINES = [
        'customers' => ['operating', 'Received from customers, net of payment processing'],
        'suppliers' => ['operating', 'Paid to suppliers'],
        'affiliates' => ['operating', 'Paid to affiliates'],
        'marketing' => ['operating', 'Paid for marketing (KOL, PekanClip, other advertising)'],
        'expenses' => ['operating', 'Paid for other expenses'],
        'prior_period' => ['operating', 'Prior-period adjustments'],
        'unexplained' => ['operating', 'Unexplained difference (see the bank reconciliation)'],
        'share_capital' => ['financing', 'Share capital received'],
        'director_loans' => ['financing', 'Director loans received, net of repayments'],
        'dividends' => ['financing', 'Dividends paid'],
    ];

    /** @var array<int, array<string, int>> close id => account => debit-positive month amount */
    private array $months = [];

    public function __construct(
        private readonly CloseJournal $journals,
        private readonly ChartOfAccounts $chart,
    ) {}

    /**
     * @return array{
     *   label: string, previous_label: ?string, year_start: string, retro: bool, warnings: list<string>,
     *   journal: list<array{code: string, account: string, ref: ?string, memo: string, debit_sen: int, credit_sen: int}>,
     *   trial_balance: list<array{code: string, account: string, type: string, debit_sen: int, credit_sen: int}>,
     *   profit_and_loss: array{sections: list<array{title: string, rows: list<array{code: string, account: string, month: int, previous: ?int, ytd: int}>, total: array{month: int, previous: ?int, ytd: int}}>, gross_profit: array{month: int, previous: ?int, ytd: int}, profit_before_tax: array{month: int, previous: ?int, ytd: int}},
     *   balance_sheet: array{sections: list<array{title: string, rows: list<array{code: string, account: string, now: int, previous: ?int}>, total: array{now: int, previous: ?int}}>, check: array{now: int, previous: ?int}}
     * }
     */
    public function for(AccountingPeriodClose $close): array
    {
        $closes = AccountingPeriodClose::query()->active()
            ->where('period_month', '<=', $close->period_month->toDateString())
            ->orderBy('period_month')->get();
        $previous = $closes->count() > 1 ? $closes[$closes->count() - 2] : null;
        $labels = collect($this->chart->accounts())->keyBy('key');
        $label = fn (string $key) => [$labels[$key]['code'] ?? $key, $labels[$key]['name'] ?? $key];

        $built = $this->journals->for($close);
        $warnings = [];
        foreach ($closes as $c) {
            if (($w = $this->journals->for($c)['warning']) !== null) {
                $warnings[] = $c->period_month->format('F Y').': '.$w;
            }
        }

        $journal = array_map(fn (array $r) => [
            'code' => $label($r['account'])[0], 'account' => $label($r['account'])[1],
            'ref' => $r['ref'], 'memo' => $r['memo'], 'debit_sen' => $r['debit_sen'], 'credit_sen' => $r['credit_sen'],
        ], $built['lines']);

        $balances = $this->balances($closes);
        $trial = [];
        foreach ($this->ordered(array_keys($balances), $labels) as $key) {
            if ($balances[$key] !== 0) {
                [$code, $name] = $label($key);
                $trial[] = ['code' => $code, 'account' => $name, 'type' => ChartOfAccounts::type($key), 'debit_sen' => max(0, $balances[$key]), 'credit_sen' => max(0, -$balances[$key])];
            }
        }

        return [
            'label' => $close->period_month->format('F Y'),
            'previous_label' => $previous?->period_month->format('F Y'),
            'year_start' => FinancialYear::startOf($close->period_month)->format('j F Y'),
            'retro' => $built['retro'],
            'warnings' => $warnings,
            'journal' => $journal,
            'trial_balance' => $trial,
            'profit_and_loss' => $this->profitAndLoss($close, $previous, $closes, $labels, $label),
            'balance_sheet' => $this->balanceSheet($closes, $previous, $labels, $label),
            'cash_flow' => $this->cashFlow($close, $previous, $closes),
            'bank_reconciliation' => $this->bankReconciliation($close, $previous, $closes),
        ];
    }

    /**
     * Every account's balance (debit positive) at the last of the closes: the
     * trial balance.
     *
     * @param  Collection<int, AccountingPeriodClose>  $closes  ordered, up to and including the one wanted
     * @return array<string, int>
     */
    private function balances(Collection $closes): array
    {
        $yearStart = FinancialYear::startOf($closes->last()->period_month)->toDateString();
        $out = [];
        foreach ($closes as $c) {
            $inYear = $c->period_month->toDateString() >= $yearStart;
            foreach ($this->month($c) as $key => $sen) {
                // An earlier year's profit and dividends are closed into retained earnings.
                $carried = ChartOfAccounts::isBalanceSheet($key) && $key !== 'distributions';
                $target = $carried || $inYear ? $key : 'retained_earnings';
                $out[$target] = ($out[$target] ?? 0) + $sen;
            }
        }

        return $out;
    }

    /** @return array<string, int> one close's journal, per account, debit positive */
    private function month(AccountingPeriodClose $close): array
    {
        if (! isset($this->months[$close->id])) {
            $sums = [];
            foreach ($this->journals->for($close)['lines'] as $r) {
                $sums[$r['account']] = ($sums[$r['account']] ?? 0) + $r['debit_sen'] - $r['credit_sen'];
            }
            $this->months[$close->id] = $sums;
        }

        return $this->months[$close->id];
    }

    /**
     * Decision 27: this month, last month and the year to date. Amounts are
     * credit positive, so income reads positive and an expense negative.
     *
     * @param  Collection<int, AccountingPeriodClose>  $closes
     */
    private function profitAndLoss(AccountingPeriodClose $close, ?AccountingPeriodClose $previous, Collection $closes, Collection $labels, callable $label): array
    {
        $yearStart = FinancialYear::startOf($close->period_month)->toDateString();
        $ytd = [];
        foreach ($closes->filter(fn (AccountingPeriodClose $c) => $c->period_month->toDateString() >= $yearStart) as $c) {
            foreach ($this->month($c) as $key => $sen) {
                $ytd[$key] = ($ytd[$key] ?? 0) + $sen;
            }
        }
        $month = $this->month($close);
        $before = $previous === null ? null : $this->month($previous);
        $keys = array_filter(array_unique([...array_keys($ytd), ...array_keys($before ?? [])]), fn (string $k) => ! ChartOfAccounts::isBalanceSheet($k));

        $sections = [];
        $totals = [];
        foreach ([ChartOfAccounts::INCOME => 'Income', ChartOfAccounts::COST_OF_SALES => 'Cost of sales', ChartOfAccounts::EXPENSE => 'Expenses'] as $type => $title) {
            $rows = [];
            foreach ($this->ordered($keys, $labels) as $key) {
                if (ChartOfAccounts::type($key) === $type) {
                    [$code, $name] = $label($key);
                    $rows[] = ['code' => $code, 'account' => $name, 'month' => -($month[$key] ?? 0), 'previous' => $before === null ? null : -($before[$key] ?? 0), 'ytd' => -($ytd[$key] ?? 0)];
                }
            }
            $totals[$type] = self::sumColumns($rows, ['month', 'previous', 'ytd'], $before !== null);
            $sections[] = ['title' => $title, 'rows' => $rows, 'total' => $totals[$type]];
        }

        $add = fn (array ...$t) => self::sumColumns($t, ['month', 'previous', 'ytd'], $before !== null);

        return [
            'sections' => $sections,
            'gross_profit' => $add($totals[ChartOfAccounts::INCOME], $totals[ChartOfAccounts::COST_OF_SALES]),
            'profit_before_tax' => $add(...array_values($totals)),
        ];
    }

    /**
     * At this month end and last month end. Assets debit positive; liabilities
     * and equity credit positive. Equity shows retained earnings brought
     * forward and this year's profit apart, as the accountant's would.
     *
     * @param  Collection<int, AccountingPeriodClose>  $closes
     */
    private function balanceSheet(Collection $closes, ?AccountingPeriodClose $previous, Collection $labels, callable $label): array
    {
        $now = $this->sheet($closes);
        $before = $previous === null ? null : $this->sheet($closes->slice(0, -1)->values());
        $keys = array_unique([...array_keys($now), ...array_keys($before ?? [])]);

        $sections = [];
        $totals = [];
        foreach ([ChartOfAccounts::ASSET => 'Assets', ChartOfAccounts::LIABILITY => 'Liabilities', ChartOfAccounts::EQUITY => 'Equity'] as $type => $title) {
            $sign = $type === ChartOfAccounts::ASSET ? 1 : -1;
            $rows = [];
            foreach ($this->ordered(array_filter($keys, fn (string $k) => ! str_starts_with($k, '~')), $labels) as $key) {
                if (ChartOfAccounts::type($key) === $type) {
                    [$code, $name] = $label($key);
                    $rows[] = ['code' => $code, 'account' => $name, 'now' => $sign * ($now[$key] ?? 0), 'previous' => $before === null ? null : $sign * ($before[$key] ?? 0)];
                }
            }
            if ($type === ChartOfAccounts::EQUITY) {
                $rows[] = ['code' => '', 'account' => 'Profit for the year to date', 'now' => -($now['~profit'] ?? 0), 'previous' => $before === null ? null : -($before['~profit'] ?? 0)];
            }
            $totals[$type] = self::sumColumns($rows, ['now', 'previous'], $before !== null);
            $sections[] = ['title' => $title, 'rows' => $rows, 'total' => $totals[$type]];
        }
        $check = fn (string $col) => $totals[ChartOfAccounts::ASSET][$col] - $totals[ChartOfAccounts::LIABILITY][$col] - $totals[ChartOfAccounts::EQUITY][$col];

        return [
            'sections' => $sections,
            // Assets − liabilities − equity: 0 by construction, printed so the reader can see it.
            'check' => ['now' => $check('now'), 'previous' => $before === null ? null : $check('previous')],
        ];
    }

    /**
     * The balance-sheet accounts at the last close, with the year's profit and
     * loss collapsed to one `~profit` line.
     *
     * @param  Collection<int, AccountingPeriodClose>  $closes
     * @return array<string, int> debit positive
     */
    private function sheet(Collection $closes): array
    {
        $out = [];
        foreach ($this->balances($closes) as $key => $sen) {
            $target = ChartOfAccounts::isBalanceSheet($key) ? $key : '~profit';
            $out[$target] = ($out[$target] ?? 0) + $sen;
        }

        return $out;
    }

    /**
     * Decision 17, direct method: each journal line but Bank, sign flipped (a
     * credit is cash in), summed by its cash flow line. An expense a director
     * paid personally moved no cash, so it is taken out of both its expense
     * line and the director loans and listed as a non-cash item (IAS 7.43);
     * a voucher an affiliate paid for is treated the same (ADR-158).
     * Marketing vouchers and tier fees taken from earnings net to nothing
     * within their own line, and are listed too.
     *
     * @param  Collection<int, AccountingPeriodClose>  $closes
     * @return array{lines: list<array{section: string, label: string, month: int, previous: ?int, ytd: int}>, sections: array<string, array{month: int, previous: ?int, ytd: int}>, change: array{month: int, previous: ?int, ytd: int}, cash_start: array{month: int, previous: ?int, ytd: int}, cash_end: array{month: int, previous: ?int, ytd: int}, non_cash: list<array{label: string, month: int}>}
     */
    private function cashFlow(AccountingPeriodClose $close, ?AccountingPeriodClose $previous, Collection $closes): array
    {
        $yearStart = FinancialYear::startOf($close->period_month)->toDateString();
        $inYear = $closes->filter(fn (AccountingPeriodClose $c) => $c->period_month->toDateString() >= $yearStart)->values();
        $month = $this->flows($close);
        $before = $previous === null ? null : $this->flows($previous);
        $ytd = [];
        foreach ($inYear as $c) {
            foreach ($this->flows($c) as $line => $sen) {
                $ytd[$line] = ($ytd[$line] ?? 0) + $sen;
            }
        }

        $lines = [];
        foreach (self::CASH_FLOW_LINES as $key => [$section, $label]) {
            $row = ['section' => $section, 'label' => $label, 'month' => $month[$key] ?? 0, 'previous' => $before === null ? null : ($before[$key] ?? 0), 'ytd' => $ytd[$key] ?? 0];
            if ($row['month'] !== 0 || $row['ytd'] !== 0 || ($row['previous'] ?? 0) !== 0 || in_array($key, ['customers', 'suppliers'], true)) {
                $lines[] = $row;
            }
        }
        $sum = fn (array $rows) => self::sumColumns($rows, ['month', 'previous', 'ytd'], $before !== null);
        $sections = [];
        foreach (['operating', 'investing', 'financing'] as $section) {
            $sections[$section] = $sum(array_values(array_filter($lines, fn (array $l) => $l['section'] === $section)));
        }
        $cash = fn (Collection $upTo) => array_sum(array_filter($upTo->isEmpty() ? [] : $this->balances($upTo), fn (string $k) => str_starts_with($k, 'bank.'), ARRAY_FILTER_USE_KEY));
        $index = $closes->search(fn (AccountingPeriodClose $c) => $c->id === $close->id);
        $firstOfYear = $closes->search(fn (AccountingPeriodClose $c) => $c->id === $inYear->first()->id);

        return [
            'lines' => $lines,
            'sections' => $sections,
            'change' => $sum($lines),
            'cash_start' => ['month' => $cash($closes->slice(0, $index)), 'previous' => $before === null ? null : $cash($closes->slice(0, $index - 1)), 'ytd' => $cash($closes->slice(0, $firstOfYear))],
            'cash_end' => ['month' => $cash($closes->slice(0, $index + 1)), 'previous' => $before === null ? null : $cash($closes->slice(0, $index)), 'ytd' => $cash($closes->slice(0, $index + 1))],
            'non_cash' => $this->nonCash($close),
        ];
    }

    /** @return array<string, int> one close's cash flow by line, cash in positive */
    private function flows(AccountingPeriodClose $close): array
    {
        $out = [];
        foreach ($this->month($close) as $key => $sen) {
            $base = ChartOfAccounts::base($key);
            if ($base !== 'bank') {
                $line = self::CASH_FLOW[$base];
                $out[$line] = ($out[$line] ?? 0) - $sen;
            }
        }
        foreach ($this->directorPaid($close) as $line => $sen) {
            $out[$line] = ($out[$line] ?? 0) + $sen;
            $out['director_loans'] = ($out['director_loans'] ?? 0) - $sen;
        }
        $vouchers = $this->affiliateVouchers($close);
        $out['affiliates'] = ($out['affiliates'] ?? 0) + $vouchers;
        $out['customers'] = ($out['customers'] ?? 0) - $vouchers;

        return $out;
    }

    /**
     * ADR-158 decision 29: vouchers affiliates paid for in the month, less
     * what came back. The claim moved from the affiliate to a customer; no
     * cash did. A closed month's ledger rows can't change.
     */
    private function affiliateVouchers(AccountingPeriodClose $close): int
    {
        [$from, $toExclusive] = MonthlyAccountingSummaryService::monthBounds($close->period_month->year, $close->period_month->month);

        return -(int) AffiliateVoucherCost::entries()->where('created_at', '>=', $from)->where('created_at', '<', $toExclusive)->sum('amount');
    }

    /**
     * Expenses directors paid personally in the month, by the cash flow line
     * their expense falls in. A closed month's postings can't change.
     *
     * @return array<string, int>
     */
    private function directorPaid(AccountingPeriodClose $close): array
    {
        $out = [];
        BudgetEnvelopePosting::query()
            ->where('type', EnvelopePostingType::DirectorPaidExpense->value)
            ->whereDate('transaction_date', '>=', $close->period_month->toDateString())
            ->whereDate('transaction_date', '<=', $close->period_month->copy()->endOfMonth()->toDateString())
            ->get(['expense_category', 'amount_sen', 'campaign_id', 'withdrawal_id'])
            ->each(function (BudgetEnvelopePosting $p) use (&$out) {
                $line = $p->campaign_id !== null || $p->withdrawal_id !== null ? 'marketing' : self::CASH_FLOW[CloseJournal::EXPENSE_CATEGORY_ACCOUNTS[$p->expense_category->value]];
                $out[$line] = ($out[$line] ?? 0) + (int) $p->amount_sen;
            });

        return $out;
    }

    /** @return list<array{label: string, month: int}> IAS 7.43: what moved no cash this month */
    private function nonCash(AccountingPeriodClose $close): array
    {
        $lines = $close->profit_lines;

        return array_values(array_filter([
            ['label' => 'Expenses paid personally by directors, added to their loans', 'month' => array_sum($this->directorPaid($close))],
            ['label' => 'Marketing vouchers issued to customers, net of balances returned', 'month' => (int) ($lines['marketing_vouchers_envelope_sen'] ?? 0)],
            ['label' => 'Vouchers affiliates paid for from their earnings, net of balances returned', 'month' => $this->affiliateVouchers($close)],
            ['label' => 'Affiliate tier fees taken from affiliate earnings', 'month' => (int) ($lines['affiliate_tier_fees_sen'] ?? 0)],
        ], fn (array $l) => $l['month'] !== 0));
    }

    /**
     * The bank balances typed at this close and the last, and the cash the
     * system expects (every claim less every non-cash asset): the difference
     * is the close's gap, explained by its note. The reconciliation
     * difference account carries the same amount with the sign turned
     * (decisions 28, 32, 33).
     *
     * @param  Collection<int, AccountingPeriodClose>  $closes
     * @return array{accounts: list<array{name: string, start: int, end: int}>, cash: int, assets: array<string, int>, claims: array<string, int>, expected: int, gap: int, gap_note: ?string, reconciliation_balance: int}
     */
    private function bankReconciliation(AccountingPeriodClose $close, ?AccountingPeriodClose $previous, Collection $closes): array
    {
        $start = collect($previous?->cash_balances ?? [])->keyBy('cash_account_id');
        $accounts = array_map(fn (array $b) => ['name' => $b['name'], 'start' => (int) ($start[$b['cash_account_id']]['balance_sen'] ?? 0), 'end' => (int) $b['balance_sen']], $close->cash_balances);
        $assets = array_map('intval', $close->equation['assets'] ?? []);
        $claims = array_map('intval', $close->equation['claims'] ?? []);
        $cash = array_sum(array_column($close->cash_balances, 'balance_sen'));

        return [
            'accounts' => $accounts,
            'cash' => $cash,
            'assets' => $assets,
            'claims' => $claims,
            'expected' => array_sum($claims) - array_sum($assets),
            'gap' => $close->gap_sen,
            'gap_note' => $close->gap_note,
            // Since the books began, not folded at a year end like the trial balance.
            'reconciliation_balance' => (int) $closes->sum(fn (AccountingPeriodClose $c) => $this->month($c)['reconciliation_difference'] ?? 0),
        ];
    }

    /**
     * Keys in the chart's order (by code, as the accountant reads it).
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function ordered(array $keys, Collection $labels): array
    {
        usort($keys, fn (string $a, string $b) => strnatcmp($labels[$a]['code'] ?? $a, $labels[$b]['code'] ?? $b));

        return $keys;
    }

    /**
     * @param  list<array<string, ?int>>  $rows
     * @param  list<string>  $columns
     * @return array<string, ?int>
     */
    private static function sumColumns(array $rows, array $columns, bool $hasPrevious): array
    {
        $out = [];
        foreach ($columns as $col) {
            $out[$col] = $col === 'previous' && ! $hasPrevious ? null : array_sum(array_map(fn (array $r) => (int) $r[$col], $rows));
        }

        return $out;
    }
}
