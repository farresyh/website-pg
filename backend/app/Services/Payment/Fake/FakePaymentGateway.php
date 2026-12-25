<?php

namespace App\Services\Payment\Fake;

use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * ADR-023 decision #6 — the payment-layer counterpart to
 * FakeSupplierAdapter: a real, zero-network PaymentGateway bound only in
 * the `e2e` environment (PaymentServiceProvider::register()), so the
 * checkout golden-path spec exercises the whole checkout → webhook →
 * fulfillment pipeline against a real, separately-booted server without
 * needing any live payment credential.
 *
 * Before ADR-022's 2026-09-01 addendum the checkout spec hit Xendit's
 * real test sandbox and simulated the webhook with a shared token. CHIP
 * verifies webhooks with an RSA signature over the raw body — a payload
 * the spec cannot forge without CHIP's private key — so faking the
 * whole gateway for e2e (as the supplier layer already is) is both the
 * only workable shape and a strict improvement: the golden path now
 * needs no secret at all.
 *
 * Response shapes mirror ChipGateway's real normalisation so the spec
 * and the controllers exercise the same code paths.
 */
final class FakePaymentGateway implements PaymentGateway
{
    private const CANCELLED_KEY = 'e2e-payment-gateway.cancelled.';

    public function createPayment(PaymentRequest $request): PaymentResponse
    {
        $paymentRequestId = 'e2e-purchase-'.$request->referenceId;

        return PaymentResponse::success([
            'payment_request_id' => $paymentRequestId,
            'reference_id' => $request->referenceId,
            'status' => 'created',
            'actions' => [[
                'type' => 'REDIRECT',
                'descriptor' => 'WEB_URL',
                'value' => 'https://e2e.local/checkout/'.$paymentRequestId,
            ]],
            'charge' => $request->charge,
        ], status: PaymentStatus::Pending);
    }

    public function getPayment(string $paymentRequestId): PaymentResponse
    {
        // ADR-135 decision 7: a purchase cancelled here stays cancelled, so an
        // e2e cancel is not reported as "already paid".
        if (Cache::has(self::CANCELLED_KEY.$paymentRequestId)) {
            return PaymentResponse::success([
                'payment_request_id' => $paymentRequestId,
                'status' => 'cancelled',
                'failure_is_final' => true,
            ], status: PaymentStatus::Failed);
        }

        return PaymentResponse::success([
            'payment_request_id' => $paymentRequestId,
            'status' => 'paid',
        ], status: PaymentStatus::Paid);
    }

    public function cancelPayment(string $paymentRequestId): PaymentResponse
    {
        Cache::put(self::CANCELLED_KEY.$paymentRequestId, true, now()->addDay());

        return $this->getPayment($paymentRequestId);
    }

    /** e2e never delivers a signed callback — the spec POSTs the body directly. */
    public function verifyWebhookSignature(Request $request): bool
    {
        return true;
    }

    public function parseWebhookEvent(array $payload): PaymentWebhookEvent
    {
        return new PaymentWebhookEvent(
            eventType: $payload['event_type'] ?? 'purchase.paid',
            referenceId: $payload['reference'] ?? '',
            paymentRequestId: $payload['id'] ?? '',
            status: match ($payload['status'] ?? '') {
                'paid' => PaymentStatus::Paid,
                'error', 'cancelled' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            },
            charge: isset($payload['purchase']['total']) ? new Charge((string) ($payload['purchase']['currency'] ?? 'MYR'), (int) $payload['purchase']['total']) : null,
            paidOn: isset($payload['payment']['paid_on']) ? (int) $payload['payment']['paid_on'] : null,
            feeSen: isset($payload['payment']['fee_amount']) ? (int) $payload['payment']['fee_amount'] : null,
        );
    }
}
