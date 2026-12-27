<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-118 V3/V11/V17: a public, budget-capped code of a KOL campaign or an
 * event promo (ADR-158). `code` is stored
 * uppercase and never reused. The budget used is computed from its
 * redemptions (CampaignService::usedSen), never kept as a counter.
 */
class PromoCode extends Model
{
    protected $fillable = [
        'campaign_id',
        'code',
        'discount_percent',
        'max_discount_sen',
        'min_order_sen',
        'budget_sen',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'campaign_id' => 'integer',
        'discount_percent' => 'decimal:2',
        'max_discount_sen' => 'integer',
        'min_order_sen' => 'integer',
        'budget_sen' => 'integer',
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    /** Both kinds (ADR-158 decision 2): the one relation that sees an event promo's row. */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class)->withoutGlobalScope('kind');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PromoCodeRedemption::class);
    }

    /** V17: trimmed and uppercased; how both storage and lookup compare codes. */
    public static function normalise(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** Everything but its start date allows it. */
    public function isNotStartedYet(): bool
    {
        return $this->is_active && $this->starts_at !== null && $this->starts_at->isFuture() && ! $this->campaign->hasEnded();
    }

    public function isRedeemableNow(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lte(now()))
            && ($this->ends_at === null || $this->ends_at->gt(now()))
            && ! $this->campaign->hasEnded();
    }
}
