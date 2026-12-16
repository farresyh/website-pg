<?php

namespace App\Models;

use App\Services\Payment\Charge;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoucherRedemption extends Model
{
    protected $fillable = [
        'voucher_id',
        'order_id',
        'amount',
        'restored_amount',
        'charge_amount_minor',
        'charge_restored_minor',
        'restored_at',
        'status',
    ];

    protected $casts = [
        'amount' => 'integer',
        'restored_amount' => 'integer',
        'charge_amount_minor' => 'integer',
        'charge_restored_minor' => 'integer',
        'restored_at' => 'datetime',
    ];

    /**
     * ADR-154 2026-12-15 PR 5 addendum, point 2: `amount` / `restored_amount`
     * are the MYR book; a foreign voucher's units sit beside them.
     */
    public function localAmount(): int
    {
        return $this->charge_amount_minor ?? $this->amount;
    }

    /** What came back to the voucher, as the customer sees it. */
    public function restoredCharge(): Charge
    {
        return new Charge($this->voucher->currency ?? 'MYR', $this->charge_restored_minor ?? (int) $this->restored_amount);
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
