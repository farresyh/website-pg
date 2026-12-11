<?php

namespace App\Services\Pricing;

/**
 * How a gateway rounds its percentage cut to whole sen. Each gateway declares
 * its own (PaymentGatewayCredentials::feeRounding()), read from its real fees
 * on prod: CHIP half up, HitPay down, Curlec up (build-log 2026-12-11).
 */
enum FeeRounding
{
    case HalfUp;
    case Up;
    case Down;

    /** `$numerator / $denominator` (both non-negative) rounded to a whole sen, exactly: no float. */
    public function of(int $numerator, int $denominator): int
    {
        return match ($this) {
            self::HalfUp => intdiv(2 * $numerator + $denominator, 2 * $denominator),
            self::Up => intdiv($numerator + $denominator - 1, $denominator),
            self::Down => intdiv($numerator, $denominator),
        };
    }
}
