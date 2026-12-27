<?php

namespace App\Models;

use App\Services\Payment\Charge;
use App\Services\Region\Region;
use App\Services\Voucher\AffiliateVoucherCost;
use App\Support\CustomerPhone;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string|null $customer_phone_msisdn
 */
class Voucher extends Model
{
    /** ADR-004 2026-11-12 addendum, decision 2: the customer's own money (a failed order's compensation). */
    public const SOURCE_CUSTOMER_CASH = 'customer_cash';

    /** Credit the platform gave (an admin-issued voucher). Only this can be revoked. */
    public const SOURCE_GIFT = 'gift';

    protected $fillable = [
        'order_id',
        'source',
        'affiliate_id',
        'charged_affiliate_id',
        'code',
        'idempotency_key',
        'customer_email',
        'customer_phone',
        'customer_phone_msisdn',
        'amount',
        'remaining',
        'currency',
        'charge_amount_minor',
        'charge_remaining_minor',
        'status',
        'revoked_at',
        'revoked_reason',
        'revoked_by',
        'expires_at',
        'reason',
        'agreement_note',
        'created_by',
        'approved_by',
        'campaign_id',
    ];

    protected $casts = [
        'amount' => 'integer',
        'remaining' => 'integer',
        'charged_affiliate_id' => 'integer',
        'charge_amount_minor' => 'integer',
        'charge_remaining_minor' => 'integer',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'campaign_id' => 'integer',
    ];

    /**
     * Expiry is `expires_at` alone: nothing ever sets `status` to
     * `expired` (§16 item 84). Checkout, merge and the admin list all ask
     * this, so the rule lives once. `status` is deliberately not
     * backfilled — the Monthly Summary's breakage reads `expires_at`.
     */
    /** ADR-116 2026-12-13 addendum: the phone as typed and as read, together. */
    public function customerPhone(): ?CustomerPhone
    {
        return CustomerPhone::stored($this->customer_phone, $this->customer_phone_msisdn);
    }

    /**
     * ADR-154 2026-12-15 PR 5 addendum, point 2: `amount` / `remaining` are the
     * MYR book; a foreign voucher's own units sit in `charge_*_minor` (null for
     * MYR). Only `VoucherService` and the customer-facing readers use these.
     */
    public function isForeign(): bool
    {
        return $this->charge_remaining_minor !== null;
    }

    /** The region whose store spends this voucher: the one selling in its currency (PR 5 addendum, point 3). */
    public function regionEnum(): Region
    {
        return Region::fromCurrency($this->currency ?? Region::MY->currency()) ?? Region::MY;
    }

    /** What the customer holds, in the voucher's own units. */
    public function localRemaining(): int
    {
        return $this->charge_remaining_minor ?? $this->remaining;
    }

    /** The face value as the customer sees it. */
    public function faceValue(): Charge
    {
        return new Charge($this->currency ?? 'MYR', $this->charge_amount_minor ?? $this->amount);
    }

    /**
     * The MYR book a use of `$localMinor` takes off: its share of what is
     * left, rounded half up; a use that empties the voucher takes all of it,
     * so the book reaches exactly 0. The identity for a MYR voucher.
     */
    public function myrShareOf(int $localMinor): int
    {
        $local = $this->localRemaining();

        return $localMinor >= $local || $local === 0
            ? $this->remaining
            : intdiv(2 * $localMinor * $this->remaining + $local, 2 * $local);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * What the admin list shows: `expired` for an active voucher past its
     * expiry, otherwise the stored status. Admin-only — appended by
     * `Admin\VoucherController`, never on a customer-facing payload.
     */
    protected function displayStatus(): Attribute
    {
        return Attribute::get(fn (): string => $this->status === 'active' && $this->isExpired() ? 'expired' : $this->status);
    }

    /**
     * Item 229: a foreign voucher as its customer holds it, formatted, beside
     * the MYR book the admin's totals read. Null for a Malaysian voucher.
     *
     * @return array{amount: string, remaining: string}|null
     */
    protected function charge(): Attribute
    {
        return Attribute::get(fn (): ?array => ! $this->isForeign() ? null : [
            'amount' => Money::format($this->faceValue()),
            'remaining' => Money::format(new Charge($this->currency, $this->localRemaining())),
        ]);
    }

    /**
     * Why this voucher cannot be paid out in cash, from its own state; null
     * when it can. `VoucherService::refundInCash()` asks it first and the
     * admin's Refund button reads it (`can_cash_refund`), so the rule lives
     * once. The checks that need a query (an open use, a late supplier
     * result) stay in the service.
     */
    public function cashRefundRefusal(): ?string
    {
        return match (true) {
            ! $this->isCustomerCash() => "Voucher {$this->code} is gift credit, not a customer's own money, so it can't be refunded in cash.",
            // ADR-154 2026-12-15 PR 5 addendum, points 1 and 4: abroad, a voucher only, so it stays non-monetary.
            $this->isForeign() => "Voucher {$this->code} is in {$this->currency}, so it can only be spent, not refunded in cash.",
            $this->status !== 'active' || $this->isExpired() => "Voucher {$this->code} is not active, so it can't be refunded.",
            $this->remaining <= 0 => "Voucher {$this->code} has no balance left to refund.",
            default => null,
        };
    }

    protected function canCashRefund(): Attribute
    {
        return Attribute::get(fn (): bool => $this->cashRefundRefusal() === null);
    }

    /**
     * ADR-024 decision #2 — every checkout that spent this voucher
     * (wallet model, may span many orders), most recent first left to
     * the caller. Distinct from `order()` (the inverse of the
     * inherited belongsTo via `order_id`) — that FK is Path B's "this
     * voucher was issued because that order failed," not "this voucher
     * was spent on that order."
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(VoucherRedemption::class);
    }

    /**
     * VCH-7 (Path B) — the failed order this voucher was issued to
     * compensate, if any (null for a standalone Path A voucher).
     */
    public function sourceOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * ADR-104 2026-10-08 addendum R11 — the one "compensation voucher"
     * definition: ADR-004 Path B (issued for an order), the source order
     * not a sandbox one. Dashboard, the Transaction Register and Reports
     * all read this; a standalone Path A voucher is a marketing promise,
     * not customer cash held.
     */
    public function scopeCompensation(Builder $query): Builder
    {
        return $query
            ->whereNotNull('vouchers.order_id')
            ->whereHas('sourceOrder', fn (Builder $q) => $q->where('is_test', false));
    }

    /** ADR-116 decision 9 — WhatsApp messages sent (or skipped) about this voucher. */
    public function customerNotifications(): HasMany
    {
        return $this->hasMany(CustomerNotification::class);
    }

    /**
     * ADR-060 PR-4d, decision 5 — the storefront brand this voucher
     * belongs to. It is redeemable only on this brand's storefront
     * (`VoucherService::assertUsable()`). Not `BelongsToAffiliate`:
     * the admin Vouchers list is deliberately cross-brand, and guest
     * checkout redeems with no affiliate session — every scope is an
     * explicit `where`, same posture as `Membership` (ADR-061 PR-B).
     */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function isCustomerCash(): bool
    {
        return $this->source === self::SOURCE_CUSTOMER_CASH;
    }

    /**
     * ADR-153 decision 1 (2026-12-07 build addendum): a marketing voucher is
     * gift credit an admin issued with no order — or a merge of such
     * vouchers, which `merge()` never mixes with anything else. A sandbox
     * order's gift voucher has an `order_id`, so it is never one. Its cost
     * sits on an envelope (`MarketingVoucherCost`), not in operating profit.
     * One an affiliate paid for is never ours (ADR-158 decision 18).
     */
    public function isMarketing(): bool
    {
        return $this->source === self::SOURCE_GIFT && $this->order_id === null && ! $this->isAffiliatePaid();
    }

    /** ADR-158 decision 16: gift credit charged to an affiliate's balance (`AffiliateVoucherCost`), frozen at issue. */
    public function isAffiliatePaid(): bool
    {
        return $this->charged_affiliate_id !== null;
    }

    public function scopeAffiliatePaid(Builder $query): Builder
    {
        return $query->whereNotNull('vouchers.charged_affiliate_id');
    }

    /** ADR-158 decision 17: the row that gave an affiliate-paid voucher's unspent part back, on a revoke or after expiry. */
    public function affiliateCloseOut(): HasOne
    {
        return $this->hasOne(LedgerEntry::class, 'reference_id')
            ->where('type', AffiliateVoucherCost::LEDGER_RETURN)
            ->where('reference_type', 'voucher')
            ->where('idempotency_key', 'like', AffiliateVoucherCost::CLOSE_OUT_KEYS);
    }

    /** The SQL twin of isMarketing(), for the Monthly Summary and the scorecard. */
    public function scopeMarketing(Builder $query): Builder
    {
        return $query->where('vouchers.source', self::SOURCE_GIFT)->whereNull('vouchers.order_id')->whereNull('vouchers.charged_affiliate_id');
    }

    /** ADR-153 decision 12: the KOL campaign a marketing voucher was given for. */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** ADR-153: the `marketing_voucher` postings that charged this voucher or returned its unspent part. */
    public function envelopePostings(): HasMany
    {
        return $this->hasMany(BudgetEnvelopePosting::class);
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'revoked_by');
    }

    /** ADR-004 2026-11-12 addendum: the bank-transfer payout that closed this voucher, if any. */
    public function cashRefund(): HasOne
    {
        return $this->hasOne(VoucherCashRefund::class);
    }

    /**
     * ADR-036 — merge audit rows where this voucher is the result
     * (the "where did this merged code come from" answer, decision 6).
     * A target voucher can have many sources; empty for a voucher
     * that was never itself the product of a merge.
     */
    public function mergesAsTarget(): HasMany
    {
        return $this->hasMany(VoucherMerge::class, 'target_voucher_id');
    }

    /**
     * The single merge that consumed this voucher as a source, if any
     * — a voucher's status flips to 'merged' at that point and it can
     * never be merged again, so at most one row exists.
     */
    public function mergeAsSource(): HasOne
    {
        return $this->hasOne(VoucherMerge::class, 'source_voucher_id');
    }

    /**
     * ADR-127 P1: what the customer could spend at `$at`, rebuilt from the
     * redemption history (`remaining` is only today's figure). A source
     * merged away by then holds nothing; its balance lives on in the target.
     * One paid out in cash by then holds nothing either (ADR-004 2026-11-12
     * addendum): the claim and the bank fall together.
     * Needs `redemptions`, `mergeAsSource` and `cashRefund` loaded.
     */
    public function balanceAsOf(CarbonInterface $at): int
    {
        if ($this->revoked_at !== null && $this->revoked_at < $at) {
            return 0;
        }

        if ($this->cashRefund !== null && $this->cashRefund->created_at < $at) {
            return 0;
        }

        if ($this->mergeAsSource !== null && $this->mergeAsSource->created_at < $at) {
            return 0;
        }

        $before = $this->redemptions->filter(fn (VoucherRedemption $r) => $r->created_at < $at);
        $restored = $before->filter(fn (VoucherRedemption $r) => $r->status === 'restored' && $r->restored_at < $at);

        return max(0, $this->amount - (int) $before->sum('amount') + (int) $restored->sum('restored_amount'));
    }

    /**
     * What the books owe for this voucher at `$at`. An expired one that is
     * still owed (scopeOutstandingAt()) is owed what it held at its expiry: a
     * restore after that already went back to the payer on its own.
     */
    public function owedAt(CarbonInterface $at): int
    {
        return $this->balanceAsOf($this->expires_at !== null && $this->expires_at < $at ? $this->expires_at : $at);
    }

    /**
     * ADR-127 invariant 9: the vouchers the books owe for at `$at` — created
     * by then, not expired, not from a sandbox order. One an affiliate paid
     * for stays owed after its expiry until its unspent part is back in that
     * affiliate's balance (ADR-158 decision 20), so the two claims move
     * together. Sum `owedAt($at)` over them. Cash Position and Reports read
     * store credit through this.
     */
    public function scopeOutstandingAt(Builder $query, CarbonInterface $at): Builder
    {
        return $query
            ->where('created_at', '<', $at)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $at)
                ->orWhere(fn (Builder $paid) => $paid->whereNotNull('vouchers.charged_affiliate_id')
                    ->whereDoesntHave('affiliateCloseOut', fn (Builder $r) => $r->where('created_at', '<', $at))))
            ->where(fn (Builder $q) => $q->whereNull('order_id')->orWhereHas('sourceOrder', fn (Builder $o) => $o->where('is_test', false)))
            ->with(['redemptions', 'mergeAsSource', 'cashRefund']);
    }
}
