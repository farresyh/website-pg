<?php

namespace Tests\Feature\Services\Payment;

use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\Chip\ChipGateway;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ADR-022 decision 5 — built directly from CHIP Collect's published
 * OpenAPI spec (docs.chip-in.asia/openapi/chip-collect.yaml, fetched
 * live 2026-08-03, not assumed): Bearer auth, `POST /purchases/` to
 * create, `GET /purchases/{id}/` to retrieve, `GET /public_key/` for
 * webhook RSA verification. Http::fake()-based only — no live CHIP
 * account exists yet (ADR-022 decision 5's own explicit gate: not
 * "verified" until a real app:chip-smoke-test passes).
 */
class ChipGatewayTest extends TestCase
{
    private function gateway(int $publicKeyTtl = 86400, ?string $callbackUrl = 'https://api.pekangame.space/api/webhooks/chip'): ChipGateway
    {
        return new ChipGateway(
            baseUrl: 'https://gate.chip-in.asia/api/v1',
            secretKey: 'sk_test_123',
            brandId: 'brand-uuid-123',
            webhookPublicKeyTtlSeconds: $publicKeyTtl,
            callbackUrl: $callbackUrl,
        );
    }

    private function probe(string $channelCode, bool $verifyChannel = true): PaymentRequest
    {
        return new PaymentRequest(
            referenceId: 'channel-test-1',
            charge: Charge::myr(100),
            country: 'MY',
            channelCode: $channelCode, payableUntil: now()->addMinutes(30),
            customer: new PaymentCustomer(referenceId: 'c-1', givenNames: 'Test', email: 'a@b.test'),
            verifyChannel: $verifyChannel,
        );
    }

    /**
     * 2026-10-28: CHIP's code for DuitNow QR is `dnqr`; we sent a guessed
     * `duitnow_qr`, which CHIP stored as-is, ignored, and fell back to the
     * card form. The Test probe now checks the code against CHIP's own list.
     */
    public function test_a_verified_probe_rejects_a_channel_code_chip_does_not_list(): void
    {
        Http::fake([
            'gate.chip-in.asia/api/v1/payment_methods/*' => Http::response(['available_payment_methods' => ['fpx', 'fpx_b2b1', 'dnqr']]),
            'gate.chip-in.asia/api/v1/purchases/' => Http::response(['id' => 'p-1', 'status' => 'created'], 201),
        ]);

        $response = $this->gateway()->createPayment($this->probe('duitnow_qr'));

        $this->assertFalse($response->success);
        $this->assertStringContainsString('dnqr', $response->errorMessage);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/purchases/'));
    }

    public function test_a_verified_probe_creates_the_purchase_for_a_listed_channel(): void
    {
        Http::fake([
            'gate.chip-in.asia/api/v1/payment_methods/*' => Http::response(['available_payment_methods' => ['fpx', 'dnqr']]),
            'gate.chip-in.asia/api/v1/purchases/' => Http::response(['id' => 'p-1', 'status' => 'created'], 201),
        ]);

        $this->assertTrue($this->gateway()->createPayment($this->probe('dnqr'))->success);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/payment_methods/')
            && $request['brand_id'] === 'brand-uuid-123' && $request['amount'] == 100);
    }

    public function test_a_normal_checkout_makes_no_extra_payment_methods_call(): void
    {
        Http::fake(['gate.chip-in.asia/api/v1/purchases/' => Http::response(['id' => 'p-1', 'status' => 'created'], 201)]);

        $this->gateway()->createPayment($this->probe('fpx', verifyChannel: false));

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/payment_methods/'));
    }

    /** ADR-154 2026-12-14 addendum: CHIP takes ringgit only, so a foreign charge never reaches it. */
    public function test_a_non_myr_charge_is_refused_before_chip(): void
    {
        Http::fake();

        $response = $this->gateway()->createPayment(new PaymentRequest(
            referenceId: 'PG-SG1', charge: new Charge('SGD', 965), country: 'SG', channelCode: 'fpx', payableUntil: now()->addMinutes(30),
        ));

        $this->assertSame('unsupported_currency', $response->errorCode);
        Http::assertNothingSent();
    }

    public function test_a_chip_error_body_surfaces_its_real_message(): void
    {
        Http::fake(['gate.chip-in.asia/*' => Http::response(['client.email' => [['code' => 'required', 'message' => 'This field is required.']]], 400)]);

        $response = $this->gateway()->createPayment($this->probe('fpx', verifyChannel: false));

        $this->assertStringContainsString('client.email', $response->errorMessage);
        $this->assertStringContainsString('This field is required.', $response->errorMessage);
    }

    public function test_create_payment_sends_bearer_auth_and_the_expected_request_shape(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123',
                'status' => 'created',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-123/',
                'reference' => 'KRS-1',
                'purchase' => ['total' => 10000],
            ], 201),
        ]);

        $this->gateway()->createPayment(new PaymentRequest(
            referenceId: 'KRS-1',
            charge: Charge::myr(10000),
            country: 'MY',
            channelCode: 'fpx', payableUntil: now()->addMinutes(30),
            channelProperties: [
                'success_return_url' => 'https://storefront.test/order/status/KRS-1',
                'failure_return_url' => 'https://storefront.test/order/status/KRS-1',
            ],
            description: 'PekanGame order KRS-1',
            customer: new PaymentCustomer(
                referenceId: 'KRS-1',
                givenNames: 'Buyer One',
                email: 'buyer@example.com',
                mobileNumber: '+60123456789',
            ),
        ));

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer sk_test_123')
                && $request->url() === 'https://gate.chip-in.asia/api/v1/purchases/'
                && $request['brand_id'] === 'brand-uuid-123'
                && $request['reference'] === 'KRS-1'
                && $request['client']['email'] === 'buyer@example.com'
                && $request['client']['full_name'] === 'Buyer One'
                && $request['client']['phone'] === '+60123456789'
                && $request['purchase']['currency'] === 'MYR'
                && $request['purchase']['products'][0]['price'] === 10000
                && $request['success_redirect'] === 'https://storefront.test/order/status/KRS-1'
                && $request['failure_redirect'] === 'https://storefront.test/order/status/KRS-1'
                && $request['success_callback'] === 'https://api.pekangame.space/api/webhooks/chip'
                && $request['payment_method_whitelist'] === ['fpx'];
        });
    }

    /**
     * ADR-110 PR-A decision 2 — a purchase this platform creates must
     * eventually become CHIP-side unpayable rather than sitting at
     * `overdue` forever (CHIP's own default: still payable past
     * `.due`). `.due` is the caller's payment window
     * (`PaymentRequest::$payableUntil`, ADR-022 2026-12-14 second
     * addendum, decision 2).
     */
    public function test_create_payment_sends_due_at_the_payable_window_and_due_strict(): void
    {
        Carbon::setTestNow('2026-09-19 10:00:00');

        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123', 'status' => 'created', 'checkout_url' => 'https://gate.chip-in.asia/p/x/',
                'reference' => 'KRS-1', 'purchase' => ['total' => 10000],
            ], 201),
        ]);

        $this->gateway()->createPayment(new PaymentRequest(
            referenceId: 'KRS-1',
            charge: Charge::myr(10000),
            country: 'MY',
            channelCode: 'fpx', payableUntil: now()->addMinutes(20),
            customer: new PaymentCustomer(referenceId: 'KRS-1', givenNames: 'Buyer One', email: 'buyer@example.com'),
        ));

        $expectedDue = Carbon::parse('2026-09-19 10:20:00')->timestamp;

        Http::assertSent(function ($request) use ($expectedDue) {
            return $request['due'] === $expectedDue
                && $request['purchase']['due_strict'] === true;
        });
    }

    /**
     * ADR-110 2026-10-29 addendum: one failed attempt ends the purchase, so a
     * cancelled bank login can never be paid again (CHIP cancels it itself).
     */
    public function test_create_payment_sends_single_attempt(): void
    {
        Http::fake(['gate.chip-in.asia/*' => Http::response(['id' => 'p-1', 'status' => 'created', 'purchase' => ['total' => 100]], 201)]);

        $this->gateway()->createPayment($this->probe('fpx', verifyChannel: false));

        Http::assertSent(fn ($request) => ($request['purchase']['single_attempt'] ?? null) === true);
    }

    /**
     * @return array<string, array{0: string, 1: bool|null, 2: bool}>
     */
    public static function finalFailureCases(): array
    {
        return [
            'cancelled is final' => ['cancelled', null, true],
            'expired is final' => ['expired', null, true],
            'overdue is final' => ['overdue', null, true],
            'blocked is final' => ['blocked', null, true],
            'error on a single-attempt purchase is final' => ['error', true, true],
            'error on a retryable purchase is not final' => ['error', false, false],
            'error with no single_attempt in the answer is not final' => ['error', null, false],
            'created is not a failure' => ['created', true, false],
            'paid is not a failure' => ['paid', true, false],
        ];
    }

    #[DataProvider('finalFailureCases')]
    public function test_get_payment_says_whether_a_failure_is_final(string $status, ?bool $singleAttempt, bool $expected): void
    {
        $purchase = ['total' => 100] + ($singleAttempt === null ? [] : ['single_attempt' => $singleAttempt]);
        Http::fake(['gate.chip-in.asia/*' => Http::response(['id' => 'p-1', 'status' => $status, 'purchase' => $purchase], 200)]);

        $result = $this->gateway()->getPayment('p-1');

        $this->assertSame($expected, $result->data['failure_is_final']);
        $this->assertSame($expected, $result->isFinalFailure());
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function expiryCases(): array
    {
        return ['expired' => ['expired', true], 'overdue' => ['overdue', true], 'cancelled' => ['cancelled', false], 'blocked' => ['blocked', false], 'paid' => ['paid', false]];
    }

    /** ADR-135 decision 6: `expired`/`overdue` end by expiry; every other final failure is a failure. */
    #[DataProvider('expiryCases')]
    public function test_get_payment_says_whether_a_purchase_ended_by_expiry(string $status, bool $expected): void
    {
        Http::fake(['gate.chip-in.asia/*' => Http::response(['id' => 'p-1', 'status' => $status, 'purchase' => ['total' => 100]], 200)]);

        $this->assertSame($expected, $this->gateway()->getPayment('p-1')->endedByExpiry());
    }

    /** ADR-135 decision 7: POST /purchases/{id}/cancel/ (probed in test mode 2026-11-02). */
    public function test_cancel_payment_posts_to_the_cancel_endpoint_and_normalises_the_answer(): void
    {
        Http::fake(['gate.chip-in.asia/api/v1/purchases/p-1/cancel/' => Http::response(['id' => 'p-1', 'status' => 'cancelled', 'purchase' => ['total' => 100]], 200)]);

        $result = $this->gateway()->cancelPayment('p-1');

        $this->assertTrue($result->success);
        $this->assertTrue($result->isFinalFailure());
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/purchases/p-1/cancel/'));
    }

    /** CHIP's 400 for a purchase that can no longer be paid (already paid or cancelled). */
    public function test_cancel_payment_reports_chips_refusal_as_a_failure(): void
    {
        Http::fake(['gate.chip-in.asia/*' => Http::response(['__all__' => [['message' => 'Only purchases that can be paid for can be canceled.', 'code' => 'purchase_cancel_wrong_status']]], 400)]);

        $result = $this->gateway()->cancelPayment('p-1');

        $this->assertFalse($result->success);
        $this->assertSame('400', $result->errorCode);
    }

    public function test_create_payment_omits_success_callback_when_no_callback_url_is_configured(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123', 'status' => 'created', 'checkout_url' => 'https://gate.chip-in.asia/p/x/',
                'reference' => 'KRS-1', 'purchase' => ['total' => 10000],
            ], 201),
        ]);

        $this->gateway(callbackUrl: null)->createPayment(new PaymentRequest(
            referenceId: 'KRS-1',
            charge: Charge::myr(10000),
            country: 'MY',
            channelCode: 'fpx', payableUntil: now()->addMinutes(30),
            customer: new PaymentCustomer(referenceId: 'KRS-1', givenNames: 'Buyer One', email: 'buyer@example.com'),
        ));

        Http::assertSent(fn ($request) => ! array_key_exists('success_callback', $request->data()));
    }

    public function test_create_payment_normalizes_a_successful_response(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123',
                'status' => 'created',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-123/',
                'reference' => 'KRS-1',
                'purchase' => ['total' => 10000],
            ], 201),
        ]);

        $result = $this->gateway()->createPayment(new PaymentRequest(
            referenceId: 'KRS-1',
            charge: Charge::myr(10000),
            country: 'MY',
            channelCode: 'fpx', payableUntil: now()->addMinutes(30),
            customer: new PaymentCustomer(referenceId: 'KRS-1', givenNames: 'Buyer One', email: 'buyer@example.com'),
        ));

        $this->assertTrue($result->success);
        $this->assertSame('purchase-123', $result->data['payment_request_id']);
        $this->assertSame('KRS-1', $result->data['reference_id']);
        $this->assertEquals(Charge::myr(10000), $result->data['charge']);
        $this->assertSame(PaymentStatus::Pending, $result->status);
    }

    /**
     * The storefront's extractCheckoutRedirectUrl() understands an
     * `actions: [{type, descriptor: "WEB_URL", value}]` array (or a
     * flat object with a `*_checkout_url` key as a fallback). CHIP's
     * own response has neither — it's a bare `checkout_url` string — so
     * ChipGateway must normalize into that array shape, or the
     * storefront would need CHIP-specific frontend logic (which it must
     * never need, per the gateway-agnostic PaymentResponse contract).
     */
    public function test_create_payment_normalizes_checkout_url_into_the_actions_array_shape(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123',
                'status' => 'created',
                'checkout_url' => 'https://gate.chip-in.asia/p/purchase-123/',
                'reference' => 'KRS-1',
                'purchase' => ['total' => 10000],
            ], 201),
        ]);

        $result = $this->gateway()->createPayment(new PaymentRequest(
            referenceId: 'KRS-1',
            charge: Charge::myr(10000),
            country: 'MY',
            channelCode: 'fpx', payableUntil: now()->addMinutes(30),
            customer: new PaymentCustomer(referenceId: 'KRS-1', givenNames: 'Buyer One', email: 'buyer@example.com'),
        ));

        $this->assertSame('WEB_URL', $result->data['actions'][0]['descriptor']);
        $this->assertSame('https://gate.chip-in.asia/p/purchase-123/', $result->data['actions'][0]['value']);
    }

    public function test_create_payment_normalizes_a_validation_failure(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['detail' => 'brand_id is invalid'], 400),
        ]);

        $result = $this->gateway()->createPayment(new PaymentRequest(
            referenceId: 'KRS-1',
            charge: Charge::myr(10000),
            country: 'MY',
            channelCode: 'fpx', payableUntil: now()->addMinutes(30),
        ));

        $this->assertFalse($result->success);
        $this->assertSame('brand_id is invalid', $result->errorMessage);
    }

    public function test_get_payment_fetches_by_id_and_normalizes_the_response(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123',
                'status' => 'paid',
                'reference' => 'KRS-1',
                'purchase' => ['total' => 10000],
            ], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        Http::assertSent(fn ($request) => $request->url() === 'https://gate.chip-in.asia/api/v1/purchases/purchase-123/'
            && $request->method() === 'GET');
        $this->assertTrue($result->success);
        $this->assertSame(PaymentStatus::Paid, $result->status);
        $this->assertEquals(Charge::myr(10000), $result->data['charge']);
    }

    /**
     * Reseller-family harden item D (docs/build-log.md): CHIP's own
     * OpenAPI spec types `purchase.total` as a string, not a number —
     * `normalizePurchase()` used to pass it through unconverted, so a
     * caller comparing it against a stored int `total_charged_sen` with
     * strict `!==` (`ReconcilePendingWalletTopupsCommand::recover()`)
     * would never match and silently refuse to credit forever.
     */
    public function test_get_payment_casts_a_string_total_to_an_int_amount_sen(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response([
                'id' => 'purchase-123',
                'status' => 'paid',
                'reference' => 'KRS-1',
                'purchase' => ['total' => '10000'],
            ], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertEquals(Charge::myr(10000), $result->data['charge']);
    }

    public function test_get_payment_maps_error_status_to_failed(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['id' => 'purchase-123', 'status' => 'error', 'purchase' => ['total' => 10000]], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    public function test_get_payment_maps_cancelled_status_to_failed(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['id' => 'purchase-123', 'status' => 'cancelled', 'purchase' => ['total' => 10000]], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    /**
     * ADR-110 PR-A — found live on a real stuck production order
     * (PG-ZUOSHF3Q9FOC, pending since 2026-09-11): CHIP's own
     * OpenAPI spec (fetched raw, not summarized) documents `overdue`
     * as "past its `.due`, but payment for it is still possible" —
     * but this platform's guest-checkout orders are never worth
     * resurrecting days later, so it's treated as a hard failure here,
     * same as `error`/`cancelled`.
     */
    public function test_get_payment_maps_overdue_status_to_failed(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['id' => 'purchase-123', 'status' => 'overdue', 'purchase' => ['total' => 10000]], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    /**
     * ADR-110 PR-A — reachable once `due_strict: true` (also this PR)
     * causes CHIP to set this status itself once `.due` passes.
     */
    public function test_get_payment_maps_expired_status_to_failed(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['id' => 'purchase-123', 'status' => 'expired', 'purchase' => ['total' => 10000]], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    /**
     * ADR-110 PR-A — CHIP's spec: "like `error`, but payment attempt
     * was blocked due to fraud scoring below threshold or other
     * security checks not passing."
     */
    public function test_get_payment_maps_blocked_status_to_failed(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['id' => 'purchase-123', 'status' => 'blocked', 'purchase' => ['total' => 10000]], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertSame(PaymentStatus::Failed, $result->status);
    }

    public function test_get_payment_maps_a_non_terminal_status_to_pending(): void
    {
        Http::fake([
            'gate.chip-in.asia/*' => Http::response(['id' => 'purchase-123', 'status' => 'hold', 'purchase' => ['total' => 10000]], 200),
        ]);

        $result = $this->gateway()->getPayment('purchase-123');

        $this->assertSame(PaymentStatus::Pending, $result->status);
    }

    public function test_parse_webhook_event_maps_a_paid_purchase(): void
    {
        $event = $this->gateway()->parseWebhookEvent([
            'event_type' => 'purchase.paid',
            'id' => 'purchase-123',
            'reference' => 'KRS-1',
            'status' => 'paid',
            'purchase' => ['total' => 10000],
        ]);

        $this->assertSame('purchase.paid', $event->eventType);
        $this->assertSame('KRS-1', $event->referenceId);
        $this->assertSame('purchase-123', $event->paymentRequestId);
        $this->assertSame(PaymentStatus::Paid, $event->status);
        $this->assertEquals(Charge::myr(10000), $event->charge);
    }

    /** ADR-127 F1/F2: CHIP's own paid time and fee ride on the event; absent before payment. */
    public function test_parse_webhook_event_carries_chips_paid_time_and_fee(): void
    {
        $paid = $this->gateway()->parseWebhookEvent([
            'event_type' => 'purchase.paid', 'id' => 'purchase-123', 'reference' => 'KRS-1', 'status' => 'paid',
            'purchase' => ['total' => 10000],
            'payment' => ['paid_on' => 1790783880, 'fee_amount' => 87, 'net_amount' => 9913],
        ]);
        $unpaid = $this->gateway()->parseWebhookEvent([
            'event_type' => 'purchase.payment_failure', 'id' => 'purchase-123', 'reference' => 'KRS-1', 'status' => 'error',
            'purchase' => ['total' => 10000], 'payment' => null,
        ]);

        $this->assertSame(1790783880, $paid->paidOn);
        $this->assertSame(87, $paid->feeSen);
        $this->assertNull($unpaid->paidOn);
        $this->assertNull($unpaid->feeSen);
    }

    public function test_parse_webhook_event_maps_a_payment_failure(): void
    {
        $event = $this->gateway()->parseWebhookEvent([
            'event_type' => 'purchase.payment_failure',
            'id' => 'purchase-123',
            'reference' => 'KRS-1',
            'status' => 'error',
            'purchase' => ['total' => 10000],
        ]);

        $this->assertSame(PaymentStatus::Failed, $event->status);
    }

    /**
     * Real RSA keypair generated in-test (not a live CHIP key) — signs
     * a raw body exactly the way CHIP's spec documents ("RSA PKCS#1
     * v1.5 signature of the SHA256 digest of the request body
     * buffer"), base64-encodes it into X-Signature, and proves
     * ChipGateway independently verifies it via the fetched public key
     * (GET /public_key/, faked here) rather than trusting anything the
     * request itself claims.
     */
    private function signedWebhookRequest(string $rawBody, \OpenSSLAsymmetricKey $privateKey): Request
    {
        openssl_sign($rawBody, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        $request = Request::create('/api/webhooks/chip', 'POST', content: $rawBody);
        $request->headers->set('X-Signature', base64_encode($signature));

        return $request;
    }

    public function test_verify_webhook_signature_accepts_a_validly_signed_body(): void
    {
        $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($keyPair, $privateKeyPem);
        $publicKeyPem = openssl_pkey_get_details($keyPair)['key'];

        Http::fake(['gate.chip-in.asia/*' => Http::response(json_encode($publicKeyPem), 200)]);

        $rawBody = '{"event_type":"purchase.paid","id":"purchase-123"}';
        $request = $this->signedWebhookRequest($rawBody, openssl_pkey_get_private($privateKeyPem));

        $this->assertTrue($this->gateway()->verifyWebhookSignature($request));
    }

    public function test_verify_webhook_signature_rejects_a_body_that_was_tampered_with_after_signing(): void
    {
        $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($keyPair, $privateKeyPem);
        $publicKeyPem = openssl_pkey_get_details($keyPair)['key'];

        Http::fake(['gate.chip-in.asia/*' => Http::response(json_encode($publicKeyPem), 200)]);

        $signedRequest = $this->signedWebhookRequest('{"event_type":"purchase.paid","id":"purchase-123"}', openssl_pkey_get_private($privateKeyPem));
        $tamperedRequest = Request::create('/api/webhooks/chip', 'POST', content: '{"event_type":"purchase.paid","id":"purchase-999"}');
        $tamperedRequest->headers->set('X-Signature', $signedRequest->headers->get('X-Signature'));

        $this->assertFalse($this->gateway()->verifyWebhookSignature($tamperedRequest));
    }

    public function test_verify_webhook_signature_rejects_a_signature_from_the_wrong_private_key(): void
    {
        $realKeyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $realPublicKeyPem = openssl_pkey_get_details($realKeyPair)['key'];

        $attackerKeyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($attackerKeyPair, $attackerPrivateKeyPem);

        Http::fake(['gate.chip-in.asia/*' => Http::response(json_encode($realPublicKeyPem), 200)]);

        $rawBody = '{"event_type":"purchase.paid","id":"purchase-123"}';
        $request = $this->signedWebhookRequest($rawBody, openssl_pkey_get_private($attackerPrivateKeyPem));

        $this->assertFalse($this->gateway()->verifyWebhookSignature($request));
    }

    public function test_verify_webhook_signature_rejects_a_missing_signature_header(): void
    {
        $request = Request::create('/api/webhooks/chip', 'POST', content: '{"event_type":"purchase.paid"}');

        $this->assertFalse($this->gateway()->verifyWebhookSignature($request));
    }

    public function test_verify_webhook_signature_caches_the_public_key_across_calls(): void
    {
        $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($keyPair, $privateKeyPem);
        $publicKeyPem = openssl_pkey_get_details($keyPair)['key'];

        Http::fake(['gate.chip-in.asia/*' => Http::response(json_encode($publicKeyPem), 200)]);

        $gateway = $this->gateway();
        $gateway->verifyWebhookSignature($this->signedWebhookRequest('body-one', openssl_pkey_get_private($privateKeyPem)));
        $gateway->verifyWebhookSignature($this->signedWebhookRequest('body-two', openssl_pkey_get_private($privateKeyPem)));

        Http::assertSentCount(1);
    }

    /**
     * A CHIP-side account key rotation: the cached key no longer verifies
     * a genuinely-signed delivery. The gateway re-fetches once and retries
     * against the new key rather than rejecting (which would strand the
     * order on the 15-min PAY-3 poll until the 24h TTL expired).
     */
    public function test_verify_webhook_signature_refetches_the_key_when_a_cached_key_stops_verifying(): void
    {
        $oldPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $oldPublicKeyPem = openssl_pkey_get_details($oldPair)['key'];

        $newPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($newPair, $newPrivateKeyPem);
        $newPublicKeyPem = openssl_pkey_get_details($newPair)['key'];

        // Stale key already cached; CHIP now serves the rotated one.
        Cache::put('payment-gateway.chip.public_key', $oldPublicKeyPem, 86400);
        Http::fake(['gate.chip-in.asia/*' => Http::response(json_encode($newPublicKeyPem), 200)]);

        $request = $this->signedWebhookRequest(
            '{"event_type":"purchase.paid","id":"purchase-123"}',
            openssl_pkey_get_private($newPrivateKeyPem),
        );

        $this->assertTrue($this->gateway()->verifyWebhookSignature($request));
        Http::assertSentCount(1);
    }

    /**
     * The re-fetch is cooldown-guarded: a burst of forged signatures must
     * not turn into a burst of GET /public_key/ calls.
     */
    public function test_verify_webhook_signature_rate_limits_the_key_refetch_under_a_forged_signature_burst(): void
    {
        $realPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $realPublicKeyPem = openssl_pkey_get_details($realPair)['key'];

        $attackerPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($attackerPair, $attackerPrivateKeyPem);

        Cache::put('payment-gateway.chip.public_key', $realPublicKeyPem, 86400);
        Http::fake(['gate.chip-in.asia/*' => Http::response(json_encode($realPublicKeyPem), 200)]);

        $gateway = $this->gateway();
        for ($i = 0; $i < 5; $i++) {
            $forged = $this->signedWebhookRequest(
                '{"event_type":"purchase.paid","id":"purchase-'.$i.'"}',
                openssl_pkey_get_private($attackerPrivateKeyPem),
            );
            $this->assertFalse($gateway->verifyWebhookSignature($forged));
        }

        // First forged request refetches once; the cooldown blocks the rest.
        Http::assertSentCount(1);
    }
}
