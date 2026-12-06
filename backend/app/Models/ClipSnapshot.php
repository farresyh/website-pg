<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-148 decision 32, consent addendum C3: one 12-hour check of a clip. Raw platform data,
 * deleted within 30 days (decision 43, pruned hourly) and at disconnect; the clip keeps only its
 * highest count. Like and comment counts (C6) are seen by review staff only.
 */
class ClipSnapshot extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'clip_id' => 'integer',
            'checked_at' => 'datetime',
            'views' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'hashtag_present' => 'boolean',
        ];
    }

    public function clip(): BelongsTo
    {
        return $this->belongsTo(Clip::class);
    }
}
