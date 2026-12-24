<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-148 decisions 12, 30: one pass of a clip through the review queue, with the admin's
 * evidence. Append-only; written only by ClipSubmissionService (open) and ClipReviewService
 * (decide).
 */
class ClipReview extends Model
{
    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'clip_id' => 'integer',
            'reasons' => 'array',
            'opened_at' => 'datetime',
            'label_asked_at' => 'datetime',
            'decided_at' => 'datetime',
            'decided_by' => 'integer',
            'disclosure_label_seen' => 'boolean',
        ];
    }

    public function clip(): BelongsTo
    {
        return $this->belongsTo(Clip::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'decided_by');
    }
}
