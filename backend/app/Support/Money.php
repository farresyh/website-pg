<?php

namespace App\Support;

use App\Services\Payment\Charge;
use App\Services\Region\Region;

/**
 * The backend's one money formatter (ADR-154 2026-12-14 4c addendum): every
 * amount a customer reads in a message, and the `display` the API sends
 * beside an amount, comes from here. `json()` is the API's money object,
 * `{minor, currency, display}`, so no frontend formats an amount itself.
 */
final class Money
{
    /**
     * "RM1,234.50", "S$3.36", "₱100.00"; a negative amount keeps its sign in
     * front. The symbol and the decimals are the currency's region's
     * (`Region`); a currency no region sells in shows its code.
     */
    public static function format(Charge $charge): string
    {
        $region = Region::fromCurrency($charge->currency);
        $decimals = self::decimals($charge->currency);

        return ($charge->minor < 0 ? '−' : '').($region?->symbol() ?? $charge->currency.' ').number_format(abs($charge->minor) / 10 ** $decimals, $decimals);
    }

    /** "3.36": the amount in major units, as a gateway or a tracking API takes it. */
    public static function decimal(Charge $charge): string
    {
        return number_format($charge->minor / 10 ** self::decimals($charge->currency), self::decimals($charge->currency), '.', '');
    }

    private static function decimals(string $currency): int
    {
        return Region::fromCurrency($currency)?->exponent() ?? 2;
    }

    /** @return array{minor: int, currency: string, display: string} */
    public static function json(Charge $charge): array
    {
        return ['minor' => $charge->minor, 'currency' => $charge->currency, 'display' => self::format($charge)];
    }
}
