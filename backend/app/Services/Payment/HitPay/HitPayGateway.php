<?php

namespace App\Services\Payment\HitPay;

use App\Models\PaymentHandoff;
use App\Services\Http\TransientFailureRetryPolicy;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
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
 * - Straight to the wallet, never HitPay's page (decisions 3, 17): a
 *   `direct_link` method asks `generate_direct_link`; no
 *   `direct_link.direct_link_url` in the answer fails the create. A
 *   national QR rail abroad (PayNow, QR Ph) is a `qr` method
 *   (ADR-022 2026-12-14 addendum): it asks `generate_qr`, and the QR's EMV
 *   payload is shown on our own page, never HitPay's checkout. HitPay's
 *   `GET` returns neither the link nor the QR, so each is kept in the
 *   gateway-neutral `PaymentHandoff` store (ADR-022 2026-12-11 Curlec
 *   addendum, decision 8) and returned by getPayment().
 * - Our `channel_code` is neutral (decision 20); METHODS maps it to
 *   HitPay's method code, the one currency it is charged in, and its mode.
 * - Status (decision 11): `completed` Paid; `expired`/`canceled`/`inactive`
 *   final failures; `failed` stays Pending (the customer can retry in the
 *   wallet). A 404 is no answer, never a failure.
 * - No cancel (decision 9): a deleted request's wallet link still took a
 *   payment (test 5). DELETE only cleans up the Middleware Test request.
 * - Webhook (decision 10): HitPay's registered event webhook,
 *   `Hitpay-Signature` = HMAC-SHA256 of the raw body with the salt.
 *   `payment_request.completed` carries `reference_number`; a charge
 *   carries ours as `order_reference_number` (GET of the 2026-12-04 charge).
 * - Amounts are decimals in the charge's currency (MYR, SGD, PHP: two
 *   decimals each), read to minor units without floats, and returned as a
 *   Charge (ADR-154 2026-12-14 addendum). A fee is kept here only on an MYR
 *   charge. On an SGD or PHP charge HitPay states its fee in MYR (confirmed
 *   2026-12-14); decision 15 takes it from the payout's charge list
 *   (`HitPayPayoutSource`), not from this response.
 */
final class HitPayGateway implements PaymentGateway
{
    public const KEY = 'hitpay';

    private const DIRECT_LINK = 'direct_link';

    private const QR = 'qr';

    /** Our neutral channel code → [HitPay's method code, the currency it is charged in, mode]. */
    private const METHODS = [
        'tng_a' => ['touch_n_go', 'MYR', self::DIRECT_LINK],
        'grab_a' => ['grabpay_direct', 'MYR', self::DIRECT_LINK],
        'paylater_grab_a' => ['grabpay_paylater', 'MYR', self::DIRECT_LINK],
        // ADR-154: PayNow and QR Ph have no direct link but return their QR (probes 2026-12-13/14); GCash has a link.
        'paynow_a' => ['paynow_online', 'SGD', self::QR],
        'qrph_a' => ['qrph_netbank', 'PHP', self::QR],
        'gcash_a' => ['gcash', 'PHP', self::DIRECT_LINK],
    ];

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
        [$method, $currency, $mode] = self::METHODS[$request->channelCode] ?? [null, null, null];
        if ($method === null) {
            return PaymentResponse::failure('unsupported_channel', "HitPay has no method for channel '{$request->channelCode}'.");
        }
        if ($request->charge->currency !== $currency) {
            return PaymentResponse::failure('unsupported_currency', "HitPay charges '{$request->channelCode}' in {$currency} only.");
        }
        $response = $this->client()->asForm()->post('/v1/payment-requests', array_filter([
            'amount' => Money::decimal($request->charge),
            'currency' => $currency,
            'payment_methods' => [$method],
            'generate_direct_link' => $mode === self::DIRECT_LINK ? 'true' : null,
            'generate_qr' => $mode === self::QR ? 'true' : null,
            'reference_number' => $request->referenceId,
            'purpose' => mb_substr($request->customerReference ?? $request->description ?? $request->referenceId, 0, 255),
            // Decision 16: the "confirm with the server" return (the order's status page), never a success page.
            'redirect_url' => $request->returnUrl ?? $request->channelProperties['success_return_url'] ?? url('/'),
            // The caller's payment window in whole minutes, at least 1 (ADR-022 2026-12-14 second addendum, decision 2).
            'expires_after' => max(1, (int) ceil(now()->diffInSeconds($request->payableUntil) / 60)).' mins',
            'email' => $request->customer?->email,
            'name' => $request->customer?->givenNames,
        ], fn ($value) => $value !== null && $value !== ''));

        if ($failure = $this->failureFrom($response)) {
            return $failure;
        }

        $body = $response->json();
        $target = $mode === self::DIRECT_LINK ? ($body['direct_link']['direct_link_url'] ?? null) : ($body['qr_code_data']['qr_code'] ?? null);
        $target = $target === null || $target === '' ? null : html_entity_decode((string) $target);
        $id = (string) ($body['id'] ?? '');
        $kind = $mode === self::QR ? PaymentHandoff::KIND_QR : PaymentHandoff::KIND_URL;

        if ($target === null || $id === '') {
            return $mode === self::DIRECT_LINK
                ? PaymentResponse::failure('no_direct_link', 'HitPay did not return a direct wallet link.')
                : PaymentResponse::failure('no_qr_code', 'HitPay did not return the QR code.');
        }

        if ($request->verifyChannel) {
            // The Middleware Test (decision 19): the link came back; remove the request, keep nothing.
            $this->client()->delete("/v1/payment-requests/{$id}");

            return PaymentResponse::success($this->normalize($body, $kind, $target), $this->mapStatus($body['status'] ?? ''));
        }

        PaymentHandoff::remember(self::KEY, $id, $kind, $target);

        return PaymentResponse::success($this->normalize($body, $kind, $target), $this->mapStatus($body['status'] ?? ''));
    }

    public function getPayment(string $paymentRequestId): PaymentResponse
    {
        $response = $this->client()->get("/v1/payment-requests/{$paymentRequestId}");

        if ($failure = $this->failureFrom($response)) {
            return $failure;
        }

        $body = $response->json();
        $handoff = PaymentHandoff::for(self::KEY, $paymentRequestId);
        $target = $handoff?->target
            ?? DB::table(self::LEGACY_LINKS)->where('payment_request_id', $paymentRequestId)->value('direct_link_url');

        return PaymentResponse::success($this->normalize($body, $handoff?->kind ?? PaymentHandoff::KIND_URL, $target), $this->mapStatus($body['status'] ?? ''));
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
            $data = $this->normalize($payload, PaymentHandoff::KIND_URL, null);

            return new PaymentWebhookEvent(
                eventType: 'payment_request.'.($payload['status'] ?? 'unknown'),
                referenceId: (string) ($payload['reference_number'] ?? ''),
                paymentRequestId: (string) ($payload['id'] ?? ''),
                status: $this->mapStatus($payload['status'] ?? ''),
                charge: $data['charge'],
                paidOn: $data['paid_on'],
                feeSen: $data['fee_sen'],
            );
        }

        // A charge (test 5: it can arrive for a request already gone).
        $charge = self::charge($payload);
        $fee = $payload['all_inclusive_fee'] ?? null;

        return new PaymentWebhookEvent(
            eventType: 'charge.'.($payload['status'] ?? 'unknown'),
            referenceId: (string) ($payload['order_reference_number'] ?? $payload['reference_number'] ?? ''),
            paymentRequestId: (string) ($payload['payment_request_id'] ?? ''),
            status: ($payload['status'] ?? '') === 'succeeded' ? PaymentStatus::Paid : PaymentStatus::Pending,
            charge: $charge,
            paidOn: isset($payload['closed_at']) ? strtotime((string) $payload['closed_at']) : null,
            feeSen: $charge?->currency !== 'MYR' ? null : ($fee === null ? self::sen($payload['fixed_fee'] ?? 0) + self::sen($payload['discount_fee'] ?? 0) : self::sen($fee)),
        );
    }

    /**
     * A payment request's or charge's amount in its own currency.
     *
     * @param  array<string, mixed>  $body
     */
    private static function charge(array $body): ?Charge
    {
        $minor = self::sen($body['amount'] ?? null);
        $currency = strtoupper((string) ($body['currency'] ?? ''));

        return $minor === null || $currency === '' ? null : new Charge($currency, $minor);
    }

    /** A HitPay decimal (string or number) in minor units (two decimals), without float arithmetic. */
    public static function sen(mixed $value): ?int
    {
        return Money::minor($value);
    }

    /**
     * A link is a redirect; a QR is shown by our own page (`QR_STRING`, the EMV payload to draw).
     */
    private function normalize(array $body, string $kind, ?string $target): array
    {
        $status = (string) ($body['status'] ?? '');
        $paid = collect($body['payments'] ?? [])->firstWhere('status', 'succeeded');
        $charge = self::charge($body);

        return [
            'payment_request_id' => $body['id'] ?? null,
            'reference_id' => $body['reference_number'] ?? null,
            'status' => $status,
            'actions' => match (true) {
                $target === null => [],
                $kind === PaymentHandoff::KIND_QR => [['type' => 'PRESENT_TO_CUSTOMER', 'descriptor' => 'QR_STRING', 'value' => $target]],
                default => [['type' => 'REDIRECT', 'descriptor' => 'WEB_URL', 'value' => $target]],
            },
            'charge' => $charge,
            'failure_is_final' => in_array($status, ['expired', 'canceled', 'inactive'], true),
            'ended_by_expiry' => $status === 'expired',
            'paid_on' => isset($paid['created_at']) ? strtotime((string) $paid['created_at']) : null,
            'fee_sen' => isset($paid['fees']) && $charge?->currency === 'MYR' ? self::sen($paid['fees']) : null,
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

    /**
     * The methods a currency's daily rate can be read through, in order
     * (ADR-154 2026-12-13 quote addendum, decision 2). HitPay has one rate per
     * currency, so any of them gives it; the next is asked only when one fails
     * (2026-12-27 addendum: QR Ph's partner bank was down).
     */
    private const PROBE_METHODS = ['SGD' => ['paynow_online'], 'PHP' => ['qrph_netbank', 'gcash_qr']];

    /**
     * HitPay's daily mid for MYR → $currency, as it returns it (1 MYR = X).
     * HitPay has no rate API, so it is read off a payment request that is
     * deleted at once (probe()). Implementation only: not on PaymentGateway.
     *
     * @throws HitPayRateUnavailable when no method gives a rate
     */
    public function dailyRate(string $currency): string
    {
        $methods = self::PROBE_METHODS[$currency] ?? throw new RuntimeException("No HitPay probe method for {$currency}.");

        $failures = [];
        foreach ($methods as $method) {
            try {
                return $this->probe($currency, $method);
            } catch (RuntimeException|ConnectionException $e) {
                $failures[] = "{$method} {$e->getMessage()}";
                Log::warning("HitPay FX probe for {$currency} failed: {$method} {$e->getMessage()}");
            }
        }

        throw new HitPayRateUnavailable("HitPay gave no {$currency} rate (".implode('; ', $failures).').');
    }

    /**
     * One Borderless QR request (RM10 MYR, generate_qr) carries `fx_rate`:
     * created, read and deleted. Its QR is never stored or logged, it expires
     * in 5 minutes, and its `FXPROBE-` reference matches no order.
     */
    private function probe(string $currency, string $method): string
    {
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
                throw new RuntimeException("HTTP {$response->status()} ".mb_substr((string) $response->json('message', ''), 0, 200));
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
