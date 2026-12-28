<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignResellerTierRequest;
use App\Http\Requests\Admin\CloseResellerRequest;
use App\Http\Requests\Admin\StoreInternalResellerRequest;
use App\Http\Requests\Admin\StoreResellerUserRequest;
use App\Http\Requests\Admin\UpdateResellerBalanceCapRequest;
use App\Http\Requests\Admin\UpdateResellerRequest;
use App\Http\Requests\Admin\UpdateResellerStatusRequest;
use App\Models\AffiliateUser;
use App\Models\PlatformSettings;
use App\Models\Reseller;
use App\Models\ResellerStatusChange;
use App\Services\Affiliate\AffiliateInviteService;
use App\Services\Auth\AccountOwnerType;
use App\Services\Auth\PortalEmailCheck;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Partner\PartnerReadinessService;
use App\Services\PartnerApplication\PartnerApplicationStatus;
use App\Services\Reseller\ResellerAccountStatus;
use App\Services\Reseller\ResellerClosureService;
use App\Services\Reseller\ResellerDeactivationReason;
use App\Services\Reseller\ResellerProvisioningService;
use App\Services\Reseller\ResellerTierChangeService;
use App\Services\Reseller\ResellerTopupInsights;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ADR-072/073 PR-B: super_admin-only Reseller (prepaid-wallet) account
 * management — register account, assign tier, activate/deactivate.
 * Wallet balance is always derived from the ledger (ADR-002) — there is
 * no balance column.
 *
 * PR-G: `storeUser()`/`resendInvite()` add this account's portal login
 * (ADR-072 decision 5) — reuses `AffiliateInviteService` (generalized
 * for `owner_type`), same shape `Admin\AffiliateController`'s own
 * staff-login actions already use. Registration itself stays
 * admin-created, no self-serve signup (PR-G planning addendum decision 1).
 */
class ResellerController extends Controller
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AffiliateInviteService $invites,
        private readonly ResellerProvisioningService $provisioning,
        private readonly ResellerClosureService $closures,
        private readonly PartnerReadinessService $readiness,
        private readonly ResellerTierChangeService $tierChanges,
        private readonly ResellerAccountStatus $accountStatus,
        private readonly ResellerTopupInsights $topups,
    ) {}

    /** ADR-131 decision 4: the platform default cap, read once per request, not once per row. */
    private ?int $defaultBalanceCapSen = null;

    public function index(): JsonResponse
    {
        $resellers = Reseller::query()
            ->with(['tier' => fn ($q) => $q->withTrashed(), 'pendingTierChange.toTier'])
            ->withExists('partnerApplication')
            ->withExists(['partnerApplication as onboarding' => fn ($q) => $q->where('status', PartnerApplicationStatus::AwaitingPayment)])
            ->orderBy('business_name')
            ->get();

        $balances = $this->ledger->balances(LedgerOwnerType::ResellerWallet, $resellers->pluck('id')->all());

        $readiness = $this->readiness->forResellers($resellers);
        $topups = $this->topups->forResellers($balances);

        $settings = PlatformSettings::current();

        return response()->json([
            'resellers' => $resellers->map(fn (Reseller $r) => $this->rowShape($r, $balances[$r->id] ?? 0)
                + ['readiness' => $readiness[$r->id]->toSummary(), 'topups' => $topups[$r->id]])->all(),
            // ADR-073 2026-12-28 addendum: top-ups over the last 30 days.
            'topup_summary' => $this->topups->summary(),
            // ADR-142 decision 25: the page shows whether auto-deactivation is on.
            'portal_ordering_open' => (bool) $settings->portal_ordering_open,
            'dormancy' => ['enabled' => $settings->reseller_dormancy_enabled, 'days' => $settings->reseller_dormancy_days],
        ]);
    }

    public function show(Reseller $reseller): JsonResponse
    {
        $reseller->load(['tier' => fn ($q) => $q->withTrashed(), 'users', 'statusChanges.admin:id,name'])->loadExists('partnerApplication');

        return response()->json($this->rowShape($reseller, $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id)) + [
            // ADR-142 decision 26: every status change, newest first; a null admin is the dormancy job.
            'status_history' => $reseller->statusChanges->map(fn (ResellerStatusChange $c) => [
                'is_active' => $c->is_active,
                'reason' => $c->reason?->value,
                'admin_name' => $c->admin?->name,
                'at' => $c->created_at->toIso8601String(),
            ])->all(),
        ]);
    }

    /** ADR-133 decision 12(c): a test or internal account, no KYC on file. Behind step-up. */
    public function storeInternal(StoreInternalResellerRequest $request): JsonResponse
    {
        $data = $request->validated();
        $reseller = $this->provisioning->provision(['internal_reason' => $data['reason']] + $data);

        Log::info('Internal reseller account created', [
            'reseller_id' => $reseller->id,
            'admin_user_id' => $request->user()->id,
            'reason' => $data['reason'],
        ]);

        return response()->json($this->rowShape($reseller->fresh(['tier', 'users']), 0), 201);
    }

    public function update(UpdateResellerRequest $request, Reseller $reseller): JsonResponse
    {
        $data = $request->validated();

        $reseller->update([
            'business_name' => $data['business_name'],
            'contact_name' => $data['contact_name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json($this->rowShape($reseller->fresh(), $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id)));
    }

    /**
     * ADR-139 decision 7 (revises ADR-073 decision 1's immediate swap): a
     * reseller's first tier is immediate; a change waits for the next 1st
     * (KL). The row returns the pending change.
     */
    public function assignTier(AssignResellerTierRequest $request, Reseller $reseller): JsonResponse
    {
        $this->tierChanges->change($reseller, (int) $request->validated('reseller_tier_id'), $request->user()->id);

        return response()->json($this->rowShape($reseller->fresh(), $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id)));
    }

    /**
     * ADR-072 decision 9, ADR-142 decision 15: activate / deactivate through
     * the one status seam, which records the reason (`manual`) and who. Does
     * not freeze or zero the Purchase Balance.
     */
    public function updateStatus(UpdateResellerStatusRequest $request, Reseller $reseller): JsonResponse
    {
        $adminId = $request->user()->id;

        $request->validated('is_active')
            ? $this->accountStatus->reactivate($reseller, $adminId)
            : $this->accountStatus->deactivate($reseller, ResellerDeactivationReason::Manual, $adminId);

        return response()->json($this->rowShape($reseller->fresh(), $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id)));
    }

    /** ADR-131 decision 12: what would stop a closure, and what it would refund, without changing anything. */
    public function closeCheck(Reseller $reseller): JsonResponse
    {
        $blockers = $this->closures->blockers($reseller);

        return response()->json([
            // ADR-139 decision 15: balance_sen = refund + unspent rebate (forfeited).
            ...$this->closures->refundable($reseller),
            'blockers' => $blockers,
            'can_close' => $blockers === [],
        ]);
    }

    /**
     * ADR-131 decisions 12-16: the only way to remove a Reseller. The refund was sent by bank
     * transfer first; this records it and closes the account. Behind step-up.
     */
    public function close(CloseResellerRequest $request, Reseller $reseller): JsonResponse
    {
        $refunded = $this->closures->close(
            $reseller,
            $request->user()->id,
            $request->validated('transferred_on'),
            $request->validated('bank_reference'),
        );

        return response()->json(['message' => 'Account closed.', 'refunded_sen' => $refunded]);
    }

    /**
     * PR-G: add a portal login for this Reseller account. Mirrors
     * `AffiliateController::storeUser()` exactly — null password, the
     * new user gets the set-password invite.
     */
    public function storeUser(StoreResellerUserRequest $request, Reseller $reseller): JsonResponse
    {
        $data = $request->validated();

        $this->provisioning->addPortalUser($reseller, $data['name'], $data['email']);

        return response()->json($this->rowShape(
            $reseller->fresh(['tier' => fn ($q) => $q->withTrashed(), 'users']),
            $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id),
        ));
    }

    /** ADR-058 2026-11-12 addendum: the invite for a user with no password yet, a reset link otherwise. */
    public function resendInvite(Reseller $reseller, AffiliateUser $affiliateUser): JsonResponse
    {
        abort_unless(
            $affiliateUser->owner_type === AccountOwnerType::Reseller && $affiliateUser->owner_id === $reseller->id,
            404,
        );

        return response()->json(['message' => $this->invites->sendInviteOrReset($affiliateUser)]);
    }

    /** ADR-159 decision 8: only after confirming on the reseller's registered WhatsApp number. */
    public function releaseHold(Request $request, Reseller $reseller, AffiliateUser $affiliateUser, PortalEmailCheck $check): JsonResponse
    {
        abort_unless(
            $affiliateUser->owner_type === AccountOwnerType::Reseller && $affiliateUser->owner_id === $reseller->id,
            404,
        );

        $check->releaseHold($affiliateUser);

        Log::info('Portal password-reset hold ended early', ['reseller_id' => $reseller->id, 'affiliate_user_id' => $affiliateUser->id, 'admin_user_id' => $request->user()->id]);

        return response()->json(['message' => 'The 24-hour wait has ended for this login.']);
    }

    /** ADR-131 decision 4: set (or clear, with null) one reseller's balance-cap override. Behind step-up. */
    public function updateBalanceCap(UpdateResellerBalanceCapRequest $request, Reseller $reseller): JsonResponse
    {
        $reseller->update(['balance_cap_sen' => $request->validated('balance_cap_sen')]);

        Log::info('Reseller balance cap changed', [
            'reseller_id' => $reseller->id,
            'balance_cap_sen' => $reseller->balance_cap_sen,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json($this->rowShape($reseller->fresh(), $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id)));
    }

    /** ADR-159 decision 17: let this one reseller order in the portal before it opens for all. Behind step-up. */
    public function updatePortalOrdering(Request $request, Reseller $reseller): JsonResponse
    {
        $reseller->update($request->validate(['portal_ordering_pilot' => ['required', 'boolean']]));

        Log::info('Reseller portal ordering pilot changed', [
            'reseller_id' => $reseller->id,
            'pilot' => $reseller->portal_ordering_pilot,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json($this->rowShape($reseller->fresh(), $this->ledger->balance(LedgerOwnerType::ResellerWallet, $reseller->id)));
    }

    /**
     * @return array<string, mixed>
     */
    private function rowShape(Reseller $reseller, int $walletBalanceSen): array
    {
        return [
            'id' => $reseller->id,
            'business_name' => $reseller->business_name,
            'contact_name' => $reseller->contact_name,
            'email' => $reseller->email,
            'phone' => $reseller->phone,
            'reseller_tier_id' => $reseller->reseller_tier_id,
            'tier_name' => $reseller->tier?->name,
            'markup_percent' => $reseller->tier?->markup_percent,
            'pending_tier_change' => ($pending = $reseller->pendingTierChange) === null ? null : [
                'to_tier_id' => $pending->to_tier_id,
                'to_tier_name' => $pending->toTier?->name,
                'effective_on' => $pending->effective_on->toDateString(),
            ],
            'is_active' => (bool) $reseller->is_active,
            // ADR-142 decision 26: why and since when it is off (null while active).
            'deactivation_reason' => $reseller->deactivation_reason?->value,
            'deactivated_at' => $reseller->deactivated_at?->toIso8601String(),
            'notes' => $reseller->notes,
            // ADR-133 decision 12: "on file" when approved from an application whose data is still
            // held; an internal account has none; any other was collected outside the system.
            'kyc' => match (true) {
                (bool) ($reseller->partner_application_exists ?? $reseller->partnerApplication()->exists()) => 'on_file',
                $reseller->internal_reason !== null => 'none',
                default => 'outside_system',
            },
            'internal_reason' => $reseller->internal_reason,
            // ADR-133 2026-12-23 addendum, decision 11: a self-serve account not paid yet (hidden by default).
            'onboarding' => (bool) ($reseller->onboarding ?? Reseller::query()->whereKey($reseller->id)->onboarding()->exists()),
            'deleted_at' => $reseller->deleted_at,
            'wallet_balance_sen' => $walletBalanceSen,
            'balance_cap_sen' => $reseller->balance_cap_sen,
            'effective_balance_cap_sen' => $reseller->balance_cap_sen
                ?? ($this->defaultBalanceCapSen ??= (int) PlatformSettings::current()->balance_cap_default_sen),
            // ADR-139 decision 36: changed only through PATCH rebate-eligibility.
            'rebate_eligible' => (bool) $reseller->rebate_eligible,
            'portal_ordering_pilot' => (bool) $reseller->portal_ordering_pilot,
            'users' => $reseller->relationLoaded('users')
                ? $reseller->users->map(fn (AffiliateUser $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'is_active' => $u->is_active,
                    'last_login_at' => $u->last_login_at,
                    'invite_pending' => $u->password === null,
                    'actions_held_until' => $u->actions_held_until?->isFuture() ? $u->actions_held_until : null,
                ])->all()
                : [],
        ];
    }
}
