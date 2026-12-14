<?php

namespace App\Services\Region;

use RuntimeException;

/**
 * ADR-154 2026-12-13 quote addendum, decision 4: a foreign region with no
 * valid quote is closed. Derived from the data, never written to a switch.
 */
final class RegionClosedException extends RuntimeException
{
    public static function noQuote(Region $region): self
    {
        return new self("No valid {$region->currency()} quote: {$region->value} checkout is closed.");
    }
}
