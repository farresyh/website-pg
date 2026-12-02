<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-118 (2026-11-04 addendum V1–V20): one KOL's marketing push, the
 * parent of its promo codes. Written and read through CampaignService.
 */
class Campaign extends Model
{
    protected $fillable = ['affiliate_id', 'name', 'ended_at', 'created_by'];

    protected $casts = ['affiliate_id' => 'integer', 'ended_at' => 'datetime'];

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function promoCodes(): HasMany
    {
        return $this->hasMany(PromoCode::class);
    }

    /** ADR-118 V12: the fee schedule, oldest first. */
    public function fees(): HasMany
    {
        return $this->hasMany(CampaignFee::class)->orderBy('from_month');
    }

    /** ADR-148 decision 24: the clip terms, if the campaign takes clips. */
    public function clipTerms(): HasOne
    {
        return $this->hasOne(CampaignClipTerms::class);
    }

    /** ADR-148 decision 27: every KOL OK file, newest first; the first is in force. */
    public function clipKolOks(): HasMany
    {
        return $this->hasMany(CampaignClipKolOk::class)->orderByDesc('id');
    }

    public function hasEnded(): bool
    {
        return $this->ended_at !== null && $this->ended_at->lte(now());
    }
}
