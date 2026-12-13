<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * ADR-116 decision 8 and its 2026-12-13 addendum (ADR-154 decision 24): the
 * one reader of a phone number. Its result is the canonical MSISDN (E.164
 * digits, no `+`), which is what is stored beside a raw number and compared.
 *
 * A customer-typed number is read once, when it is written, in the country
 * the customer chose (`canonical()`). A typed `+` (or the country's own
 * international prefix, `00` in Malaysia) always wins over that country;
 * otherwise the chosen country decides, and nothing is guessed. Only an
 * impossible length for the country is refused (libphonenumber's
 * `isPossibleNumber`), never an unknown prefix, so a new number range is
 * never turned away.
 */
final class PhoneNumber
{
    /** A request that names no country: every caller before the selector, and the storefront today. */
    public const DEFAULT_COUNTRY = 'MY';

    public static function canonical(?string $phone, ?string $country = null): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();
        $country = strtoupper($country ?? self::DEFAULT_COUNTRY);
        if ($country !== 'ZZ' && ! in_array($country, $util->getSupportedRegions(), true)) {
            return null;
        }

        try {
            $number = $util->parse($phone, $country);
        } catch (NumberParseException) {
            return null;
        }

        return $util->isPossibleNumber($number) ? ltrim($util->format($number, PhoneNumberFormat::E164), '+') : null;
    }

    /** Digits that already carry their country code: a WhatsApp id, a stored MSISDN. */
    public static function international(?string $digits): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $digits) ?? '';

        return $digits === '' ? null : self::canonical('+'.$digits, 'ZZ');
    }

    /** @return list<string> ISO 3166-1 alpha-2 codes a phone's country may be. */
    public static function countries(): array
    {
        return PhoneNumberUtil::getInstance()->getSupportedRegions();
    }
}
