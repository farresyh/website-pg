<?php

namespace App\Services\Region;

use App\Services\Payment\Charge;
use App\Support\Money;
use App\Support\StorefrontRegion;

/**
 * ADR-154 2026-12-16 PR 7b addendum, points 15–16: the amounts the
 * storefront's copy uses that are not prices. Each is MYR, converted into the
 * region through `Presentment` (PHP is worth less than MYR, SGD more, so
 * "100 of any currency" would mean different things). Null while the region
 * is closed: the copy then shows no amount.
 */
final class RegionDisplay
{
    /** "Rule of 100": from this standard price the savings badge shows the amount, not the percent. */
    public const SAVINGS_BADGE_FROM_SEN = 10_000;

    /** The membership calculator's spend picks, and the one it starts on. */
    public const SPEND_PICKS_SEN = [10_000, 30_000, 60_000];

    public const SPEND_DEFAULT_SEN = 30_000;

    /** @return array{savings_badge_from_money: array<string, mixed>, spend_picks_money: list<array<string, mixed>>, spend_default_money: array<string, mixed>}|null */
    public static function of(StorefrontRegion $region): ?array
    {
        if (! $region->isOpen()) {
            return null;
        }

        $price = $region->price();
        $pick = fn (int $sen) => Money::json(new Charge($price->currency(), self::readable($price->convert($sen), $region->region())));

        return [
            // Never shown, only compared: converted exactly.
            'savings_badge_from_money' => $price->money(self::SAVINGS_BADGE_FROM_SEN),
            'spend_picks_money' => array_map($pick, self::SPEND_PICKS_SEN),
            'spend_default_money' => $pick(self::SPEND_DEFAULT_SEN),
        ];
    }

    /**
     * An illustration's amount rounded to a step a customer reads at a glance:
     * half its order of magnitude, never below one major unit (S$31.07 → S$30,
     * ₱4,604 → ₱4,500). Malaysia's round picks come back unchanged.
     */
    public static function readable(int $minor, Region $region): int
    {
        $unit = 10 ** $region->exponent();
        $major = $minor / $unit;
        if ($major < 1) {
            return $minor;
        }

        $step = max(1, 10 ** (int) floor(log10($major)) / 2);

        return (int) (round($major / $step) * $step * $unit);
    }
}
