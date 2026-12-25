<?php

namespace App\Services\Accounting\Register;

/**
 * One Transaction Register row. Every row carries every column, whatever its
 * source; a source names only the ones it fills.
 */
final class RegisterRow
{
    private const BLANK = [
        'date' => null, 'type' => null, 'reference' => null, 'description' => null,
        'supplier' => null, 'currency' => 'MYR',
        'gross_sen' => null, 'fee_sen' => null, 'cost_sen' => null, 'net_sen' => null,
        'amount_foreign' => null, 'status' => 'active', 'funding_source' => null,
    ];

    /**
     * @param  array{date: string, type: string, reference: string, description: string, ...<string, mixed>}  $row
     * @return array<string, mixed>
     */
    public static function of(array $row): array
    {
        return array_replace(self::BLANK, $row);
    }
}
