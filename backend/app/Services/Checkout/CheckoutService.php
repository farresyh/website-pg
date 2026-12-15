<?php

namespace App\Services\Checkout;

use App\Jobs\FulfillOrderJob;
use App\Models\Membership;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Campaign\CampaignService;
use App\Services\Campaign\PromoCustomer;
use App\Services\Campaign\PromoQuote;
use App\Services\Membership\MembershipQuotaService;
use App\Services\NightMarket\NightMarketCardService;
use App\Services\NightMarket\NightMarketOffer;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Order\DuplicateOrderException;
use App\Services\Order\OrderDraft;
use App\Services\Order\OrderFactory;
use App\Services\Order\PaymentStatus;
use App\Services\Order\PlacedVia;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Pricing\CheckoutTotal;
use App\Services\Pricing\CheckoutTotalService;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Pricing\PaymentAmountOutsideLimitsException;
use App\Services\Pricing\PaymentMethodFeeConfig;
use App\Services\Pricing\PricingBasis;
use App\Services\Pricing\PricingResolution;
use App\Services\Region\Region;
use App\Services\Region\RegionClosedException;
use App\Services\Region\RegionPrice;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\VoucherPreview;
use App\Services\Voucher\VoucherService;
use App\Support\BrandIdentity;
use App\Support\StorefrontBrand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Orchestrates checkout INITIATION only — pricing through creating the
 * payment request. Everything after payment confirmation (supplier
 * delivery) is a separate concern: App\Services\Fulfillment\
 * OrderFulfillmentService. This split mirrors the domain itself —
 * payment_status and delivery_status are two independent state
 * machines (ORD-11) — not an arbitrary abstraction.
 */
final class CheckoutService
{
    public function __construct(
        private readonly OrderPricingResolver $pricingResolver,
        private readonly CheckoutTotalService $checkoutTotal,
        private readonly OrderFactory $orderFactory,
        private readonly VoucherService $vouchers,
        private readonly MembershipQuotaService $membershipQuota,
        private readonly StorefrontBrand $storefrontBrand,
        private readonly CampaignService $campaigns,
        private readonly CustomerNotificationService $notifications,
        // A default for the hand-built test fixtures; it has no dependencies (ADR-141 decision 15).
        private readonly NightMarketCardService $nightMarketCards = new NightMarketCardService,
    ) {}

    /**
     * Deliberately NOT wrapped in one DB transaction spanning the
     * payment-gateway call: the Order is created and committed FIRST.
     * If the gateway call then fails, or the connection drops right
     * after it succeeds, the failure mode is the safe direction — an
     * Order stuck at Pending with no payment_ref, recoverable by
     * retry — rather than the dangerous direction a wrapping
     * transaction would risk: a real, payable CHIP purchase link
     * existing with no matching Order anywhere in the system if the
     * transaction rolled back after CHIP had already accepted it.
     *
     * $gateway is caller-resolved (CheckoutController looks up the
     * matched PaymentMethod row's `gateway` column via
     * PaymentGatewayFactory) rather than constructor-injected — kept
     * this shape through ADR-022's 2026-09-01 addendum even though CHIP
     * is the only gateway, so a future multi-region ADR that re-adds a
     * second one needs no change here (see the payment_methods
     * migration's doc comment).
     */
    public function initiate(CheckoutRequest $request, PaymentGateway $gateway): Order
    {
        $region = RegionPrice::at($request->region, now());

        // ADR-126 decision 8: a joki order arrives already priced (Fixed).
        $listed = $request->joki?->pricing ?? $this->pricingResolver->resolveStorefront(
            $request->costPriceSen,
            $request->standardSellingPriceSen,
            $request->packageMarkupPercent,
            $request->affiliateMarkupPct,
            $request->tierMarkupPct,
            self::memberPricedIn($region, $request->memberPricingApplies ? $request->membershipId : null),
            self::nightMarketIn($region, $request->nightMarket),
        );

        [$promo, $pricing] = $this->applyPromo($request->promoCode, $request->promoCustomer, $request->affiliateId, $listed);

        // ADR-068 decision 16: a logged-in member's order is attributed
        // to their OTP-verified membership email, never a contact address
        // typed into checkout — identity is not trusted from the client
        // (the ORD-9 principle). Resolved from the membership id alone, so
        // an out-of-quota member (standard-priced fallback,
        // $pricing->membershipId === null) still gets their email bound.
        // Name and phone stay as typed — a member legitimately tops up for
        // other people.
        // ADR-141 decision 2: a Night Market order is the verified card holder's, the same way.
        $customerEmail = $this->resolveMemberEmail($request->membershipId)
            ?? ($pricing->basis === PricingBasis::NightMarket ? $request->nightMarket?->email : null)
            ?? $request->customerEmail;

        $price = $this->price(
            $listed,
            $pricing,
            $request->voucherCode,
            $customerEmail,
            $request->customerPhone?->msisdn,
            $request->paymentFeeConfig,
            $request->affiliateId,
            $region,
        );
        $fullyCoveredByVoucher = $price->fullyCoveredByVoucher;
        $booking = $price->booking;

        // ADR-131 decision 20: before the Order row exists (no orphan Pending order), and
        // only when a CHIP payment will follow (a voucher that covers it all calls no gateway).
        if (! $fullyCoveredByVoucher) {
            $this->storefrontBrand->assertPaymentsEnabled();
        }

        // ADR-019 idempotency finding: the checkout path never relies on
        // a gateway-side idempotency-key header. A retried gateway call
        // *within* this one initiate() reuses the same order_number as
        // its reference, so a gateway that dedupes on reference (CHIP's
        // `reference` field — verify the exact collision behaviour via
        // app:chip-smoke-test before trusting it) won't create a second
        // live purchase. The gap that didn't close on its own — a
        // retried POST /api/checkout HTTP request (customer double-click,
        // client-side timeout retry) calling initiate() again from
        // scratch with a brand-new order_number each time — is closed by
        // $request->idempotencyKey below: stamped onto the Order at
        // creation (not after payment succeeds), under a DB-level unique
        // constraint, so a genuinely concurrent duplicate request fails
        // fast at the INSERT rather than ever reaching the gateway a
        // second time.
        try {
            $order = $this->orderFactory->create(new OrderDraft(
                pricing: $booking->pricing,
                idempotencyKey: $request->idempotencyKey,
                idempotencyPayloadHash: $request->idempotencyPayloadHash,
                customerEmail: $customerEmail,
                customerName: $request->customerName,
                customerPhone: $request->customerPhone,
                playerId: $request->playerId,
                serverId: $request->serverId,
                affiliateId: $request->affiliateId,
                // M-6, 2026-09-29 audit: a full-cover order used to be
                // stamped Paid right here, before the voucher's own
                // redeem() lock ever ran — settleWithVoucher() below is
                // now the real commit checkpoint (mirrors decision #1's
                // "lock only after the gateway confirms success", with
                // redeem() itself standing in for the gateway since a
                // full-cover order never calls one).
                paymentStatus: PaymentStatus::Pending,
                paidAt: null,
                // §16 item 70: no gateway runs on a full cover, so the
                // channel picked at checkout would be a false label in
                // Order Detail and the Reports Payment Methods tab.
                paymentMethod: $fullyCoveredByVoucher ? 'voucher' : $request->paymentMethod,
                placedVia: PlacedVia::Storefront,
                gameId: $request->gameId,
                packageId: $request->packageId,
                supplierId: $request->supplierId,
                supplierProductRef: $request->supplierProductRef,
                voucherId: $price->voucherPreview?->voucherId,
                voucherDiscountSen: $booking->voucherDiscountSen,
                transactionFeeSen: $booking->transactionFeeSen,
                finalAmountSen: $booking->finalAmountSen,
                charge: $booking->charge,
                affiliateMarkupPct: $request->affiliateMarkupPct,
                paymentGateway: $request->paymentGateway,
                channelCode: $request->channelCode,
                credentials: $request->credentials,
                joki: $request->joki,
                promoCodeId: $promo?->promoCodeId,
                promoDiscountSen: $promo?->discountSen ?? 0,
                attributedPromoCodeId: $promo?->promoCodeId ?? $this->attributionFor($request),
            ));
        } catch (DuplicateOrderException $e) {
            throw new DuplicateCheckoutAttemptException(
                "Duplicate checkout attempt for idempotency key {$request->idempotencyKey}",
                previous: $e,
            );
        }

        if ($fullyCoveredByVoucher) {
            return $this->settleWithVoucher($order);
        }

        return $this->requestPayment(
            $order,
            $gateway,
            channelCode: $request->channelCode,
            channelProperties: $request->channelProperties,
        );
    }

    /**
     * The idempotent-replay path for an Order that already exists (found
     * by CheckoutController via checkout_idempotency_key). Without a
     * payment_ref, the previous attempt's gateway call failed or the
     * process died before recording it: retry the payment leg, reusing
     * the Order's snapshotted pricing (ORD-9) and its order_number as the
     * gateway `reference`, so the gateway's own reference dedupe still
     * applies. With one, the link already exists.
     *
     * Either way, ADR-024 2026-10-04 addendum decision 6: the order is
     * reserved before any link goes back out (a no-op if it already is),
     * and a Failed order is refused — a replay must never hand out the
     * link of an attempt that lost its voucher/quota reservation.
     */
    public function resume(Order $order, PaymentGateway $gateway, string $channelCode, array $channelProperties = []): Order
    {
        if ($order->payment_status === PaymentStatus::Failed) {
            throw CheckoutAttemptClosedException::alreadyFailed();
        }

        if ($order->payment_ref === null) {
            // ADR-131 decision 20: this branch asks CHIP for a new purchase; one that already has a
            // link below is just handed back (and stays payable until CHIP's own expiry).
            $this->storefrontBrand->assertPaymentsEnabled();

            return $this->requestPayment($order, $gateway, $channelCode, $channelProperties);
        }

        return $this->reserveOrClose($order);
    }

    /**
     * ADR-024 decision #5 — a voucher fully covers the price: no
     * gateway call, no fee, straight to fulfillment (same job a real
     * webhook would dispatch, just triggered from checkout instead).
     * payment_ref stays permanently null for an order settled this
     * way — a real, structural signal that no gateway was ever
     * involved, confirmed to never collide with
     * ReconcilePendingPaymentsCommand (its own query only ever selects
     * payment_status=pending, never Paid).
     *
     * M-6, 2026-09-29 audit (ADR-024 addendum): `redeem()` is this
     * branch's real commit checkpoint, unlike the accepted residual
     * race `requestPayment()` below still logs-and-proceeds through —
     * there, real money (or a real gateway payment request) already
     * exists by the time `redeem()` could lose, so ADR-004 forbids
     * clawing it back. Here, nothing has moved yet: the Order is still
     * Pending and `FulfillOrderJob` hasn't been dispatched, so a lost
     * race can — and must — fail the checkout outright instead of
     * shipping real goods for an unpaid, unbacked order. Otherwise N
     * concurrent requests citing the same exactly-covering voucher
     * would each pass `preview()` and each get fulfilled, repeatably,
     * bounded only by how many an attacker sends.
     *
     * ADR-024 2026-10-04 addendum decision 4: member quota is reserved
     * here too, before Paid, under the same rule.
     */
    private function settleWithVoucher(Order $order): Order
    {
        $lost = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if (! $this->reserveAll($locked)) {
                $locked->update(['payment_status' => PaymentStatus::Failed->value]);

                return true;
            }

            $locked->update(['payment_status' => PaymentStatus::Paid->value, 'paid_at' => now()]);
            $this->notifications->orderPaymentReceipt($locked);

            return false;
        });

        if ($lost) {
            $this->logReservationLost($order);

            throw CheckoutAttemptClosedException::reservationLost();
        }

        FulfillOrderJob::dispatch($order->fresh());

        return $order->fresh();
    }

    /**
     * M-7, 2026-09-29 audit: two concurrent calls for the same Order
     * (double-click retry, two tabs, a client-side timeout retry racing
     * the still-in-flight first attempt) used to both read
     * payment_ref===null and both call $gateway->createPayment() — CHIP's
     * own reference-dedupe behaviour is unconfirmed (see the comment on
     * initiate() above), so this could mint two live purchases for one
     * order; whichever update() committed last silently discarded the
     * other's payment_request_id, orphaning it (unpayable back to this
     * order once PaymentWebhookController's strict payment_ref match misses).
     * Locked and re-checked exactly like OrderFulfillmentService's own
     * defense-in-depth pattern, at the cost of holding this lock across
     * the live gateway call — deliberately different from initiate()'s
     * own "never wrap the gateway call in a transaction" rule above,
     * which is about not risking a rolled-back Order INSERT; this Order
     * already exists and is already committed, so a transaction failure
     * here only reproduces the pre-existing "stuck at Pending, retryable"
     * failure mode, never a worse one. A retry-storm on this path isn't
     * expected (a customer-facing single-order retry, not a queued job),
     * so the held-lock cost is accepted rather than building a separate
     * reservation column.
     */
    private function requestPayment(Order $order, PaymentGateway $gateway, string $channelCode, array $channelProperties): Order
    {
        [$order, $created] = DB::transaction(function () use ($order, $gateway, $channelCode, $channelProperties) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // 2026-09-29 pre-release review: a full-cover-by-voucher order
            // (final_amount 0) never has a gateway leg — since M-6 it can
            // sit at Pending/Failed with payment_ref null, and a replayed
            // idempotency key must not send it to CHIP as a RM0 purchase.
            if ($locked->payment_ref !== null || $locked->final_amount === 0) {
                return [$locked, false];
            }

            return [$this->createPaymentFor($locked, $gateway, $channelCode, $channelProperties), true];
        });

        // 2026-09-29 pre-release review: reservations run AFTER payment_ref
        // commits, never in its transaction — an unexpected failure in the
        // voucher/quota lock (lock-wait timeout, deadlock) used to roll back
        // payment_ref too, orphaning a live CHIP purchase the webhook's
        // strict payment_ref match could never find. Every caller reserves,
        // not just the one that created the link: reserveOrClose() is
        // idempotent under the Order lock, and no caller may return a link
        // the order hasn't reserved for (ADR-024 2026-10-04 addendum).
        return $this->reserveOrClose($order);
    }

    private function createPaymentFor(Order $order, PaymentGateway $gateway, string $channelCode, array $channelProperties): Order
    {
        // The storefront can't put order_number in the return URLs it
        // sends with the checkout request — it doesn't have one yet at
        // that point (this Order didn't exist until just above/earlier
        // in initiate()). Now that it does, overwrite whatever generic
        // URL the storefront sent with the real per-order tracking page,
        // so a redirect-based channel (FPX, some e-wallets) lands the
        // customer straight on their own order's status instead of the
        // general "look up an order" search page.
        //
        // Bug fix, 2026-09-24: this MUST be built from `StorefrontBrand`'s
        // own request-scoped origin, not the platform default — an order
        // placed on an affiliate's custom domain (e.g. fixfastapp.com)
        // otherwise redirected to pekangame.space/order/status/..., whose
        // /track-order is itself brand-scoped and 404s on that order.
        $orderStatusUrl = BrandIdentity::orderStatusUrlAt($this->storefrontBrand->url(), $order->order_number);

        if (array_key_exists('success_return_url', $channelProperties)) {
            $channelProperties['success_return_url'] = $orderStatusUrl;
        }
        if (array_key_exists('failure_return_url', $channelProperties)) {
            $channelProperties['failure_return_url'] = $orderStatusUrl;
        }

        // ADR-022 2026-12-14 second addendum, decision 2: the window starts with the request.
        $payableUntil = PaymentMethod::payableUntil($channelCode);

        $payment = $gateway->createPayment(new PaymentRequest(
            referenceId: $order->order_number,
            charge: $order->expectedCharge(),
            country: $order->region,
            channelCode: $channelCode,
            payableUntil: $payableUntil,
            channelProperties: $channelProperties,
            // Item 39 (2026-09-27 money-critical audit): the order_number
            // is already carried separately as `reference` above — this is
            // the line-item name CHIP shows the customer on its checkout
            // page/receipt, so it should describe what they're buying, not
            // repeat the reference.
            description: $order->package?->name ?? $order->game?->name ?? "Order {$order->order_number}",
            // ADR-022 2026-12-04 addendum, decision 6: what a wallet shows the customer.
            customerReference: "{$this->storefrontBrand->displayName()} {$order->order_number}",
            returnUrl: $orderStatusUrl,
            clientIp: request()->ip(),
            userAgent: request()->userAgent(),
            customer: new PaymentCustomer(
                referenceId: $order->order_number,
                givenNames: $order->customer_name,
                email: $order->customer_email,
                mobileNumber: $order->customer_phone_msisdn !== null ? '+'.$order->customer_phone_msisdn : null,
            ),
        ));

        if (! $payment->success) {
            throw new CheckoutFailedException(
                "Payment request creation failed for order {$order->order_number}: [{$payment->errorCode}] {$payment->errorMessage}",
            );
        }

        $order->update([
            'payment_ref' => $payment->data['payment_request_id'] ?? null,
            'payment_expires_at' => $payableUntil,
        ]);

        return $order;
    }

    /**
     * ADR-024 2026-10-04 addendum, decisions 1 and 5: reserve the
     * voucher and member quota for an order whose payment link exists,
     * or close the attempt. Reservation still runs after the gateway
     * confirmed the link (decision 1 of the base ADR — a gateway failure
     * never touches either balance), but a lost race is no longer
     * logged-and-accepted: at this point the customer has paid nothing
     * and has not even received the link, so refusing costs nothing.
     *
     * The whole check-reserve-or-fail runs in one transaction holding
     * the Order row lock, separate from the payment_ref transaction.
     * redeem()/decrement() treat an existing row for the order as
     * success even once it was restored, so the Order lock is what lets
     * a concurrent replay see the final state rather than a half-undone
     * reservation. Lock order Order → Voucher → Membership, matching
     * OrderSettlementService and the CHIP webhook.
     */
    private function reserveOrClose(Order $order): Order
    {
        [$order, $lost] = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // Paid (a successful replay) or no link yet (full-cover, or a
            // gateway call that failed): nothing to reserve here.
            if ($locked->payment_status !== PaymentStatus::Pending || $locked->payment_ref === null) {
                return [$locked, false];
            }

            if ($this->reserveAll($locked)) {
                return [$locked, false];
            }

            $locked->update(['payment_status' => PaymentStatus::Failed->value]);

            return [$locked, true];
        });

        if ($order->payment_status === PaymentStatus::Failed && ! $lost) {
            throw CheckoutAttemptClosedException::alreadyFailed();
        }

        if ($lost) {
            $this->logReservationLost($order);

            throw CheckoutAttemptClosedException::reservationLost();
        }

        return $order->fresh();
    }

    /**
     * Reserves every instrument the order was priced with — voucher,
     * member quota, promo code, Night Market card — or reserves nothing (decision 3: a
     * voucher that won is given back when the quota loses). Callers
     * hold the Order row lock. Idempotent per order: both services
     * no-op on an order that already has its row.
     */
    private function reserveAll(Order $order): bool
    {
        if ($order->voucher_id !== null) {
            try {
                // ADR-154 2026-12-15 PR 5 addendum, point 3: in the voucher's units; its MYR is the order's booked voucher.
                $this->vouchers->redeem(
                    $order->voucher_id,
                    $order->id,
                    $order->chargeMoney()['voucher']->minor,
                    $order->customer_email,
                    $order->customer_phone_msisdn,
                    $order->affiliate_id,
                    currency: $order->currency,
                    expectedMyrSen: $order->charge_amount_minor === null ? null : (int) $order->voucher_discount,
                );
            } catch (InvalidVoucherException) {
                return false;
            }
        }

        if ($order->membership_id !== null
            && ! $this->membershipQuota->decrement($order->membership_id, $order->id, $order->member_quota_sen)) {
            $this->vouchers->restore($order->id);

            return false;
        }

        // ADR-118 V8: the promo is the third instrument; losing it gives back the other two.
        if (! $this->campaigns->reserve($order)) {
            $this->membershipQuota->restore($order->id);
            $this->vouchers->restore($order->id);

            return false;
        }

        // ADR-141 decision 15: the Night Market card is the fourth; losing it gives back the rest.
        if (! $this->nightMarketCards->reserve($order)) {
            $this->campaigns->restore($order->id);
            $this->membershipQuota->restore($order->id);
            $this->vouchers->restore($order->id);

            return false;
        }

        return true;
    }

    /** ADR-118 V6: a later order of a customer a KOL brought in counts for that KOL's code. */
    private function attributionFor(CheckoutRequest $request): ?int
    {
        return $request->promoCustomer !== null && $request->affiliateId !== null
            ? $this->campaigns->attributionFor($request->affiliateId, $request->promoCustomer)
            : null;
    }

    /**
     * Not an error: the order failed closed and nothing was given away.
     * Kept at warning with the order and both instruments, since a burst
     * from one customer is the abuse signal (addendum, consequence 1).
     */
    private function logReservationLost(Order $order): void
    {
        Log::warning('Checkout reservation lost — order failed closed', [
            'order_number' => $order->order_number,
            'voucher_id' => $order->voucher_id,
            'membership_id' => $order->membership_id,
            'promo_code_id' => $order->promo_code_id,
            'night_market_card_id' => $order->night_market_card_id,
        ]);
    }

    /**
     * ADR-068 decision 16 — the membership's own OTP-verified email,
     * looked up independently of member *pricing* (that decision lives in
     * OrderPricingResolver now). `CheckoutController::
     * resolveMembershipId()` only ever returns an id for an Active,
     * unexpired membership on this brand, so a non-null id here is a
     * genuine logged-in member; a lapsed/absent session leaves the
     * client-typed email untouched (guest behaviour, ADR-011).
     */
    private function resolveMemberEmail(?int $membershipId): ?string
    {
        if ($membershipId === null) {
            return null;
        }

        return Membership::query()->whereKey($membershipId)->value('email');
    }

    /**
     * ADR-154 2026-12-14 addendum, decision 3: a foreign order takes no
     * member price until PR 5 builds the membership's own currency, and a
     * membership works only in the region it was bought in (decision 22).
     * The order still binds to the member's email (resolveMemberEmail()).
     */
    private static function memberPricedIn(RegionPrice $region, ?int $membershipId): ?int
    {
        return $region->isForeign() ? null : $membershipId;
    }

    /** ADR-154 2026-12-15 PR 5 addendum, point 12: Night Market is Malaysia-only; nothing may offer a card abroad. */
    private static function nightMarketIn(RegionPrice $region, ?NightMarketOffer $offer): ?NightMarketOffer
    {
        if ($offer !== null && $region->isForeign()) {
            throw new LogicException("Night Market is not offered in {$region->currency()}.");
        }

        return $offer;
    }

    /**
     * ADR-118 V7: the promo lowers the price and the platform profit before
     * anything is totalled or stored, so selling_price is after it (R1).
     * The promo is in MYR, its cap and budget too (ADR-154 Q16).
     *
     * @return array{0: ?PromoQuote, 1: PricingResolution} the quote, and the pricing after it
     */
    private function applyPromo(?string $promoCode, ?PromoCustomer $promoCustomer, ?int $affiliateId, PricingResolution $listed): array
    {
        $promo = $promoCode !== null && $promoCustomer !== null && $affiliateId !== null
            ? $this->campaigns->quote($promoCode, $affiliateId, $listed, $promoCustomer)
            : null;

        return [$promo, $promo?->pricing ?? $listed];
    }

    /**
     * The one pricing path of initiate() and previewTotal(), so a preview and
     * its order can never drift apart (ADR-154 2026-12-14 addendum, decision 1):
     * the MYR price is converted once into the region's currency, the voucher
     * and the fee are applied there, and the total is booked back into MYR.
     *
     * @param  PricingResolution  $listed  before the promo
     * @param  PricingResolution  $pricing  after the promo
     */
    private function price(
        PricingResolution $listed,
        PricingResolution $pricing,
        ?string $voucherCode,
        string $customerEmail,
        ?string $customerPhoneMsisdn,
        PaymentMethodFeeConfig $paymentFeeConfig,
        ?int $affiliateId,
        RegionPrice $region,
    ): CheckoutPrice {
        // A method's fees and limits are in its own currency (decision 4); the caller picks the row.
        if ($paymentFeeConfig->currency !== $region->currency()) {
            throw new LogicException("A {$paymentFeeConfig->currency} payment method cannot price a {$region->currency()} order.");
        }

        [$voucherPreview, $total, $fullyCoveredByVoucher] = $this->computeTotal(
            $region->convert($pricing->sellingPriceSen),
            $voucherCode,
            $customerEmail,
            $customerPhoneMsisdn,
            $paymentFeeConfig,
            $affiliateId,
            $region->currency(),
        );

        return new CheckoutPrice($voucherPreview, $total, $fullyCoveredByVoucher, $region->book($pricing, $total, $listed->sellingPriceSen, $voucherPreview?->discountMyrSen ?? 0));
    }

    /**
     * The voucher preview and the fee/total, in the region's minor units.
     *
     * @return array{0: ?VoucherPreview, 1: CheckoutTotal, 2: bool}
     */
    private function computeTotal(
        int $sellingPriceMinor,
        ?string $voucherCode,
        string $customerEmail,
        ?string $customerPhoneMsisdn,
        PaymentMethodFeeConfig $paymentFeeConfig,
        ?int $affiliateId,
        string $currency,
    ): array {
        // ADR-024 decision #3: resolved server-side from the voucher's
        // own stored code/remaining/ownership — never a client-
        // submitted discount amount (ORD-9). preview() only reads, it
        // never locks or mutates — the real, locked spend happens
        // later, in requestPayment()/settleWithVoucher() below,
        // matching decision #1's exact timing.
        // ADR-060 PR-4d: $affiliateId is the Host-resolved storefront
        // brand — a voucher issued on another brand is rejected here.
        $voucherPreview = $voucherCode !== null
            ? $this->vouchers->preview($voucherCode, $customerEmail, $customerPhoneMsisdn, $sellingPriceMinor, $affiliateId, $currency)
            : null;

        $total = $this->checkoutTotal->calculate(
            $sellingPriceMinor,
            $voucherPreview?->discountSen ?? 0,
            $paymentFeeConfig,
        );

        // ADR-024 decision #5: a voucher covering the full price means
        // feeBase is 0 — CheckoutTotalService's own transactionFee
        // formula would still apply a payment method's flat-fee
        // component even at feeBase=0 (only the percentage component
        // scales with the base), which makes no sense for an order
        // that never touches a payment gateway at all. Forced to 0
        // here rather than trusting that formula for this branch.
        $fullyCoveredByVoucher = $total->feeBase === 0 && $voucherPreview !== null;
        if ($fullyCoveredByVoucher) {
            $total = new CheckoutTotal($total->sellingPrice, $total->voucherDiscount, 0, 0, 0);
        }

        return [$voucherPreview, $total, $fullyCoveredByVoucher];
    }

    /**
     * Bug fix, 2026-08-30: the storefront's pre-payment Order Summary/
     * Review Modal only ever showed `package price - voucher discount`,
     * never the transaction fee — so the real charge (this exact
     * formula, via initiate() above) was always higher than what the
     * customer saw before clicking "Confirm & Pay" whenever the chosen
     * channel had a nonzero fee. Read-only: no Order, no gateway call,
     * no voucher lock (VoucherService::preview() itself never mutates).
     * Amounts are in the region's minor units (ADR-154 PR 4b).
     *
     * @throws RegionClosedException a foreign region with no valid quote
     */
    public function previewTotal(
        int $costPriceSen,
        int $standardSellingPriceSen,
        float $packageMarkupPercent,
        float $affiliateMarkupPct,
        // Null before a method is chosen: the preview then has no fee (PayLater addendum, decision 9).
        ?PaymentMethodFeeConfig $paymentFeeConfig,
        ?int $membershipId,
        ?string $voucherCode,
        string $customerEmail,
        // ADR-116 2026-12-13 addendum: the number as read, only to match a voucher's owner.
        ?string $customerPhoneMsisdn,
        ?float $tierMarkupPct = null,
        ?int $affiliateId = null,
        // ADR-126 decision 8: a joki review total, priced as its checkout will be.
        ?PricingResolution $pricing = null,
        // ADR-118 V7: the same quote checkout applies.
        ?string $promoCode = null,
        ?PromoCustomer $promoCustomer = null,
        // ADR-141: the card checkout will price with, so the preview matches it.
        ?NightMarketOffer $nightMarket = null,
        Region $region = Region::MY,
    ): CheckoutTotalPreview {
        $regionPrice = RegionPrice::at($region, now());

        $listed = $pricing ?? $this->pricingResolver->resolveStorefront(
            $costPriceSen,
            $standardSellingPriceSen,
            $packageMarkupPercent,
            $affiliateMarkupPct,
            $tierMarkupPct,
            self::memberPricedIn($regionPrice, $membershipId),
            self::nightMarketIn($regionPrice, $nightMarket),
        );

        [, $pricing] = $this->applyPromo($promoCode, $promoCustomer, $affiliateId, $listed);

        $noFee = new PaymentMethodFeeConfig(percentageRate: 0.0, flatFeeMinor: 0, currency: $regionPrice->currency());
        $priceWith = fn (PaymentMethodFeeConfig $fee): CheckoutPrice => $this->price($listed, $pricing, $voucherCode, $customerEmail, $customerPhoneMsisdn, $fee, $affiliateId, $regionPrice);
        $channelAllowed = true;
        try {
            $price = $priceWith($paymentFeeConfig ?? $noFee);
        } catch (PaymentAmountOutsideLimitsException) {
            // Decision 9: a preview never errors on the limit; it says the method does not fit,
            // priced without its fee, and the picker clears it. Checkout itself refuses.
            $channelAllowed = false;
            $price = $priceWith($noFee);
        }
        $total = $price->total;
        $listedMinor = $regionPrice->convert($listed->sellingPriceSen);

        return new CheckoutTotalPreview(
            currency: $regionPrice->currency(),
            // Before the promo, so the customer sees the price, then "Jimat RMx" (V4).
            sellingPriceMinor: $listedMinor,
            promoDiscountMinor: $listedMinor - $total->sellingPrice,
            memberDiscountPercent: $pricing->memberDiscountPercent,
            nightMarketSavingMinor: $pricing->basis === PricingBasis::NightMarket ? $regionPrice->convert($pricing->normalSellingPriceSen) - $total->sellingPrice : 0,
            voucherDiscountMinor: $total->voucherDiscount,
            voucherRemainingAfterMinor: $price->voucherPreview?->remainingAfterSen,
            transactionFeeMinor: $total->transactionFee,
            finalAmountMinor: $total->finalAmount,
            feeBaseMinor: $total->feeBase,
            channelAllowed: $channelAllowed,
        );
    }
}
