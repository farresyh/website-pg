<?php

namespace Tests\Feature\Services\Payment\Curlec;

use App\Models\PaymentHandoff;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\Curlec\CurlecGateway;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-022 2026-12-11 Curlec addendum, decisions 6–13, 16. The two HTML
 * shapes are the live probes' of 2026-12-11 (pay_UAakikdiElYfeM Touch 'n Go,
 * pay_UAb4eGsWjUuURy GrabPay) with their values replaced.
 */
class CurlecGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://api.razorpay.com';

    private const TNG = 'https://m.tngdigital.com.my/s/cashier/index.html?timestamp=1&bizNo=2&merchantId=3&sign=A%252B';

    public static function tngPage(string $target = self::TNG): string
    {
        return '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url='.htmlspecialchars($target).'">'
            .'<script>var payment_id = "pay_X"; if (window.opener) { opener.setPaymentID(payment_id); }</script></head><body>Redirecting…</body></html>';
    }

    public static function eghlPage(string $action = 'https://securepay.e-ghl.com/IPG/Payment.aspx', string $extraInput = ''): string
    {
        return <<<HTML
<!doctype html><html><head><title>Processing, Please Wait...</title><meta http-equiv="X-UA-Compatible" content="IE=edge">
<script>var events = { page: 'gateway_postform', props: { payment_id: 'pay_X' } }</script></head>
<body><div id="cntnt">LWF GROUP SDN BHD</div>
<form id="form1" name="form1" action="{$action}" method="post" onsubmit="return true;">
  <input type="hidden" name="Amount" value="1.00">
  <input type="hidden" name="CurrencyCode" value="MYR">
  <input type="hidden" name="HashValue" value="abc&amp;def">
  <input type="hidden" name="IssuingBank" value="GrabPay">
  <input type="hidden" name="PaymentID" value="P1">
  <input type="hidden" name="ServiceID" value="CDH">
  {$extraInput}
</form>
<form id="form2" name="form2"><input type="hidden" name="type" value="first"><input type="hidden" name="gateway" value=""></form>
<script>if (window.RazorpayShield) { /* … */ } else { document.form1.submit(); }</script>
</body></html>
HTML;
    }

    private function gateway(string $defaultContact = ''): CurlecGateway
    {
        return new CurlecGateway(self::BASE, 'rzp_live_1', 'secret-1', 'whsec-1', $defaultContact);
    }

    private function request(array $overrides = []): PaymentRequest
    {
        return new PaymentRequest(...array_merge([
            'payableUntil' => now()->addMinutes(30),
            'referenceId' => 'PG-ABC123',
            'charge' => Charge::myr(1016),
            'country' => 'MY',
            'channelCode' => 'tng_b',
            'returnUrl' => 'https://pekangame.space/order/status/PG-ABC123',
            'description' => '100 Diamonds',
            'customer' => new PaymentCustomer(referenceId: 'PG-ABC123', givenNames: 'Ali', email: 'ali@example.com', mobileNumber: '+60123456789'),
            'customerReference' => 'PekanGame PG-ABC123',
            'clientIp' => '203.0.113.9',
            'userAgent' => 'Mozilla/5.0 (iPhone)',
        ], $overrides));
    }

    private function order(array $overrides = []): array
    {
        return array_merge(['id' => 'order_1', 'entity' => 'order', 'amount' => 1016, 'currency' => 'MYR', 'receipt' => 'PG-ABC123',
            'status' => 'created', 'created_at' => now()->getTimestamp(), 'notes' => ['reference' => 'PG-ABC123']], $overrides);
    }

    private function payment(array $overrides = []): array
    {
        return array_merge(['id' => 'pay_1', 'entity' => 'payment', 'amount' => 1016, 'currency' => 'MYR', 'status' => 'created',
            'order_id' => 'order_1', 'method' => 'wallet', 'wallet' => 'touchngo', 'fee' => null, 'tax' => null,
            'created_at' => now()->getTimestamp(), 'notes' => ['reference' => 'PG-ABC123']], $overrides);
    }

    private function fakeCreate(string $page): void
    {
        Http::fake([
            self::BASE.'/v1/orders' => Http::response($this->order()),
            self::BASE.'/v1/payments/create/redirect' => Http::response($page, 200, ['Content-Type' => 'text/html']),
        ]);
    }

    public function test_touch_n_go_goes_straight_to_the_wallet_and_returns_to_the_status_page(): void
    {
        $this->fakeCreate(self::tngPage());

        $response = $this->gateway()->createPayment($this->request());

        $this->assertTrue($response->success, (string) $response->errorMessage);
        $this->assertSame(PaymentStatus::Pending, $response->status);
        $this->assertSame('order_1', $response->data['payment_request_id']);
        $this->assertSame(self::TNG, $response->data['actions'][0]['value']);

        $handoff = PaymentHandoff::for(CurlecGateway::KEY, 'order_1');
        $this->assertSame(PaymentHandoff::KIND_URL, $handoff->kind);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BASE.'/v1/orders'
            && $r['receipt'] === 'PG-ABC123' && $r['amount'] === 1016 && $r['notes'] === ['reference' => 'PG-ABC123']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BASE.'/v1/payments/create/redirect'
            && $r['order_id'] === 'order_1' && $r['wallet'] === 'touchngo' && $r['method'] === 'wallet'
            && $r['contact'] === '+60123456789' && $r['ip'] === '203.0.113.9' && $r['user_agent'] === 'Mozilla/5.0 (iPhone)'
            && $r['callback_url'] === route('payments.return', ['token' => $handoff->token]) && $r['notes'] === ['reference' => 'PG-ABC123']);

        // Curlec POSTs the customer back to that token: our status page, never its body.
        $this->post("/api/payments/return/{$handoff->token}", ['razorpay_payment_id' => 'pay_forged'])
            ->assertStatus(303)->assertRedirect('https://pekangame.space/order/status/PG-ABC123');
    }

    public function test_grabpay_goes_through_our_own_form_page_never_curlecs(): void
    {
        $this->fakeCreate(self::eghlPage());

        $response = $this->gateway()->createPayment($this->request(['channelCode' => 'grab_b']));

        $handoff = PaymentHandoff::for(CurlecGateway::KEY, 'order_1');
        $this->assertSame(PaymentHandoff::KIND_FORM, $handoff->kind);
        $this->assertSame(['Amount' => '1.00', 'CurrencyCode' => 'MYR', 'HashValue' => 'abc&def', 'IssuingBank' => 'GrabPay', 'PaymentID' => 'P1', 'ServiceID' => 'CDH'], $handoff->fields);
        $this->assertSame(route('payments.handoff', ['token' => $handoff->token]), $response->data['actions'][0]['value']);

        $page = $this->get($response->data['actions'][0]['value'])->assertOk();
        $this->assertStringContainsString('action="https://securepay.e-ghl.com/IPG/Payment.aspx"', $page->getContent());
        $this->assertStringNotContainsString('RazorpayShield', $page->getContent());
        $this->assertStringContainsString('form-action https://securepay.e-ghl.com', $page->headers->get('Content-Security-Policy'));
    }

    public function test_only_the_known_shapes_are_accepted(): void
    {
        $this->assertSame('url', CurlecGateway::handoffFrom(self::tngPage())['kind']);
        $this->assertSame('form', CurlecGateway::handoffFrom(self::eghlPage())['kind']);

        foreach ([
            'another wallet host' => self::tngPage('https://evil.example/s/cashier'),
            'plain http' => self::tngPage('http://m.tngdigital.com.my/s/cashier'),
            'a look-alike host' => self::tngPage('https://m.tngdigital.com.my.evil.example/x'),
            'a form to another host' => self::eghlPage('https://evil.example/IPG/Payment.aspx'),
            'a visible input' => self::eghlPage(extraInput: '<input type="text" name="card">'),
            'a second outward form' => self::eghlPage(extraInput: '</form><form action="https://securepay.e-ghl.com/x" method="post"><input type="hidden" name="a" value="b">'),
            'a refresh and a form' => str_replace('<head>', '<head><meta http-equiv="refresh" content="0;url='.self::TNG.'">', self::eghlPage()),
            'an error page' => '<html><body>Payment failed</body></html>',
            'nothing' => '',
        ] as $case => $html) {
            $this->assertNull(CurlecGateway::handoffFrom($html), $case);
        }
    }

    public function test_an_unknown_page_fails_the_create_and_stores_nothing(): void
    {
        $this->fakeCreate('<html><body>Something new</body></html>');

        $response = $this->gateway()->createPayment($this->request());

        $this->assertFalse($response->success);
        $this->assertSame('unexpected_page', $response->errorCode);
        $this->assertSame(0, PaymentHandoff::query()->count());
    }

    public function test_the_customers_ip_browser_and_a_valid_contact_are_required_before_anything_is_created(): void
    {
        Http::fake();

        $this->assertSame('missing_client', $this->gateway()->createPayment($this->request(['clientIp' => null]))->errorCode);
        $this->assertSame('missing_client', $this->gateway()->createPayment($this->request(['userAgent' => '']))->errorCode);
        $this->assertSame('invalid_contact', $this->gateway()->createPayment($this->request([
            'customer' => new PaymentCustomer(referenceId: 'M-1', givenNames: 'Member', email: 'm@example.com'),
        ]))->errorCode);
        $this->assertSame('unsupported_channel', $this->gateway()->createPayment($this->request(['channelCode' => 'tng_a']))->errorCode);
        // No keys saved in Middleware: said first, not hidden behind the contact check.
        $this->assertSame('not_configured', (new CurlecGateway(self::BASE, '', '', ''))->createPayment($this->request([
            'customer' => new PaymentCustomer(referenceId: 'M-1', givenNames: 'Member', email: 'm@example.com'),
        ]))->errorCode);
        Http::assertNothingSent();
    }

    public function test_membership_sends_the_company_contact_from_middleware(): void
    {
        $this->fakeCreate(self::tngPage());

        $response = $this->gateway('011-1888 4011')->createPayment($this->request([
            'customer' => new PaymentCustomer(referenceId: 'M-1', givenNames: 'Member', email: 'm@example.com'),
        ]));

        $this->assertTrue($response->success);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/create/redirect') && $r['contact'] === '+601118884011');
    }

    public function test_a_replayed_attempt_reuses_the_order_holding_its_receipt_and_its_hand_off(): void
    {
        PaymentHandoff::remember(CurlecGateway::KEY, 'order_1', PaymentHandoff::KIND_URL, self::TNG);
        Http::fake([
            self::BASE.'/v1/orders' => Http::response(['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => 'Duplicate request']], 400),
            self::BASE.'/v1/orders?receipt=PG-ABC123' => Http::response(['items' => [$this->order()]]),
        ]);

        $response = $this->gateway()->createPayment($this->request());

        $this->assertTrue($response->success);
        $this->assertSame('order_1', $response->data['payment_request_id']);
        $this->assertSame(self::TNG, $response->data['actions'][0]['value']);
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/create/redirect'));
    }

    public function test_a_replayed_attempt_whose_order_has_no_payment_yet_creates_it(): void
    {
        Http::fake([
            self::BASE.'/v1/orders' => Http::response(['error' => ['description' => 'Duplicate request']], 400),
            self::BASE.'/v1/orders?receipt=PG-ABC123' => Http::response(['items' => [$this->order()]]),
            self::BASE.'/v1/payments/create/redirect' => Http::response(self::tngPage()),
        ]);

        $this->assertTrue($this->gateway()->createPayment($this->request())->success);
        $this->assertNotNull(PaymentHandoff::for(CurlecGateway::KEY, 'order_1'));
    }

    public function test_a_receipt_held_for_another_amount_is_refused(): void
    {
        Http::fake([
            self::BASE.'/v1/orders' => Http::response(['error' => ['description' => 'Duplicate request']], 400),
            self::BASE.'/v1/orders?receipt=PG-ABC123' => Http::response(['items' => [$this->order(['amount' => 999])]]),
        ]);

        $this->assertSame('receipt_mismatch', $this->gateway()->createPayment($this->request())->errorCode);
    }

    public function test_the_middleware_test_keeps_no_hand_off(): void
    {
        $this->fakeCreate(self::eghlPage());

        $response = $this->gateway()->createPayment($this->request(['verifyChannel' => true, 'channelCode' => 'boost_b']));

        $this->assertTrue($response->success);
        $this->assertSame(0, PaymentHandoff::query()->count());
    }

    /**
     * Decision 10, every branch. Curlec never reports expiry, so the adapter
     * never ends a payment itself; the record's window does, through
     * `PaymentGatewayFactory::lookup()` (ADR-022 2026-12-14 second addendum,
     * decision 4; `PaymentWindowTest`).
     */
    public function test_status_captured_is_paid_authorized_is_in_progress_and_nothing_else_ends(): void
    {
        Carbon::setTestNow('2026-12-11 12:00:00');
        $now = now()->getTimestamp();
        $cases = [
            'captured' => [[$this->payment(['status' => 'failed', 'created_at' => $now - 3000]), $this->payment(['id' => 'pay_2', 'status' => 'captured', 'fee' => 16, 'tax' => 1, 'created_at' => $now - 2000])], 'paid', PaymentStatus::Paid, false],
            'authorized, even late' => [[$this->payment(['status' => 'authorized', 'created_at' => $now - 9000])], 'authorized', PaymentStatus::Pending, true],
            'failed, long ago' => [[$this->payment(['status' => 'failed', 'created_at' => $now - 9000])], 'created', PaymentStatus::Pending, false],
            'no payment' => [[], 'created', PaymentStatus::Pending, false],
        ];

        $payments = [];
        Http::fake(function (HttpRequest $r) use (&$payments, $now) {
            return str_ends_with($r->url(), '/payments')
                ? Http::response(['items' => $payments])
                : Http::response($this->order(['created_at' => $now - 3600]));
        });

        foreach ($cases as $case => [$payments, $status, $expected, $inProgress]) {

            $response = $this->gateway()->getPayment('order_1');

            $this->assertSame($expected, $response->status, $case);
            $this->assertSame($status, $response->data['status'], $case);
            $this->assertSame($inProgress, $response->data['in_progress'], $case);
            $this->assertFalse($response->isFinalFailure(), $case);
            if ($expected === PaymentStatus::Paid) {
                $this->assertSame(16, $response->data['fee_sen'], 'fee already includes tax: never fee + tax');
                $this->assertSame($now - 2000, $response->data['paid_on']);
                $this->assertEquals(Charge::myr(1016), $response->data['charge']);
            }
        }
    }

    public function test_the_webhook_is_verified_with_the_webhook_secret_and_parsed_by_order_id(): void
    {
        $body = json_encode(['entity' => 'event', 'event' => 'payment.captured', 'payload' => ['payment' => ['entity' => $this->payment(['status' => 'captured', 'fee' => 16, 'tax' => 1])]]]);
        $signed = fn (string $secret) => Request::create('/api/webhooks/curlec', 'POST', server: ['HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret)], content: $body);

        $this->assertTrue($this->gateway()->verifyWebhookSignature($signed('whsec-1')));
        $this->assertFalse($this->gateway()->verifyWebhookSignature($signed('secret-1')), 'the Key Secret is not the webhook secret');

        $event = $this->gateway()->parseWebhookEvent(json_decode($body, true));
        $this->assertSame(PaymentStatus::Paid, $event->status);
        $this->assertSame('PG-ABC123', $event->referenceId);
        $this->assertSame('order_1', $event->paymentRequestId);
        $this->assertEquals(Charge::myr(1016), $event->charge);
        $this->assertSame(16, $event->feeSen);

        $failed = $this->gateway()->parseWebhookEvent(['event' => 'payment.failed', 'payload' => ['payment' => ['entity' => $this->payment(['status' => 'failed'])]]]);
        $this->assertSame(PaymentStatus::Pending, $failed->status);
        $usd = $this->gateway()->parseWebhookEvent(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => $this->payment(['status' => 'captured', 'currency' => 'USD'])]]]);
        $this->assertFalse(Charge::myr(1016)->equals($usd->charge), 'a USD answer never equals the MYR charge');
    }
}
