<?php

namespace App\Services\Region;

/**
 * ADR-154 decision 6: a storefront region. Facts that never change live here,
 * not in a table; what the founder tunes is `region_settings` (Middleware).
 */
enum Region: string
{
    case MY = 'MY';
    case SG = 'SG';
    case PH = 'PH';

    public function currency(): string
    {
        return match ($this) {
            self::MY => 'MYR',
            self::SG => 'SGD',
            self::PH => 'PHP',
        };
    }

    /** Minor units per major unit's power of ten (IDR, if it comes, is 0). */
    public function exponent(): int
    {
        return 2;
    }

    /** The default country of a phone field in this region (ADR-154 decision 24). */
    public function phoneCountry(): string
    {
        return $this->value;
    }

    /** The selling price's rounding step in minor units: S$0.01, ₱1 (decision 8). */
    public function stepMinor(): int
    {
        return match ($this) {
            self::PH => 100,
            default => 1,
        };
    }

    /** @return list<self> the regions sold in another currency. */
    public static function foreign(): array
    {
        return [self::SG, self::PH];
    }
}
