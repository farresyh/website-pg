<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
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
