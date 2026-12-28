<?php

namespace App\Models;

use App\Services\Auth\AccountOwnerType;
use App\Services\PartnerApplication\PartnerApplicationStatus;
use App\Services\Reseller\ResellerDeactivationReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ADR-072/073: a prepaid-wallet wholesale buyer — the Reseller API
 * (ADR-074) and Reseller Bot (ADR-075) channels' shared account shape.
 * Distinct from `Affiliate` (whitelabel storefront partner): this entity
 * only ever spends against a deposited balance, never earns. No
 * `balance` column — always derived from `LedgerEntry` (ADR-002), owner
 * type `LedgerOwnerType::ResellerWallet`.
 *
 * `is_active` (ADR-072 decision 9) is the account-level kill switch; it
 * does not freeze the wallet balance itself. Since ADR-142 it is not
 * fillable: its one writer is ResellerAccountStatus, which records the
 * reason and the history. Soft-delete
 * mirrors `Affiliate`'s own precedent (order history, once PR-D lands,
 * must outlive a "deleted" reseller).
 */
class Reseller extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'business_name',
        'contact_name',
        'email',
        'phone',
        'reseller_tier_id',
        'rebate_eligible',
        'notes',
        'balance_cap_sen',
        'internal_reason',
        'portal_ordering_pilot',
    ];

    /** Mirrors the column default (a new account is active), so a model fresh from create() reads the same as the row. */
    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'deactivation_reason' => ResellerDeactivationReason::class,
        'deactivated_at' => 'datetime',
        'rebate_eligible' => 'boolean',
        'balance_cap_sen' => 'integer',
        'portal_ordering_pilot' => 'boolean',
    ];

    /** ADR-142 decision 15: every change of `is_active`, newest first. */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(ResellerStatusChange::class)->latest('id');
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(ResellerTier::class, 'reseller_tier_id');
    }

    /** ADR-139 decision 7: the one tier change waiting for its 1st (KL), if any. */
    public function pendingTierChange(): HasOne
    {
        return $this->hasOne(ResellerWalletTierChange::class)->whereNull('applied_at');
    }

    /** ADR-133: the application this account was approved from, if it came through the KYC form. */
    public function partnerApplication(): HasOne
    {
        return $this->hasOne(PartnerApplication::class);
    }

    /**
     * ADR-133 2026-12-23 addendum, decision 11: a self-serve account that pressed Pay and has not
     * paid yet. Derived from its application (`awaiting_payment` until the first paid top-up), never
     * a stored column. Kept out of the rebate broadcasts and counted apart in the admin list.
     */
    public function scopeOnboarding(Builder $query): void
    {
        $query->whereHas('partnerApplication', fn ($q) => $q->where('status', PartnerApplicationStatus::AwaitingPayment));
    }

    public function scopeNotOnboarding(Builder $query): void
    {
        $query->whereDoesntHave('partnerApplication', fn ($q) => $q->where('status', PartnerApplicationStatus::AwaitingPayment));
    }

    /** ADR-074 decision 1: this account's Reseller API credentials, live and test (`is_test`, ADR-161). */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ResellerApiKey::class);
    }

    /** ADR-075 decision 2: this account's linked Reseller Bot WhatsApp groups. */
    public function whatsAppGroups(): HasMany
    {
        return $this->hasMany(WhatsAppGroup::class, 'owner_id')->where('owner_type', WhatsAppGroup::OWNER_RESELLER);
    }

    /** ADR-084 PR-3 decision 4: this account's live delivery-webhook endpoint. */
    public function webhook(): HasOne
    {
        return $this->hasOne(ResellerWebhook::class)->where('is_test', false);
    }

    /** ADR-161 decision 6: where the events of its own test orders go. */
    public function testWebhook(): HasOne
    {
        return $this->hasOne(ResellerWebhook::class)->where('is_test', true);
    }

    public function webhookFor(bool $isTest): ?ResellerWebhook
    {
        return $isTest ? $this->testWebhook : $this->webhook;
    }

    /** ADR-084 PR-3 decision 4: the (order, event) delivery log behind the dead-letter view, for live or for test orders. */
    public function webhookDeliveriesFor(bool $isTest): HasMany
    {
        return $this->hasMany(ResellerWebhookDelivery::class)->whereHas('order', fn ($q) => $q->where('is_test', $isTest));
    }

    /**
     * PR-G: this account's portal login user(s) — `affiliate_users` rows
     * with `owner_type = 'reseller'`. Mirrors `Affiliate::users()`'s own
     * scoped `hasMany` (no Eloquent morphTo, see `AffiliateUser`'s own
     * doc comment for why).
     */
    public function users(): HasMany
    {
        return $this->hasMany(AffiliateUser::class, 'owner_id')
            ->where('owner_type', AccountOwnerType::Reseller->value);
    }
}
