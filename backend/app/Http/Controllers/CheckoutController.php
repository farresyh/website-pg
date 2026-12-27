<?php

namespace App\Http\Controllers;

use App\Http\Requests\Checkout\CreateCheckoutRequest;
use App\Http\Requests\Checkout\PreviewCheckoutTotalRequest;
use App\Models\Affiliate;
use App\Models\AffiliateGame;
use App\Models\Game;
use App\Models\Membership;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Models\PlayerValidation;
use App\Models\PromoCode;
use App\Services\Campaign\CampaignService;
use App\Services\Campaign\InvalidPromoCodeException;
use App\Services\Campaign\PromoCustomer;
use App\Services\Checkout\CheckoutAttemptClosedException;
use App\Services\Checkout\CheckoutFailedException;
use App\Services\Checkout\CheckoutInputValidator;
use App\Services\Checkout\CheckoutRequest;
use App\Services\Checkout\CheckoutService;
use App\Services\Checkout\DuplicateCheckoutAttemptException;
use App\Services\Checkout\LoginCredentials;
use App\Services\Fraud\BlacklistService;
use App\Services\Fraud\CheckoutVelocityGuard;
use App\Services\Joki\JokiCheckoutService;
use App\Services\Joki\JokiPurchase;
use App\Services\Membership\MembershipSessionTokenService;
use App\Services\Membership\MembershipStatus;
use App\Services\NightMarket\NightMarketCardUnavailableException;
use App\Services\NightMarket\NightMarketCheckout;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Chip\FpxBankRedirect;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentQr;
use App\Services\Payment\PaymentReconciliationService;
use App\Services\Payment\PaymentSurface;
use App\Services\Pricing\PaymentMethodFeeResolver;
use App\Services\Region\Region;
use App\Services\Tracking\PurchaseEvent;
use App\Services\Tracking\TrackingContextRecorder;
use App\Services\Voucher\InvalidVoucherException;
use App\Support\CustomerPhone;
use App\Support\Money;
use App\Support\PhoneNumber;
use App\Support\StorefrontBrand;
use App\Support\StorefrontRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Public, guest-checkout endpoint (ADR-011 — no Customer auth exists;
 * anyone can call this). Resolves Game/Package/Affiliate, enforces the
 * game's per-game validation_rules (ADR-005 addendum — Gamevion's
 * order endpoint has no field schema of its own, so we must know
 * whether a second field beyond Player ID is required before ever
 * reaching the supplier), re-checks player-ID validation server-side
 * when the game requires it (see assertPlayerIdIsValidated()), then
 * hands off to the already-tested
 * CheckoutService for pricing/Order-creation/payment-request logic —
 * this controller does not compute or trust any money value itself
 * (ORD-9's principle: cost/standard-selling-price come from the stored
 * Package, never from client input).
 *
 * Voucher-at-checkout (ADR-024): only `voucher_code` is ever accepted
 * from the client, passed through to CheckoutService untouched — the
 * discount amount, ownership match, and the real locked redemption are
 * all resolved server-side inside CheckoutService/VoucherService, this
 * controller never computes or trusts any of that itself either.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly PaymentGatewayFactory $gatewayFactory,
        private readonly PaymentMethodFeeResolver $fees,
        private readonly BlacklistService $blacklist,
        private readonly CheckoutVelocityGuard $velocityGuard,
        private readonly MembershipSessionTokenService $membershipSessionTokens,
        private readonly StorefrontBrand $storefrontBrand,
        private readonly CheckoutInputValidator $checkoutInputValidator,
        private readonly JokiCheckoutService $jokiCheckout,
        private readonly PaymentReconciliationService $reconciliation,
        private readonly CampaignService $campaigns,
        private readonly NightMarketCheckout $nightMarketCheckout,
        // ADR-154 2026-12-16 PR 7 addendum, points 1 and 3: the region every new order is priced in.
        private readonly StorefrontRegion $region,
    ) {}

    public function store(CreateCheckoutRequest $request, TrackingContextRecorder $tracking): JsonResponse
    {
        // ADR-028 decision 8: maintenance mode blocks new checkout
        // submissions only — browsing, order tracking, and payment/
        // webhook routes stay live on purpose, so a customer who
        // already paid can still track their order and an in-flight
        // webhook can still land and fulfil. Enforced right here, not
        // as a blanket route-group gate.
        $platformSettings = PlatformSettings::current();
        if ($platformSettings->maintenance_mode) {
            return response()->json([
                'message' => $platformSettings->maintenance_message
                    ?: 'The store is temporarily unavailable for maintenance. Please try again shortly.',
            ], 503);
        }

        $data = $request->validated();

        [$game, $package, $joki] = $this->sellableHere($data);

        // ADR-125 decision 32: a login game's player_id is set here from
        // its identifier field, before validation and the blacklist, so a
        // client-sent player_id can never sit beside a different login.
        $credentials = null;
        if ($game->isLoginGame()) {
            [$data, $credentials] = $this->resolveLoginCredentials($game, $data, $platformSettings);
        } elseif (filled($data['credentials'] ?? null)) {
            throw ValidationException::withMessages(['credentials' => ['This game does not take a login.']]);
        }

        // ADR-097 decision 19 + 2026-10-05 addendum — the same per-game
        // player-input contract every channel enforces.
        if ($error = $this->checkoutInputValidator->validate($game, $data['player_id'], $data['server_id'] ?? null)) {
            throw ValidationException::withMessages([$error['field'] => [$error['message']]]);
        }

        // Guaranteed chargeable by CreateCheckoutRequest's
        // ChargeablePaymentChannel rule — a race between validation and here
        // (channel deactivated mid-request) fails via firstOrFail(), never a
        // silent fallback to some default gateway, since that would
        // misroute a real payment.
        $paymentMethod = PaymentMethod::chargeableForChannel($data['channel_code'], PaymentSurface::Storefront, $this->region->currency())
            ->firstOrFail();
        $gateway = $this->gatewayFactory->make($paymentMethod->gateway);

        // ADR-019's checkout-level idempotency fix: any Order already
        // tagged with this key was created by an earlier request that
        // already passed every check below it (player validation,
        // blacklist/velocity) — re-running them here would be
        // redundant at best, and would double-count a velocity hit at
        // worst. This is a retry (double-click, client timeout retry)
        // of an attempt already in flight or already finished, not a
        // new checkout to re-vet.
        $payloadHash = self::payloadHash($data, $this->region->region(), $credentials, $joki);

        $existing = Order::query()->where('checkout_idempotency_key', $data['idempotency_key'])->first();
        if ($existing !== null) {
            // ADR-022 2026-11-14 addendum: a replay continues on the gateway
            // its order started on (stamped on every storefront order since
            // 2026-08-03), never on whatever the method maps to now.
            return $this->respondForExistingOrder($existing, $payloadHash, $this->gatewayFactory->make($existing->payment_gateway), $data['channel_code'], $data['channel_properties'] ?? [], $data['fpx_bank_code'] ?? null);
        }

        if (! $game->isLoginGame() && $game->player_validator_enabled && $game->player_validator_profile_id !== null) {
            $this->assertPlayerIdIsValidated($game, $data['player_id'], $data['server_id'] ?? null);
        }

        // ADR-116 2026-12-13 addendum: read once here, in the country chosen; everything below uses it.
        $customerPhone = CustomerPhone::typed($data['customer_phone'] ?? null, $data['customer_phone_country'] ?? null);

        $this->assertNotBlacklisted($data['player_id'], $data['customer_email'], $customerPhone, $request->ip());

        // ADR-060 PR-4c: the storefront brand this request belongs to,
        // resolved from `X-Storefront-Host` by the `storefront.brand`
        // middleware (falls back to `Affiliate::primary()` for the primary
        // storefront / a header-less caller). The order — and therefore
        // the ledger profit split at fulfilment — is attributed to this
        // brand, priced against its own wholesale tier + markup.
        // Membership needs BOTH the global kill-switch and this brand's
        // own toggle (ADR-061 decision 4).
        $affiliate = $this->storefrontBrand->get();
        // ADR-125 decisions 35/37: identity stays bound even when this
        // game gives no member price.
        $membershipId = $affiliate->membershipEnabledEffective($platformSettings)
            ? $this->resolveMembershipId($request, $affiliate->id)
            : null;

        $terms = $affiliate->storefrontPriceTerms();

        // ADR-118 V5/V6: who is buying — for a promo's new-customer rule and
        // for counting a KOL's returning customer.
        $promoCode = filled($data['promo_code'] ?? null) ? $data['promo_code'] : null;
        $promoCustomer = PromoCustomer::at($game, $data['customer_email'], $customerPhone?->msisdn, $data['player_id'], $data['server_id'] ?? null);
        $nightMarket = $this->nightMarketOffer($request, $data, $affiliate, $game, $package, $joki !== null, $promoCode, $platformSettings);

        if ($promoCode !== null) {
            $this->releaseAbandonedPromoCheckout($affiliate->id, $promoCustomer, $promoCode);
        }

        try {
            $order = $this->checkout->initiate(new CheckoutRequest(
                customerEmail: $data['customer_email'],
                customerName: $data['customer_name'],
                customerPhone: $customerPhone,
                playerId: $data['player_id'],
                serverId: $data['server_id'] ?? null,
                costPriceSen: $package->cost_price,
                standardSellingPriceSen: $package->standard_selling_price,
                packageMarkupPercent: (float) $package->markup_percent,
                affiliateMarkupPct: $terms['markup'],
                tierMarkupPct: $terms['tier'],
                paymentFeeConfig: $this->fees->resolve($data['channel_code'], PaymentSurface::Storefront, $this->region->currency()),
                paymentMethod: $paymentMethod->category,
                paymentGateway: $paymentMethod->gateway,
                channelCode: $data['channel_code'],
                idempotencyKey: $data['idempotency_key'],
                region: $this->region->region(),
                idempotencyPayloadHash: $payloadHash,
                channelProperties: $data['channel_properties'] ?? [],
                voucherCode: $data['voucher_code'] ?? null,
                supplierProductRef: $package->supplier_package_ref,
                gameId: $game->id,
                packageId: $package->id,
                supplierId: $package->supplier_id,
                affiliateId: $affiliate->id,
                membershipId: $membershipId,
                credentials: $credentials,
                // ADR-118 decision 4 / R13: a promo is never on top of member pricing.
                memberPricingApplies: $game->memberPricingApplies() && $promoCode === null,
                joki: $joki,
                promoCode: $promoCode,
                promoCustomer: $promoCustomer,
                nightMarket: $nightMarket,
            ), $gateway);
        } catch (DuplicateCheckoutAttemptException) {
            // Lost a genuine race — a concurrent request with the same
            // key won the INSERT between our lookup above and now.
            // Treat it exactly like the lookup had found it.
            $winner = Order::query()->where('checkout_idempotency_key', $data['idempotency_key'])->firstOrFail();

            return $this->respondForExistingOrder($winner, $payloadHash, $gateway, $data['channel_code'], $data['channel_properties'] ?? [], $data['fpx_bank_code'] ?? null);
        } catch (CheckoutAttemptClosedException $e) {
            return $this->checkoutClosedResponse($e);
        } catch (CheckoutFailedException $e) {
            // ADR-019: previously silent — no record anywhere of *why*
            // a checkout failed. game_id/package_id/channel_code are
            // enough to reproduce without logging customer PII.
            Log::warning('Checkout failed', [
                'game_id' => $game->id,
                'package_id' => $package->id,
                'channel_code' => $data['channel_code'],
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'payment' => [$e->getMessage()],
            ]);
        } catch (InvalidVoucherException) {
            // ADR-024: thrown by VoucherService::preview() before any
            // Order is created — nothing to roll back. The message is
            // deliberately generic (see preview()'s own doc comment),
            // never distinguishing "wrong owner" from "doesn't exist"
            // from the client's point of view.
            throw ValidationException::withMessages([
                'voucher_code' => ['This voucher code is not valid for this order.'],
            ]);
        } catch (InvalidPromoCodeException $e) {
            // ADR-118: thrown by the quote, before any Order is created.
            throw ValidationException::withMessages(['promo_code' => [$e->getMessage()]]);
        }

        // ADR-151 decision 12: after the order's transaction, best-effort, owned brands only.
        $tracking->record($affiliate, PurchaseEvent::SUBJECT_ORDER, $order->id, $request->validated('tracking'), $request);

        return $this->buildCheckoutResponse($order, $gateway, 201, $data['fpx_bank_code'] ?? null);
    }

    /**
     * Bug fix, 2026-08-30: read-only Package Price/Transaction Fee/
     * Voucher Discount/Total breakdown for the storefront's Order
     * Summary sidebar and Review Modal — see
     * CheckoutService::previewTotal()'s own doc comment for why this
     * exists (the displayed total never included the transaction fee
     * before this). No Order is created, no payment gateway is called,
     * no voucher is locked — matches store()'s own Game/Package
     * active-status gate, but skips player-ID validation, blacklist,
     * and velocity checks, none of which apply to a price display.
     */
    public function previewTotal(PreviewCheckoutTotalRequest $request): JsonResponse
    {
        $data = $request->validated();
        $previewPhone = PhoneNumber::canonical($data['customer_phone'] ?? null, $data['customer_phone_country'] ?? null);

        [$game, $package, $joki] = $this->sellableHere($data);

        $affiliate = $this->storefrontBrand->get();
        $platformSettings = PlatformSettings::current();
        $promoCode = filled($data['promo_code'] ?? null) ? $data['promo_code'] : null;
        // ADR-118 decision 4 / R13: a promo prices as Standard, as checkout does.
        $membershipId = $promoCode === null ? $this->membershipIdFor($request, $game, $affiliate, $platformSettings) : null;

        $terms = $affiliate->storefrontPriceTerms();
        $nightMarket = $this->nightMarketOffer($request, $data, $affiliate, $game, $package, $joki !== null, $promoCode, $platformSettings);

        try {
            $preview = $this->checkout->previewTotal(
                costPriceSen: $package->cost_price,
                standardSellingPriceSen: $package->standard_selling_price,
                packageMarkupPercent: (float) $package->markup_percent,
                affiliateMarkupPct: $terms['markup'],
                tierMarkupPct: $terms['tier'],
                affiliateId: $affiliate->id,
                paymentFeeConfig: filled($data['channel_code'] ?? null) ? $this->fees->resolve($data['channel_code'], PaymentSurface::Storefront, $this->region->currency()) : null,
                membershipId: $membershipId,
                voucherCode: $data['voucher_code'] ?? null,
                customerEmail: $data['customer_email'] ?? '',
                customerPhoneMsisdn: $previewPhone,
                region: $this->region->region(),
                pricing: $joki?->pricing,
                promoCode: $promoCode,
                promoCustomer: $promoCode === null ? null : PromoCustomer::at($game, $data['customer_email'], $previewPhone, $data['player_id'], $data['server_id'] ?? null),
                nightMarket: $nightMarket,
            );
        } catch (InvalidVoucherException) {
            // Same generic message as store()'s own catch — a voucher
            // that expired/was redeemed elsewhere between the storefront's
            // own vouchers/preview call and this totals re-fetch.
            throw ValidationException::withMessages([
                'voucher_code' => ['This voucher code is not valid for this order.'],
            ]);
        } catch (InvalidPromoCodeException $e) {
            throw ValidationException::withMessages(['promo_code' => [$e->getMessage()]]);
        }

        return response()->json([
            // ADR-154 2026-12-14 4c addendum, decision 2: every amount is a money object in
            // the region's currency (`*_money`, from `CheckoutTotalPreview::money()`).
            'member_discount_percent' => $preview->memberDiscountPercent,
            'channel_allowed' => $preview->channelAllowed,
            ...$preview->money(),
            // ADR-154 2026-12-16 PR 7b addendum, point 14: every method's fit and fee for this order.
            'methods' => $this->fees->eachOffered($preview->feeBaseMinor, PaymentSurface::Storefront, $preview->currency),
        ]);
    }

    /**
     * Idempotent-replay path for an Order already tagged with the
     * incoming request's idempotency_key (ADR-019). If it already has a
     * payment_ref, this is a replay of an attempt that already got its
     * link — the same response shape a fresh checkout returned, after
     * resume() confirms the reservation. If it doesn't, the previous attempt
     * created the Order but never reached a successful payment (gateway
     * error, or the process died in between) — retry just the payment
     * leg via CheckoutService::resume() against this same Order, never
     * a new one.
     */
    private function respondForExistingOrder(Order $order, string $payloadHash, PaymentGateway $gateway, string $channelCode, array $channelProperties, ?string $bankCode): JsonResponse
    {
        // Item 63: a replay must be the same request — the Reseller API's
        // payload-hash rule (ADR-084 PR-1 decision 5). An order from before
        // hashing has no hash and is not checked.
        if ($order->idempotency_payload_hash !== null && ! hash_equals($order->idempotency_payload_hash, $payloadHash)) {
            return response()->json([
                'code' => 'idempotency_mismatch',
                'message' => 'This checkout was already submitted with different details. Please review your order and try again.',
            ], 422);
        }

        // ADR-110 2026-10-29 addendum: never hand out the link of a purchase CHIP
        // has already ended (a cancelled bank login, then Back and Confirm again).
        // A final failure fails the order here, and resume() below closes the attempt.
        if ($order->payment_ref !== null && $order->payment_status === PaymentStatus::Pending) {
            $this->reconciliation->reconcileOrder($order, earlyCheck: true);
            $order->refresh();
        }

        // ADR-024 decision #5: an order already settled entirely by a
        // voucher has payment_ref permanently null and payment_status
        // already Paid — resume() (which calls the gateway) is neither
        // needed nor safe to call for it. Both conditions together are
        // the same "never pending, never needs the gateway" signal
        // settleWithVoucher() itself relies on.
        if ($order->payment_ref === null && $order->payment_status === PaymentStatus::Paid) {
            return $this->buildCheckoutResponse($order, $gateway, 200, $bankCode);
        }

        // ADR-024 2026-10-04 addendum decision 6: every other replay goes
        // through resume(), which reserves before a link goes back out and
        // refuses a Failed order — including one that already has a link.
        try {
            $order = $this->checkout->resume($order, $gateway, $channelCode, $channelProperties);
        } catch (CheckoutAttemptClosedException $e) {
            return $this->checkoutClosedResponse($e);
        } catch (CheckoutFailedException $e) {
            Log::warning('Checkout resume failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'payment' => [$e->getMessage()],
            ]);
        }

        return $this->buildCheckoutResponse($order, $gateway, 200, $bankCode);
    }

    /**
     * What is bought, charged and delivered — not contact details (a
     * name edited between a timed-out submit and its retry is still the
     * same order) and not the key itself. Stable field order.
     *
     * @param  array<string, mixed>  $data
     */
    private static function payloadHash(array $data, Region $region, ?LoginCredentials $credentials = null, ?JokiPurchase $joki = null): string
    {
        $payload = [];

        // ADR-154 2026-12-16 PR 7 addendum, point 6: a replay under another region
        // is a mismatch. Added only abroad, so a Malaysian order's hash is unchanged.
        if ($region !== Region::MY) {
            $payload['region'] = $region->value;
        }

        $payload += [
            'game_id' => (int) $data['game_id'],
            'package_id' => (int) $data['package_id'],
            'channel_code' => $data['channel_code'],
            'voucher_code' => $data['voucher_code'] ?? null,
            'player_id' => $data['player_id'],
            'server_id' => $data['server_id'] ?? null,
        ];

        // ADR-125 decision 40: the non-secret login fields only. The hash
        // is stored unsalted, so a password must never be in it.
        if ($credentials !== null) {
            $payload['credential_fields'] = $credentials->fields;
        }

        // ADR-126 addendum decision 8: the climb bought is part of the order.
        if ($joki !== null) {
            $payload['joki'] = [$joki->quote->from, $joki->quote->to, $joki->quote->isExpress];
        }

        // ADR-118 V7: the promo changes the price, so a replay must carry the
        // same code. Added only when present, so hashes of orders placed
        // before promo codes existed still match their replays.
        if (filled($data['promo_code'] ?? null)) {
            $payload['promo_code'] = PromoCode::normalise($data['promo_code']);
        }

        // ADR-141 decision 15: the card changes the price, so a replay must carry
        // the same one. Added only when present, as the promo code is.
        if (filled($data['night_market_card_id'] ?? null)) {
            $payload['night_market_card_id'] = (int) $data['night_market_card_id'];
        }

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * ADR-125 decisions 32 + ADR-124 decision 8: checks the login form and
     * the consent box, and sets `player_id` from the identifier field.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: LoginCredentials}
     */
    private function resolveLoginCredentials(Game $game, array $data, PlatformSettings $settings): array
    {
        if (filled($data['player_id'] ?? null) || filled($data['server_id'] ?? null)) {
            throw ValidationException::withMessages(['player_id' => ['This game takes a login, not a Player ID.']]);
        }

        if (! ($data['credential_consent'] ?? false)) {
            throw ValidationException::withMessages(['credential_consent' => ['Please agree to how your login is used.']]);
        }

        $input = (array) ($data['credentials'] ?? []);
        if ($error = $this->checkoutInputValidator->validateCredentials($game, $input)) {
            throw ValidationException::withMessages([$error['field'] => [$error['message']]]);
        }

        $credentials = LoginCredentials::fromValidatedInput($game, $input, $settings->credential_consent_text);

        return [[...$data, 'player_id' => $credentials->identifier, 'server_id' => null], $credentials];
    }

    /**
     * ADR-125 decision 37: the preview's member-pricing gate; checkout
     * passes the same switch as `memberPricingApplies`, so the review total
     * and the charge always agree.
     */
    /**
     * ADR-141 decisions 15 and 17: the card sent with this checkout, checked, or
     * null without one. A card and a promo code never go together: the promo
     * is refused by the basis anyway, but the customer gets a plain answer.
     *
     * @param  array<string, mixed>  $data
     */
    private function nightMarketOffer(Request $request, array $data, Affiliate $affiliate, Game $game, Package $package, bool $isJoki, ?string $promoCode, PlatformSettings $settings): ?NightMarketOffer
    {
        if (! filled($data['night_market_card_id'] ?? null)) {
            return null;
        }

        if ($promoCode !== null) {
            throw ValidationException::withMessages(['promo_code' => ['A promo code cannot be used with a Night Market card.']]);
        }

        try {
            return $this->nightMarketCheckout->offer((int) $data['night_market_card_id'], $request->bearerToken(), $affiliate, $this->region->region(), $game, $package, $isJoki, $settings);
        } catch (NightMarketCardUnavailableException $e) {
            throw ValidationException::withMessages(['night_market_card_id' => [$e->getMessage()]]);
        }
    }

    private function membershipIdFor(Request $request, Game $game, Affiliate $affiliate, PlatformSettings $settings): ?int
    {
        return $game->memberPricingApplies() && $affiliate->membershipEnabledEffective($settings)
            ? $this->resolveMembershipId($request, $affiliate->id)
            : null;
    }

    /**
     * A coded 422 (same `code` + `message` shape as
     * ResolveStorefrontBrand's) so the storefront can tell "this attempt
     * is closed — start a fresh, re-priced one" apart from an ordinary
     * payment error it should retry with the same idempotency key.
     */
    private function checkoutClosedResponse(CheckoutAttemptClosedException $e): JsonResponse
    {
        return response()->json([
            'code' => 'checkout_closed',
            'message' => $e->getMessage(),
        ], 422);
    }

    /**
     * Shared response shape for a fresh checkout and an idempotent
     * replay alike. ADR-024 decision #5: an order settled entirely by
     * a voucher has no payment_ref at all — calling
     * `$gateway->getPayment(null)` for it would be meaningless (no
     * gateway was ever involved), so `payment_actions` stays an empty
     * array and the storefront's own signal to skip any redirect is
     * `payment_status === "paid"` immediately in this response, rather
     * than a separate flag — a normal (non-voucher-settled) order is
     * structurally never already Paid at this point, since that only
     * ever happens later via webhook/reconciliation.
     */
    private function buildCheckoutResponse(Order $order, PaymentGateway $gateway, int $status, ?string $bankCode = null): JsonResponse
    {
        $actions = [];

        if ($order->payment_ref !== null) {
            $payment = $gateway->getPayment($order->payment_ref);
            $actions = $payment->success ? ($payment->data['actions'] ?? []) : [];

            // ADR-130: the bank the customer picked on our page, applied to
            // this response only — never stored, so a replay can pick another.
            if ($order->payment_status === PaymentStatus::Pending) {
                $actions = FpxBankRedirect::apply($actions, $bankCode);
            }
        }

        return response()->json([
            'order_number' => $order->order_number,
            // ADR-154 2026-12-14 4c addendum, decision 2: what the customer is charged, in its currency.
            'final_amount_money' => Money::json($order->expectedCharge()),
            'payment_status' => $order->payment_status,
            'payment_actions' => $actions,
            // ADR-022 2026-12-14 second addendum, decision 7: the same QR the status page shows,
            // so a replay after the QR ended never hands back a live-looking one.
            'payment_qr' => PaymentQr::forOrder($order),
        ], $status);
    }

    /**
     * ADR-027 Phase 6, base ADR decision 10: personalization happens
     * once, silently, at "Proceed to Pay" — a session-recognized member
     * gets member pricing with no extra step; anyone without a token
     * (or an invalid/expired one) checks out exactly as a guest always
     * has. Gated by the caller on `Affiliate::membershipEnabledEffective()`
     * (ADR-061 decision 4 — the global kill switch AND the brand's own
     * toggle, seeded off) — the same gate
     * `CatalogController` already applies to `member_price_sen`, so a
     * pre-launch/disabled membership feature never silently applies
     * member pricing at checkout even for an account with a still-valid
     * session token from earlier testing. Same `Authorization: Bearer` convention
     * `MembershipController::resolveEmail()` already uses — deliberately
     * not a `CreateCheckoutRequest` field, since a header (not a body
     * field the storefront must remember to set) matches how every
     * other `/membership`-authenticated call already works.
     *
     * Checks `expires_at` explicitly rather than trusting `status`
     * alone — no job anywhere yet flips a lapsed membership's `status`
     * to Expired (MembershipStatus's own doc comment describes the
     * intent, not a built mechanism), so `status` alone isn't reliable
     * proof a membership is still genuinely current.
     */
    private function resolveMembershipId(Request $request, int $affiliateId): ?int
    {
        $token = $request->bearerToken();

        if ($token === null) {
            return null;
        }

        $session = $this->membershipSessionTokens->resolve($token);

        // ADR-061 decision 5: a session token minted on another brand's
        // storefront never applies member pricing here — treated exactly
        // like a missing/expired token (silent guest fallback).
        if ($session === null || $session['affiliate_id'] !== $affiliateId) {
            return null;
        }

        return Membership::query()
            ->where('affiliate_id', $affiliateId)
            ->where('email', $session['email'])
            ->where('status', MembershipStatus::Active)
            ->where('expires_at', '>=', now())
            ->value('id');
    }

    /**
     * PlayerValidationController's `POST /api/games/{game}/validate-player`
     * only ever gated the storefront wizard's own "Proceed to Payment"
     * button client-side — a UI nicety, not a security boundary, since
     * guest checkout (ADR-011) has no session to actually own that gate.
     * A direct `POST /api/checkout` call could always skip validation
     * entirely. Re-check server-side here: the exact game/player_id
     * (/server_id) tuple must have a recent `status=valid` row, matching
     * on data rather than on any per-session token — deliberately not
     * stricter than that (founder call, 2026-07-27 audit follow-up).
     */
    private function assertPlayerIdIsValidated(Game $game, string $playerId, ?string $serverId): void
    {
        $windowMinutes = (int) config('services.player_validation.checkout_window_minutes', 30);

        $validated = PlayerValidation::query()
            ->where('game_id', $game->id)
            ->where('player_id', $playerId)
            ->where('server_id', $serverId)
            ->where('status', 'valid')
            ->where('validated_at', '>=', now()->subMinutes($windowMinutes))
            ->exists();

        if (! $validated) {
            throw ValidationException::withMessages([
                'player_id' => ['Please validate this Player ID before checking out.'],
            ]);
        }
    }

    /**
     * ADR-007 / FRAUD-2/4, per prd.md §7.1 step 5 - checked before
     * payment or supplier submission. The velocity guard is checked
     * first: an IP already over FRAUD-4's threshold is rejected
     * without even running the blacklist query, since by then it's
     * already demonstrated probing behavior regardless of whether
     * this particular attempt happens to match an entry. The rejection
     * message is deliberately generic either way - never reveals
     * *why* (blacklisted vs. rate-limited), so a real fraudster can't
     * use the response to distinguish "wrong value, try another" from
     * "you're rate-limited, wait it out."
     */
    /**
     * ADR-118 V8: the same customer (email, phone and player account all
     * equal) left an earlier promo checkout unpaid — a reload, a closed
     * CHIP tab. Ask CHIP to cancel it, then act only on CHIP's answer
     * (ADR-135 decision 5's pattern), so its redemption goes back through
     * the one failure seam and this checkout can take the code. If CHIP
     * does not confirm the cancel, the old checkout keeps the code and
     * this one is told to try again later.
     */
    private function releaseAbandonedPromoCheckout(int $brandId, PromoCustomer $customer, string $promoCode): void
    {
        $holder = $this->campaigns->abandonedCheckoutOf($brandId, $customer, $promoCode);

        if ($holder === null) {
            return;
        }

        if ($holder->payment_ref !== null && $holder->payment_gateway !== null) {
            $this->gatewayFactory->make($holder->payment_gateway)->cancelPayment($holder->payment_ref);
            $this->reconciliation->reconcileOrder($holder, earlyCheck: true);
        }

        if ($holder->fresh()->payment_status === PaymentStatus::Pending) {
            throw ValidationException::withMessages(['promo_code' => [$this->campaigns->heldElsewhere($promoCode)->message()]]);
        }

        Log::info('Abandoned promo checkout cancelled for a new one', ['order_number' => $holder->order_number]);
    }

    /**
     * 2026-09-29 audit (Wave 5 Low): CatalogController already hides a
     * game the brand turned off (`affiliate_game.is_visible = false`), but
     * a direct POST with its ids still checked out. Same rule, same table.
     */
    private function isHiddenOnThisBrand(Game $game): bool
    {
        return in_array($game->id, AffiliateGame::hiddenGameIdsFor($this->storefrontBrand->get()->id, $this->region->region()), true);
    }

    /**
     * The game and package a checkout or its review total may sell on this
     * brand. A joki game is in no catalog (ADR-126 decision 2), so instead
     * of the hidden-game rule it is gated, and priced, by
     * JokiCheckoutService; a `joki` block on any other game is refused.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Game, 1: Package, 2: ?JokiPurchase}
     */
    private function sellableHere(array $data): array
    {
        $game = Game::query()->findOrFail($data['game_id']);
        $package = Package::query()->findOrFail($data['package_id']);

        if ($package->game_id !== $game->id) {
            throw ValidationException::withMessages([
                'package_id' => ['This package does not belong to the selected game.'],
            ]);
        }

        if (! $game->is_active || ! $package->is_active || (! $game->is_joki && $this->isHiddenOnThisBrand($game))) {
            throw ValidationException::withMessages([
                'package_id' => ['This package is not currently available.'],
            ]);
        }

        if (! $game->is_joki) {
            if (filled($data['joki'] ?? null)) {
                throw ValidationException::withMessages(['joki' => ['Only a joki order takes a joki selection.']]);
            }

            return [$game, $package, null];
        }

        return [$game, $package, $this->jokiCheckout->resolve($package, (array) ($data['joki'] ?? []), $this->storefrontBrand->get(), $this->region->region())];
    }

    private function assertNotBlacklisted(string $playerId, string $email, ?CustomerPhone $phone, ?string $ip): void
    {
        if ($ip !== null && $this->velocityGuard->tooManyRecentHits($ip)) {
            throw ValidationException::withMessages([
                'player_id' => ['This order cannot be processed.'],
            ]);
        }

        $entry = $this->blacklist->check($playerId, $email, $phone?->msisdn);

        if ($entry === null) {
            return;
        }

        $this->blacklist->recordHit($entry, $playerId, $email, $phone?->raw, $ip);

        if ($ip !== null) {
            $this->velocityGuard->recordHit($ip);
        }

        Log::warning('Checkout blocked by blacklist', [
            'blacklist_entry_id' => $entry->id,
        ]);

        throw ValidationException::withMessages([
            'player_id' => ['This order cannot be processed.'],
        ]);
    }
}
