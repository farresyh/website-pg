<?php

namespace App\Http\Controllers;

use App\Console\Commands\Membership\ResetMembershipCyclesCommand;
use App\Http\Requests\Membership\SubscribeRequest;
use App\Models\Membership;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Package;
use App\Services\Membership\MembershipAttemptClosedException;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Membership\MembershipStatus;
use App\Services\Membership\MembershipSubscriptionException;
use App\Services\Membership\MembershipSubscriptionService;
use App\Services\Membership\MembershipWhatsAppReminders;
use App\Services\Payment\Charge;
use App\Services\Payment\Chip\FpxBankRedirect;
use App\Services\Pricing\MembershipPricingService;
use App\Services\Tracking\PurchaseEvent;
use App\Services\Tracking\TrackingContextRecorder;
use App\Support\Money;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-027 decision 13 / its 2026-08-29 addendum decisions 24/25: the
 * /membership dashboard's backend. Guest-callable like
 * MembershipOtpController (ADR-011's trust model), but every action
 * here requires the session token (Authorization: Bearer, issued by
 * MembershipOtpController::verify()) instead of a request body field
 * — there's no admin.role gate to reuse, and this identity isn't
 * Sanctum-backed (decision 2's own "lighter than a full account").
 *
 * ADR-055 decision 3: `plans()` is the one deliberately anonymous
 * exception on this controller — the upsell card's data source, no
 * session token needed.
 */
class MembershipController extends Controller
{
    public function __construct(
        private readonly MembershipSessionTokenService $sessionTokens,
        private readonly MembershipSubscriptionService $subscriptions,
        private readonly StorefrontBrand $brand,
        private readonly MembershipPricingService $membershipPricing,
        private readonly MembershipWhatsAppReminders $whatsAppReminders,
        private readonly StorefrontRegion $region,
    ) {}

    /**
     * ADR-055 decision 3: the public tier listing for the storefront
     * upsell card — `name`/`fee_sen`/`discount_percent` per tier, both
     * tiers (not just the top one, so /membership's own comparison UI
     * has a ready-made source), deliberately no `quota_sen`/`id`/
     * timestamps. Empty array when the kill switch is off — a single
     * contract shape the storefront can render as "no card" without a
     * 404 special case. "Kill switch" here is ADR-061 decision 4's dual
     * gate — the global master AND the storefront brand's own toggle
     * (the primary brand today; `Host`-resolved in ADR-060). Cached in the same scoped, tagged store as the
     * catalog packages (60s TTL), tagged `catalog.packages` so
     * CatalogController::forgetPackagesCacheForMembership() — already
     * flushed on every membership_plans edit and kill-switch toggle —
     * invalidates this endpoint for free.
     */
    public function plans(): JsonResponse
    {
        $enabled = $this->brand->get()->membershipEnabledEffective();

        if (! $enabled) {
            return response()->json([]);
        }

        $currency = $this->currency();
        $plans = Cache::store(config('cache.catalog_packages_store'))
            ->tags(['catalog.packages', 'catalog.public.membership.plans'])
            ->remember(
                "catalog.public.membership.plans.{$currency}",
                60,
                fn () => MembershipPlan::pricedIn($currency)
                    ->map(fn (MembershipPlan $plan) => [
                        'name' => $plan->name,
                        'fee_sen' => $plan->fee_sen,
                        'fee_money' => self::planMoney($plan, $currency)['fee_money'],
                        'discount_percent' => (float) $plan->discount_percent,
                    ])
                    ->all(),
            );

        return response()->json($plans);
    }

    /**
     * ADR-055 2026-11-07 addendum: what the signed-out /membership page
     * needs, kept apart from plans() because that one is read on every
     * page and stays narrow. Every figure comes from the seams checkout
     * and subscribe use. Prices need no brand terms: Membership only runs
     * on our own brands, which add no markup (ADR-061). The reward game
     * ("≈ N free diamonds") does depend on the brand, which may hide it (ADR-060 PR-6).
     */
    public function offer(MembershipSubscriptionService $subscriptions): JsonResponse
    {
        $brand = $this->brand->get();

        $offer = Cache::store(config('cache.catalog_packages_store'))
            ->tags(['catalog.packages', 'catalog.public.membership.offer'])
            ->remember('catalog.public.membership.offer.'.$this->currency().".{$brand->id}", 60, function () use ($subscriptions, $brand) {
                $currency = $this->currency();
                $plans = MembershipPlan::pricedIn($currency);
                $representative = $this->membershipPricing->representativePackage();

                return [
                    'plans' => $plans->map(fn (MembershipPlan $plan) => [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'fee_sen' => $plan->fee_sen,
                        'lowest_charge_sen' => $subscriptions->lowestChargeSen($plan),
                        'quota_sen' => $plan->quota_sen,
                        ...self::planMoney($plan, $currency),
                        'lowest_charge_money' => Money::json(new Charge($currency, $subscriptions->lowestChargeMinor($plan, $currency))),
                        'real_savings_percent' => $representative !== null
                            ? $this->membershipPricing->realSavingsPercent($representative, (float) $plan->discount_percent)
                            : null,
                    ])->all(),
                    'reward' => $this->membershipPricing->rewardPackages($brand->id, $this->region->region()),
                ];
            });

        // ADR-154 2026-12-16 PR 7 addendum, point 15: the reward game's prices in the region's
        // currency, converted after the cache like the catalog's (null while the region is closed).
        if ($offer['reward'] !== null) {
            $offer['reward']['packages'] = array_map(fn (array $package) => $this->region->withMoney($package, ['regular_sen']), $offer['reward']['packages']);
        }

        return response()->json([...$offer, 'is_primary_brand' => (bool) $brand->is_primary]);
    }

    /**
     * ADR-022 multi-gateway review addendum, decision 8: where a member lands
     * back from the wallet. Asks the latest attempt's own gateway once (an
     * early check), then reports that attempt's status, so a missed webhook
     * never leaves a paid member waiting for the daily sweep.
     */
    public function checkoutStatus(Request $request): JsonResponse
    {
        $session = $this->resolveSession($request);

        if ($session === null) {
            return response()->json(['message' => 'Invalid or expired session.'], 401);
        }

        $attempt = MembershipCheckoutAttempt::query()
            ->where('affiliate_id', $session['affiliate_id'])
            ->where('email', $session['email'])
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->first();

        if ($attempt?->status === MembershipCheckoutAttemptStatus::Pending) {
            $this->subscriptions->reconcileAttempt($attempt, earlyCheck: true);
            $attempt->refresh();
        }

        return response()->json(['status' => $attempt?->status->value]);
    }

    public function me(Request $request): JsonResponse
    {
        $session = $this->resolveSession($request);

        if ($session === null) {
            return response()->json(['message' => 'Invalid or expired session.'], 401);
        }

        [$affiliateId, $email] = [$session['affiliate_id'], $session['email']];

        $membership = Membership::query()
            ->with(['membershipPlan', 'affiliate'])
            ->where('affiliate_id', $affiliateId)
            ->where('email', $email)
            ->where('status', MembershipStatus::Active)
            ->first();

        return response()->json([
            // ADR-068 decision 16: the storefront pre-fills and locks the
            // checkout contact email to this, so a logged-in member's
            // orders can never be split across a mistyped address.
            'email' => $email,
            'membership' => $membership !== null ? $this->publicMembership($membership) : null,
            'order_history' => $this->orderHistory($affiliateId, $email, $membership?->id),
        ]);
    }

    /**
     * ADR-068 decision 6 — the authenticated tier list the /membership
     * subscribe view renders: full plan rows (unlike the anonymous,
     * deliberately-narrow `plans()`), plus the caller's current plan and
     * a per-plan relation so the UI can label and gate each option.
     * S15: an `expired` member is treated as having no current plan —
     * every tier reads `subscribe`, and paying runs recordFeePaid's
     * reactivate branch.
     */
    public function subscribeOptions(Request $request): JsonResponse
    {
        // ADR-080 decision 1: the brand's Membership gate is now the
        // `membership.enabled` route middleware (403 before this runs),
        // not an inline check here.
        $session = $this->resolveSession($request);

        if ($session === null) {
            return response()->json(['message' => 'Invalid or expired session.'], 401);
        }

        $current = Membership::query()
            ->where('affiliate_id', $session['affiliate_id'])
            ->where('email', $session['email'])
            ->where('status', MembershipStatus::Active)
            ->where('expires_at', '>=', now())
            ->first();

        $currentPlanId = $current?->membership_plan_id;
        $currentDiscount = $currentPlanId !== null
            ? (float) MembershipPlan::query()->whereKey($currentPlanId)->value('discount_percent')
            : null;

        // 2026-09-20 addendum: `discount_percent` is a "% cut off markup"
        // config value, not the real price-level savings a customer
        // actually gets (the mismatch that started this addendum) —
        // `real_savings_percent` is the number the subscribe screen's
        // badge must show instead, computed against the same
        // representative package + PricingService::calculate() call the
        // admin preview and the real guest checkout both use.
        $representativePackage = $this->membershipPricing->representativePackage();

        $currency = $this->currency();
        $plans = MembershipPlan::pricedIn($currency)
            ->map(fn (MembershipPlan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
                'fee_sen' => $plan->fee_sen,
                'quota_sen' => $plan->quota_sen,
                ...self::planMoney($plan, $currency),
                'discount_percent' => (float) $plan->discount_percent,
                'real_savings_percent' => $representativePackage !== null
                    ? $this->membershipPricing->realSavingsPercent($representativePackage, (float) $plan->discount_percent)
                    : null,
                'relation' => $this->planRelation($plan, $currentPlanId, $currentDiscount),
            ])
            ->all();

        return response()->json([
            'current_plan_id' => $currentPlanId,
            'plans' => $plans,
        ]);
    }

    /**
     * ADR-068 decision 5 — start a self-serve subscription payment. The
     * plan is the only thing trusted from the client (ORD-9); brand,
     * email, and the amount are all resolved server-side. Returns the
     * CHIP checkout URL for the storefront to redirect to.
     */
    public function subscribe(SubscribeRequest $request, TrackingContextRecorder $tracking): JsonResponse
    {
        // ADR-080 decision 1: the brand's Membership gate is the
        // `membership.enabled` route middleware (403 before this runs).
        $session = $this->resolveSession($request);

        if ($session === null) {
            return response()->json(['message' => 'Invalid or expired session.'], 401);
        }

        try {
            $attempt = $this->subscriptions->initiate(
                $session['affiliate_id'],
                $session['email'],
                (int) $request->validated('membership_plan_id'),
                $request->validated('payment_method'),
                $request->validated('channel_properties') ?? [],
                $request->validated('idempotency_key'),
                $this->region->region(),
            );
        } catch (MembershipAttemptClosedException $e) {
            // ADR-110 2026-10-29: same code the order checkout answers, so the storefront starts afresh.
            return response()->json(['code' => 'checkout_closed', 'message' => $e->getMessage()], 422);
        } catch (MembershipSubscriptionException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        // ADR-151 decision 12: attribution context for the membership purchase.
        $tracking->record($attempt->affiliate, PurchaseEvent::SUBJECT_MEMBERSHIP, $attempt->id, $request->validated('tracking'), $request);

        return response()->json([
            'subscription_number' => $attempt->subscription_number,
            // ADR-130: the bank applies to this response only; the stored URL stays plain.
            'checkout_url' => $attempt->status === MembershipCheckoutAttemptStatus::Pending
                ? FpxBankRedirect::applyToUrl($attempt->checkout_url, $request->validated('fpx_bank_code'))
                : $attempt->checkout_url,
            'fee_sen' => $attempt->fee_sen,
            'total_charged_sen' => $attempt->total_charged_sen,
            // ADR-154 2026-12-15 PR 5 addendum (5c): what the customer is charged, in its currency.
            'fee_money' => Money::json($attempt->feeCharge()),
            'total_charged_money' => Money::json($attempt->expectedCharge()),
        ], 201);
    }

    /** ADR-154 2026-12-16 PR 7 addendum, point 8: membership sells in the request's region. */
    private function currency(): string
    {
        return $this->region->currency();
    }

    /** @return array{fee_money: array<string, int|string>, quota_money: array<string, int|string>} */
    private static function planMoney(MembershipPlan $plan, string $currency): array
    {
        $price = $plan->priceIn($currency);

        return [
            'fee_money' => Money::json(new Charge($currency, $price['fee_minor'])),
            'quota_money' => Money::json(new Charge($currency, $price['quota_minor'])),
        ];
    }

    /**
     * @return 'renew'|'upgrade'|'downgrade'|'subscribe'
     */
    private function planRelation(MembershipPlan $plan, ?int $currentPlanId, ?float $currentDiscount): string
    {
        if ($currentPlanId === null) {
            return 'subscribe';
        }

        if ($plan->id === $currentPlanId) {
            return 'renew';
        }

        // Compare on discount %, not id — "higher tier" means the better
        // member price, which is what the anchor psychology is about
        // (ADR-027 decision 4 / decision 19's Tier 2 > Tier 1 rule).
        return (float) $plan->discount_percent > ($currentDiscount ?? 0.0) ? 'upgrade' : 'downgrade';
    }

    /**
     * ADR-061 decision 5: a session token is only honoured on the brand
     * it was issued for. The storefront brand is resolved per `Host`
     * (ADR-060, `storefront.brand` middleware; `Affiliate::primary()` when
     * no `X-Storefront-Host`); a token from another brand resolves to
     * `null` here, exactly like an expired one.
     *
     * @return array{affiliate_id: int, email: string}|null
     */
    private function resolveSession(Request $request): ?array
    {
        $token = $request->bearerToken();
        $session = $token !== null ? $this->sessionTokens->resolve($token) : null;

        if ($session === null || $session['affiliate_id'] !== $this->brand->get()->id) {
            return null;
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function publicMembership(Membership $membership): array
    {
        return [
            'tier_name' => $membership->membershipPlan->name,
            'status' => $membership->status->value,
            'expires_at' => $membership->expires_at->toISOString(),
            'cycle_started_at' => $membership->cycle_started_at->toISOString(),
            // ADR-154 2026-12-16 PR 7b addendum, point 13: a quota applies only in its own region.
            'region' => $membership->regionEnum()->value,
            'quota_remaining_sen' => $membership->quota_remaining_minor,
            // Point 8: the quota is held in the membership's own currency.
            'quota_remaining_money' => Money::json(new Charge($membership->regionEnum()->currency(), $membership->quota_remaining_minor)),
            'quota_resets_at' => $this->quotaResetsAt($membership)?->toISOString(),
            'whatsapp_reminder' => $this->whatsAppReminder($membership),
        ];
    }

    /**
     * ADR-027 2026-12-07 addendum, decision 4: when an empty quota refills —
     * the first daily cycle reset (`daily()`, 00:00 UTC) once CYCLE_DAYS have
     * passed. Null when the pass ends before then: it never refills.
     */
    private function quotaResetsAt(Membership $membership): ?CarbonInterface
    {
        $resetsAt = $membership->cycle_started_at->copy()->utc()->addDays(ResetMembershipCyclesCommand::CYCLE_DAYS)->ceilDay();

        return $resetsAt->lessThanOrEqualTo($membership->expires_at) ? $resetsAt : null;
    }

    /**
     * ADR-068 2026-11-29 addendum, decisions 6, 20–21: the dashboard's
     * "Remind me on WhatsApp". The code goes only to this verified member,
     * and only while an opt-in is possible and not already on.
     *
     * @return array{available: bool, on: bool, opt_in_code: string|null}
     */
    private function whatsAppReminder(Membership $membership): array
    {
        $available = $this->whatsAppReminders->canOptIn($membership);
        $on = $available && $this->whatsAppReminders->activeSubscription($membership) !== null;

        return [
            'available' => $available,
            'on' => $on,
            'opt_in_code' => $available && ! $on ? $membership->whatsapp_opt_in_code : null,
        ];
    }

    /**
     * Decision 25's dashboard scope — free from Decision 3's existing
     * Order.customer_email match, no new linkage table. Same narrow,
     * customer-safe field subset as TrackOrderController::show().
     *
     * ADR-068 decision 17: match on customer_email OR membership_id, not
     * email alone. Orders have carried membership_id since ADR-027
     * Phase 6, so an order bought as this member surfaces even when its
     * contact email differs — a legacy order, or one placed before
     * decision 16 bound the checkout email.
     *
     * @return array<int, array<string, mixed>>
     */
    private function orderHistory(int $affiliateId, string $email, ?int $membershipId): array
    {
        return Order::query()
            ->with(['game:id,name,slug', 'package:id,name'])
            ->where('affiliate_id', $affiliateId)
            ->where(function ($query) use ($email, $membershipId): void {
                $query->where('customer_email', $email);

                if ($membershipId !== null) {
                    $query->orWhere('membership_id', $membershipId);
                }
            })
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (Order $order) => [
                'order_number' => $order->order_number,
                'game' => $order->game !== null ? ['name' => $order->game->name, 'slug' => $order->game->slug] : null,
                'package_name' => $order->package?->name,
                'final_amount' => $order->final_amount,
                'final_amount_money' => Money::json($order->chargeMoney()['final']),
                'payment_status' => $order->payment_status->value,
                'delivery_status' => $order->delivery_status->value,
                'created_at' => $order->created_at?->toISOString(),
            ])
            ->all();
    }
}
