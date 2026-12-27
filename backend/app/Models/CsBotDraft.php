<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-136 decisions 18 and 33: what the assistant decided for one customer
 * burst. In Live it links what came of it: the message sent, or the handover
 * opened; with neither, nothing was done (Shadow, or someone else had the
 * chat by then). A super_admin marks the wrong ones, for the knowledge review.
 */
class CsBotDraft extends Model
{
    /** A send that reached the customer, or may still: its question is answered. */
    private const ANSWERED = [CustomerNotification::STATUS_QUEUED, CustomerNotification::STATUS_SENT, CustomerNotification::STATUS_UNKNOWN];

    protected $fillable = [
        'chat_hash', 'last_message_id', 'first_message_id', 'question', 'order_numbers', 'affiliate_id', 'asked_at',
        'model', 'action', 'reply', 'handover_reason', 'category', 'entry_ids', 'violations', 'error', 'customer_notification_id', 'cs_handover_id',
        'input_tokens', 'output_tokens', 'cost_usd_micros',
        'marked_wrong_at', 'marked_wrong_by',
    ];

    protected $casts = [
        'order_numbers' => 'array',
        'entry_ids' => 'array',
        'violations' => 'array',
        'asked_at' => 'datetime',
        'marked_wrong_at' => 'datetime',
    ];

    /** What the customer got: sent, sending, not_sent, handed_over, or nothing (drafted only). */
    public function outcome(): string
    {
        return match (true) {
            $this->cs_handover_id !== null => 'handed_over',
            $this->notification === null => 'nothing',
            $this->notification->status === CustomerNotification::STATUS_SENT => 'sent',
            $this->notification->status === CustomerNotification::STATUS_QUEUED => 'sending',
            default => 'not_sent',
        };
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function answered(Builder $query): void
    {
        $query->whereHas('notification', fn (Builder $q) => $q->whereIn('status', self::ANSWERED));
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function givenBack(Builder $query): void
    {
        $query->whereIn('cs_handover_id', CsHandover::query()->whereNotNull('returned_at')->select('id'));
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(CustomerNotification::class, 'customer_notification_id');
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class)->withTrashed();
    }
}
