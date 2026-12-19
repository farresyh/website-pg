<?php

namespace App\Services\Payment\Curlec;

use App\Models\PaymentHandoff;
use App\Services\Http\TransientFailureRetryPolicy;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Support\PhoneNumber;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Adapter for Curlec (Razorpay) S2S Redirect: Touch 'n Go, GrabPay and Boost
 * (ADR-022 2026-12-11 Curlec addendum; live-probed 2026-12-11, nothing paid).
 *
 * - One Curlec order per payment attempt, then one
 *   `POST /v1/payments/create/redirect` (decision 6). `receipt` = our
 *   reference, one per attempt; a create that Curlec refuses is retried
 *   from the order already holding that receipt, never a second receipt.
 *   `payment_ref` is the Curlec **order** id everywhere.
 * - Curlec answers HTML. Only two shapes are accepted (decision 8): a
 *   `meta refresh` to an allow-listed wallet host, or one outward `POST`
 *   form of hidden inputs to an allow-listed host. Anything else fails the
 *   create; Curlec's HTML and scripts are never served. The result is kept
 *   in `PaymentHandoff`, whose token is also the `callback_url` (decision 9).
 * - Status (decision 10): `captured` Paid; `authorized` Pending and in
 *   progress (auto-capture follows); otherwise Pending. Curlec never reports
 *   an expiry, so the record's own payment window ends it
 *   (`PaymentGatewayFactory::lookup()`, ADR-022 2026-12-14 second addendum,
 *   decision 4). A later capture takes the Paid-after-Failed path.
 * - No cancel (decision 11). MYR only (decision 12).
 * - Webhook (decision 13): `X-Razorpay-Signature` = HMAC-SHA256 of the raw
 *   body with the webhook secret. Fee = `fee`, which already includes `tax`
 *   (decision 16).
 */
final class CurlecGateway implements PaymentGateway
{
    public const KEY = 'curlec';

    /** Our neutral channel code → Curlec's wallet code (`GET /v1/methods`, 2026-12-11). */
    private const WALLETS = ['tng_b' => 'touchngo', 'grab_b' => 'grabpay', 'boost_b' => 'boost'];

    /** Decision 8: where Curlec's HTML may send the customer, by shape. */
    private const REFRESH_HOSTS = ['m.tngdigital.com.my'];

    private const FORM_HOSTS = ['securepay.e-ghl.com'];

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $keyId,
        private readonly string $keySecret,
        private readonly string $webhookSecret,
        private readonly string $defaultContact = '',
        private readonly int $timeoutSeconds = 15,
        private readonly int $connectTimeoutSeconds = 5,
    ) {}

    public function createPayment(PaymentRequest $request): PaymentResponse
    {
        if ($this->keyId === '' || $this->keySecret === '') {
            return PaymentResponse::failure('not_configured', 'Curlec keys are not set: save the Key ID, Key Secret, webhook secret and contact on Middleware → Payment Gateways → Curlec.');
        }
        $wallet = self::WALLETS[$request->channelCode] ?? null;
        if ($wallet === null) {
            return PaymentResponse::failure('unsupported_channel', "Curlec has no wallet for channel '{$request->channelCode}'.");
        }
        if ($request->charge->currency !== 'MYR') {
            return PaymentResponse::failure('unsupported_currency', 'Curlec payments are made in MYR only.');
        }
        if (($request->clientIp ?? '') === '' || ($request->userAgent ?? '') === '') {
            return PaymentResponse::failure('missing_client', "Curlec needs the customer's IP address and browser.");
        }
        $email = $request->customer?->email;
        if (($email ?? '') === '') {
            return PaymentResponse::failure('missing_email', 'Curlec needs an email address.');
        }
        // The customer's number arrives as read (+MSISDN); the fallback is a Malaysian number set in Middleware.
        $contact = PhoneNumber::international($request->customer?->mobileNumber) ?? PhoneNumber::canonical($this->defaultContact, 'MY');
        if ($contact === null) {
            return PaymentResponse::failure('invalid_contact', 'Curlec needs a valid phone number; set "Contact for payments without a phone" in Middleware.');
        }
        if (strlen($request->referenceId) > 40) {
            return PaymentResponse::failure('reference_too_long', 'Curlec receipts are at most 40 characters.');
        }

        $order = $this->orderFor($request);
        if ($order instanceof PaymentResponse) {
            return $order;
        }
        $orderId = (string) $order['id'];

        if (! $request->verifyChannel && ($handoff = PaymentHandoff::for(self::KEY, $orderId))) {
            // A replay of an attempt that already reached the wallet: the same hand-off, never a second payment.
            return PaymentResponse::success($this->normalize($order, [], $handoff->actionUrl()), PaymentStatus::Pending);
        }

        $token = PaymentHandoff::newToken();
        $response = $this->client()->post('/v1/payments/create/redirect', array_filter([
            'amount' => $request->charge->minor,
            'currency' => 'MYR',
            'order_id' => $orderId,
            'email' => $email,
            'contact' => '+'.$contact,
            'method' => 'wallet',
            'wallet' => $wallet,
            'ip' => $request->clientIp,
            'user_agent' => $request->userAgent,
            'callback_url' => route('payments.return', ['token' => $token]),
            'description' => mb_substr($request->customerReference ?? $request->description ?? $request->referenceId, 0, 255),
            'notes' => ['reference' => $request->referenceId],
        ], fn ($value) => $value !== null && $value !== ''));

        if ($failure = $this->failureFrom($response)) {
            return $failure;
        }

        $handoff = self::handoffFrom($response->body());
        if ($handoff === null) {
            return PaymentResponse::failure('unexpected_page', 'Curlec answered with a page that is not a known wallet redirect.');
        }

        if ($request->verifyChannel) {
            // The Middleware Test (decision 20): the page parsed; keep nothing. The payment fails by itself in 10 minutes.
            return PaymentResponse::success($this->normalize($order, [], $handoff['target']), PaymentStatus::Pending);
        }

        $stored = PaymentHandoff::remember(self::KEY, $orderId, $handoff['kind'], $handoff['target'], $handoff['fields'],
            $request->returnUrl ?? $request->channelProperties['success_return_url'] ?? null, $token);

        return PaymentResponse::success($this->normalize($order, [], $stored->actionUrl()), PaymentStatus::Pending);
    }

    public function getPayment(string $paymentRequestId): PaymentResponse
    {
        $order = $this->client()->get("/v1/orders/{$paymentRequestId}");
        if ($failure = $this->failureFrom($order)) {
            return $failure;
        }
        $payments = $this->client()->get("/v1/orders/{$paymentRequestId}/payments");
        if ($failure = $this->failureFrom($payments)) {
            return $failure;
        }

        $data = $this->normalize($order->json(), $payments->json('items') ?? [], PaymentHandoff::for(self::KEY, $paymentRequestId)?->actionUrl());

        return PaymentResponse::success($data, match (true) {
            $data['status'] === 'paid' => PaymentStatus::Paid,
            default => PaymentStatus::Pending,
        });
    }

    public function cancelPayment(string $paymentRequestId): PaymentResponse
    {
        return PaymentResponse::failure('cancel_unsupported', 'Curlec has no cancel API; an attempt ends at the payable window.');
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $signature = (string) $request->header('X-Razorpay-Signature');

        return $this->webhookSecret !== '' && $signature !== ''
            && hash_equals(hash_hmac('sha256', $request->getContent(), $this->webhookSecret), $signature);
    }

    public function parseWebhookEvent(array $payload): PaymentWebhookEvent
    {
        $payment = $payload['payload']['payment']['entity'] ?? [];
        $order = $payload['payload']['order']['entity'] ?? [];

        return new PaymentWebhookEvent(
            eventType: (string) ($payload['event'] ?? 'unknown'),
            referenceId: (string) ($payment['notes']['reference'] ?? $order['notes']['reference'] ?? $order['receipt'] ?? ''),
            paymentRequestId: (string) ($payment['order_id'] ?? $order['id'] ?? ''),
            status: ($payment['status'] ?? '') === 'captured' ? PaymentStatus::Paid : PaymentStatus::Pending,
            charge: self::charge($payment),
            paidOn: isset($payment['created_at']) ? (int) $payment['created_at'] : null,
            feeSen: isset($payment['fee']) ? (int) $payment['fee'] : null,
            // Fiuu addendum, decision 10: one Curlec order can carry several payment attempts.
            transactionId: isset($payment['id']) ? (string) $payment['id'] : null,
        );
    }

    /**
     * Decision 8: Curlec's HTML reduced to where it sends the customer, or
     * null for any shape not known to be safe.
     *
     * @return array{kind: string, target: string, fields: array<string, string>|null}|null
     */
    public static function handoffFrom(string $html): ?array
    {
        $dom = new DOMDocument;
        if (trim($html) === '' || ! @$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }
        $xpath = new DOMXPath($dom);

        $refreshes = [];
        foreach ($xpath->query('//meta[translate(@http-equiv, "REFRSH", "refrsh")="refresh"]') as $meta) {
            /** @var DOMElement $meta */
            if (preg_match('/url\s*=\s*[\'"]?([^\'"]+)/i', $meta->getAttribute('content'), $m)) {
                $refreshes[] = html_entity_decode(trim($m[1]));
            }
        }
        // A form with no action submits nowhere useful; only outward forms count.
        $forms = array_values(array_filter(iterator_to_array($xpath->query('//form')), fn (DOMElement $f) => trim($f->getAttribute('action')) !== ''));

        if (count($refreshes) === 1 && $forms === []) {
            return self::allowed($refreshes[0], self::REFRESH_HOSTS) ? ['kind' => PaymentHandoff::KIND_URL, 'target' => $refreshes[0], 'fields' => null] : null;
        }
        if ($refreshes !== [] || count($forms) !== 1) {
            return null;
        }

        $form = $forms[0];
        $action = trim($form->getAttribute('action'));
        if (strtolower($form->getAttribute('method')) !== 'post' || ! self::allowed($action, self::FORM_HOSTS)) {
            return null;
        }
        $fields = [];
        foreach ($xpath->query('.//input|.//select|.//textarea|.//button', $form) as $input) {
            /** @var DOMElement $input */
            if ($input->tagName !== 'input' || strtolower($input->getAttribute('type')) !== 'hidden' || $input->getAttribute('name') === '') {
                return null;
            }
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $fields === [] ? null : ['kind' => PaymentHandoff::KIND_FORM, 'target' => $action, 'fields' => $fields];
    }

    /** @param  list<string>  $hosts */
    private static function allowed(string $url, array $hosts): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && in_array(strtolower($parts['host'] ?? ''), $hosts, true)
            && ! isset($parts['user']) && ! isset($parts['port']);
    }

    /**
     * The attempt's Curlec order: a new one, or (decision 6) the one already
     * holding this receipt when Curlec refuses a second.
     *
     * @return array<string, mixed>|PaymentResponse
     */
    private function orderFor(PaymentRequest $request): array|PaymentResponse
    {
        $created = $this->client()->post('/v1/orders', [
            'amount' => $request->charge->minor,
            'currency' => 'MYR',
            'receipt' => $request->referenceId,
            'notes' => ['reference' => $request->referenceId],
        ]);
        if ($created->successful()) {
            return $created->json();
        }
        if ($created->status() === 400) {
            $existing = collect($this->client()->get('/v1/orders', ['receipt' => $request->referenceId])->json('items') ?? [])
                ->first(fn (array $o) => ($o['receipt'] ?? null) === $request->referenceId);
            if ($existing !== null) {
                return $request->charge->equals(self::charge($existing))
                    ? $existing
                    : PaymentResponse::failure('receipt_mismatch', "Curlec already holds receipt {$request->referenceId} for another amount.");
            }
        }

        return $this->failureFrom($created) ?? PaymentResponse::failure((string) $created->status(), 'Curlec did not create the order.');
    }

    /**
     * @param  array<string, mixed>  $order
     * @param  list<array<string, mixed>>  $payments
     */
    private function normalize(array $order, array $payments, ?string $link): array
    {
        $captured = collect($payments)->firstWhere('status', 'captured');
        $authorized = collect($payments)->contains('status', 'authorized');
        $paid = $captured !== null || ($order['status'] ?? '') === 'paid';

        // Decision 10: Curlec never reports an expiry. The record's payment window
        // decides it (`reportsExpiry()` false, `PaymentGatewayFactory::lookup()`,
        // ADR-022 2026-12-14 second addendum, decision 4); an authorized payment
        // is in progress, its capture follows.
        return [
            'payment_request_id' => $order['id'] ?? null,
            'reference_id' => $order['receipt'] ?? null,
            'status' => $paid ? 'paid' : ($authorized ? 'authorized' : (string) ($order['status'] ?? '')),
            'actions' => $link === null ? [] : [['type' => 'REDIRECT', 'descriptor' => 'WEB_URL', 'value' => $link]],
            'charge' => self::charge($order),
            'in_progress' => ! $paid && $authorized,
            'failure_is_final' => false,
            'ended_by_expiry' => false,
            'paid_on' => isset($captured['created_at']) ? (int) $captured['created_at'] : null,
            'fee_sen' => isset($captured['fee']) ? (int) $captured['fee'] : null,
        ];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->apiUrl, '/'))
            ->withBasicAuth($this->keyId, $this->keySecret)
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
        $error = $response->json('error') ?? [];

        return PaymentResponse::failure((string) $response->status(), (string) ($error['description'] ?? "Curlec request failed with HTTP {$response->status()}"));
    }

    /**
     * A Curlec order or payment's amount (integer minor units) in its currency.
     *
     * @param  array<string, mixed>  $entity
     */
    private static function charge(array $entity): ?Charge
    {
        return isset($entity['amount'], $entity['currency']) ? new Charge((string) $entity['currency'], (int) $entity['amount']) : null;
    }
}
