<?php

namespace App\Services\Membership;

use App\Models\Membership;
use App\Models\MembershipCheckoutAttempt;
use App\Models\MembershipPlan;
use App\Models\PaymentMethod;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\AttemptPaymentOutcome;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentSurface;
use App\Services\Pricing\CheckoutTotalService;
use App\Services\Pricing\PaymentMethodFeeResolver;
use App\Services\Region\Region;
use App\Services\Region\RegionPrice;
use App\Services\Tracking\PurchaseEvent;
use App\Services\Tracking\TrackingDispatcher;
use App\Support\StorefrontBrand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ADR-068 — the self-serve membership subscription flow: turn a
 * verified member's tier choice into a CHIP checkout, then (on the
 * webhook / reconcile side) turn a paid attempt into a real membership
 * via the existing `MembershipFeeService::recordFeePaid()` seam.
 *
 * `initiate()` mirrors `CheckoutService::initiate()` — one synchronous
 * gateway call on the customer path (the sanctioned exception to
 * "never call a gateway inline"), an amount computed and snapshotted
 * server-side (ORD-9), and a short-window dedup so a slow webhook can't
 * lead a customer into paying twice (S4).
 */
final class MembershipSubscriptionService
{
    /** S4 — a pending attempt younger than this is reused, not duplicated. */
    private const DEDUP_WINDOW_MINUTES = 15;

    public function __construct(
        private readonly PaymentGatewayFactory $gateways,
        private readonly PaymentMethodFeeResolver $fees,
        private readonly CheckoutTotalService $totals,
        private readonly MembershipFeeService $membershipFees,
        private readonly StorefrontBrand $storefrontBrand,
    ) {}

    /**
     * Ask the attempt's own gateway once and apply its answer: the daily sweep
     * and the member's return share this (ADR-022 multi-gateway review
     * addendum, decision 8). An early check (the return) applies a failure only
     * when the gateway says it is final, as an order's status page does.
     * Null when no payment was ever created.
     */
    public function reconcileAttempt(MembershipCheckoutAttempt $attempt, bool $earlyCheck = false): ?PaymentResponse
    {
        if ($attempt->payment_ref === null) {
            return null;
        }

        $payment = $this->gateways->lookup($attempt->gateway, $attempt->payment_ref, $attempt->payment_expires_at);

        if (! $payment->success) {
            Log::warning('Membership reconciliation: gateway lookup failed', [
                'subscription_number' => $attempt->subscription_number,
                'error_code' => $payment->errorCode,
                'error_message' => $payment->errorMessage,
            ]);

            return $payment;
        }

        if ($payment->status === PaymentStatus::Paid) {
            // ADR-135 decision 11: the amount check and the activation live in the one seam.
            if ($this->applyPaid($attempt, $payment->data['charge'] ?? null, $payment->data['fee_sen'] ?? null) === AttemptPaymentOutcome::Applied) {
                Log::info('Membership reconciliation: recovered a pending subscription', ['subscription_number' => $attempt->subscription_number]);
            }
        } elseif ($payment->status === PaymentStatus::Failed && (! $earlyCheck || $payment->isFinalFailure())) {
            $attempt->leavePending(MembershipCheckoutAttemptStatus::Failed);
        }

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $channelProperties
     */
    public function initiate(
        int $affiliateId,
        string $email,
        int $planId,
        string $channelCode,
        array $channelProperties,
        string $clientIdempotencyKey,
        // ADR-154 2026-12-15 PR 5 addendum, points 8–11: the storefront region subscribed from.
        // Required (2026-12-16 PR 7 addendum, point 3).
        Region $region,
    ): MembershipCheckoutAttempt {
        // ADR-131 decision 20: the top of initiate(), so its replay, dedup and fresh paths are all covered.
        $this->storefrontBrand->assertPaymentsEnabled();

        // S9 — HTTP retry of the same request: return the row the first
        // call created (with its checkout_url if the gateway leg got
        // that far; the resume path below fills it in otherwise).
        $existing = MembershipCheckoutAttempt::query()
            ->where('idempotency_key', $clientIdempotencyKey)
            ->first();

        if ($existing !== null) {
            $this->failIfFinal($existing);

            if ($existing->status === MembershipCheckoutAttemptStatus::Failed) {
                throw new MembershipAttemptClosedException('This payment was not completed. Please start again.');
            }

            return $this->ensureCheckoutUrl($existing, $channelProperties);
        }

        // S4 — a different request, but a fresh pending attempt for this
        // member already has a live CHIP purchase: hand back that one
        // rather than open a second the member could also pay. Only one of the
        // same region: an RM link is never handed to a subscribe from /sg
        // (ADR-154 2026-12-17 pre-launch addendum, point 6).
        $recent = MembershipCheckoutAttempt::query()
            ->where('affiliate_id', $affiliateId)
            ->where('email', $email)
            ->where('region', $region->value)
            ->where('status', MembershipCheckoutAttemptStatus::Pending->value)
            ->where('created_at', '>=', now()->subMinutes(self::DEDUP_WINDOW_MINUTES))
            ->latest('id')
            ->first();

        // ADR-110 2026-10-29 addendum: a recent attempt whose purchase CHIP has ended
        // is failed here and a new one is made below, never reused as a dead link.
        if ($recent !== null) {
            $this->failIfFinal($recent);
        }

        if ($recent !== null && $recent->status === MembershipCheckoutAttemptStatus::Pending) {
            return $this->ensureCheckoutUrl($recent, $channelProperties);
        }

        $this->assertSameRegion($affiliateId, $email, $region);

        // Point 11: priced in the region's currency, booked beside its MYR at the day's quote.
        $regionPrice = RegionPrice::at($region, now());
        $plan = MembershipPlan::query()->with('prices')->findOrFail($planId);
        $paymentMethod = PaymentMethod::chargeableForChannel($channelCode, PaymentSurface::Membership, $regionPrice->currency())
            ->firstOrFail();

        $feeMinor = $plan->priceIn($regionPrice->currency())['fee_minor']
            ?? throw new MembershipAttemptClosedException("{$plan->name} is not offered in this region.");

        $attempt = MembershipCheckoutAttempt::query()->create([
            'affiliate_id' => $affiliateId,
            'email' => $email,
            'membership_plan_id' => $plan->id,
            ...$regionPrice->bookFee($feeMinor, $this->chargeMinor($feeMinor, $channelCode, $regionPrice->currency())),
            'channel_code' => $channelCode,
            'gateway' => $paymentMethod->gateway,
            'subscription_number' => $this->generateSubscriptionNumber(),
            'idempotency_key' => $clientIdempotencyKey,
            'status' => MembershipCheckoutAttemptStatus::Pending->value,
        ]);

        return $this->requestPayment($attempt, $channelProperties);
    }

    /**
     * ADR-068 decision 3 / S14 — a paid attempt becomes a membership
     * through the one shared seam. Idempotent: `recordFeePaid` dedups on
     * `subscription_number`, and the status flip is a plain set, so the
     * webhook and the reconcile sweep can both run this for the same
     * attempt without doubling anything.
     */
    /**
     * S6 — the fee plus the payment method's fee, in `$currency`'s minor
     * units, through the same CheckoutTotalService every order uses (each
     * gateway's own rounding, ADR-024 2026-12-11), but nothing else from
     * the order total path (no voucher, no velocity).
     */
    private function chargeMinor(int $feeMinor, string $channelCode, string $currency): int
    {
        return $this->totals->calculate($feeMinor, 0, $this->fees->resolve($channelCode, PaymentSurface::Membership, $currency))->finalAmount;
    }

    /**
     * ADR-154 2026-12-15 PR 5 addendum, point 8: the customer's message. The
     * guarantee is `MembershipFeeService::recordFeePaid()`'s lock.
     */
    private function assertSameRegion(int $affiliateId, string $email, Region $region): void
    {
        $active = Membership::query()
            ->where('affiliate_id', $affiliateId)
            ->where('email', $email)
            ->where('expires_at', '>', now())
            ->value('region');
        $pending = MembershipCheckoutAttempt::query()
            ->where('affiliate_id', $affiliateId)
            ->where('email', $email)
            ->where('status', MembershipCheckoutAttemptStatus::Pending->value)
            ->where('region', '!=', $region->value)
            ->value('region');

        if ($active !== null && $active !== $region->value) {
            throw new MembershipAttemptClosedException('Your membership is in '.Region::from($active)->label().'. It can be renewed there, or here once it ends.');
        }
        if ($pending !== null) {
            throw new MembershipAttemptClosedException('A membership payment in '.Region::from($pending)->label().' is still open. Finish it there, or try here again once it expires.');
        }
    }

    /** ADR-055 2026-11-07 addendum: the least a customer can pay for this plan today, in `$currency` (ADR-154 2026-12-15 PR 5 addendum, point 9); null where the plan has no price there. */
    public function lowestChargeMinor(MembershipPlan $plan, string $currency): ?int
    {
        $fee = $plan->priceIn($currency)['fee_minor'] ?? null;

        if ($fee === null) {
            return null;
        }

        // Only a method whose order limit takes this fee (ADR-022 2026-12-11 PayLater addendum, decision 8).
        return PaymentMethod::query()
            ->offered(PaymentSurface::Membership, $currency)
            ->pluck('channel_code')
            ->filter(fn (string $channelCode) => $this->fees->resolve($channelCode, PaymentSurface::Membership, $currency)->allowsAmount($fee))
            ->map(fn (string $channelCode) => $this->chargeMinor($fee, $channelCode, $currency))
            ->min() ?? $fee;
    }

    /**
     * ADR-135 decision 11: the one place a gateway's "paid" answer about a
     * membership attempt is applied. The CHIP webhook, the reconcile sweep
     * and Re-check with CHIP all call this; the amount check lives here.
     */
    public function applyPaid(MembershipCheckoutAttempt $attempt, ?Charge $charge, ?int $gatewayFeeSen): AttemptPaymentOutcome
    {
        if ($attempt->status === MembershipCheckoutAttemptStatus::Paid) {
            return AttemptPaymentOutcome::AlreadyProcessed;
        }

        // Defense-in-depth: a mismatch (a missing amount included) never activates.
        if (! $attempt->expectedCharge()->equals($charge)) {
            Log::error('Membership paid answer rejected: amount mismatch', [
                'subscription_number' => $attempt->subscription_number,
                'expected' => (string) $attempt->expectedCharge(),
                'received' => $charge === null ? null : (string) $charge,
            ]);

            return AttemptPaymentOutcome::AmountMismatch;
        }

        $this->completePaidAttempt($attempt, $gatewayFeeSen);

        return AttemptPaymentOutcome::Applied;
    }

    /** @param  int|null  $gatewayFeeSen  the fee CHIP reported (ADR-127 F2) */
    public function completePaidAttempt(MembershipCheckoutAttempt $attempt, ?int $gatewayFeeSen = null): void
    {
        // ADR-080 decision 5: the subscribe -> brand-disabled -> webhook
        // race. The payment is honoured (the member paid in good faith
        // while the brand was still enabled), so this does NOT re-check
        // `membershipEnabledEffective()` — the resulting membership just
        // becomes one of decision 4's "active member on a disabled
        // brand". Log it so the rare race is visible, not silent.
        if ($attempt->affiliate !== null && ! $attempt->affiliate->membershipEnabledEffective()) {
            Log::warning('Completing a paid membership attempt on a brand whose Membership is no longer enabled', [
                'subscription_number' => $attempt->subscription_number,
                'affiliate_id' => $attempt->affiliate_id,
                'email' => $attempt->email,
            ]);
        }

        try {
            $this->membershipFees->recordFeePaid(
                $attempt->affiliate_id,
                $attempt->email,
                $attempt->membership_plan_id,
                $attempt->fee_sen,
                null,
                null,
                $attempt->subscription_number,
                $attempt->regionEnum(),
                $attempt->feeCharge(),
            );
        } catch (MembershipRegionMismatchException $e) {
            // ADR-154 2026-12-15 PR 5 addendum, point 8: paid, but nothing applied. Alerted once.
            if ($attempt->leavePending(MembershipCheckoutAttemptStatus::NeedsReview, ['gateway_fee_sen' => $gatewayFeeSen])) {
                app(BackupFailureAlerter::class)->alert("Membership payment {$attempt->subscription_number} needs review", $e->getMessage().' The payment was taken; nothing was applied.', 'Membership');
            }

            return;
        }

        if ($attempt->status !== MembershipCheckoutAttemptStatus::Paid) {
            $attempt->update(['status' => MembershipCheckoutAttemptStatus::Paid->value, 'gateway_fee_sen' => $gatewayFeeSen]);
        }

        // ADR-151 decision 8: membership has no observer, so its server-side
        // purchase is queued here. This runs unlocked, so a concurrent
        // completion can reach it twice; the delivery's unique key stops a
        // second send.
        app(TrackingDispatcher::class)->dispatchPurchase(PurchaseEvent::SUBJECT_MEMBERSHIP, $attempt->id, $attempt->affiliate);
    }

    /**
     * ADR-022 2026-12-04 addendum, decision 16: the attempt row is locked
     * and re-checked before the gateway is asked, as orders already are
     * (CheckoutService::requestPayment(), M-7). Two concurrent retries of
     * one attempt would otherwise both create a purchase: CHIP may dedupe
     * on `reference`, HitPay does not. A failed call fails the attempt
     * under the same lock, so a racing retry never finds it pending with
     * no purchase behind it (S3).
     *
     * @param  array<string, mixed>  $channelProperties
     */
    private function requestPayment(
        MembershipCheckoutAttempt $attempt,
        array $channelProperties,
    ): MembershipCheckoutAttempt {
        // Bug fix, 2026-09-24: same fix as CheckoutService::requestPayment()
        // — must redirect back to the affiliate's own storefront origin,
        // not the platform default, or a member subscribing on
        // fixfastapp.com lands back on pekangame.space/membership instead.
        // ADR-022 multi-gateway review addendum, decision 8: one return page
        // that asks the server, whatever the gateway reports on the way back.
        // ADR-154 2026-12-16 PR 7 addendum, point 10: back to the plans of the region subscribed from.
        $regionPath = $attempt->regionEnum()->path();
        $returnUrl = "{$this->storefrontBrand->url()}{$regionPath}/membership?checkout=return";
        unset($channelProperties['success_return_url'], $channelProperties['failure_return_url']);

        [$attempt, $payment] = DB::transaction(function () use ($attempt, $channelProperties, $returnUrl) {
            $locked = MembershipCheckoutAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            // The same condition ensureCheckoutUrl() reads, now under the lock:
            // a racing retry that waited here finds the link and hands it back.
            if ($locked->checkout_url !== null || $locked->status !== MembershipCheckoutAttemptStatus::Pending) {
                return [$locked, null];
            }

            $payableUntil = PaymentMethod::payableUntil($locked->channel_code);
            $payment = $this->gateways->make($locked->gateway)->createPayment(new PaymentRequest(
                referenceId: $locked->subscription_number,
                charge: $locked->expectedCharge(),
                country: $locked->region ?? 'MY',
                channelCode: $locked->channel_code,
                payableUntil: $payableUntil,
                channelProperties: $channelProperties,
                // Item 39 (2026-09-27 money-critical audit): brand name, not a
                // hardcoded "PekanGame" — a member subscribing on an
                // affiliate's whitelabel storefront should see that affiliate's
                // own store name on CHIP's checkout page/receipt.
                description: "{$this->storefrontBrand->displayName()} membership — {$locked->membershipPlan->name}",
                customerReference: "{$this->storefrontBrand->displayName()} {$locked->subscription_number}",
                returnUrl: $returnUrl,
                clientIp: request()->ip(),
                userAgent: request()->userAgent(),
                customer: new PaymentCustomer(
                    referenceId: $locked->subscription_number,
                    givenNames: 'Member',
                    email: $locked->email,
                ),
            ));

            if (! $payment->success) {
                // S3 — no attempt is ever left `pending` with no purchase behind it.
                $locked->leavePending(MembershipCheckoutAttemptStatus::Failed);

                return [$locked, $payment];
            }

            $locked->update([
                'payment_ref' => $payment->data['payment_request_id'] ?? null,
                'checkout_url' => $this->checkoutUrlFrom($payment->data),
                'payment_expires_at' => $payableUntil,
            ]);

            return [$locked, $payment];
        });

        if ($payment !== null && ! $payment->success) {
            Log::warning('Membership subscription gateway call failed', [
                'subscription_number' => $attempt->subscription_number,
                'error_code' => $payment->errorCode,
                'error_message' => $payment->errorMessage,
            ]);

            throw new MembershipSubscriptionException('The payment provider could not start this subscription. Please try again.');
        }

        return $attempt->fresh();
    }

    /**
     * S9 — a retry landed on a row whose first `createPayment()` call
     * never recorded a checkout_url (lost response). Re-call the gateway
     * with the same `subscription_number` as the CHIP `reference` so
     * CHIP returns the existing purchase rather than opening a second.
     *
     * @param  array<string, mixed>  $channelProperties
     */
    private function ensureCheckoutUrl(
        MembershipCheckoutAttempt $attempt,
        array $channelProperties,
    ): MembershipCheckoutAttempt {
        if ($attempt->checkout_url !== null
            || $attempt->status !== MembershipCheckoutAttemptStatus::Pending) {
            return $attempt;
        }

        return $this->requestPayment($attempt, $channelProperties);
    }

    /**
     * ADR-110 2026-10-29 addendum: a Pending attempt whose CHIP purchase has
     * ended for good (a cancelled bank login, `single_attempt`) is failed now,
     * through the same conditional write the sweep uses, instead of being
     * handed out again as a dead link. A lookup that fails changes nothing.
     */
    private function failIfFinal(MembershipCheckoutAttempt $attempt): void
    {
        if ($attempt->status !== MembershipCheckoutAttemptStatus::Pending || $attempt->payment_ref === null) {
            return;
        }

        if ($this->gateways->lookup($attempt->gateway, $attempt->payment_ref, $attempt->payment_expires_at)->isFinalFailure()) {
            $attempt->leavePending(MembershipCheckoutAttemptStatus::Failed);
            $attempt->refresh();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function checkoutUrlFrom(array $data): ?string
    {
        foreach ($data['actions'] ?? [] as $action) {
            if (($action['type'] ?? null) === 'REDIRECT') {
                return $action['value'] ?? null;
            }
        }

        return null;
    }

    private function generateSubscriptionNumber(): string
    {
        return 'MS-'.Str::upper(Str::random(10));
    }
}
