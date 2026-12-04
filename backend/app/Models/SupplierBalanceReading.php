<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-083 2026-12-04 addendum, decision 2: one supplier balance call, beside
 * our ledger read at the same moment. Written only by
 * `SupplierBalanceReader`. Balances are in the supplier's currency.
 * Kept 13 months (decision 7); the month-end snapshot is the record kept
 * for good.
 */
class SupplierBalanceReading extends Model
{
    use MassPrunable;

    /** Both sides at one instant, nothing moved during the call: the only outcome that is compared. */
    public const OUTCOME_COMPARED = 'compared';

    /** Orders or combo legs were in flight: the supplier has debited what our ledger records on success. */
    public const OUTCOME_IN_FLIGHT = 'in_flight';

    /** Our ledger or the in-flight set changed while the call was out. */
    public const OUTCOME_MOVED = 'moved';

    /** The supplier gave no balance. */
    public const OUTCOME_FAILED = 'failed';

    public const SOURCE_SCHEDULED = 'scheduled';

    public const SOURCE_BUTTON = 'button';

    public const SOURCE_TRANSFER = 'transfer';

    public const SOURCE_MONTH_END = 'month_end';

    public const KEEP_MONTHS = 13;

    protected $fillable = ['supplier_id', 'taken_at', 'source', 'outcome', 'reported_balance', 'ledger_balance', 'ledger_entries', 'in_flight', 'is_drifted', 'note'];

    protected $casts = [
        'taken_at' => 'datetime',
        'reported_balance' => 'decimal:4',
        'ledger_balance' => 'decimal:4',
        'ledger_entries' => 'integer',
        'in_flight' => 'array',
        'is_drifted' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** The supplier's balance minus our ledger, or null when the supplier gave none. */
    public function difference(): ?string
    {
        return $this->reported_balance === null ? null : bcsub((string) $this->reported_balance, (string) $this->ledger_balance, 4);
    }

    /**
     * What Accounting → Suppliers and the Supplier Funding modal show: the
     * reading as it was, decimals as strings like the funding ledger's.
     *
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'taken_at' => $this->taken_at->toISOString(),
            'source' => $this->source,
            'outcome' => $this->outcome,
            'reported_balance' => $this->reported_balance === null ? null : (string) $this->reported_balance,
            'ledger_balance' => (string) $this->ledger_balance,
            'difference' => $this->difference(),
            'in_flight' => $this->in_flight,
            'is_drifted' => $this->is_drifted,
            'note' => $this->note,
        ];
    }

    public function prunable(): Builder
    {
        return static::query()->where('taken_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS));
    }
}
