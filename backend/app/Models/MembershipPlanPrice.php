<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ADR-154 decision 20 and its 2026-12-15 PR 5 addendum, points 9–10: a plan's
 * listed fee and quota in a foreign currency, set by the founder, never
 * converted. Malaysia's stay on `membership_plans`. Read through
 * `MembershipPlan::priceIn()`.
 */
class MembershipPlanPrice extends Model
{
    protected $fillable = ['membership_plan_id', 'currency', 'fee_minor', 'quota_minor'];

    protected $casts = ['fee_minor' => 'integer', 'quota_minor' => 'integer'];

    public function membershipPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class);
    }
}
