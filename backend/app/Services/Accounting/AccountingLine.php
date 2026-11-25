<?php

namespace App\Services\Accounting;

/**
 * ADR-083 2026-11-25 addendum, decision 3: one row behind an accounting
 * figure. A figure that has rows is computed as `sum()` of them, so the
 * month-end pack's listing and the figure can never disagree.
 *
 * @phpstan-type Line array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>}
 */
final class AccountingLine
{
    /** @return array{label: string, reference: ?string, amount_sen: int, detail: array<string, mixed>} */
    public static function make(string $label, ?string $reference, int $amountSen, array $detail = []): array
    {
        return ['label' => $label, 'reference' => $reference, 'amount_sen' => $amountSen, 'detail' => $detail];
    }

    /** @param  iterable<array{amount_sen: int}>  $lines */
    public static function sum(iterable $lines): int
    {
        $total = 0;
        foreach ($lines as $line) {
            $total += $line['amount_sen'];
        }

        return $total;
    }
}
