<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-083 2026-11-25 addendum, decision 9. `source` is `api` (the supplier's
 * own balance call at the month end) or `last_order` (the balance the
 * supplier reported on the month's last delivered order, when the call
 * failed); `reported_balance` is null when neither was available.
 * Balances are in the supplier's currency.
 */
class SupplierBalanceSnapshot extends Model
{
    public const SOURCE_API = 'api';

    public const SOURCE_LAST_ORDER = 'last_order';

    protected $fillable = ['supplier_id', 'period_month', 'taken_at', 'source', 'reported_balance', 'ledger_balance', 'in_flight', 'note'];

    protected $casts = [
        'period_month' => 'date:Y-m-d',
        'taken_at' => 'datetime',
        'reported_balance' => 'decimal:4',
        'ledger_balance' => 'decimal:4',
        'in_flight' => 'array',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
