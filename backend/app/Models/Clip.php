<?php

namespace App\Models;

use App\Services\Clip\ClipStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-148 decision 30, F4: a clip submitted to a campaign. Created only by
 * ClipSubmissionService; its review state changes only through ClipReviewService.
 */
class Clip extends Model
{
    protected $guarded = ['*'];

    protected $hidden = ['video_hmac'];

    protected function casts(): array
    {
        return [
            'clipper_id' => 'integer',
            'campaign_id' => 'integer',
            'clipper_platform_account_id' => 'integer',
            'rate_per_1k_sen' => 'integer',
            'min_views' => 'integer',
            'max_per_clip_sen' => 'integer',
            'counted_views' => 'integer',
            'last_checked_at' => 'datetime',
            'missing_checks' => 'integer',
            'held_at' => 'datetime',
            'unavailable_at' => 'datetime',
            'status' => ClipStatus::class,
            'posted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'tracking_ends_at' => 'datetime',
            'declared_at' => 'datetime',
            'rejected_at' => 'datetime',
            'open_review_id' => 'integer',
        ];
    }

    public function clipper(): BelongsTo
    {
        return $this->belongsTo(Clipper::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function platformAccount(): BelongsTo
    {
        return $this->belongsTo(ClipperPlatformAccount::class, 'clipper_platform_account_id');
    }

    public function openReview(): BelongsTo
    {
        return $this->belongsTo(ClipReview::class, 'open_review_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ClipReview::class)->orderBy('id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ClipSnapshot::class)->orderBy('id');
    }

    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(ClipSnapshot::class)->latestOfMany();
    }

    /** The review queue, and every count of it (the panel's menu, the Dashboard). */
    public function scopeAwaitingReview(Builder $query): void
    {
        $query->whereNotNull('open_review_id');
    }

    public function awaitsReview(): bool
    {
        return $this->open_review_id !== null;
    }
}
