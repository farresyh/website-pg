<?php

namespace App\Services\Accounting\Register;

use App\Models\SupplierLedgerEntry;
use App\Models\SupplierTransfer;
use App\Services\Accounting\SupplierLedgerEntryType;
use App\Support\MalaysiaTime;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/** Transaction Register rows for suppliers: funding transfers, their corrections, and refunds. */
final class SupplierRows
{
    /** @return list<RegisterSource> */
    public function sources(): array
    {
        return [
            // ADR-083 2026-10-10 addendum, decision 15: dated by the KL day
            // the money left the bank, as a UTC instant like every other row.
            new RegisterSource('supplier_transfer', SupplierTransfer::query(), MalaysiaTime::dayStartSql('supplier_transfers.transferred_on'), self::transferRow(...)),
            new RegisterSource('supplier_adjustment', SupplierLedgerEntry::query()
                ->whereIn('type', [SupplierLedgerEntryType::ManualAdjustment->value, SupplierLedgerEntryType::VoidReversal->value])
                ->where('reference_type', 'supplier_transfer'), 'supplier_ledger_entries.created_at', self::adjustmentRow(...)),
            new RegisterSource('supplier_refund', SupplierLedgerEntry::query()->where('type', SupplierLedgerEntryType::Refund->value),
                'supplier_ledger_entries.created_at', self::refundRow(...)),
        ];
    }

    /**
     * ADR-083 2026-09-28 addendum: a voided transfer's own row **keeps
     * its original recorded figures** (`net_sen` computed exactly as
     * before, never zeroed/blanked) — only `status` changes to
     * `'voided'`. Real double-entry practice never rewrites a historical
     * entry in place; the actual cancellation is the `VOID_REVERSAL`
     * ledger entry, which shows up as its own row via
     * `adjustmentRow()` below, dated when the void happened.
     * Zeroing the original here would erase the fact that RM X was
     * once genuinely recorded as moving.
     *
     * @param  Collection<int, SupplierTransfer>  $transfers
     */
    private static function transferRow(Collection $transfers): Closure
    {
        $transfers->load('supplier');

        return fn (SupplierTransfer $transfer) => RegisterRow::of([
            'date' => Carbon::parse($transfer->transferred_on->toDateString(), MalaysiaTime::TIMEZONE)->utc()->toIso8601String(),
            'type' => 'supplier_transfer',
            'reference' => $transfer->reference_no ?? "Transfer #{$transfer->id}",
            'description' => 'Supplier top-up — '.($transfer->supplier?->name ?? 'unknown supplier'),
            'supplier' => $transfer->supplier?->name,
            'currency' => $transfer->currency,
            'fee_sen' => $transfer->fee_myr,
            'net_sen' => -($transfer->amount_myr_sent + $transfer->fee_myr),
            'amount_foreign' => $transfer->amount_foreign_received,
            'status' => $transfer->voided_at !== null ? 'voided' : 'active',
        ]);
    }

    /**
     * ADR-083 2026-09-28 addendum: every `MANUAL_ADJUSTMENT`/
     * `VOID_REVERSAL` ledger entry against a transfer becomes its own
     * register row, dated at the entry's **own** `created_at` — not the
     * original transfer's date. A correction made this month against a
     * three-month-old transfer belongs in this month's range, not
     * silently attributed to the original transfer's period. This is
     * the fix for decision 9's "nothing is ever lost" premise not
     * previously holding for the one row-type that actually gets
     * corrected after the fact.
     *
     * `net_sen` stays null — this is an FX-side ledger correction, never
     * a new RM outflow, so inventing an RM figure here would be wrong.
     *
     * @param  Collection<int, SupplierLedgerEntry>  $entries
     */
    private static function adjustmentRow(Collection $entries): Closure
    {
        $entries->load('supplier');

        return fn (SupplierLedgerEntry $entry) => RegisterRow::of([
            'date' => $entry->created_at->toIso8601String(),
            'type' => 'supplier_adjustment',
            'reference' => "Adjustment #{$entry->id} (Transfer #{$entry->reference_id})",
            'description' => ($entry->type === SupplierLedgerEntryType::VoidReversal->value ? 'Void reversal' : 'Manual adjustment').' — '.$entry->reason,
            'supplier' => $entry->supplier?->name,
            'currency' => $entry->currency,
            'amount_foreign' => (string) $entry->amount,
        ]);
    }

    /** @param  Collection<int, SupplierLedgerEntry>  $entries */
    private static function refundRow(Collection $entries): Closure
    {
        $entries->load('supplier');

        return fn (SupplierLedgerEntry $entry) => RegisterRow::of([
            'date' => $entry->created_at->toIso8601String(),
            'type' => 'supplier_refund',
            'reference' => "Ledger entry #{$entry->id}",
            'description' => 'Supplier refund — '.($entry->supplier?->name ?? 'unknown supplier').($entry->reason ? " ({$entry->reason})" : ''),
            'supplier' => $entry->supplier?->name,
            'currency' => $entry->currency,
            'amount_foreign' => $entry->amount,
        ]);
    }
}
