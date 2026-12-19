<?php

namespace App\Services\Payment\Fiuu;

use App\Models\PaymentHandoff;
use App\Services\Http\TransientFailureRetryPolicy;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentRequest;
use App\Services\Payment\PaymentResponse;
use App\Services\Payment\PaymentWebhookEvent;
use App\Support\MalaysiaTime;
use App\Support\Money;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Adapter for Fiuu Seamless: Touch 'n Go and GrabPay (ADR-022 2026-12-19
 * Fiuu addendum; live-probed 2026-12-19, nothing paid).
 *
 * - The customer's browser creates the Fiuu transaction (decision 4):
 *   createPayment() makes no call; it signs the Extended VCode and stores a
 *   `seamless` hand-off whose page posts the fields to Fiuu and follows the
 *   wallet address it answers. The keys never leave the server.
 * - `orderid` = `payment_ref` = our reference (decision 6). Fiuu's
 *   `tranID` is the event's transaction id.
 * - Status (decision 9): `00` Paid; anything else, "no such order yet"
 *   included, Pending. Fiuu never reports an expiry, so the record's own
 *   payment window ends it (`PaymentGatewayFactory::lookup()`).
 * - Webhook (decision 13): form fields, `skey` over the strings as posted.
 */
final class FiuuGateway implements PaymentGateway
{
    public const KEY = 'fiuu';

    /** The plugin's endpoint, called by our own hand-off script (decision 4). */
    public const SEAMLESS_URL = 'https://www.onlinepayment.com.my/MOLPay/API/seamless/index.php';

    /**
     * Our neutral channel code → Fiuu's channel name, and how Fiuu's
     * `redirect` fields are sent on (its plugin: GET for GrabPay, POST for
     * the rest; live probes, 2026-12-19).
     */
    private const CHANNELS = ['tng_f' => ['TNG-EWALLET', 'POST'], 'grab_f' => ['GrabPay', 'GET']];

    /**
     * Decision 5: where Fiuu's answer may send the customer, as host and path
     * prefix. Touch 'n Go on a phone goes through Fiuu's intermediate page,
     * which forwards to the wallet's own; no other Fiuu page is allowed.
     */
    private const WALLET_PREFIXES = ['m.tngdigital.com.my/', 'partner-api.grab.com/', 'pay.fiuu.com/RMS/tng/'];

    /** Fiuu's "Transaction record not found" (Indirect Status Requery). */
    private const NOT_FOUND = ['Q203', 'Q303', 'Q00005'];

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $merchantId,
        private readonly string $verifyKey,
        private readonly string $secretKey,
        private readonly string $defaultContact = '',
        private readonly int $timeoutSeconds = 15,
        private readonly int $connectTimeoutSeconds = 5,
    ) {}

    /** Extended VCode: the basic formula (without currency) answers P03. */
    public static function vcode(string $amount, string $merchantId, string $orderId, string $verifyKey, string $currency): string
    {
        return md5($amount.$merchantId.$orderId.$verifyKey.$currency);
    }

    public function createPayment(PaymentRequest $request): PaymentResponse
    {
        if ($this->merchantId === '' || $this->verifyKey === '' || $this->secretKey === '') {
            return PaymentResponse::failure('not_configured', 'Fiuu keys are not set: save the Merchant ID, Verify Key and Secret Key on Middleware → Payment Gateways → Fiuu.');
        }
        [$channel, $method] = self::CHANNELS[$request->channelCode] ?? [null, null];
        if ($channel === null) {
            return PaymentResponse::failure('unsupported_channel', "Fiuu has no wallet for channel '{$request->channelCode}'.");
        }
        if ($request->charge->currency !== 'MYR') {
            return PaymentResponse::failure('unsupported_currency', 'Fiuu wallet payments are made in MYR only.');
        }
        if ($request->verifyChannel) {
            // The Middleware Test (decision 20): a server cannot start a Seamless payment; prove the keys instead.
            return $this->keysAnswer();
        }
        // q_by_oid takes at most 32 characters, under Fiuu's 40 for an order id.
        if (strlen($request->referenceId) > 32) {
            return PaymentResponse::failure('reference_too_long', 'Fiuu order ids are at most 32 characters here.');
        }

        $email = $request->customer?->email;
        if (($email ?? '') === '') {
            return PaymentResponse::failure('missing_email', 'Fiuu needs an email address.');
        }
        // Decision 7: the customer's number as read; Membership has none, so the Middleware contact. Fiuu P04 refuses a fake one.
        $contact = PhoneNumber::international($request->customer?->mobileNumber) ?? PhoneNumber::canonical($this->defaultContact, 'MY');
        if ($contact === null) {
            return PaymentResponse::failure('invalid_contact', 'Fiuu needs a valid phone number; set "Contact for payments without a phone" in Middleware.');
        }

        $orderId = $request->referenceId;
        if ($handoff = PaymentHandoff::for(self::KEY, $orderId)) {
            // A replay: the same hand-off. Its vcode is good for this one order at this one amount.
            return PaymentResponse::success($this->normalize($orderId, null, $handoff->actionUrl()), PaymentStatus::Pending);
        }

        $token = PaymentHandoff::newToken();
        $amount = Money::decimal($request->charge);
        $back = route('payments.return', ['token' => $token]);
        $post = [
            'mpsmerchantid' => $this->merchantId,
            'mpschannel' => $channel,
            'mpsamount' => $amount,
            'mpsorderid' => $orderId,
            'mpsbill_name' => mb_substr($request->customer?->givenNames ?: 'Customer', 0, 128),
            'mpsbill_email' => $email,
            'mpsbill_mobile' => $contact,
            'mpsbill_desc' => mb_substr($request->customerReference ?? $request->description ?? $orderId, 0, 255),
            'mpscountry' => 'MY',
            'mpscurrency' => 'MYR',
            'mpsvcode' => self::vcode($amount, $this->merchantId, $orderId, $this->verifyKey, 'MYR'),
            'mpsreturnurl' => $back,
            'mpscancelurl' => $back,
            'mpsnotifyurl' => route('webhooks.payment', ['gateway' => self::KEY]),
            'mpscallbackurl' => route('webhooks.payment', ['gateway' => self::KEY]),
            'mpsapiversion' => '3.28',
            'mpsl_version' => '3',
            'mpslangcode' => 'en',
        ];

        $stored = PaymentHandoff::remember(self::KEY, $orderId, PaymentHandoff::KIND_SEAMLESS, self::SEAMLESS_URL,
            ['post' => $post, 'allow' => self::WALLET_PREFIXES, 'method' => $method],
            $request->returnUrl ?? $request->channelProperties['success_return_url'] ?? null, $token, $request->payableUntil);

        return PaymentResponse::success($this->normalize($orderId, null, $stored->actionUrl()), PaymentStatus::Pending);
    }

    public function getPayment(string $paymentRequestId): PaymentResponse
    {
        $rows = $this->transactions($paymentRequestId);
        if ($rows instanceof PaymentResponse) {
            return $rows;
        }

        // Two tabs or a reload can make two Fiuu transactions for one order: paid if any is captured.
        $paid = collect($rows)->firstWhere('StatCode', '00');
        $data = $this->normalize($paymentRequestId, $paid, PaymentHandoff::for(self::KEY, $paymentRequestId)?->actionUrl());

        return PaymentResponse::success($data, $paid !== null ? PaymentStatus::Paid : PaymentStatus::Pending);
    }

    /** Decision 11: Fiuu's Void Pending Non-Cash API is for orders made by its Direct Server API; ours come from Seamless. */
    public function cancelPayment(string $paymentRequestId): PaymentResponse
    {
        return PaymentResponse::failure('cancel_unsupported', 'Fiuu has no cancel for a wallet payment; an attempt ends at the payable window.');
    }

    public function verifyWebhookSignature(Request $request): bool
    {
        $f = fn (string $key): string => (string) $request->input($key, '');
        if ($this->secretKey === '' || $f('skey') === '' || $f('domain') !== $this->merchantId) {
            return false;
        }
        $pre = md5($f('tranID').$f('orderid').$f('status').$f('domain').$f('amount').$f('currency'));

        return hash_equals(md5($f('paydate').$f('domain').$pre.$f('appcode').$this->secretKey), strtolower($f('skey')));
    }

    public function parseWebhookEvent(array $payload): PaymentWebhookEvent
    {
        $orderId = (string) ($payload['orderid'] ?? '');
        $paid = ($payload['status'] ?? '') === '00';

        return new PaymentWebhookEvent(
            eventType: ($payload['nbcb'] ?? '') === '1' ? 'callback' : 'notification',
            referenceId: $orderId,
            paymentRequestId: $orderId,
            status: $paid ? PaymentStatus::Paid : PaymentStatus::Pending,
            charge: self::charge($payload['amount'] ?? null, $payload['currency'] ?? null),
            paidOn: $paid ? self::instant($payload['paydate'] ?? null) : null,
            transactionId: ($payload['tranID'] ?? '') === '' ? null : (string) $payload['tranID'],
        );
    }

    /**
     * Every Fiuu transaction for our order id: the batch query (24 hours,
     * several transactions), then the single one (7 days). An empty list
     * means Fiuu has none, which is Pending, never a failed lookup.
     *
     * @return list<array<string, mixed>>|PaymentResponse
     */
    private function transactions(string $orderId): array|PaymentResponse
    {
        $batch = $this->client()->asForm()->post('/RMS/query/q_oid_batch.php', [
            'oID' => $orderId, 'domain' => $this->merchantId, 'skey' => md5($orderId.$this->merchantId.$this->verifyKey), 'type' => '2',
        ]);
        $body = $batch->json();
        if ($batch->successful() && is_array($body) && array_is_list($body)) {
            return $body;
        }
        $code = is_array($body) ? (string) ($body['ErrorCode'] ?? '') : '';
        if (in_array($code, self::NOT_FOUND, true)) {
            return [];
        }
        if ($code !== 'Q06') {
            return $this->failureFrom($code, $body, $batch->status());
        }

        // Q06: older than the batch query's day. The single query wants the amount, from the stored hand-off.
        $amount = PaymentHandoff::for(self::KEY, $orderId)?->fields['post']['mpsamount'] ?? null;
        if ($amount === null) {
            return [];
        }
        $single = $this->client()->asForm()->post('/RMS/query/q_by_oid.php', [
            'amount' => $amount, 'oID' => $orderId, 'domain' => $this->merchantId, 'skey' => md5($orderId.$this->merchantId.$this->verifyKey.$amount), 'type' => '2',
        ]);
        $row = $single->json();
        if ($single->successful() && is_array($row) && isset($row['StatCode'])) {
            return [$row];
        }
        $code = is_array($row) ? (string) ($row['ErrorCode'] ?? '') : '';

        return in_array($code, self::NOT_FOUND, true) ? [] : $this->failureFrom($code, $row, $single->status());
    }

    /** The Middleware Test: a made-up order id answers "not found" only when the Merchant ID and Verify Key match. */
    private function keysAnswer(): PaymentResponse
    {
        $rows = $this->transactions('channel-test-'.bin2hex(random_bytes(6)));

        return $rows instanceof PaymentResponse ? $rows : PaymentResponse::success(['status' => 'keys_ok', 'actions' => []], PaymentStatus::Pending);
    }

    /** @param  array<string, mixed>|null  $paid  the captured transaction, if any */
    private function normalize(string $orderId, ?array $paid, ?string $link): array
    {
        return [
            'payment_request_id' => $orderId,
            'reference_id' => $orderId,
            'status' => $paid !== null ? 'paid' : 'pending',
            'actions' => $link === null ? [] : [['type' => 'REDIRECT', 'descriptor' => 'WEB_URL', 'value' => $link]],
            'charge' => $paid === null ? null : self::charge($paid['Amount'] ?? null, $paid['Currency'] ?? null),
            'in_progress' => false,
            'failure_is_final' => false,
            'ended_by_expiry' => false,
            // BillingDate is when the transaction was made, not paid (prod, 2026-12-19): paid_at falls back to now.
            'paid_on' => null,
            // Decision 16: the fee comes with the settlement (PR B), never the status answer.
            'fee_sen' => null,
            'transaction_id' => $paid === null ? null : (string) ($paid['TranID'] ?? ''),
        ];
    }

    private function failureFrom(string $code, mixed $body, int $status): PaymentResponse
    {
        $message = is_array($body) ? (string) ($body['ErrorDesc'] ?? '') : '';
        Log::warning('Fiuu status query failed', ['code' => $code, 'http' => $status]);

        return PaymentResponse::failure($code !== '' ? $code : (string) $status, $message !== '' ? $message : "Fiuu status query failed with HTTP {$status}");
    }

    private static function charge(mixed $amount, mixed $currency): ?Charge
    {
        $minor = Money::minor(is_string($amount) ? $amount : null);
        // Fiuu's real notification says `RM`, its status API `MYR` (prod, 2026-12-19); `skey` is over what was posted.
        $currency = $currency === 'RM' ? 'MYR' : $currency;

        return $minor === null || ! is_string($currency) || $currency === '' ? null : new Charge($currency, $minor);
    }

    /** Fiuu's dates are Malaysian time, `Y-m-d H:i:s`. */
    private static function instant(mixed $date): ?int
    {
        if (! is_string($date) || $date === '') {
            return null;
        }
        $at = Carbon::createFromFormat('Y-m-d H:i:s', $date, MalaysiaTime::TIMEZONE);

        return $at === null ? null : $at->getTimestamp();
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->apiUrl, '/'))
            ->acceptJson()
            ->timeout($this->timeoutSeconds)
            ->connectTimeout($this->connectTimeoutSeconds)
            ->retry([200, 500, 1000], when: TransientFailureRetryPolicy::shouldRetry(), throw: false);
    }
}
