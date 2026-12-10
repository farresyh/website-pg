<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-022 2026-12-10 addendum: one payout as a synced gateway last reported
 * it. Written only by `GatewayPayoutSyncService`; `payment_settlement_id` is
 * set once, when the payout is recorded.
 */
class GatewayPayout extends Model
{
    protected $fillable = [
        'gateway',
        'external_id',
        'currency',
        'amount_sen',
        'status',
        'arrival_date',
        'gateway_created_at',
        'payment_settlement_id',
        'unrecordable_reason',
    ];

    protected $casts = [
        'amount_sen' => 'integer',
        'arrival_date' => 'date:Y-m-d',
        'gateway_created_at' => 'datetime',
    ];

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(PaymentSettlement::class, 'payment_settlement_id');
    }
}
