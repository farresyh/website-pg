<?php

namespace App\Services\Accounting;

use App\Support\Csv;
use App\Support\MalaysiaTime;
use Illuminate\Support\Carbon;

/**
 * The Transaction Register as CSV: the admin download and the month-end
 * pack write it here, so there is one format (ADR-083 2026-11-25 addendum,
 * decision 10). Dates are Kuala Lumpur time, as the bank and CHIP print
 * them. An order row shows what was charged after voucher and promo, and
 * its gateway transaction id, so the accountant can join it to that
 * gateway's report (ADR-022 2026-12-04 addendum, decision 24). The footer is one subtotal per row type, excluding voided rows;
 * a single total across types added profit, cash and liabilities together.
 */
final class TransactionRegisterCsv
{
    private const MONEY_COLUMNS = ['gross_sen', 'voucher_applied_sen', 'promo_sen', 'charged_sen', 'fee_sen', 'cost_sen', 'net_sen'];

    /**
     * Written row by row, so a year is no larger in memory than a day.
     *
     * @param  resource  $handle
     * @param  iterable<array<string, mixed>>  $rows  TransactionRegisterService::rows()
     */
    public static function write($handle, iterable $rows): void
    {
        Csv::put($handle, ['Date (Kuala Lumpur)', 'Type', 'Reference', 'Description', 'Supplier', 'Currency', 'Gross (RM)', 'Voucher applied (RM)', 'Promo (RM)', 'Charged (RM)', 'Fee (RM)', 'Cost at delivery rate (RM)', 'Net (RM)', 'Amount (foreign)', 'Status', 'Funding source', 'Gateway transaction']);

        /** @var array<string, array<string, ?int>> $subtotals  type => money column => sen, null while no row had a figure */
        $subtotals = [];
        foreach ($rows as $row) {
            Csv::put($handle, [
                Carbon::parse($row['date'])->setTimezone(MalaysiaTime::TIMEZONE)->format('Y-m-d H:i'),
                $row['type'],
                // 2026-09-30 audit fix: a CSV can't strike a row through, so a voided reference says so itself.
                $row['status'] === 'voided' ? '[VOIDED] '.$row['reference'] : $row['reference'],
                $row['description'],
                $row['supplier'] ?? '',
                $row['currency'],
                ...array_map(fn (string $key) => Csv::rm($row[$key] ?? null), self::MONEY_COLUMNS),
                $row['amount_foreign'] ?? '',
                $row['status'],
                $row['funding_source'] ?? '',
                $row['gateway_transaction_id'] ?? '',
            ]);

            if ($row['status'] === 'voided') {
                continue;
            }
            $subtotals[$row['type']] ??= array_fill_keys(self::MONEY_COLUMNS, null);
            foreach (self::MONEY_COLUMNS as $key) {
                if (($row[$key] ?? null) !== null) {
                    $subtotals[$row['type']][$key] += (int) $row[$key];
                }
            }
        }

        ksort($subtotals);
        foreach ($subtotals as $type => $sums) {
            Csv::put($handle, ['', $type, 'SUBTOTAL', "Subtotal {$type} (excluding voided rows)", '', '', ...array_map(Csv::rm(...), array_values($sums)), '', '', '', '']);
        }
    }
}
