<?php

namespace App\Models;

use App\Services\Accounting\MovingAveragePool;
use App\Services\Accounting\PaidFrom;
use App\Services\Accounting\SupplierLedgerEntryType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-083 decision 2: one capital transfer of company funds into a
 * supplier's prepaid account. Not append-only itself (unlike
 * `SupplierLedgerEntry`) — the linked `TOPUP` ledger entry snapshots its
 * own `amount`/`currency` at creation time, so a later correction here
 * (e.g. fixing a typo'd reference number) can't retroactively corrupt the
 * ledger. `SupplierFundingService` is the intended sole writer.
 */
class SupplierTransfer extends Model
{
    protected $fillable = [
        'supplier_id',
        'transferred_on',
        'source_channel',
        'paid_by',
        'amount_myr_sent',
        'fee_myr',
        'currency',
        'amount_foreign_received',
        'supplier_fee',
        'effective_rate',
        'receipt_path',
        'reference_no',
        'idempotency_key',
        'duplicate_reason',
        'voided_at',
        'void_reason',
        'created_by',
    ];

    protected $casts = [
        'amount_myr_sent' => 'integer',
        'fee_myr' => 'integer',
        'amount_foreign_received' => 'decimal:4',
        'supplier_fee' => 'decimal:4',
        'effective_rate' => 'decimal:8',
        'transferred_on' => 'date:Y-m-d',
        'voided_at' => 'datetime',
        'paid_by' => PaidFrom::class,
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'created_by');
    }

    /**
     * ADR-083 2026-09-15 addendum: every `MANUAL_ADJUSTMENT` entry that
     * corrects this transfer — `reference_type`/`reference_id` is the
     * same loosely-typed pair every other ledger table uses (not a real
     * polymorphic relation), so this is a plain `hasMany` with the type
     * pinned as an extra constraint rather than Eloquent's own
     * `morphMany`.
     */
    public function adjustments(): HasMany
    {
        return $this->hasMany(SupplierLedgerEntry::class, 'reference_id')
            ->where('reference_type', 'supplier_transfer')
            // Excludes this transfer's own TOPUP row (same reference
            // pair, but that's the original entry, not a correction of it).
            ->where('type', SupplierLedgerEntryType::ManualAdjustment->value)
            ->orderByDesc('created_at');
    }

    /**
     * ADR-083 2026-09-15 addendum: the real wallet credit —
     * `amount_foreign_received` (gross, the receipt-literal figure)
     * less the supplier's own deposit-side fee. This is what
     * `SupplierFundingService::recordTransfer()` actually writes as
     * the TOPUP ledger amount; kept here too so a caller (the void
     * flow, a future report) never has to redo the subtraction
     * inline.
     */
    public function netForeignReceived(): string
    {
        $gross = (float) $this->amount_foreign_received;
        $fee = (float) ($this->supplier_fee ?? 0);

        return number_format($gross - $fee, 4, '.', '');
    }

    /**
     * ADR-134 decision 3: the ringgit a transfer puts into its supplier's
     * stock cost — its fee too, for a pooled (prepaid) supplier from the
     * pool's opening. `MovingAveragePool` adds the same.
     */
    public static function costSen(Supplier $supplier, string $transferredOn, int $amountMyrSent, int $feeMyr): int
    {
        return $amountMyrSent + ($supplier->isPooled() && $transferredOn >= MovingAveragePool::OPENS_ON ? $feeMyr : 0);
    }

    /** MYR per unit actually usable at the supplier: the cost above over the net credit; null with no credit. */
    public static function rateFor(Supplier $supplier, string $transferredOn, int $amountMyrSent, int $feeMyr, string $netForeignReceived): ?float
    {
        $net = (float) $netForeignReceived;

        return $net > 0.0 ? (self::costSen($supplier, $transferredOn, $amountMyrSent, $feeMyr) / 100) / $net : null;
    }

    /**
     * ADR-083 2026-09-28 addendum: every metadata-only correction
     * (`amount_myr_sent`/`fee_myr`/`source_channel`/`reference_no`/
     * receipt) made against this transfer — never a ledger-affecting
     * one, those stay on `adjustments()` above.
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(SupplierTransferCorrection::class)->orderByDesc('created_at');
    }
}
