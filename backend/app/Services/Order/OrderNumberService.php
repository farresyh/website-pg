<?php

namespace App\Services\Order;

use App\Models\Order;
use Illuminate\Support\Str;
use Random\Randomizer;

/**
 * The customer-facing order_number: generates it, and reads the ones people
 * type (ADR-136 2026-12-31 addendum, 1). It is distinct from
 * reference_number (our idempotency key sent to suppliers, ORD-8) and
 * supplier_ref (the supplier's own opaque order id). Assigned exactly
 * once at order creation; unlike reference_number, there is no
 * retry/reuse semantics for this value, so no resolve() method exists.
 *
 * Format: `PG-` + 12 uppercase characters (ADR-062 addendum). Shorter
 * than the previous ULID form at the founder's request — it lands on the
 * customer's bank/e-wallet statement. Characters that look alike (0/O,
 * 1/I/L) are left out of new numbers; older ones have them. Uniqueness is
 * not structural the way a ULID's is: 31^12 (~7.9e17) makes a collision negligible at this
 * platform's order volume, and `orders.order_number`'s UNIQUE constraint
 * is the hard backstop (a collision fails that one checkout, never
 * silently double-books).
 */
final class OrderNumberService
{
    /** An order number inside a text, in any case. */
    public const PATTERN = '/\bPG-[A-Z0-9]{6,}\b/i';

    private const PREFIX = 'PG-';

    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    /** What a person may have meant by a character that looks like another. */
    private const LOOK_ALIKE = ['0' => '0O', 'O' => '0O', '1' => '1IL', 'I' => '1IL', 'L' => '1IL'];

    /** Readings of one typed number that are looked up; one with more is taken as typed. */
    private const MAX_READINGS = 1000;

    public function generate(): string
    {
        return self::PREFIX.(new Randomizer)->getBytesFromString(self::ALPHABET, 12);
    }

    /**
     * The order numbers named in a text, each once, as the order it matches:
     * exactly, else the only order it could be when 0/O and 1/I/L are mixed
     * up. A number that matches none, or could be two, stays as typed.
     *
     * @return list<string>
     */
    public function named(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches);

        return array_values(array_unique(array_map(fn (string $typed) => $this->meant(Str::upper($typed)), $matches[0])));
    }

    private function meant(string $typed): string
    {
        $readings = [self::PREFIX];
        foreach (str_split(substr($typed, strlen(self::PREFIX))) as $char) {
            $options = str_split(self::LOOK_ALIKE[$char] ?? $char);
            if (count($readings) * count($options) > self::MAX_READINGS) {
                return $typed;
            }
            $readings = array_merge(...array_map(fn (string $option) => array_map(fn (string $r) => $r.$option, $readings), $options));
        }

        if ($readings === [$typed]) {
            return $typed;
        }

        // On the unique index, so at most MAX_READINGS key lookups.
        $orders = Order::query()->whereIn('order_number', $readings)->pluck('order_number');

        return $orders->count() === 1 && ! $orders->contains($typed) ? $orders->first() : $typed;
    }
}
