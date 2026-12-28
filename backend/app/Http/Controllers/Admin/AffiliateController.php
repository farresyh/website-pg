<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignAffiliateTierRequest;
use App\Http\Requests\Admin\StoreAffiliateRequest;
use App\Http\Requests\Admin\StoreAffiliateUserRequest;
use App\Http\Requests\Admin\UpdateAffiliateRequest;
use App\Http\Requests\Admin\UpdateAffiliateStatusRequest;
use App\Http\Requests\Admin\UpdateDomainPaymentsApprovalRequest;
use App\Models\Affiliate;
use App\Models\AffiliateDomain;
use App\Models\AffiliateImpersonationSession;
use App\Models\AffiliateMarkupChange;
use App\Models\AffiliateMembershipTier;
use App\Models\AffiliateUser;
use App\Models\Game;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Affiliate\AffiliateInviteService;
use App\Services\Affiliate\AffiliateStatus;
use App\Services\Affiliate\AffiliateSubscriptionService;
use App\Services\Affiliate\AffiliateTierFeeService;
use App\Services\Affiliate\Domain\AffiliateDomainService;
use App\Services\Affiliate\Domain\DomainProviderException;
use App\Services\Affiliate\PaymentsApprovedNotice;
use App\Services\Auth\AccountOwnerType;
use App\Services\Auth\PortalEmailCheck;
use App\Services\Cache\NextRevalidation;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Membership\MembershipStatus;
use App\Services\Partner\PartnerReadinessService;
use App\Services\Seo\IndexNow;
use App\Services\Voucher\AffiliateVoucherCost;
use App\Services\Withdrawal\WithdrawalStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ADR-058 58b (RES-1..3, RES-5, RES-6): super_admin-only Affiliate
 * Management. Same role tier as Settings / Blacklist / Membership —
 * route-level `admin.role:super_admin` is the gate, this controller
 * assumes it already ran.
 *
 * Impersonation (RES-4) lives in AffiliateImpersonationController; the
 * `affiliate_membership_tiers` CRUD lives in
 * AffiliateMembershipTierController. Affiliate balances are always derived
 * from the ledger (ADR-002) — there is no balance column.
 */
class AffiliateController extends Controller
{
    /**
     * ADR-061 decision 8 / ADR-126 addendum decision 1: capabilities only
     * an internal brand (`is_owned`) may switch on; forced off otherwise.
     */
    private const OWNED_BRAND_SWITCHES = ['membership_enabled', 'joki_enabled', 'night_market_enabled'];

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AffiliateSubscriptionService $subscriptions,
        private readonly AffiliateInviteService $invites,
        private readonly AffiliateTierFeeService $tierFees,
        private readonly AffiliateDomainService $domains,
        private readonly PartnerReadinessService $readiness,
        private readonly PaymentsApprovedNotice $paymentsNotice,
    ) {}

    /**
     * RES-1: the affiliate table. Earnings balance is batched into one
     * grouped ledger query, not one per row.
     */
    public function index(): JsonResponse
    {
        $affiliates = Affiliate::query()
            ->with(['subscription.tier' => fn ($q) => $q->withTrashed()])
            // A reseller-wallet order is its Reseller's, not the primary brand's (ADR-086 2026-10-25 addendum).
            ->withCount(['orders' => fn ($q) => $q->whereNull('wallet_reseller_id')])
            ->withCount(['memberships as active_membership_count' => fn ($q) => $q->where('status', MembershipStatus::Active)])
            ->orderByDesc('is_primary')->orderBy('business_name')
            ->get();

        $balances = $this->ledger->balances(LedgerOwnerType::Affiliate, $affiliates->pluck('id')->all());
        // ADR-133 decision 18: the platform's own brand is not a partner, so it has no readiness.
        $readiness = $this->readiness->forAffiliates($affiliates->reject(fn (Affiliate $a) => $a->is_primary));

        return response()->json([
            'affiliates' => $affiliates->map(fn (Affiliate $r) => $this->rowShape($r, $balances[$r->id] ?? 0)
                + ['readiness' => isset($readiness[$r->id]) ? $readiness[$r->id]->toSummary() : null])->all(),
        ]);
    }

    public function show(Affiliate $affiliate): JsonResponse
    {
        return response()->json($this->detailShape($affiliate));
    }

    /**
     * RES-2: create the Affiliate row + its first affiliate_user (null
     * password → set-password invite), optionally assign an initial
     * wholesale tier. The user create + invite send are wrapped in the
     * same transaction as the affiliate create; an email failure rolls the
     * whole thing back so the admin retries cleanly rather than being
     * left with a half-created affiliate.
     */
    public function store(StoreAffiliateRequest $request): JsonResponse
    {
        $data = $request->validated();

        // ADR-061 decision 8: consumer Membership is an internal-brand-only
        // capability — a third-party affiliate can never turn it on, so the
        // toggle is ignored unless "our own brand" is set.
        // ADR-126 addendum decision 1: Joki follows the same rule.
        $isOwned = (bool) ($data['is_owned'] ?? false);
        $ownedOnly = [];
        foreach (self::OWNED_BRAND_SWITCHES as $key) {
            $ownedOnly[$key] = $isOwned && (bool) ($data[$key] ?? false);
        }
        // ADR-154 decision 2: a region abroad is switched on for an owned brand only.
        $ownedOnly['regions'] = $isOwned ? array_values($data['regions'] ?? []) : [];

        // ADR-061 2026-10-30 addendum decisions 3 and 5: an owned brand has
        // no brand markup and no wholesale tier — it prices as the platform.
        if ($isOwned && ! empty($data['tier_id'])) {
            throw $this->ownedBrandHasNoTier();
        }
        $data['markup_pct'] = $isOwned ? 0 : $data['markup_pct'];
        $this->assertMarkupWithinCeiling($isOwned, $data);

        $affiliate = DB::transaction(function () use ($data, $request, $isOwned, $ownedOnly) {
            $affiliate = Affiliate::query()->create([
                'business_name' => $data['business_name'],
                'contact_name' => $data['contact_name'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'markup_pct' => $data['markup_pct'],
                'max_markup_pct' => $data['max_markup_pct'] ?? null,
                'status' => AffiliateStatus::Active,
                'is_owned' => $isOwned,
                ...$ownedOnly,
                'notes' => $data['notes'] ?? null,
            ]);

            $user = AffiliateUser::query()->create([
                'owner_type' => AccountOwnerType::Affiliate->value,
                'owner_id' => $affiliate->id,
                'name' => $data['user_name'],
                'email' => $data['user_email'],
                'password' => null,
                'is_active' => true,
            ]);

            if (! empty($data['tier_id'])) {
                $tier = AffiliateMembershipTier::query()->findOrFail($data['tier_id']);
                $this->subscriptions->assignTier($affiliate, $tier, $request->user()->id, 'Initial tier (RES-2)');
            }

            $this->invites->sendInvite($user);

            return $affiliate;
        });

        Log::info('Affiliate created', [
            'affiliate_id' => $affiliate->id,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json($this->detailShape($affiliate->fresh()), 201);
    }

    /** RES-3: edit business details + markup ceiling + brand/membership flags. */
    public function update(UpdateAffiliateRequest $request, Affiliate $affiliate): JsonResponse
    {
        $data = $request->validated();

        // ADR-061 decision 8: only an internal brand may carry consumer
        // Membership. Resolve `is_owned` first (may be unchanged), then
        // force the toggle off for a third-party affiliate. The primary
        // affiliate is `is_owned` by definition (decision 3) — it cannot
        // be un-owned while it is the fallback tenant.
        $isOwned = $affiliate->is_primary
            || (array_key_exists('is_owned', $data) ? (bool) $data['is_owned'] : (bool) $affiliate->is_owned);
        $ownedOnly = [];
        foreach (self::OWNED_BRAND_SWITCHES as $key) {
            $ownedOnly[$key] = $isOwned && (array_key_exists($key, $data) ? (bool) $data[$key] : (bool) $affiliate->{$key});
        }
        $ownedOnly['regions'] = $isOwned ? array_values($data['regions'] ?? $affiliate->regions ?? []) : [];

        // ADR-061 2026-10-30 addendum decisions 3 and 4: an owned brand's
        // stored markup is forced to 0, and every admin markup change leaves
        // an audit row (the append-only history stays true).
        $oldMarkup = (float) $affiliate->markup_pct;
        $newMarkup = $isOwned ? 0.0 : (float) $data['markup_pct'];
        $this->assertMarkupWithinCeiling($isOwned, $data);

        $affiliate->update([
            'business_name' => $data['business_name'],
            'contact_name' => $data['contact_name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'markup_pct' => $newMarkup,
            'max_markup_pct' => $data['max_markup_pct'] ?? null,
            'is_owned' => $isOwned,
            ...$ownedOnly,
            'notes' => $data['notes'] ?? null,
        ]);

        if (number_format($newMarkup, 2) !== number_format($oldMarkup, 2)) {
            $admin = $request->user();
            AffiliateMarkupChange::create([
                'affiliate_id' => $affiliate->id,
                'old_pct' => $oldMarkup,
                'new_pct' => $newMarkup,
                'source' => 'admin',
                'changed_by_id' => $admin->id,
                'changed_by_label' => trim($admin->name.' <'.$admin->email.'>'),
                'created_at' => now(),
            ]);
        }

        // The public catalog caches the primary brand's markup into every
        // game's `price_from_sen` / package price (CatalogController::
        // sellingPriceSen) and gates member pricing on the effective
        // Membership flag — all must be re-derived when any of them changes.
        // `is_owned` and the ceiling change the price too (an owned brand has
        // no tier or markup; the markup is held to its ceiling — ADR-061
        // 2026-10-30 addendum decision 10).
        if ($affiliate->wasChanged(['markup_pct', 'max_markup_pct', 'membership_enabled', 'is_owned'])) {
            CatalogController::forgetPackagesCacheForMembership();
            CatalogController::forgetIndexCache();
        }

        // ADR-126 decision 1: the storefront's "Joki Rank" menu and /joki read this brand's switch.
        // ADR-141 decision 3: so does Night Market, through the branding capabilities.
        // ADR-154 decision 2: the storefront's region routes read the brand's regions.
        if ($affiliate->wasChanged(['joki_enabled', 'night_market_enabled', 'regions'])) {
            NextRevalidation::purge();
        }
        // ADR-140 2026-12-17 addendum (2), decision 8: a region opening on the primary is a set of new pages.
        if ($affiliate->is_primary && $affiliate->wasChanged('regions')) {
            IndexNow::submit(['/', ...Game::query()->where('is_active', true)->orderBy('slug')->pluck('slug')->map(fn (string $slug) => '/order/'.$slug)->all()]);
        }

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * ADR-061 2026-10-31 addendum: a blank ceiling opens no markup, so a
     * third-party brand without one must have 0 (`gte:markup_pct` holds it
     * under a set ceiling). An owned brand's markup is forced to 0 anyway.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMarkupWithinCeiling(bool $isOwned, array $data): void
    {
        if (! $isOwned && ($data['max_markup_pct'] ?? null) === null && (float) $data['markup_pct'] > 0) {
            throw ValidationException::withMessages([
                'markup_pct' => ['Set a max markup first: with no ceiling the brand cannot add a markup.'],
            ]);
        }
    }

    /** ADR-061 2026-10-30 addendum decision 5: a tier would not move any price of an owned brand. */
    private function ownedBrandHasNoTier(): ValidationException
    {
        return ValidationException::withMessages([
            'tier_id' => ['An owned brand prices as the platform and has no wholesale tier.'],
        ]);
    }

    /** RES-3 / ADR-056 decision 8: assign or change the wholesale tier. */
    public function assignTier(AssignAffiliateTierRequest $request, Affiliate $affiliate): JsonResponse
    {
        if ($affiliate->is_owned) {
            throw $this->ownedBrandHasNoTier();
        }

        $tier = AffiliateMembershipTier::query()->findOrFail($request->validated('tier_id'));

        $this->subscriptions->assignTier(
            $affiliate,
            $tier,
            $request->user()->id,
            $request->validated('note'),
        );

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * ADR-056 decision 6: trigger this affiliate's tier-fee charge now
     * instead of waiting for the scheduled run — debits earnings, or
     * starts/continues grace if earnings are short.
     */
    public function chargeTierFee(Affiliate $affiliate): JsonResponse
    {
        $subscription = $affiliate->tierSubscription();

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'tier' => ['This affiliate has no wholesale-tier subscription to charge.'],
            ]);
        }

        $this->tierFees->chargeCycle($subscription);

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * ADR-056 decision 3/6: reactivation is an explicit admin action.
     * Brings a grace/lapsed subscription back to active with a fresh
     * 30-day cycle (does not itself charge the fee).
     */
    public function reactivateSubscription(Affiliate $affiliate): JsonResponse
    {
        $subscription = $affiliate->tierSubscription();

        if ($subscription === null) {
            throw ValidationException::withMessages([
                'tier' => ['This affiliate has no wholesale-tier subscription to reactivate.'],
            ]);
        }

        $this->subscriptions->reactivate($subscription);

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /** Add another staff login to an existing affiliate (+ invite). */
    public function storeUser(StoreAffiliateUserRequest $request, Affiliate $affiliate): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $affiliate) {
            $user = AffiliateUser::query()->create([
                'owner_type' => AccountOwnerType::Affiliate->value,
                'owner_id' => $affiliate->id,
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => null,
                'is_active' => true,
            ]);

            $this->invites->sendInvite($user);
        });

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /** ADR-058 2026-11-12 addendum: the invite for a user with no password yet, a reset link otherwise. */
    public function resendInvite(Affiliate $affiliate, AffiliateUser $affiliateUser): JsonResponse
    {
        abort_unless(
            $affiliateUser->owner_type === AccountOwnerType::Affiliate && $affiliateUser->owner_id === $affiliate->id,
            404,
        );

        return response()->json(['message' => $this->invites->sendInviteOrReset($affiliateUser)]);
    }

    /** ADR-159 decision 8: only after confirming on the affiliate's registered WhatsApp number. */
    public function releaseHold(Request $request, Affiliate $affiliate, AffiliateUser $affiliateUser, PortalEmailCheck $check): JsonResponse
    {
        abort_unless(
            $affiliateUser->owner_type === AccountOwnerType::Affiliate && $affiliateUser->owner_id === $affiliate->id,
            404,
        );

        $check->releaseHold($affiliateUser);

        Log::info('Portal password-reset hold ended early', ['affiliate_id' => $affiliate->id, 'affiliate_user_id' => $affiliateUser->id, 'admin_user_id' => $request->user()->id]);

        return response()->json(['message' => 'The 24-hour wait has ended for this login.']);
    }

    /**
     * ADR-060 addendum section F: admin break-glass — force a provider
     * re-check of one custom domain (for a stuck row or a support
     * ticket). There is deliberately no admin add-domain path.
     */
    public function recheckDomain(Affiliate $affiliate, AffiliateDomain $affiliateDomain): JsonResponse
    {
        abort_unless($affiliateDomain->affiliate_id === $affiliate->id, 404);

        try {
            $this->domains->recheck($affiliateDomain);
        } catch (DomainProviderException $e) {
            throw ValidationException::withMessages(['domain' => [$e->getMessage()]]);
        }

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * ADR-131 decision 21: approve (or revoke) a domain for CHIP payments. CHIP approves a branded
     * domain in writing first; this is where that is recorded. Behind step-up.
     */
    public function updateDomainPaymentsApproval(UpdateDomainPaymentsApprovalRequest $request, Affiliate $affiliate, AffiliateDomain $affiliateDomain): JsonResponse
    {
        abort_unless($affiliateDomain->affiliate_id === $affiliate->id, 404);

        // ADR-060 second 2026-10-30 addendum decision 4: a redirect twin takes no payment, so there is nothing to approve.
        if ($affiliateDomain->isRedirectTwin()) {
            throw ValidationException::withMessages(['domain' => ['A www redirect takes no payments, so it needs no approval.']]);
        }

        $approved = $request->validated('approved');
        $wasApproved = $affiliateDomain->paymentsApproved();
        $affiliateDomain->update([
            'payments_approved_at' => $approved ? now() : null,
            'payments_approved_by' => $approved ? $request->user()->id : null,
        ]);

        Log::info('Affiliate domain payments approval changed', [
            'affiliate_id' => $affiliate->id,
            'domain_id' => $affiliateDomain->id,
            'hostname' => $affiliateDomain->hostname,
            'approved' => $approved,
            'admin_user_id' => $request->user()->id,
        ]);

        // ADR-133 decision 17: only the move from not approved to approved is news to the affiliate.
        if ($approved && ! $wasApproved) {
            $this->paymentsNotice->send($affiliateDomain);
        }

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * ADR-060 addendum section F: admin break-glass — remove one custom
     * domain (abuse, or an affiliate request). Detaches at the provider
     * and deletes the row; primary fails over if needed.
     */
    public function removeDomain(Affiliate $affiliate, AffiliateDomain $affiliateDomain): JsonResponse
    {
        abort_unless($affiliateDomain->affiliate_id === $affiliate->id, 404);

        try {
            $this->domains->remove($affiliateDomain);
        } catch (DomainProviderException $e) {
            throw ValidationException::withMessages(['domain' => [$e->getMessage()]]);
        }

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * RES-5: activate / deactivate. Deactivating ends any live impersonation
     * and suspends every custom domain (ADR-060 addendum section G), in one
     * transaction. Reactivating re-checks the suspended domains with the
     * hosting provider, a network call, so it runs after the commit.
     *
     * ADR-058 2026-11-16 addendum: the primary affiliate is the storefront's
     * own brand and the fallback tenant, so it cannot be switched off.
     */
    public function updateStatus(UpdateAffiliateStatusRequest $request, Affiliate $affiliate): JsonResponse
    {
        $status = AffiliateStatus::from($request->validated('status'));

        if ($status === AffiliateStatus::Inactive && $affiliate->is_primary) {
            throw ValidationException::withMessages([
                'status' => ['The primary affiliate cannot be deactivated.'],
            ]);
        }

        DB::transaction(function () use ($affiliate, $status) {
            $affiliate->update(['status' => $status]);

            if ($status === AffiliateStatus::Inactive) {
                $this->endImpersonationSessions($affiliate, 'affiliate_deactivated');
                $this->domains->suspendAll($affiliate);
            }
        });

        if ($status === AffiliateStatus::Active) {
            $this->domains->resumeAll($affiliate);
        }

        Log::info('Affiliate status changed', [
            'affiliate_id' => $affiliate->id,
            'status' => $status->value,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json($this->detailShape($affiliate->fresh()));
    }

    /**
     * RES-6: soft-delete only, and only when there is nothing owed — the
     * earnings balance is exactly zero and no withdrawal is pending or
     * approved-but-uncompleted. Every custom domain is torn down at the
     * hosting provider first (ADR-060 addendum section G); a provider
     * failure aborts the delete so it is never left half-done.
     *
     * ADR-061 decision 8: the primary affiliate is the console/job/migration
     * fallback tenant and can never be deleted. A non-primary `is_owned`
     * brand (a future internal brand, or one being sold off) follows the
     * normal rules below.
     */
    public function destroy(Affiliate $affiliate): JsonResponse
    {
        if ($affiliate->is_primary) {
            throw ValidationException::withMessages([
                'affiliate' => ['The primary affiliate cannot be deleted.'],
            ]);
        }

        $balance = $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliate->id);
        if ($balance !== 0) {
            throw ValidationException::withMessages([
                'affiliate' => ["This affiliate has a non-zero earnings balance ({$balance} sen). Settle it before deleting."],
            ]);
        }

        $hasOpenWithdrawal = DB::table('withdrawals')
            ->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->where('owner_id', $affiliate->id)
            ->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Approved->value])
            ->exists();

        if ($hasOpenWithdrawal) {
            throw ValidationException::withMessages([
                'affiliate' => ['This affiliate has a pending or approved withdrawal. Complete or reject it before deleting.'],
            ]);
        }

        // ADR-158: an open promo, or an unpaid order still using one, can yet move this balance.
        if (app(AffiliateFunds::class)->heldSen($affiliate->id) > 0) {
            throw ValidationException::withMessages([
                'affiliate' => ['This affiliate has an event promo that still holds money. End it and let its open orders finish before deleting.'],
            ]);
        }

        // ADR-158: its unspent part would come back to an affiliate that is gone.
        if (app(AffiliateVoucherCost::class)->affiliateHasOpenVouchers($affiliate->id)) {
            throw ValidationException::withMessages([
                'affiliate' => ['A customer can still use a voucher this affiliate paid for. Revoke it or wait until it is spent or expires, before deleting.'],
            ]);
        }

        try {
            $this->domains->removeAllForDelete($affiliate);
        } catch (DomainProviderException $e) {
            throw ValidationException::withMessages([
                'affiliate' => ['A custom domain could not be removed from the hosting provider ('.$e->getMessage().'). Try again, or contact support.'],
            ]);
        }

        $this->endImpersonationSessions($affiliate, 'affiliate_deleted');

        $affiliate->update(['status' => AffiliateStatus::Inactive]);
        $affiliate->delete();

        Log::info('Affiliate soft-deleted', ['affiliate_id' => $affiliate->id]);

        return response()->json(['message' => 'Affiliate deleted.']);
    }

    private function endImpersonationSessions(Affiliate $affiliate, string $reason): void
    {
        $sessions = AffiliateImpersonationSession::query()
            ->where('affiliate_id', $affiliate->id)
            ->whereNull('ended_at')
            ->get();

        foreach ($sessions as $session) {
            if ($session->personal_access_token_id !== null) {
                DB::table('personal_access_tokens')->where('id', $session->personal_access_token_id)->delete();
            }
            $session->update(['ended_at' => now(), 'ended_reason' => $reason]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function detailShape(Affiliate $affiliate): array
    {
        $affiliate->load([
            'users',
            'customDomains',
            'tierChanges.admin:id,name',
            'subscription.tier' => fn ($q) => $q->withTrashed(),
            'tierChanges.fromTier' => fn ($q) => $q->withTrashed(),
            'tierChanges.toTier' => fn ($q) => $q->withTrashed(),
        ]);
        $affiliate->loadCount('orders');
        $affiliate->loadCount(['memberships as active_membership_count' => fn ($q) => $q->where('status', MembershipStatus::Active)]);

        return [
            'affiliate' => $this->rowShape($affiliate, $this->ledger->balance(LedgerOwnerType::Affiliate, $affiliate->id)),
            'domains' => $affiliate->customDomains
                ->sortByDesc('is_primary')->values()
                ->map(fn (AffiliateDomain $d) => [
                    'id' => $d->id,
                    'hostname' => $d->hostname,
                    'status' => $d->status->value,
                    'is_primary' => $d->is_primary,
                    'redirects_to' => $d->isRedirectTwin() ? $affiliate->customDomains->firstWhere('id', $d->redirects_to_domain_id)?->hostname : null,
                    'payments_approved' => $d->paymentsApproved(),
                    'payments_approved_at' => $d->payments_approved_at?->toIso8601String(),
                    'provider' => $d->provider,
                    'provider_managed' => $d->provider_ref !== null,
                    'last_checked_at' => $d->last_checked_at?->toIso8601String(),
                    'verified_at' => $d->verified_at?->toIso8601String(),
                    'last_error' => $d->last_error,
                ])->all(),
            'users' => $affiliate->users->map(fn (AffiliateUser $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'is_active' => $u->is_active,
                'last_login_at' => $u->last_login_at,
                'invite_pending' => $u->password === null,
                'actions_held_until' => $u->actions_held_until?->isFuture() ? $u->actions_held_until : null,
            ])->all(),
            'tier_changes' => $affiliate->tierChanges->sortByDesc('created_at')->values()->map(fn ($c) => [
                'id' => $c->id,
                'from_tier' => $c->fromTier?->name,
                'to_tier' => $c->toTier?->name,
                'admin' => $c->admin?->name,
                'note' => $c->note,
                'created_at' => $c->created_at,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowShape(Affiliate $affiliate, int $earningsBalanceSen): array
    {
        // An owned brand has no tier (ADR-061 2026-10-30 addendum decision 5), whatever row is left over.
        $subscription = $affiliate->is_owned ? null : $affiliate->subscription;

        return [
            'id' => $affiliate->id,
            'business_name' => $affiliate->business_name,
            'contact_name' => $affiliate->contact_name,
            'email' => $affiliate->email,
            'phone' => $affiliate->phone,
            'markup_pct' => $affiliate->markup_pct,
            'max_markup_pct' => $affiliate->max_markup_pct,
            'status' => $affiliate->status->value,
            'notes' => $affiliate->notes,
            'is_owned' => (bool) $affiliate->is_owned,
            'is_primary' => (bool) $affiliate->is_primary,
            'membership_enabled' => (bool) $affiliate->membership_enabled,
            'joki_enabled' => (bool) $affiliate->joki_enabled,
            'night_market_enabled' => (bool) $affiliate->night_market_enabled,
            'regions' => $affiliate->regions ?? [],
            // ADR-080 decision 4: the admin form warns before Membership
            // is turned off on a brand that still has active members.
            'active_membership_count' => (int) ($affiliate->active_membership_count ?? 0),
            'deleted_at' => $affiliate->deleted_at,
            'orders_count' => $affiliate->orders_count ?? 0,
            'earnings_balance_sen' => $earningsBalanceSen,
            'subscription' => $subscription === null ? null : [
                'status' => $subscription->status->value,
                'tier_id' => $subscription->affiliate_membership_tier_id,
                'tier_name' => $subscription->tier?->name,
                'monthly_fee_sen' => $subscription->tier?->monthly_fee_sen,
                'markup_percent' => $subscription->tier?->markup_percent,
                'current_period_started_at' => $subscription->current_period_started_at,
                'next_charge_at' => $subscription->next_charge_at,
                'grace_until' => $subscription->grace_until,
            ],
        ];
    }
}
