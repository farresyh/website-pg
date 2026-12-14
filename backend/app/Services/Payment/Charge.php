<?php

namespace App\Services\Payment;

/**
 * ADR-154 2026-12-14 addendum, decision 1 (4a): an amount of money on the
 * wire to or from a gateway, in its own currency's minor units. Every
 * "is this what we asked for?" check compares two of these with equals(),
 * so a currency is never compared by digits alone (S$9.65 is not RM9.65).
 */
final readonly class Charge
{
    public function __construct(
        public string $currency,
        public int $minor,
    ) {}

    public static function myr(int $sen): self
    {
        return new self('MYR', $sen);
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $other->currency === $this->currency && $other->minor === $this->minor;
    }

    /** For logs: `SGD 965`. */
    public function __toString(): string
    {
        return "{$this->currency} {$this->minor}";
    }
}
