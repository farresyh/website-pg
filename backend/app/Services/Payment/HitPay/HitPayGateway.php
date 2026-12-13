<?php

namespace App\Services\Payment\HitPay;

use App\Models\PaymentHandoff;
use App\Services\Http\TransientFailureRetryPolicy;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Adapter for HitPay's Payment Requests API (docs.hitpayapp.com, read
 * 2026-12-05; live-tested 2026-12-04, ADR-022 2026-12-04 addendum).
 *
 * - Straight to the wallet, never HitPay's page (decisions 3, 17): every
 *   request asks `generate_direct_link` for one method; no
 *   `direct_link.direct_link_url` in the answer fails the create. HitPay's
 *   `GET` has no direct link, so it is kept in the gateway-neutral
 *   `PaymentHandoff` store (ADR-022 2026-12-11 Curlec addendum, decision 8)
 *   and returned by getPayment(), which the checkout response reads.
 * - Our `channel_code` is neutral (decision 20); METHODS maps it to
 *   HitPay's method code.
 * - Status (decision 11): `completed` Paid; `expired`/`canceled`/`inactive`
 *   final failures; `failed` stays Pending (the customer can retry in the
 *   wallet). A 404 is no answer, never a failure.
 * - No cancel (decision 9): a deleted request's wallet link still took a
 *   payment (test 5). DELETE only cleans up the Middleware Test request.
 * - Webhook (decision 10): HitPay's registered event webhook,
 *   `Hitpay-Signature` = HMAC-SHA256 of the raw body with the salt.
 *   `payment_request.completed` carries `reference_number`; a charge
 *   carries ours as `order_reference_number` (GET of the 2026-12-04 charge).
 * - Amounts are decimals in MYR, read to sen without floats; any other
 *   currency has no amount, which the paid paths treat as a mismatch
 *   (decision 15).
 */
final class HitPayGateway implements PaymentGateway
{
    public const KEY = 'hitpay';

    /** Our neutral channel code → HitPay's method code. */
    private const METHODS = ['tng_a' => 'touch_n_go', 'grab_a' => 'grabpay_direct', 'paylater_grab_a' => 'grabpay_paylater'];

    /** Before the neutral store: read only, for a link the previous release wrote during the deploy. Dropped later. */
    private const LEGACY_LINKS = 'hitpay_direct_links';

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $apiKey,
        private readonly string $salt,
        private readonly int $timeoutSeconds = 10,
        private readonly int $connectTimeoutSeconds = 5,
    ) {}

    public function createPayment(PaymentRequest $request): PaymentResponse
    {
        $method = self::METHODS[$request->channelCode] ?? null;
        if ($method === null) {
            return PaymentResponse::failure('unsupported_channel', "HitPay has no method for channel '{$request->channelCode}'.");
        }
        if ($request->currency !== 'MYR') {
            return PaymentResponse::failure('unsupported_currency', 'HitPay requests are made in MYR only.');
        }

        $response = $this->client()->asForm()->post('/v1/payment-requests', array_filter([
            'amount' => sprintf('%d.%02d', intdiv($request->amountSen, 100), $request->amountSen % 100),
            'currency' => 'MYR',
            'payment_methods' => [$method],
            'generate_direct_link' => 'true',
            'reference_number' => $request->referenceId,
            'purpose' => mb_substr($request->customerReference ?? $request->description ?? $request->referenceId, 0, 255),
            // Decision 16: the "confirm with the server" return (the order's status page), never a success page.
            'redirect_url' => $request->returnUrl ?? $request->channelProperties['success_return_url'] ?? url('/'),
            'expires_after' => (int) config('services.payment.payable_minutes').' mins',
            'email' => $request->customer?->email,
            'name' => $request->customer?->givenNames,
        ], fn ($value) => $value !== null && $value !== ''));

        if ($failure = $this->failureFrom($response)) {
            return $failure;
        }

        $body = $response->json();
        $link = isset($body['direct_link']['direct_link_url']) ? html_entity_decode((string) $body['direct_link']['direct_link_url']) : null;
        $id = (string) ($body['id'] ?? '');

        if ($link === null || $id === '') {
            return PaymentResponse::failure('no_direct_link', 'HitPay did not return a direct wallet link.');
        }

        if ($request->verifyChannel) {
            // The Middleware Test (decision 19): the link came back; remove the request, keep nothing.
            $this->client()->delete("/v1/payment-requests/{$id}");

            return PaymentResponse::success($this->normalize($body, $link), $this->mapStatus($body['status'] ?? ''));
        }

        PaymentHandoff::remember(self::KEY, $id, PaymentHandoff::KIND_URL, $link);

        return PaymentResponse::success($this->normalize($body, $link), $this->mapStatus($body['status'] ?? ''));
    }

    public function getPayment(string $paymentRequestId): PaymentResponse
    {
        $response = $this->client()->get("/v1/payment-requests/{$paymentRequestId}");

        if ($failure = $this->failureFrom($response)) {
            return $failure;
        }

        $body = $response->json();
        $link = PaymentHandoff::for(self::KEY, $paymentRequestId)?->target
            ?? DB::table(self::LEGACY_LINKS)->where('payment_request_id', $paymentRequestId)->value('direct_link_url');

        return PaymentResponse::success($this->normalize($body, $link), $this->mapStatus($body['status'] ?? ''));
    }

    public function cancelPayment(string $paymentRequestId): PaymentResponse
    {
        return PaymentResponse::failure('cancel_unsupported', 'A HitPay wallet link stays payable after its request is deleted, so it is never cancelled early.');
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $signature = (string) $request->header('Hitpay-Signature');

        return $this->salt !== '' && $signature !== ''
            && hash_equals(hash_hmac('sha256', $request->getContent(), $this->salt), $signature);
    }

    public function parseWebhookEvent(array $payload): PaymentWebhookEvent
    {
        if (array_key_exists('payments', $payload) || ! array_key_exists('payment_request_id', $payload)) {
            $data = $this->normalize($payload, null);

            return new PaymentWebhookEvent(
                eventType: 'payment_request.'.($payload['status'] ?? 'unknown'),
                referenceId: (string) ($payload['reference_number'] ?? ''),
                paymentRequestId: (string) ($payload['id'] ?? ''),
                status: $this->mapStatus($payload['status'] ?? ''),
                amountSen: (int) ($data['amount_sen'] ?? 0),
                paidOn: $data['paid_on'],
                feeSen: $data['fee_sen'],
            );
        }

        // A charge (test 5: it can arrive for a request already gone).
        $myr = strtolower((string) ($payload['currency'] ?? '')) === 'myr';
        $fee = $payload['all_inclusive_fee'] ?? null;

        return new PaymentWebhookEvent(
            eventType: 'charge.'.($payload['status'] ?? 'unknown'),
            referenceId: (string) ($payload['order_reference_number'] ?? $payload['reference_number'] ?? ''),
            paymentRequestId: (string) ($payload['payment_request_id'] ?? ''),
            status: ($payload['status'] ?? '') === 'succeeded' ? PaymentStatus::Paid : PaymentStatus::Pending,
            amountSen: $myr ? (int) self::sen($payload['amount'] ?? null) : 0,
            paidOn: isset($payload['closed_at']) ? strtotime((string) $payload['closed_at']) : null,
            feeSen: $fee === null ? self::sen($payload['fixed_fee'] ?? 0) + self::sen($payload['discount_fee'] ?? 0) : self::sen($fee),
        );
    }

    /** A HitPay decimal (string or number) as sen, without float arithmetic. */
    public static function sen(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = is_string($value) ? trim($value) : sprintf('%.2f', $value);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $text, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    private function normalize(array $body, ?string $link): array
    {
        $status = (string) ($body['status'] ?? '');
        $paid = collect($body['payments'] ?? [])->firstWhere('status', 'succeeded');

        return [
            'payment_request_id' => $body['id'] ?? null,
            'reference_id' => $body['reference_number'] ?? null,
            'status' => $status,
            'actions' => $link === null ? [] : [['type' => 'REDIRECT', 'descriptor' => 'WEB_URL', 'value' => $link]],
            'amount_sen' => strtolower((string) ($body['currency'] ?? '')) === 'myr' ? self::sen($body['amount'] ?? null) : null,
            'failure_is_final' => in_array($status, ['expired', 'canceled', 'inactive'], true),
            'ended_by_expiry' => $status === 'expired',
            'paid_on' => isset($paid['created_at']) ? strtotime((string) $paid['created_at']) : null,
            'fee_sen' => isset($paid['fees']) ? self::sen($paid['fees']) : null,
        ];
    }

    private function mapStatus(string $raw): PaymentStatus
    {
        return match ($raw) {
            'completed' => PaymentStatus::Paid,
            'expired', 'canceled', 'inactive' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };
    }

    /** The method a currency's daily rate is read through (ADR-154 2026-12-13 quote addendum, decision 2). */
    private const PROBE_METHODS = ['SGD' => 'paynow_online', 'PHP' => 'qrph_netbank'];

    /**
     * HitPay's daily mid for MYR → $currency, as it returns it (1 MYR = X).
     * HitPay has no rate API: a Borderless QR request (RM10 MYR, generate_qr)
     * carries `fx_rate`, so one is created, read and deleted at once. Its QR
     * is never stored or logged, it expires in 5 minutes, and its `FXPROBE-`
     * reference matches no order. Implementation only: not on PaymentGateway.
     *
     * @throws RuntimeException when no rate can be read
     */
    public function dailyRate(string $currency): string
    {
        $method = self::PROBE_METHODS[$currency] ?? throw new RuntimeException("No HitPay probe method for {$currency}.");

        $response = $this->client()->asForm()->post('/v1/payment-requests', [
            'amount' => '10.00',
            'currency' => 'MYR',
            'payment_methods' => [$method],
            'generate_qr' => 'true',
            'reference_number' => "FXPROBE-{$currency}-".now()->format('YmdHis'),
            'purpose' => 'FX rate probe (deleted)',
            'expires_after' => '5 mins',
        ]);

        $id = (string) ($response->json('id') ?? '');
        try {
            $rate = (string) ($response->json('qr_code_data.fx_rate') ?? '');
            $qrCurrency = strtoupper((string) ($response->json('qr_code_data.qr_currency') ?? ''));

            if ($response->failed() || $qrCurrency !== $currency || ! preg_match('/^\d+(\.\d+)?$/', $rate) || (float) $rate <= 0) {
                throw new RuntimeException("HitPay gave no {$currency} rate (HTTP {$response->status()}: ".mb_substr((string) $response->json('message', ''), 0, 200).').');
            }

            return $rate;
        } finally {
            if ($id !== '' && $this->client()->delete("/v1/payment-requests/{$id}")->failed()) {
                Log::warning("HitPay FX probe {$id} was not deleted; it expires in 5 minutes.");
            }
        }
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->apiUrl, '/'))
            ->withHeaders(['X-BUSINESS-API-KEY' => $this->apiKey, 'X-Requested-With' => 'XMLHttpRequest'])
            ->acceptJson()
            ->timeout($this->timeoutSeconds)
            ->connectTimeout($this->connectTimeoutSeconds)
            ->retry([200, 500, 1000], when: TransientFailureRetryPolicy::shouldRetry(), throw: false);
    }

    private function failureFrom(Response $response): ?PaymentResponse
    {
        if (! $response->failed()) {
            return null;
        }
        $body = $response->json() ?? [];
        $errors = collect($body['errors'] ?? [])->flatten()->implode('; ');

        return PaymentResponse::failure((string) $response->status(), $errors !== '' ? $errors : (string) ($body['message'] ?? "HitPay request failed with HTTP {$response->status()}"));
    }
}
