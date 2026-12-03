<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-148 decision 32, consent addendum C3: one 12-hour check of a clip. Raw platform data,
 * deleted after 30 days (decision 43); the clip keeps only its highest count.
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
            'hashtag_present' => 'boolean',
        ];
    }

    public function clip(): BelongsTo
    {
        return $this->belongsTo(Clip::class);
    }
}
