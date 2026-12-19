<?php

namespace App\Services\Payment;

use App\Models\MembershipCheckoutAttempt;
use App\Models\Order;
use App\Models\WalletTopupAttempt;
use App\Services\Backup\BackupFailureAlerter;
use App\Services\Membership\MembershipCheckoutAttemptStatus;
use App\Services\Membership\MembershipSubscriptionService;
use App\Services\Order\PaymentStatus;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Reseller\WalletTopupAttemptStatus;
use App\Services\Reseller\WalletTopupEndCause;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * ADR-022 2026-12-04 addendum, decisions 12 and 13: the one place a
 * verified, parsed payment webhook event is routed to the record it pays —
 * an order, a membership checkout attempt or a wallet top-up attempt —
 * by `(gateway, our reference)`, or by the payment id alone when the
 * event carries no reference (matchByKey()). Each gateway's webhook controller only
 * verifies and parses, then calls route() with the gateway its URL names.
 *
 * The gateway check means one gateway can never mark another gateway's
 * record paid. The gateway's own payment id is a consistency check, never
 * the only key: HitPay can send a charge with a blank payment request id
 * (decision 12, live test 5).
 *
 * An order is matched only once its `payment_ref` exists, and it must equal
 * the event's payment id whenever the event carries one, as the order match
 * always has: an order whose link never committed has no voucher or quota
 * reserved (CheckoutService reserveOrClose), so paying it would give the
 * discount away unreserved. An attempt is matched on its reference alone,
 * as before: a second create for the same attempt (decision 16's race)
 * leaves the stored id naming the other purchase, and the customer's real
 * payment must still land.
 *
 * ADR-014: fulfillment is dispatched by OrderPaymentOutcomeService to
 * FulfillOrderJob, never run inline.
 */
final class PaymentEventRouter
{
    public function __construct(
        private readonly OrderPaymentOutcomeService $paymentOutcomes,
        private readonly MembershipSubscriptionService $subscriptions,
        private readonly ResellerWalletService $wallets,
        private readonly BackupFailureAlerter $alerter,
        private readonly PaymentGatewayFactory $gateways,
    ) {}

    public function route(string $gateway, PaymentWebhookEvent $event): JsonResponse
    {
        $order = $this->matchOrder($gateway, $event);
        if ($order !== null) {
            return $this->handleOrder($gateway, $order, $event);
        }

        // ADR-068 decision 3 / S2: a self-serve membership subscription,
        // matched on our own `subscription_number`.
        $attempt = $this->matchByKey(MembershipCheckoutAttempt::query()->where('gateway', $gateway), 'subscription_number', 'payment_ref', $event);
        if ($attempt !== null) {
            return $this->handleMembershipAttempt($gateway, $attempt, $event);
        }

        // PR-G planning addendum decision 11: a self-serve wallet top-up,
        // matched on our own WalletTopupAttempt.reference.
        $topupAttempt = $this->matchByKey(WalletTopupAttempt::query()->where('gateway', $gateway), 'reference', 'chip_payment_ref', $event);
        if ($topupAttempt !== null) {
            return $this->handleWalletTopupAttempt($topupAttempt, $event);
        }

        Log::warning('Rejected payment webhook: no record found', [
            'gateway' => $gateway,
            'payment_request_id' => $event->paymentRequestId,
            'reference' => $event->referenceId,
        ]);

        return response()->json(['message' => 'order not found'], 404);
    }

    /**
     * Our reference first. An event with none (a HitPay charge event can
     * carry only its payment request id, seen on prod 2026-12-05) matches
     * the record whose stored payment ref is exactly that id, which is the
     * purchase we created, so the match is never wider than the reference's.
     * An event with neither matches nothing.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @return T|null
     */
    private function matchByKey($query, string $referenceColumn, string $paymentRefColumn, PaymentWebhookEvent $event)
    {
        if ($event->referenceId !== '') {
            return $query->where($referenceColumn, $event->referenceId)->first();
        }

        return $event->paymentRequestId === '' ? null : $query->where($paymentRefColumn, $event->paymentRequestId)->first();
    }

    private function matchOrder(string $gateway, PaymentWebhookEvent $event): ?Order
    {
        $order = $this->matchByKey(Order::query()->where('payment_gateway', $gateway)->whereNotNull('payment_ref'), 'order_number', 'payment_ref', $event);

        if ($order === null) {
            return null;
        }

        if ($event->paymentRequestId !== '' && $order->payment_ref !== $event->paymentRequestId) {
            Log::warning('Rejected payment webhook: payment id does not match the order', [
                'gateway' => $gateway,
                'order_number' => $order->order_number,
                'payment_request_id' => $event->paymentRequestId,
            ]);

            return null;
        }

        return $order;
    }

    private function handleOrder(string $gateway, Order $order, PaymentWebhookEvent $event): JsonResponse
    {
        Log::withContext([
            'order_number' => $order->order_number,
            'payment_request_id' => $event->paymentRequestId,
            // Informational only: the outcome keys off `status`.
            'event_type' => $event->eventType,
        ]);

        // Item 63 (2026-10-04): every decision about the order — the PAY-2
        // repeat-delivery check, the amount cross-check, M-4 and
        // Paid-after-Failed → NeedsReview, the ADR-024 6a / M-9 give-back —
        // lives in OrderPaymentOutcomeService under the Order lock, shared
        // with reconciliation. A non-terminal status is acknowledged and
        // never written.
        $outcome = match ($event->status) {
            PaymentStatus::Paid => $this->paymentOutcomes->applyPaid($order, $event->charge, $event->paidOn, $event->feeSen),
            PaymentStatus::Failed => $this->paymentOutcomes->applyFailed($order),
            default => null,
        };

        if (in_array($outcome, [OrderPaymentOutcome::Fulfilling, OrderPaymentOutcome::FlaggedForReview, OrderPaymentOutcome::AlreadyProcessed], true)) {
            $this->claimTransaction($gateway, $order, $order->order_number, $event);
        }

        return match ($outcome) {
            null, OrderPaymentOutcome::Failed => response()->json(['message' => 'acknowledged']),
            OrderPaymentOutcome::AlreadyProcessed => response()->json(['message' => 'already processed']),
            OrderPaymentOutcome::AmountMismatch => response()->json(['message' => 'amount mismatch'], 409),
            OrderPaymentOutcome::FlaggedForReview => response()->json(['message' => 'ok, flagged for manual review']),
            OrderPaymentOutcome::Fulfilling => response()->json(['message' => 'ok']),
        };
    }

    /**
     * ADR-068 decision 3: dedupe a repeat delivery, acknowledge a non-paid
     * status, then hand a paid event to the one shared seam, which
     * cross-checks the amount against the attempt's frozen snapshot.
     */
    private function handleMembershipAttempt(string $gateway, MembershipCheckoutAttempt $attempt, PaymentWebhookEvent $event): JsonResponse
    {
        Log::withContext([
            'subscription_number' => $attempt->subscription_number,
            'payment_request_id' => $event->paymentRequestId,
            'event_type' => $event->eventType,
        ]);

        if ($attempt->status === MembershipCheckoutAttemptStatus::Paid) {
            if ($event->status === PaymentStatus::Paid) {
                $this->claimTransaction($gateway, $attempt, $attempt->subscription_number, $event);
            }

            return response()->json(['message' => 'already processed']);
        }

        if ($event->status !== PaymentStatus::Paid) {
            if ($event->status === PaymentStatus::Failed) {
                $attempt->leavePending(MembershipCheckoutAttemptStatus::Failed);
            }

            return response()->json(['message' => 'acknowledged']);
        }

        $outcome = $this->subscriptions->applyPaid($attempt, $event->charge, $event->feeSen);
        if ($outcome !== AttemptPaymentOutcome::AmountMismatch) {
            $this->claimTransaction($gateway, $attempt, $attempt->subscription_number, $event);
        }

        return $this->attemptPaidResponse($outcome);
    }

    /**
     * PR-G planning addendum decision 11: same shape as the membership
     * branch; the amount is checked against `total_charged_sen`, the
     * fee-inclusive charge, never `amount_sen`.
     */
    private function handleWalletTopupAttempt(WalletTopupAttempt $attempt, PaymentWebhookEvent $event): JsonResponse
    {
        Log::withContext([
            'wallet_topup_reference' => $attempt->reference,
            'payment_request_id' => $event->paymentRequestId,
            'event_type' => $event->eventType,
        ]);

        if ($attempt->status === WalletTopupAttemptStatus::Paid) {
            return response()->json(['message' => 'already processed']);
        }

        if ($event->status !== PaymentStatus::Paid) {
            if ($event->status === PaymentStatus::Failed) {
                // ADR-135 decision 8b: the one ended seam (status + the group's message).
                $this->wallets->markEnded($attempt, WalletTopupEndCause::BankFailed);
            }

            return response()->json(['message' => 'acknowledged']);
        }

        return $this->attemptPaidResponse($this->wallets->applyPaid($attempt, $event->charge, $event->feeSen));
    }

    /**
     * ADR-022 2026-12-19 Fiuu addendum, decision 10: the first paid
     * transaction a record hears of is its own; another one means the
     * customer paid twice (two tabs, a reload), which is alerted, never
     * silent. The claim is one conditional update, so two answers racing
     * each other still leave exactly one owner and one alert.
     * ponytail: webhook only; a Paid applied by the poll is claimed by its own webhook when that arrives.
     */
    private function claimTransaction(string $gateway, Model $record, string $reference, PaymentWebhookEvent $event): void
    {
        if ($event->transactionId === null) {
            return;
        }
        $row = $record->newQuery()->whereKey($record->getKey());
        if ((clone $row)->whereNull('payment_transaction_id')->update(['payment_transaction_id' => $event->transactionId]) === 1) {
            return;
        }
        $applied = (string) (clone $row)->value('payment_transaction_id');
        if ($applied === $event->transactionId) {
            return;
        }

        Log::error('A second paid transaction for one record', ['reference' => $reference, 'applied' => $applied, 'second' => $event->transactionId]);
        $this->alerter->alert(
            'Paid twice',
            sprintf('%s reports a second paid transaction for "%s": %s (the one applied is %s). Nothing was delivered twice. Check it in the gateway dashboard; the extra payment is made good as store credit (ADR-004), never refunded to the payment method.', $this->gateways->displayName($gateway), $reference, $event->transactionId, $applied),
            'Payments',
        );
    }

    /** ADR-135 decision 11: the attempt's own seam decided; this only maps it to the reply. */
    private function attemptPaidResponse(AttemptPaymentOutcome $outcome): JsonResponse
    {
        return match ($outcome) {
            AttemptPaymentOutcome::AmountMismatch => response()->json(['message' => 'amount mismatch'], 409),
            AttemptPaymentOutcome::AlreadyProcessed => response()->json(['message' => 'already processed']),
            AttemptPaymentOutcome::Applied, AttemptPaymentOutcome::AppliedToClosedAccount => response()->json(['message' => 'ok']),
        };
    }
}
