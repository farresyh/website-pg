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

    /** The country's name in a customer message. */
    public function label(): string
    {
        return match ($this) {
            self::MY => 'Malaysia',
            self::SG => 'Singapore',
            self::PH => 'the Philippines',
        };
    }

    /** The currency's symbol in front of an amount (`Money::format`). */
    public function symbol(): string
    {
        return match ($this) {
            self::MY => 'RM',
            self::SG => 'S$',
            self::PH => '₱',
        };
    }

    /** The region that sells in this currency; null for a currency no region sells in. */
    public static function fromCurrency(string $currency): ?self
    {
        foreach (self::cases() as $region) {
            if ($region->currency() === $currency) {
                return $region;
            }
        }

        return null;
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

    /**
     * ADR-154 2026-12-15 PR 5 addendum, point 7: the most a member's quota
     * debit may exceed what is left. A quota read into MYR rounds down and
     * converts back up to the step, so less than one step (0 in Malaysia).
     */
    public function quotaShortfallMinor(): int
    {
        return $this === self::MY ? 0 : $this->stepMinor() - 1;
    }

    /** The storefront's path prefix: '' for Malaysia at the root, '/sg' (decision 27). */
    public function path(): string
    {
        return $this === self::MY ? '' : '/'.strtolower($this->value);
    }

    /** ADR-154 2026-12-16 PR 7 addendum, point 7: what a region sells. */
    public function sells(RegionalProduct $product): bool
    {
        return $this === self::MY;
    }

    /**
     * ADR-140 2026-12-17 addendum, decision 2: the language of a game's content
     * here. Singapore and the Philippines share one English set (decision 3).
     */
    public function locale(): string
    {
        // Explicit per region (ADR-140 2026-12-17 addendum (2), decision 10):
        // a new region must choose its language, not inherit English.
        return match ($this) {
            self::MY => 'ms',
            self::SG, self::PH => 'en',
        };
    }

    /** @return list<string> every content locale, Malaysia's first. */
    public static function locales(): array
    {
        return array_values(array_unique(array_map(fn (self $region) => $region->locale(), self::cases())));
    }

    /** @return list<self> the regions that show this locale's content. */
    public static function forLocale(string $locale): array
    {
        return array_values(array_filter(self::cases(), fn (self $region) => $region->locale() === $locale));
    }

    /** @return list<self> the regions sold in another currency. */
    public static function foreign(): array
    {
        return array_values(array_filter(self::cases(), fn (self $region) => $region !== self::MY));
    }
}
