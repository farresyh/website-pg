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
 * chat by then). In Shadow the nightly judge pairs it with what staff
 * replied and grades it; a super_admin may overrule the grade.
 */
class CsBotDraft extends Model
{
    public const GRADES = ['same', 'partly', 'different', 'correct_handover', 'should_have_handed_over', 'should_have_answered', 'knowledge_gap', 'unclear'];

    /** Grades that count as right for decision 27's accuracy. */
    public const RIGHT = ['same', 'partly', 'correct_handover'];

    /** Grades left out of decision 27's counts: no evidence either way (2026-11-30 addendum, 5). */
    public const NOT_COUNTED = ['unclear', 'knowledge_gap'];

    /** A send that reached the customer, or may still: its question is answered. */
    private const ANSWERED = [CustomerNotification::STATUS_QUEUED, CustomerNotification::STATUS_SENT, CustomerNotification::STATUS_UNKNOWN];

    protected $fillable = [
        'chat_hash', 'last_message_id', 'first_message_id', 'question', 'order_numbers', 'affiliate_id', 'asked_at',
        'model', 'action', 'reply', 'handover_reason', 'category', 'entry_ids', 'violations', 'error', 'customer_notification_id', 'cs_handover_id',
        'input_tokens', 'output_tokens', 'cost_usd_micros',
        'staff_answer', 'grade', 'grade_note', 'judge_model', 'judge_cost_usd_micros', 'judged_at', 'admin_grade', 'graded_by',
    ];

    protected $casts = [
        'order_numbers' => 'array',
        'entry_ids' => 'array',
        'violations' => 'array',
        'asked_at' => 'datetime',
        'judged_at' => 'datetime',
    ];

    /** The admin's grade wins over the judge's. */
    public function finalGrade(): ?string
    {
        return $this->admin_grade ?? $this->grade;
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function answered(Builder $query): void
    {
        $query->whereHas('notification', fn (Builder $q) => $q->whereIn('status', self::ANSWERED));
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
