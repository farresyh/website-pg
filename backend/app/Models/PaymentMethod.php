<?php

namespace App\Models;

use App\Services\Payment\PaymentSurface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * SET-7/SET-11: an admin-curated, per-channel record of which CHIP
 * payment channels are actually usable and what they cost — see the
 * create_payment_methods_table migration's doc comment for why this is
 * curated rather than synced. CHIP does expose
 * `GET /payment_methods/?brand_id=…&currency=MYR` (ADR-022's 2026-09-01
 * addendum), but auto-syncing from it is deliberately not built —
 * activation stays a manual admin action gated on a real smoke test
 * (ADR-022 decision 5).
 */
class PaymentMethod extends Model
{
    protected $fillable = [
        'channel_code',
        'method_key',
        'label',
        'category',
        'gateway',
        'is_active',
        'percentage_rate',
        'flat_fee_sen',
        'requires_issuer',
        'last_tested_at',
        'last_test_result',
        'offered_storefront',
        'offered_membership',
        'offered_reseller_topup',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'percentage_rate' => 'decimal:2',
        'flat_fee_sen' => 'integer',
        'requires_issuer' => 'boolean',
        'last_tested_at' => 'datetime',
        'offered_storefront' => 'boolean',
        'offered_membership' => 'boolean',
        'offered_reseller_topup' => 'boolean',
    ];

    /**
     * ADR-076 2026-11-12 addendum, decision 2: the methods a payer is
     * offered, in the order they are shown. The portal catalog and the
     * bot's `.topupbaki` both read this, so the group and the portal never
     * offer from different sets. ADR-022 2026-12-04 addendum, decision 14:
     * always for one surface.
     */
    public function scopeOffered(Builder $query, PaymentSurface $surface): Builder
    {
        return $query->where('is_active', true)->where($surface->column(), true)->orderBy('category')->orderBy('label');
    }

    /**
     * PRD §16 item 180: the one lookup by channel code, active or not.
     * For a payment already started (a pending attempt's gateway, a
     * receipt's label): switching a method off must not strand it.
     */
    public function scopeForChannel(Builder $query, string $channelCode): Builder
    {
        return $query->where('channel_code', $channelCode);
    }

    /**
     * The labels of several channels at once, active or not (a listed
     * payment's method, ADR-131 2026-11-26 addendum): one query for a page.
     *
     * @param  list<string>  $channelCodes
     * @return array<string, string> channel code => label
     */
    public static function labelsForChannels(array $channelCodes): array
    {
        return $channelCodes === [] ? [] : static::query()->whereIn('channel_code', array_values(array_unique($channelCodes)))->pluck('label', 'channel_code')->all();
    }

    /** The same lookup for a new charge: only a method active and offered on that surface may take one. */
    public function scopeChargeableForChannel(Builder $query, string $channelCode, PaymentSurface $surface): Builder
    {
        return $query->forChannel($channelCode)->where('is_active', true)->where($surface->column(), true);
    }
}
