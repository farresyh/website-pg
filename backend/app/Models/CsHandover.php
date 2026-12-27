<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-136 2026-12-26 addendum, decision 8: one chat handed to staff. Written
 * only by CsHandovers. The WhatsApp group post is the bell; this row is the
 * state, so a failed post loses nothing.
 */
class CsHandover extends Model
{
    public const CLOSED_BY_STAFF = 'staff';

    /** Nobody replied in time: the assistant may answer this chat again. */
    public const CLOSED_NOT_ATTENDED = 'not_attended';

    /** Staff gave it back without writing to the customer. */
    public const CLOSED_RETURNED = 'returned';

    protected $fillable = [
        'chat_hash', 'open_key', 'reason', 'order_number', 'affiliate_id', 'customer_name', 'phone_last4',
        'summary', 'opened_at', 'reminded_at', 'closed_at', 'closed_by', 'returned_at',
    ];

    protected $hidden = ['chat_hash', 'open_key'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'returned_at' => 'immutable_datetime',
        ];
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class)->withTrashed();
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNotNull('open_key');
    }
}
