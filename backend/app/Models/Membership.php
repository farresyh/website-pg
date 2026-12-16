<?php

namespace App\Models;

use App\Services\Membership\MembershipStatus;
use App\Services\Payment\Charge;
use App\Services\Region\Region;
use App\Support\MalaysiaTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ADR-027 decision 2/3, narrowed by its 2026-08-29 addendum decision
 * 27: identity is email-keyed (OTP delivery moved to email, off
 * WhatsApp/phone) — one row per email, ever. `cycle_started_at` is the
 * rolling-30-day quota anchor (decision 7); `expires_at` is the
 * fee-paid-through date. Order-history linkage (decision 3) matches
 * `Order.customer_email` against this row's `email`, unchanged from
 * the base ADR's design other than which column it matches on.
 *
 * ADR-061 decision 5 (PR-B): identity is now per-brand — `affiliate_id`
 * plus `unique(affiliate_id, email)`. The `BelongsToAffiliate` scoping
 * trait is deliberately NOT applied: every read path is either a guest
 * storefront endpoint (no `affiliate` guard active, so the scope would
 * be a no-op) or the admin registry (cross-brand on purpose).
 * Isolation is enforced by explicit `where('affiliate_id', ...)` in
 * `OtpService`, `CheckoutController`, `CatalogController`,
 * `MembershipController`, and `MembershipFeeService` — same reasoning
 * as `AffiliateUser` (ADR-058 58b). Revisit if ADR-059 adds a
 * affiliate-guard "my members" screen.
 */
class Membership extends Model
{
    protected $fillable = [
        'affiliate_id',
        'email',
        'membership_plan_id',
        'region',
        'status',
        'cycle_started_at',
        'quota_remaining_minor',
        'expires_at',
        'whatsapp_opt_in_code',
    ];

    protected $casts = [
        'status' => MembershipStatus::class,
        'cycle_started_at' => 'datetime',
        'quota_remaining_minor' => 'integer',
        'expires_at' => 'datetime',
    ];

    /** No 0/O or 1/I, so a code read aloud or retyped survives. */
    private const OPT_IN_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * ADR-068 2026-11-29 addendum, decision 6: a fresh code for "MEMBER
     * REMIND ON <host> <code>". 32^6 codes against a handful of members, so
     * the existence check is a formality the unique index backs up.
     */
    public static function newOptInCode(): string
    {
        do {
            $code = 'M-'.implode('', array_map(fn () => self::OPT_IN_ALPHABET[random_int(0, 31)], range(1, 6)));
        } while (static::query()->where('whatsapp_opt_in_code', $code)->exists());

        return $code;
    }

    /** ADR-154 2026-12-15 PR 5 addendum, point 8: the region it was bought in; its quota is in that region's currency. */
    public function regionEnum(): Region
    {
        return Region::from($this->region ?? 'MY');
    }

    /**
     * ADR-154 2026-12-15 PR 5 addendum (5c): the plan's fee in this
     * membership's currency, for a customer message. Falls back to the MYR
     * fee only where the plan has since lost its price there.
     */
    public function planFee(): Charge
    {
        $currency = $this->regionEnum()->currency();
        $fee = $this->membershipPlan->priceIn($currency)['fee_minor'] ?? null;

        return $fee === null ? Charge::myr((int) $this->membershipPlan->fee_sen) : new Charge($currency, $fee);
    }

    public function membershipPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class);
    }

    /** ADR-061 decision 5: the brand this membership belongs to. */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    /**
     * Orders priced as this membership (orders.membership_id, stamped at
     * checkout in ADR-027 Phase 6). Registry "orders count" only — full
     * order history by email remains decision 3's customer_email match.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'membership_id');
    }

    public function feeRecords(): HasMany
    {
        return $this->hasMany(MembershipFeeRecord::class);
    }

    /** ADR-068 2026-11-29 addendum: the WhatsApp reminder opt-ins (one active at most; older numbers stay as history). */
    public function whatsAppReminderSubscriptions(): HasMany
    {
        return $this->hasMany(MessageSubscription::class, 'subject_id')
            ->where('purpose', MessageSubscription::PURPOSE_MEMBERSHIP_REMINDER)
            ->where('channel', MessageSubscription::CHANNEL_WHATSAPP);
    }

    /** `on`, `stopped` (opted in once, then STOP or replaced) or `none`. */
    public function whatsAppReminderState(): string
    {
        $rows = $this->whatsAppReminderSubscriptions;

        return match (true) {
            $rows->contains(fn (MessageSubscription $row) => $row->isActive()) => 'on',
            $rows->isNotEmpty() => 'stopped',
            default => 'none',
        };
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(MembershipReminder::class);
    }

    /**
     * The calendar day the membership ends, in Malaysia time. `expires_at`
     * is UTC, so formatting it directly shows the day before for any
     * expiry after 16:00 UTC. Every member-facing date and the reminder
     * windows use this (ADR-068 2026-10-13 addendum, decisions 2 and 12).
     */
    public function expiresOn(): ?CarbonImmutable
    {
        return $this->expires_at?->toImmutable()->setTimezone(MalaysiaTime::TIMEZONE)->startOfDay();
    }
}
