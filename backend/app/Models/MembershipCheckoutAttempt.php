<?php

namespace App\Models;

use App\Models\Concerns\HasChargeSet;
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
    use HasChargeSet, HasPaymentWindow, LeavesPendingOnce;

    protected $fillable = [
        'affiliate_id',
        'email',
        'membership_plan_id',
        'region',
        'currency',
        'fx_quote_id',
        'fx_rate',
        'fee_sen',
        'total_charged_sen',
        'charge_fee_minor',
        'charge_amount_minor',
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
        'charge_fee_minor' => 'integer',
        'charge_amount_minor' => 'integer',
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

    /** ADR-154 2026-12-15 PR 5 addendum, point 11: `fee_sen` / `total_charged_sen` are the MYR book; a foreign attempt's charge sits beside them. */
    /** The plan's fee as the customer was charged it, before the payment method's fee. */
    public function feeCharge(): Charge
    {
        return $this->charge_fee_minor === null
            ? Charge::myr((int) $this->fee_sen)
            : new Charge($this->currency, (int) $this->charge_fee_minor);
    }

    protected function chargedSen(): int
    {
        return (int) $this->total_charged_sen;
    }
}
