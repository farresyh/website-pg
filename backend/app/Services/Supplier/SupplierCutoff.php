<?php

namespace App\Services\Supplier;

use App\Support\WibTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * ADR-147 decision 1: a supplier product's daily cutoff, `[start, end)` in
 * minutes of the day in WIB, wrapping midnight when start > end. The one
 * parser of Digiflazz's `start_cut_off` / `end_cut_off`, which arrive
 * unpadded ("0:15", "23:0", "5:0"). Start equal to end, or a missing or
 * unparseable value, is no cutoff (the founder: the seller sells 24 hours).
 */
final class SupplierCutoff
{
    private const DAY = 1440;

    private function __construct(public readonly int $startMin, public readonly int $endMin) {}

    public static function fromRaw(?string $start, ?string $end): ?self
    {
        return self::fromMinutes(self::minutes($start), self::minutes($end));
    }

    public static function fromMinutes(?int $start, ?int $end): ?self
    {
        if ($start === null || $end === null || $start === $end) {
            return null;
        }

        return new self($start, $end);
    }

    /** Inside the window at $at, the window opening $bufferMin earlier. */
    /** "23:00–00:30 WIB", for an admin screen. */
    public function label(): string
    {
        $hhmm = fn (int $min) => sprintf('%02d:%02d', intdiv($min, 60), $min % 60);

        return $hhmm($this->startMin).'–'.$hhmm($this->endMin).' WIB';
    }

    public function contains(CarbonInterface $at, int $bufferMin = 0): bool
    {
        $now = self::minuteOfDay($at);
        $start = (($this->startMin - $bufferMin) % self::DAY + self::DAY) % self::DAY;

        return $start <= $this->endMin
            ? $now >= $start && $now < $this->endMin
            : $now >= $start || $now < $this->endMin;
    }

    /** The next end of the window after $at, as an absolute instant. */
    public function endsAfter(CarbonInterface $at): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(WibTime::TIMEZONE);
        $end = $local->startOfDay()->addMinutes($this->endMin);

        return ($end->lessThanOrEqualTo($local) ? $end->addDay() : $end)->utc();
    }

    private static function minuteOfDay(CarbonInterface $at): int
    {
        $local = CarbonImmutable::instance($at)->setTimezone(WibTime::TIMEZONE);

        return $local->hour * 60 + $local->minute;
    }

    private static function minutes(?string $value): ?int
    {
        if ($value === null || ! preg_match('/^\s*(\d{1,2}):(\d{1,2})\s*$/', $value, $m)) {
            return null;
        }

        [$hour, $minute] = [(int) $m[1], (int) $m[2]];

        return $hour < 24 && $minute < 60 ? $hour * 60 + $minute : null;
    }
}
