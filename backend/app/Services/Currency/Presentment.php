<?php

namespace App\Services\Currency;

use App\Services\Region\Region;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * ADR-154 decision 10 and its 2026-12-13 quote addendum, decision 3: the only
 * conversion from MYR to a region's currency.
 *
 *   local = ceil_to_step(myr × local_per_myr × 1.01 × (1 + buffer))
 *
 * `local_per_myr` is HitPay's mid as it returns it (1 MYR = X local). HitPay
 * settles a charge at mid ÷ 1.01, so × 1.01 makes the MYR received equal the
 * MYR price; the buffer covers the 06:00 crossing and HitPay's rounding.
 * Exact decimal arithmetic: a float ceil can turn an exact step into the next.
 */
final class Presentment
{
    /** HitPay's FX markup: settlement = mid ÷ 1.01 (HitPay's email, 2026-12-13). */
    public const SETTLEMENT_DIVISOR = '1.01';

    public static function convert(int $myrSen, Region $region, string $localPerMyr, int $bufferBps): int
    {
        if ($region === Region::MY) {
            return $myrSen;
        }

        $step = $region->stepMinor();
        $steps = BigDecimal::of($myrSen)
            ->multipliedBy($localPerMyr)
            ->multipliedBy(self::SETTLEMENT_DIVISOR)
            ->multipliedBy(10_000 + $bufferBps)
            ->multipliedBy(BigDecimal::ten()->power($region->exponent()))
            ->dividedBy(100 * 10_000 * $step, 0, RoundingMode::Ceiling);

        return $steps->toInt() * $step;
    }

    /**
     * The inverse of convert(): the most MYR whose converted price fits in
     * `$localMinor`, rounded down (ADR-154 2026-12-15 PR 5 addendum, point 7:
     * a foreign member's quota read into MYR). `convert(inverse(q))` exceeds
     * `q` by less than one step, the most a quota debit may fall short.
     */
    public static function inverse(int $localMinor, Region $region, string $localPerMyr, int $bufferBps): int
    {
        if ($region === Region::MY) {
            return $localMinor;
        }

        return BigDecimal::of($localMinor)
            ->multipliedBy(100 * 10_000)
            ->dividedBy(
                BigDecimal::of($localPerMyr)
                    ->multipliedBy(self::SETTLEMENT_DIVISOR)
                    ->multipliedBy(10_000 + $bufferBps)
                    ->multipliedBy(BigDecimal::ten()->power($region->exponent())),
                0,
                RoundingMode::Floor,
            )
            ->toInt();
    }
}
