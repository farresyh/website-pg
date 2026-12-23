<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-148 decision 24: a campaign's clip terms. Written only by ClipTermsService.
 */
class CampaignClipTerms extends Model
{
    protected $table = 'campaign_clip_terms';

    protected $guarded = ['*'];

    protected $casts = [
        'campaign_id' => 'integer',
        'source_links' => 'array',
        'platforms' => 'array',
        'hashtags' => 'array',
        'budget_sen' => 'integer',
        'rate_per_1k_sen' => 'integer',
        'min_views' => 'integer',
        'max_per_clip_sen' => 'integer',
        'is_open' => 'boolean',
        'opened_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }
}
