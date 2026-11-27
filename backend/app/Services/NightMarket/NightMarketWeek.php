<?php

namespace App\Services\NightMarket;

use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * ADR-141 decision 4: Night Market is open Friday 20:00 to Sunday 23:59
 * Malaysia time. A week is keyed by the Malaysia date of its Friday.
 */
final class NightMarketWeek
{
    /** The open window's week key (Y-m-d of its Friday), or null when Night Market is closed. */
    public static function openKey(CarbonInterface $at): ?string
    {
        $local = CarbonImmutable::instance($at)->setTimezone(MalaysiaTime::TIMEZONE);

        $friday = match ($local->dayOfWeek) {
            CarbonInterface::FRIDAY => $local->hour >= 20 ? $local->startOfDay() : null,
            CarbonInterface::SATURDAY => $local->subDay()->startOfDay(),
            CarbonInterface::SUNDAY => $local->subDays(2)->startOfDay(),
            default => null,
        };

        return $friday?->toDateString();
    }

    /** When Night Market next opens: Friday 20:00 Malaysia time (today's, if it is Friday before 20:00). */
    public static function opensAt(CarbonInterface $at): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(MalaysiaTime::TIMEZONE);
        $friday = $local->dayOfWeek === CarbonInterface::FRIDAY ? $local : $local->next(CarbonInterface::FRIDAY);

        $opens = $friday->setTime(20, 0);

        return $opens->greaterThan($local) ? $opens : $local->next(CarbonInterface::FRIDAY)->setTime(20, 0);
    }

    /** When the week's window closes: the first instant after Sunday 23:59:59, Malaysia time. */
    public static function closesAt(string $weekKey): CarbonImmutable
    {
        return CarbonImmutable::parse($weekKey, MalaysiaTime::TIMEZONE)->addDays(3)->startOfDay();
    }
}
