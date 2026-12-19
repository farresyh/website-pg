<?php

namespace Tests\Feature\Services\Payment\Fiuu;

use App\Models\PaymentHandoff;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\Fiuu\FiuuGateway;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-022 2026-12-19 Fiuu addendum, decisions 4–13. The status answers are
 * the live `q_oid_batch` / `q_by_oid` replies of 2026-12-19 (probe orders,
 * nothing paid) with their values replaced.
 */
class FiuuGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.fiuu.com';

    private function gateway(string $defaultContact = ''): FiuuGateway
    {
        return new FiuuGateway(self::API, 'pekangame', 'verify-1', 'secret-1', $defaultContact);
    }

    private function request(array $overrides = []): PaymentRequest
    {
        return new PaymentRequest(...array_merge([
            'payableUntil' => now()->addMinutes(15),
            'referenceId' => 'PG-ABC123',
            'charge' => Charge::myr(110),
            'country' => 'MY',
            'channelCode' => 'tng_f',
            'returnUrl' => 'https://pekangame.com/order/status/PG-ABC123',
            'description' => '100 Diamonds',
            'customer' => new PaymentCustomer(referenceId: 'PG-ABC123', givenNames: 'Ali', email: 'ali@example.com', mobileNumber: '+60123456789'),
            'customerReference' => 'PekanGame PG-ABC123',
        ], $overrides));
    }

    private static function row(string $stat, string $tranId = '4280942317', string $amount = '1.10'): array
    {
        return ['TranID' => $tranId, 'BillingDate' => '2026-12-19 14:44:57', 'StatCode' => $stat, 'StatName' => $stat === '00' ? 'captured' : 'failed', 'Amount' => $amount, 'Currency' => 'MYR', 'ErrorCode' => null];
    }

    /** Fiuu's notification as it posts it: form fields, `skey` over the strings as sent. */
    public static function notification(array $overrides = [], string $secret = 'secret-1'): array
    {
        $fields = array_merge([
            'nbcb' => '2', 'tranID' => '4280942317', 'orderid' => 'PG-ABC123', 'status' => '00', 'domain' => 'pekangame',
            'amount' => '1.10', 'currency' => 'MYR', 'appcode' => '', 'paydate' => '2026-12-19 15:01:02', 'channel' => 'TNG-EWALLET',
            'error_code' => '', 'error_desc' => '',
        ], $overrides);
        $pre = md5($fields['tranID'].$fields['orderid'].$fields['status'].$fields['domain'].$fields['amount'].$fields['currency']);
        $fields['skey'] ??= md5($fields['paydate'].$fields['domain'].$pre.$fields['appcode'].$secret);

        return $fields;
    }

    public function test_the_extended_vcode_signs_amount_merchant_order_key_and_currency(): void
    {
        // Live probe 2026-12-19: the basic formula (no currency) answers P03.
        $this->assertSame(md5('1.10pekangamePG-ABC123verify-1MYR'), FiuuGateway::vcode('1.10', 'pekangame', 'PG-ABC123', 'verify-1', 'MYR'));
    }

    public function test_create_makes_no_fiuu_call_and_stores_a_seamless_handoff(): void
    {
        Http::fake();

        $response = $this->gateway()->createPayment($this->request());

        Http::assertNothingSent();
        $this->assertTrue($response->success);
        $this->assertSame(PaymentStatus::Pending, $response->status);
        $handoff = PaymentHandoff::for(FiuuGateway::KEY, 'PG-ABC123');
        $this->assertSame(PaymentHandoff::KIND_SEAMLESS, $handoff->kind);
        $this->assertSame(FiuuGateway::SEAMLESS_URL, $handoff->target);
        $this->assertSame('PG-ABC123', $response->data['payment_request_id']);
        $this->assertSame(route('payments.handoff', ['token' => $handoff->token]), $response->data['actions'][0]['value']);
        $this->assertNotNull($handoff->expires_at);

        $this->assertSame(['m.tngdigital.com.my/', 'partner-api.grab.com/', 'pay.fiuu.com/RMS/tng/'], $handoff->fields['allow']);
        $this->assertSame('POST', $handoff->fields['method']);
        $fields = $handoff->fields['post'];
        $this->assertSame('TNG-EWALLET', $fields['mpschannel']);
        $this->assertSame('1.10', $fields['mpsamount']);
        $this->assertSame('PG-ABC123', $fields['mpsorderid']);
        $this->assertSame('MYR', $fields['mpscurrency']);
        $this->assertSame('60123456789', $fields['mpsbill_mobile']);
        $this->assertSame(FiuuGateway::vcode('1.10', 'pekangame', 'PG-ABC123', 'verify-1', 'MYR'), $fields['mpsvcode']);
        $this->assertSame(route('payments.return', ['token' => $handoff->token]), $fields['mpsreturnurl']);
        $this->assertSame(route('webhooks.payment', ['gateway' => 'fiuu']), $fields['mpsnotifyurl']);
        $this->assertSame(route('webhooks.payment', ['gateway' => 'fiuu']), $fields['mpscallbackurl']);
        // Neither key ever reaches the browser: only their hash of this one order and amount.
        $this->assertStringNotContainsString('verify-1', json_encode($fields));
        $this->assertStringNotContainsString('secret-1', json_encode($fields));
    }

    public function test_a_replay_returns_the_same_handoff(): void
    {
        $first = $this->gateway()->createPayment($this->request());
        $second = $this->gateway()->createPayment($this->request());

        $this->assertSame($first->data['actions'][0]['value'], $second->data['actions'][0]['value']);
        $this->assertSame(1, PaymentHandoff::query()->count());
    }

    public function test_create_refuses_what_fiuu_would_refuse(): void
    {
        $this->assertSame('unsupported_channel', $this->gateway()->createPayment($this->request(['channelCode' => 'shopee_f']))->errorCode);
        $this->assertSame('unsupported_currency', $this->gateway()->createPayment($this->request(['charge' => new Charge('SGD', 110)]))->errorCode);
        $this->assertSame('reference_too_long', $this->gateway()->createPayment($this->request(['referenceId' => str_repeat('A', 33)]))->errorCode);
        $this->assertSame('not_configured', (new FiuuGateway(self::API, 'pekangame', '', 'secret-1'))->createPayment($this->request())->errorCode);
        // Membership has no phone: without the Middleware contact Fiuu would answer P04.
        $noPhone = $this->request(['referenceId' => 'MS-1', 'customer' => new PaymentCustomer(referenceId: 'MS-1', givenNames: 'Member', email: 'a@example.com')]);
        $this->assertSame('invalid_contact', $this->gateway()->createPayment($noPhone)->errorCode);
        $this->assertSame(0, PaymentHandoff::query()->count());

        // With the company's number set in Middleware, Membership goes through.
        $this->assertTrue($this->gateway('0123334444')->createPayment($noPhone)->success);
        $this->assertSame('60123334444', PaymentHandoff::for(FiuuGateway::KEY, 'MS-1')->fields['post']['mpsbill_mobile']);
    }

    public function test_the_middleware_test_checks_the_keys_and_stores_nothing(): void
    {
        Http::fake([self::API.'/RMS/query/q_oid_batch.php' => Http::response('{"ErrorCode":"Q203","ErrorDesc":"Transaction record not found."}')]);

        $response = $this->gateway()->createPayment($this->request(['referenceId' => 'channel-test-01JFZ6S9ZK8W3Q0M5V7B2N4C6D', 'verifyChannel' => true]));

        $this->assertTrue($response->success);
        $this->assertSame(0, PaymentHandoff::query()->count());
    }

    public function test_status_is_paid_only_when_one_of_the_orders_transactions_is_captured(): void
    {
        $this->gateway()->createPayment($this->request());
        Http::fake([self::API.'/RMS/query/q_oid_batch.php' => Http::sequence()
            ->push([self::row('11', '2'), self::row('00', '1')])
            ->push([self::row('11', '2'), self::row('11', '1')])
            ->push('{"ErrorCode":"Q203","ErrorDesc":"Transaction record not found."}'),
        ]);

        $paid = $this->gateway()->getPayment('PG-ABC123');
        $this->assertSame(PaymentStatus::Paid, $paid->status);
        $this->assertTrue(Charge::myr(110)->equals($paid->data['charge']));
        $this->assertSame('1', $paid->data['transaction_id']);
        // BillingDate is when the transaction was made, not paid: the order's paid_at falls back to when we learn of it.
        $this->assertNull($paid->data['paid_on']);

        // A closed TNG QR is `11` within a minute; the customer may still pay a new one.
        $closed = $this->gateway()->getPayment('PG-ABC123');
        $this->assertTrue($closed->success);
        $this->assertSame(PaymentStatus::Pending, $closed->status);
        $this->assertFalse($closed->data['in_progress']);

        // The browser never reached Fiuu: Pending, so the payment window ends it and holds come back.
        $none = $this->gateway()->getPayment('PG-ABC123');
        $this->assertTrue($none->success);
        $this->assertSame(PaymentStatus::Pending, $none->status);
        // The checkout response reads its action here, before Fiuu has heard of the payment.
        $this->assertSame(PaymentHandoff::for(FiuuGateway::KEY, 'PG-ABC123')->actionUrl(), $none->data['actions'][0]['value']);

        Http::assertSent(fn (HttpRequest $r) => $r['oID'] === 'PG-ABC123' && $r['domain'] === 'pekangame' && $r['skey'] === md5('PG-ABC123pekangameverify-1') && $r['type'] === '2');
    }

    public function test_an_order_older_than_a_day_falls_back_to_the_single_query(): void
    {
        $this->gateway()->createPayment($this->request());
        Http::fake([
            self::API.'/RMS/query/q_oid_batch.php' => Http::response('{"ErrorCode":"Q06","ErrorDesc":"Query period expired."}'),
            self::API.'/RMS/query/q_by_oid.php' => Http::response(self::row('00', '9') + ['OrderID' => 'PG-ABC123']),
        ]);

        $this->assertSame(PaymentStatus::Paid, $this->gateway()->getPayment('PG-ABC123')->status);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), 'q_by_oid.php') && $r['amount'] === '1.10' && $r['skey'] === md5('PG-ABC123pekangameverify-11.10'));
    }

    public function test_a_status_error_is_a_failed_lookup_never_a_guess(): void
    {
        Http::fake([self::API.'/RMS/query/q_oid_batch.php' => Http::response('{"ErrorCode":"Q99","ErrorDesc":"Service blocked."}')]);

        $answer = $this->gateway()->getPayment('PG-ABC123');

        $this->assertFalse($answer->success);
        $this->assertSame('Q99', $answer->errorCode);
    }

    public function test_the_webhook_signature_is_fiuus_skey_over_the_posted_strings(): void
    {
        $gateway = $this->gateway();

        $this->assertTrue($gateway->verifyWebhookSignature(Request::create('/', 'POST', self::notification())));
        $this->assertFalse($gateway->verifyWebhookSignature(Request::create('/', 'POST', self::notification(['amount' => '0.10', 'skey' => self::notification()['skey']]))));
        $this->assertFalse($gateway->verifyWebhookSignature(Request::create('/', 'POST', self::notification([], 'another-secret'))));
        $this->assertFalse($gateway->verifyWebhookSignature(Request::create('/', 'POST', self::notification(['domain' => 'someone-else']))));
        $this->assertFalse((new FiuuGateway(self::API, 'pekangame', 'verify-1', ''))->verifyWebhookSignature(Request::create('/', 'POST', self::notification([], ''))));
    }

    public function test_a_notification_parses_to_our_reference_its_amount_and_its_transaction(): void
    {
        $event = $this->gateway()->parseWebhookEvent(self::notification());

        $this->assertSame('PG-ABC123', $event->referenceId);
        $this->assertSame('PG-ABC123', $event->paymentRequestId);
        $this->assertSame(PaymentStatus::Paid, $event->status);
        $this->assertTrue(Charge::myr(110)->equals($event->charge));
        $this->assertSame('4280942317', $event->transactionId);
        $this->assertNull($event->feeSen);
        $this->assertSame(strtotime('2026-12-19 07:01:02 UTC'), $event->paidOn);

        $this->assertSame(PaymentStatus::Pending, $this->gateway()->parseWebhookEvent(self::notification(['status' => '11']))->status);
        $this->assertSame(PaymentStatus::Pending, $this->gateway()->parseWebhookEvent(self::notification(['status' => '22']))->status);
    }

    /** Prod, 2026-12-19 (PG-6KZFMPPUXSIP, PG-FXTSOHYMNLJU): Fiuu's real notification says `RM`, its status API `MYR`. */
    public function test_a_notification_in_rm_is_myr_and_still_signed_over_rm(): void
    {
        $posted = self::notification(['currency' => 'RM']);

        $this->assertTrue($this->gateway()->verifyWebhookSignature(Request::create('/', 'POST', $posted)));
        $this->assertTrue(Charge::myr(110)->equals($this->gateway()->parseWebhookEvent($posted)->charge));
    }

    public function test_there_is_no_cancel(): void
    {
        $this->assertSame('cancel_unsupported', $this->gateway()->cancelPayment('PG-ABC123')->errorCode);
    }
}
