<?php

namespace App\Models;

use App\Services\Affiliate\AffiliateDomainStatus;
use App\Services\Affiliate\AffiliateStatus;
use App\Services\Auth\AccountOwnerType;
use App\Services\Region\Region;
use App\Services\Region\RegionalProduct;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRD §8: a branded storefront owner. Every storefront — ours and
 * third-party — is a row here, treated uniformly (ADR-061, superseding
 * ADR-013's magic-string discriminator). Our own brands carry `is_owned`;
 * exactly one of those is `is_primary` (the console/job/migration
 * fallback tenant, never deletable). No `balance` column: balance is
 * always derived from LedgerEntry (ADR-002).
 *
 * Soft-deletes since ADR-058 58b (RES-6): an `orders.affiliate_id` FK
 * points here and that history must outlive a "deleted" affiliate.
 */
class Affiliate extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'business_name',
        'contact_name',
        'email',
        'phone',
        'markup_pct',
        'max_markup_pct',
        'status',
        'is_owned',
        'is_primary',
        'membership_enabled',
        'joki_enabled',
        'night_market_enabled',
        'regions',
        'notes',
        // The bank fields are deliberately not fillable: their one writer is
        // AffiliateBankDetailsService, which records every change and tells
        // the affiliate and the admins (ADR-058 2026-11-16 addendum).
    ];

    /** Mirrors the column default, so a model fresh from create() reads the same as the row. */
    protected $attributes = [
        'status' => 'active',
    ];

    protected $casts = [
        'status' => AffiliateStatus::class,
        'markup_pct' => 'decimal:2',
        'max_markup_pct' => 'decimal:2',
        'is_owned' => 'boolean',
        // Stored as `1` on the single primary row and `NULL` on every
        // other affiliate (portable nullable-unique — see the
        // add_ownership_flags_to_affiliates_table migration). The cast
        // makes reads a clean bool; no write path may ever persist
        // `false`/`0` here or it collides with the real primary.
        'is_primary' => 'boolean',
        'membership_enabled' => 'boolean',
        'joki_enabled' => 'boolean',
        'night_market_enabled' => 'boolean',
        'regions' => 'array',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * ADR-061 decision 5 / ADR-080 decision 4: consumer memberships that
     * belong to this brand. Used for the admin `active_membership_count`
     * that warns before Membership is turned off on a brand that still
     * has active members.
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * ADR-060 (2026-09-06 "domain lifecycle" addendum): the custom
     * domains attached to this brand's storefront. Does NOT include the
     * primary affiliate's own hostnames — those are deploy config
     * (`STOREFRONT_PRIMARY_HOSTS`), never rows (PR-3 addendum).
     */
    public function customDomains(): HasMany
    {
        return $this->hasMany(AffiliateDomain::class);
    }

    /**
     * ADR-072 decision 5 / PR-G: `affiliate_users` is polymorphic now
     * (`owner_type`/`owner_id`, no more a plain `affiliate_id` FK) — a
     * scoped `hasMany` (matching this codebase's existing "no Eloquent
     * morphTo" idiom, see AffiliateUser's own doc comment) rather than
     * Eloquent's `morphMany()`.
     */
    public function users(): HasMany
    {
        return $this->hasMany(AffiliateUser::class, 'owner_id')
            ->where('owner_type', AccountOwnerType::Affiliate->value);
    }

    /** ADR-056: one subscription row per affiliate (its `affiliate_id` is unique). */
    public function subscription(): HasOne
    {
        return $this->hasOne(AffiliateSubscription::class);
    }

    /** ADR-058 58b (RES-3): append-only wholesale-tier assignment history. */
    public function tierChanges(): HasMany
    {
        return $this->hasMany(AffiliateTierChange::class);
    }

    /** ADR-060 PR-6: append-only `markup_pct` change history (Q17). */
    public function markupChanges(): HasMany
    {
        return $this->hasMany(AffiliateMarkupChange::class);
    }

    /** ADR-060 PR-6: per-brand catalog visibility rows (absent = visible). */
    public function gameVisibilities(): HasMany
    {
        return $this->hasMany(AffiliateGame::class);
    }

    /** ADR-060 PR-6: this brand's own hero slides (null-`affiliate_id` slides are global). */
    public function heroSlides(): HasMany
    {
        return $this->hasMany(HeroSlide::class);
    }

    /**
     * ADR-061: the single fallback tenant for any context with no `Host`
     * to resolve a brand from — console commands, queue jobs, migrations,
     * and admin screens not yet made brand-aware. Exactly one row carries
     * `is_primary` (DB-enforced), so `sole()` is correct: it throws on 0
     * (environment never seeded — a loud, actionable failure) or >1 (the
     * nullable-unique index was bypassed) rather than silently creating or
     * picking a row the way the old `platformOwner()` firstOrCreate did.
     *
     * ADR-028 decision 9 / ADR-061: this is the one place every "resolve
     * the platform's own storefront" call site points at. ADR-060 replaces
     * these calls with `Host` resolution in the storefront-config and
     * pricing paths; `primary()` stays only for the non-`Host` contexts
     * above.
     */
    /** RES-5: the one reading of the activate/deactivate switch. */
    public function isActive(): bool
    {
        return $this->status === AffiliateStatus::Active;
    }

    public static function primary(): self
    {
        return static::query()->where('is_primary', true)->sole();
    }

    /**
     * ADR-120 decision 2: the one place a brand's public storefront
     * origin is resolved — canonical tags, sitemap, robots, llms.txt,
     * JSON-LD, and customer-message links. The platform brand's
     * hostnames are deploy config (`STOREFRONT_URL`); an affiliate's is
     * its active primary domain, else its first active one (a row can
     * keep a stale primary flag mid-failover), else the platform's.
     * Never the request host — an alias (`www.`) must not self-canonicalise.
     */
    public function canonicalOrigin(): string
    {
        $platform = rtrim((string) config('services.storefront.url'), '/');

        if ($this->is_primary) {
            return $platform;
        }

        $host = AffiliateDomain::withoutAffiliateScope()
            ->servable()
            ->where('affiliate_id', $this->id)
            ->where('status', AffiliateDomainStatus::Active->value)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->value('hostname');

        return $host !== null ? 'https://'.$host : $platform;
    }

    /**
     * ADR-133 decision 13: the one answer to "can the monthly payout reach this affiliate". The
     * payout plan, the portal's withdrawal screen and the readiness checklist all call it.
     */
    public function hasBankDetails(): bool
    {
        return $this->bank_name !== null && $this->bank_account_no !== null && $this->bank_account_holder !== null;
    }

    /**
     * The tier subscription this brand pays for — null for an owned brand,
     * which has no tier (ADR-061 2026-10-30 addendum decision 5), even if a
     * leftover row exists. What the portal shows as "your plan".
     */
    public function tierSubscription(): ?AffiliateSubscription
    {
        return $this->is_owned ? null : $this->subscription()->with('tier')->first();
    }

    /**
     * ADR-061 2026-10-30 addendum, decision 2: the one place a storefront's
     * pricing terms are decided — `tier` is the wholesale-tier markup (null
     * = the standard chain) and `markup` is the brand's own margin, already
     * held to its ceiling (a null `max_markup_pct` opens no markup: a
     * ceiling of 0, ADR-061 2026-10-31 addendum).
     *
     * An owned brand is the platform under another name: no tier and no
     * markup whatever the row stores, so it prices exactly as the primary
     * brand and every margin is `platform_profit`. Checkout, checkout
     * preview, the catalog, voucher preview and the portal's preview read
     * this; nothing prices from `markup_pct` or a subscription directly.
     *
     * A third-party brand gets its tier while the subscription grants the
     * wholesale rate, `active` OR `grace` (ADR-056: grace is not lapsed, a
     * few days' billing lag must not re-price a real brand). Lapsed, no
     * subscription or no tier row is null, which `OrderPricingResolver` and
     * `PricingService::calculateForAffiliate()` treat as the standard guest
     * chain. Needs `subscription.tier` loaded; `ResolveStorefrontBrand`
     * eager-loads it.
     *
     * @return array{tier: ?float, markup: float}
     */
    public function storefrontPriceTerms(): array
    {
        if ($this->is_owned) {
            return ['tier' => null, 'markup' => 0.0];
        }

        $subscription = $this->subscription;
        $tier = $subscription?->grantsWholesaleRate() ? $subscription->tier : null;
        $markup = (float) $this->markup_pct;

        return [
            'tier' => $tier === null ? null : (float) $tier->markup_percent,
            'markup' => min($markup, (float) ($this->max_markup_pct ?? 0)),
        ];
    }

    /**
     * ADR-158 decisions 9 and 16: an event promo or an admin's voucher on this
     * brand is paid from its own balance. Asked once, when either is made, and
     * frozen on it.
     */
    public function paysForDiscounts(): bool
    {
        return ! $this->is_owned;
    }

    /**
     * ADR-126 addendum decision 1: the global Joki switch AND this brand's
     * own `joki_enabled`, on an owned brand only (the admin forces it off
     * elsewhere; checked again here so no stale row sells joki).
     */
    public function jokiEnabledEffective(?JokiSetting $settings = null): bool
    {
        return $this->is_owned && $this->joki_enabled && ($settings ?? JokiSetting::current())->is_enabled;
    }

    /**
     * ADR-061 decisions 4 and 8: consumer Membership (ADR-027) is live for a
     * storefront only when BOTH the global master kill-switch
     * (`PlatformSettings.membership_enabled` — flipped off everywhere
     * during an incident) AND this brand's own `membership_enabled` are
     * true, on an owned brand only (the admin forces it off elsewhere;
     * checked again here so no stale row sells membership). Callers that
     * already hold the settings row pass it in to avoid a second lookup.
     */
    /**
     * ADR-141 decisions 1 and 3: Night Market copies Joki's gate — the global
     * switch AND this brand's own `night_market_enabled`, on an owned brand
     * only, read from the flag so a future owned brand needs no code change.
     */
    public function nightMarketEnabledEffective(?PlatformSettings $settings = null): bool
    {
        return $this->is_owned && $this->night_market_enabled && ($settings ?? PlatformSettings::current())->night_market_enabled;
    }

    /**
     * ADR-154 decision 2 (2026-12-16 PR 7 addendum, point 2): the one rule for
     * where this brand sells. Malaysia always; a foreign region only for an
     * owned brand an admin switched it on for.
     */
    public function sellsIn(Region $region): bool
    {
        return $region === Region::MY
            || ($this->is_owned && in_array($region->value, $this->regions ?? [], true));
    }

    /**
     * ADR-091 2026-12-28 addendum: the pages that recruit resellers speak for the
     * company, so they are the primary brand's, never another owned brand's.
     * `is_owned` says whose money a sale is, not who the company is. Resellers are
     * Malaysia's (ADR-154 decision 5).
     */
    public function recruitsResellersIn(Region $region): bool
    {
        return $this->is_primary === true && $region->sells(RegionalProduct::ResellerPriceList);
    }

    public function membershipEnabledEffective(?PlatformSettings $settings = null): bool
    {
        $global = ($settings ?? PlatformSettings::current())->membership_enabled;

        return $this->is_owned && $this->membership_enabled && $global;
    }
}
