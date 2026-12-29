<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriodClose;
use App\Services\Backup\BackupFailureAlerter;

/**
 * ADR-127 decision 3's alert, widened by ADR-083's 2026-12-29 second addendum,
 * decision 4. Nightly: recompute what each close stands on, store it, and
 * email when a figure moved since the last check (since the close itself, on
 * the first). A closed month should never move, so any alert is a bug to find.
 *
 * Every month: operating profit (the stored figure the close preview reads)
 * and net profit. The latest month: every asset and claim of its position.
 * Those are balances, so a row changed in an earlier month moves them too.
 *
 * It changes no figure of a close. Only operating profit's movement is
 * carried into the next one (`MonthCloseService::priorAdjustment()`).
 */
final class ClosedMonthCheck
{
    public function __construct(
        private readonly MonthlyAccountingSummaryService $summary,
        private readonly CashPositionService $position,
        private readonly BackupFailureAlerter $alerter,
    ) {}

    /** @return int how many closed months were checked */
    public function run(): int
    {
        // Not the whole row: a close also keeps every line behind its position, megabytes each.
        $closes = AccountingPeriodClose::query()->active()->orderBy('period_month')
            ->get(['id', 'period_month', 'operating_profit_sen', 'live_operating_profit_sen', 'live_figures', 'profit_lines', 'equation']);
        $latest = $closes->last();

        $figures = $this->summary->together(fn () => $closes->mapWithKeys(function (AccountingPeriodClose $c) use ($latest) {
            [$year, $month] = [$c->period_month->year, $c->period_month->month];
            $lines = $this->summary->forPeriod($year, $month);

            return [$c->id => [
                'operating' => $lines['operating_profit_sen'],
                'net' => MonthlyAccountingSummaryService::netProfit($lines),
                'position' => $c->is($latest) ? self::balances($this->position->asOf($year, $month)) : null,
            ]];
        }));

        $moved = [];
        foreach ($closes as $close) {
            $live = $figures[$close->id];
            $before = self::lastSeen($close);
            $stored = ['net_sen' => $live['net'], 'position' => $live['position'] ?? $before['position']];
            AccountingPeriodClose::query()->whereKey($close->id)->whereNull('voided_at')
                ->update(['live_operating_profit_sen' => $live['operating'], 'live_figures' => json_encode($stored), 'live_checked_at' => now()]);

            $label = $close->period_month->format('F Y');
            if ($live['operating'] !== $before['operating']) {
                $moved[] = self::line($label, 'operating profit', $before['operating'], $live['operating']).sprintf(' It is now RM%s from its close, and the next close carries that.', self::rm($live['operating'] - $close->operating_profit_sen));
            }
            // Said on its own only when operating profit does not explain it.
            if ($live['net'] - $before['net'] !== $live['operating'] - $before['operating']) {
                $moved[] = self::line($label, 'net profit', $before['net'], $live['net']);
            }
            foreach ($live['position'] ?? [] as $key => $sen) {
                if ($sen !== ($before['position'][$key] ?? 0)) {
                    $moved[] = self::line($label, MonthEndPackLabels::position($key).' at the month end', $before['position'][$key] ?? 0, $sen);
                }
            }
            foreach (array_diff_key($live['position'] === null ? [] : $before['position'], $live['position'] ?? []) as $key => $sen) {
                if ($sen !== 0) {
                    $moved[] = self::line($label, MonthEndPackLabels::position($key).' at the month end', $sen, 0);
                }
            }
        }

        if ($moved !== []) {
            $this->alerter->alert(
                'Closed month moved',
                implode("\n", $moved)."\nA closed month should not change (ADR-127 decision 3): find the write that landed in it. Nothing in the close was changed.",
                'Accounting',
            );
        }

        return $closes->count();
    }

    /**
     * What the last check saw; before the first, what the close froze. A
     * movement in operating profit already stored (and reported) moved the net
     * profit with it, so it is not reported again as a net profit change.
     *
     * @return array{operating: int, net: int, position: array<string, int>}
     */
    private static function lastSeen(AccountingPeriodClose $close): array
    {
        $operating = $close->live_operating_profit_sen ?? $close->operating_profit_sen;

        return [
            'operating' => $operating,
            'net' => $close->live_figures['net_sen'] ?? MonthlyAccountingSummaryService::netProfit($close->profit_lines) - $close->operating_profit_sen + $operating,
            'position' => $close->live_figures['position'] ?? self::balances($close->equation),
        ];
    }

    /** @return array<string, int> */
    private static function balances(array $position): array
    {
        return array_map(intval(...), ($position['assets'] ?? []) + ($position['claims'] ?? []));
    }

    private static function line(string $label, string $what, int $before, int $now): string
    {
        return "{$label}: {$what} moved from RM".self::rm($before).' to RM'.self::rm($now).'.';
    }

    private static function rm(int $sen): string
    {
        return number_format($sen / 100, 2);
    }
}
