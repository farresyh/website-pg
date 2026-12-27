<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-118 (2026-11-04 addendum V1–V20): one KOL's marketing push, the
 * parent of its promo codes. Written and read through CampaignService.
 *
 * ADR-158 decision 2: this model is KOL campaigns only. An event promo is a
 * row of the same table read through EventPromo, so no reader here can put
 * one in a KOL's books. Only PromoCode::campaign() reads both kinds.
 *
 * @property string $kind
 * @property string $funded_by
 */
class Campaign extends Model
{
    public const KIND_KOL = 'kol';

    public const KIND_EVENT = 'event';

    public const FUNDED_BY_PLATFORM = 'platform';

    public const FUNDED_BY_AFFILIATE = 'affiliate';

    protected $attributes = ['kind' => self::KIND_KOL, 'funded_by' => self::FUNDED_BY_PLATFORM];

    protected $fillable = ['affiliate_id', 'name', 'ended_at', 'created_by'];

    protected $casts = ['affiliate_id' => 'integer', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::addGlobalScope('kind', fn (Builder $q) => $q->where('campaigns.kind', self::KIND_KOL));
    }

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

    public function isEvent(): bool
    {
        return $this->kind === self::KIND_EVENT;
    }

    public function isFundedByAffiliate(): bool
    {
        return $this->funded_by === self::FUNDED_BY_AFFILIATE;
    }

    public function hasEnded(): bool
    {
        return $this->ended_at !== null && $this->ended_at->lte(now());
    }
}
