<?php

namespace App\Support;

use App\Services\Payment\Charge;

/**
 * The backend's one money formatter (ADR-154 2026-12-14 4c addendum): every
 * amount a customer reads in a message, and the `display` the API sends
 * beside an amount, comes from here. `json()` is the API's money object,
 * `{minor, currency, display}`, so no frontend formats an amount itself.
 */
final class Money
{
    private const SYMBOL = ['MYR' => 'RM', 'SGD' => 'S$', 'PHP' => '₱'];

    /** "RM1,234.50", "S$3.36", "₱100.00"; a negative amount keeps its sign in front. */
    public static function format(Charge $charge): string
    {
        $symbol = self::SYMBOL[$charge->currency] ?? $charge->currency.' ';

        return ($charge->minor < 0 ? '−' : '').$symbol.number_format(abs($charge->minor) / 100, 2);
    }

    /** @return array{minor: int, currency: string, display: string} */
    public static function json(Charge $charge): array
    {
        return ['minor' => $charge->minor, 'currency' => $charge->currency, 'display' => self::format($charge)];
    }
}
