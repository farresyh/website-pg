<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-027's 2026-08-29 addendum, decision 15: exactly two rows,
 * edit-only from /admin/membership — no create/delete endpoint exists
 * or is planned, since decision 4's anchor/decoy pricing structurally
 * requires exactly two tiers live together.
 */
class MembershipPlan extends Model
{
    protected $fillable = [
        'name',
        'fee_sen',
        'quota_sen',
        'discount_percent',
    ];

    protected $casts = [
        'fee_sen' => 'integer',
        'quota_sen' => 'integer',
        'discount_percent' => 'decimal:2',
    ];

    public function prices(): HasMany
    {
        return $this->hasMany(MembershipPlanPrice::class);
    }

    /**
     * ADR-154 2026-12-15 PR 5 addendum, point 9: the plan's fee and quota in
     * `$currency`, the one read of either. MYR is this row's own columns; a
     * foreign currency is its listed price, or null where the plan is not
     * sold in it.
     *
     * @return array{fee_minor: int, quota_minor: int}|null
     */
    public function priceIn(string $currency): ?array
    {
        if ($currency === 'MYR') {
            return ['fee_minor' => (int) $this->fee_sen, 'quota_minor' => (int) $this->quota_sen];
        }

        $price = $this->prices->firstWhere('currency', $currency);

        return $price === null ? null : ['fee_minor' => $price->fee_minor, 'quota_minor' => $price->quota_minor];
    }

    /**
     * The plans with a price in `$currency` (PR 5 addendum, point 9: no price
     * there, not offered). A price is not a sale: the storefront reads
     * `SellableMembershipPlans::in()`, which also needs a method that can take
     * the fee (ADR-154 2026-12-17 addendum, sold in).
     *
     * @return Collection<int, self>
     */
    public static function pricedIn(string $currency): Collection
    {
        return static::query()->with('prices')->orderBy('id')->get()
            ->filter(fn (self $plan) => $plan->priceIn($currency) !== null)
            ->values();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }
}
