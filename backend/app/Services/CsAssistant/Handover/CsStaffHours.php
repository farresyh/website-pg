<?php

namespace App\Services\CsAssistant\Handover;

use App\Models\CsAssistantSettings;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * ADR-136 decision 23 and the 2026-12-26 addendum, decision 10: when support
 * staff are online, in Malaysia time. The window may cross midnight (11:00 to
 * 02:00), so a shift is found by its opening, never by the calendar day.
 */
final readonly class CsStaffHours
{
    public function __construct(private string $opens, private string $closes) {}

    public static function current(): self
    {
        $settings = CsAssistantSettings::current();

        return new self($settings->staff_opens_at, $settings->staff_closes_at);
    }

    /** When the shift that covers this moment opened, or null when staff are offline. */
    public function shiftStart(CarbonInterface $at): ?CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(MalaysiaTime::TIMEZONE);

        foreach ([$local, $local->subDay()] as $day) {
            $start = $day->setTimeFromTimeString($this->opens);
            $end = $day->setTimeFromTimeString($this->closes);
            $end = $end->lte($start) ? $end->addDay() : $end;

            if ($local->gte($start) && $local->lt($end)) {
                return $start;
            }
        }

        return null;
    }

    public function isOpen(CarbonInterface $at): bool
    {
        return $this->shiftStart($at) !== null;
    }

    /** "11 am to 2 am". */
    public function inEnglish(): string
    {
        $time = function (string $clock): string {
            $at = CarbonImmutable::createFromFormat('H:i', $clock);

            return $at->format($at->minute === 0 ? 'g a' : 'g:i a');
        };

        return "{$time($this->opens)} to {$time($this->closes)}";
    }

    /** "11 pagi", "2.30 petang": how the customer reads the opening time. */
    public function opensInWords(): string
    {
        return self::inWords($this->opens);
    }

    public function closesInWords(): string
    {
        return self::inWords($this->closes);
    }

    private static function inWords(string $clock): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $clock));
        $part = match (true) {
            $hour === 0 => 'tengah malam',
            $hour < 12 => 'pagi',
            $hour < 14 => 'tengah hari',
            $hour < 19 => 'petang',
            default => 'malam',
        };

        return ($hour % 12 ?: 12).($minute === 0 ? '' : sprintf('.%02d', $minute)).' '.$part;
    }
}
