<?php

namespace App\Services\Payment;

/**
 * The one place that knows a payment category's name for people and its
 * place in the checkout (ADR-022 2026-12-11 PayLater addendum, decision 10).
 * The catalog, the admin and every customer message read it; a new
 * category is one case here.
 */
enum PaymentCategory: string
{
    case Fpx = 'fpx';
    case DuitNowQr = 'duitnow_qr';
    // ADR-154: a country's national QR rail abroad (PayNow, QR Ph).
    case Qr = 'qr';
    case Ewallet = 'ewallet';
    case PayLater = 'paylater';
    case Card = 'card';

    public function label(): string
    {
        return match ($this) {
            self::Fpx => 'Online Banking (FPX)',
            self::DuitNowQr => 'DuitNow QR',
            self::Qr => 'QR Payment',
            self::Ewallet => 'e-Wallet',
            self::PayLater => 'PayLater',
            self::Card => 'Debit & Credit Card',
        };
    }

    /** A stored category's label; an unknown value reads as itself, never an error. */
    public static function labelFor(?string $category): string
    {
        return self::tryFrom((string) $category)?->label() ?? ucfirst(str_replace('_', ' ', (string) $category));
    }

    /** The same order as SQL, for a query that lists methods (`PaymentMethod::scopeOffered()`). */
    public static function orderSql(): string
    {
        $whens = implode(' ', array_map(fn (self $case, int $i) => "WHEN '{$case->value}' THEN {$i}", self::cases(), array_keys(self::cases())));

        return "CASE category {$whens} ELSE ".count(self::cases()).' END';
    }
}
