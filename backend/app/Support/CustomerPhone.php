<?php

namespace App\Support;

/**
 * A customer's phone as stored on an order or voucher: `raw` exactly as
 * typed (it goes to suppliers and is never rewritten, ADR-116 decision 8)
 * and `msisdn`, read once from it in its country (`PhoneNumber::canonical()`),
 * which every comparison and send uses. Built only here, so the two are
 * never written apart.
 */
final readonly class CustomerPhone
{
    private function __construct(
        public string $raw,
        public ?string $msisdn,
    ) {}

    public static function typed(?string $raw, ?string $country): ?self
    {
        return $raw === null || trim($raw) === '' ? null : new self($raw, PhoneNumber::canonical($raw, $country));
    }

    public static function stored(?string $raw, ?string $msisdn): ?self
    {
        return $raw === null ? null : new self($raw, $msisdn);
    }
}
