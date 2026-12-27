<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-158: a short promo with one code, a budget and dates, for every
 * customer once. A `campaigns` row of kind `event`; `Campaign` never sees
 * it. Written only by EventPromoService.
 *
 * @property string $funded_by
 */
class EventPromo extends Model
{
    protected $table = 'campaigns';

    protected $attributes = ['kind' => Campaign::KIND_EVENT];

    protected $fillable = ['affiliate_id', 'funded_by', 'name', 'agreement_note', 'ended_at', 'created_by'];

    protected $casts = ['affiliate_id' => 'integer', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::addGlobalScope('kind', fn (Builder $q) => $q->where('campaigns.kind', Campaign::KIND_EVENT));
    }

    public function affiliate(): BelongsTo
    {
        // A closed promo outlives its brand.
        return $this->belongsTo(Affiliate::class)->withTrashed();
    }

    public function code(): HasOne
    {
        return $this->hasOne(PromoCode::class, 'campaign_id');
    }

    /** ADR-158 decision 9: frozen when it was made. */
    public function isPaidByAffiliate(): bool
    {
        return $this->funded_by === Campaign::FUNDED_BY_AFFILIATE;
    }

    /** For the lists; an open promo whose budget is spent opens again when a refund frees room. */
    public function status(int $usedSen): string
    {
        return match (true) {
            ! $this->isOpen() => 'ended',
            $this->code->starts_at->isFuture() => 'scheduled',
            $usedSen >= $this->code->budget_sen => 'used_up',
            default => 'live',
        };
    }

    /** Still able to take a new redemption, now or from its start date. A closed promo never opens again. */
    public function isOpen(): bool
    {
        return $this->ended_at === null && $this->code->is_active && $this->code->ends_at->isFuture();
    }
}
