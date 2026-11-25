<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-083 2026-11-25 addendum, decision 1: one built ZIP of a month close.
 * `pending` until the queued build finishes, then `ready` (with `path`) or
 * `failed` (with `error`); `voided_at` when its close is reopened.
 */
class MonthEndPack extends Model
{
    public const PENDING = 'pending';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected $fillable = ['accounting_period_close_id', 'version', 'status', 'reason', 'path', 'size_bytes', 'error', 'built_at', 'voided_at'];

    protected $casts = [
        'version' => 'integer',
        'size_bytes' => 'integer',
        'built_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function close(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriodClose::class, 'accounting_period_close_id');
    }
}
