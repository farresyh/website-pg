<?php

namespace App\Services\Region;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * ADR-154 2026-12-13 quote addendum, decision 4: a foreign region with no
 * valid quote is closed. Derived from the data, never written to a switch.
 * Rendered once, here, as a coded 503 (2026-12-16 PR 7 addendum, point 4).
 */
final class RegionClosedException extends RuntimeException
{
    public static function noQuote(Region $region): self
    {
        return new self("No valid {$region->currency()} quote: {$region->value} checkout is closed.");
    }

    /** ADR-154 2026-12-16 PR 7 addendum, point 4: a closed region answers, never a 500. */
    public function render(): JsonResponse
    {
        return response()->json([
            'code' => 'region_closed',
            'message' => 'Purchases here are temporarily unavailable. Please try again later.',
        ], 503);
    }
}
