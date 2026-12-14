<?php

namespace App\Models;

use App\Models\Concerns\HasPaymentWindow;
use App\Models\Concerns\LeavesPendingOnce;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Payment\Charge;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * ADR-068 decision 2 — one self-serve membership subscription payment
 * attempt: `pending` → `paid` / `failed` / `expired`. See the
 * migration's doc comment for the three-identifier design.
 */
class MembershipCheckoutAttempt extends Model
{
    use HasPaymentWindow, LeavesPendingOnce;

    protected $fillable = [
        'affiliate_id',
        'email',
        'membership_plan_id',
        'fee_sen',
        'total_charged_sen',
        'channel_code',
        'gateway',
        'subscription_number',
        'idempotency_key',
        'payment_ref',
        'checkout_url',
        'status',
        'gateway_fee_sen',
        'payment_expires_at',
    ];

    protected $casts = [
        'fee_sen' => 'integer',
        'total_charged_sen' => 'integer',
        'status' => MembershipCheckoutAttemptStatus::class,
        'payment_expires_at' => 'datetime',
    ];

    public function membershipPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class);
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    /** The fee record a paid attempt wrote, once, with its ledger credit: its accounting date (ADR-127 F5). */
    public function feeRecord(): HasOne
    {
        return $this->hasOne(MembershipFeeRecord::class, 'idempotency_key', 'subscription_number');
    }

    /** ADR-154 2026-12-14 addendum, decision 1: what a gateway must say it was paid. Always MYR (decision 5). */
    public function expectedCharge(): Charge
    {
        return Charge::myr((int) $this->total_charged_sen);
    }
}
