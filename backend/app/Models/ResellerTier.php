<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ADR-073 decision 1: the fee-less prepaid-wallet tier ladder a
 * `Reseller` account is assigned to. `markup_percent` over supplier
 * `cost_price`, same math as `AffiliateMembershipTier` but no
 * `monthly_fee_sen` / lapse state machine — assignment is a direct FK
 * swap on `Reseller.reseller_tier_id`.
 *
 * Soft-deletes: `resellers.reseller_tier_id` is restrict-on-delete at the
 * DB, so a tier any reseller is currently assigned to can't be
 * hard-deleted anyway — soft-delete mirrors `AffiliateMembershipTier`'s
 * own precedent for a consistent admin-CRUD "delete" semantic.
 *
 * ADR-091: `show_on_price_list` opts a tier into the public Reseller
 * Price List page (`PublicResellerPriceListController`) — at most 3
 * `true` at once (enforced in Store/UpdateResellerTierRequest, not a DB
 * constraint), display order is the existing `sort_order`.
 *
 * ADR-133 2026-12-23 addendum, decision 4: `self_serve_first_topup_sen` is the
 * fixed first top-up a self-serve sign-up pays to open its account on this
 * tier; null = not offered at sign-up. Independent of `show_on_price_list`.
 */
class ResellerTier extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'markup_percent',
        'is_active',
        'sort_order',
        'show_on_price_list',
        'self_serve_first_topup_sen',
    ];

    protected $casts = [
        'markup_percent' => 'decimal:2',
        'is_active' => 'boolean',
        'show_on_price_list' => 'boolean',
        'self_serve_first_topup_sen' => 'integer',
    ];

    /** The tiers a self-serve sign-up may choose, in the price list's order: the pay step and `/partnership` show the same ones. */
    public function scopeOfferedAtSignUp(Builder $query): void
    {
        $query->where('is_active', true)->whereNotNull('self_serve_first_topup_sen')->orderByDesc('sort_order')->orderByDesc('id');
    }

    public function resellers(): HasMany
    {
        return $this->hasMany(Reseller::class);
    }
}
