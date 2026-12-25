<?php

namespace App\Services\Report;

use App\Support\PeriodComparison;
use Carbon\CarbonImmutable;

/**
 * The one Compare block behind every Reports figure that has one.
 */
final class ReportComparison
{
    /**
     * The one Compare seam (R12–R14): `$fetch` re-runs the tab's own
     * breakdown over the previous range, `$changes` turns current vs
     * previous into `PeriodComparison` results. Null for an unbounded
     * ("All time") range, which has no previous period.
     *
     * @param  \Closure(CarbonImmutable, CarbonImmutable): array  $fetch
     * @param  \Closure(array): array  $changes
     */
    public static function compareWith(?CarbonImmutable $from, ?CarbonImmutable $toExclusive, bool $monthToDate, \Closure $fetch, \Closure $changes): ?array
    {
        if ($from === null || $toExclusive === null) {
            return null;
        }

        [$prevFrom, $prevTo] = PeriodComparison::previousRange($from, $toExclusive, $monthToDate);
        $previous = $fetch($prevFrom, $prevTo);

        return [
            'previous_range' => PeriodComparison::rangeLabel($prevFrom, $prevTo),
            'previous' => $previous,
            'changes' => $changes($previous),
        ];
    }

    public static function changes(array $current, array $previous, array $keys): array
    {
        return array_combine($keys, array_map(fn ($key) => PeriodComparison::change($current[$key], $previous[$key]), $keys));
    }
}
