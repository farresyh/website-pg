<?php

namespace App\Services\Accounting;

use App\Models\PlatformSettings;
use Illuminate\Support\Carbon;

/**
 * ADR-083 2026-12-09 addendum, decisions 25 and 27: the financial years the
 * accountant's statements count "year to date" in. The books start in
 * September 2026; the first year ends on the date set on the Chart of
 * accounts tab (at most 18 months from incorporation, Companies Act 2016),
 * and each later year 12 months after the one before.
 */
final class FinancialYear
{
    public const INCORPORATED = '2026-09-23';

    /** @return list<string> every month end the first year may end on, Y-m-d */
    public static function firstYearEndChoices(): array
    {
        $latest = Carbon::parse(self::INCORPORATED)->addMonthsNoOverflow(18);
        $choices = [];
        for ($end = Carbon::parse(MonthCloseService::FIRST_PERIOD)->endOfMonth(); $end->lte($latest); $end = $end->addMonthNoOverflow()->endOfMonth()) {
            $choices[] = $end->toDateString();
        }

        return $choices;
    }

    /** The first day of the financial year the month (any day in it) falls in. */
    public static function startOf(Carbon $month, ?Carbon $firstYearEnd = null): Carbon
    {
        $end = ($firstYearEnd ?? PlatformSettings::current()->first_financial_year_end)->copy()->startOfMonth();
        $month = $month->copy()->startOfMonth();
        if ($month->lte($end)) {
            return Carbon::parse(MonthCloseService::FIRST_PERIOD);
        }
        while ($end->copy()->addMonthsNoOverflow(12)->lt($month)) {
            $end = $end->addMonthsNoOverflow(12);
        }

        return $end->addMonthNoOverflow();
    }
}
