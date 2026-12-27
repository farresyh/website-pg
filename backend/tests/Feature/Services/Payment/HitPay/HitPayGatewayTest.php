<?php

namespace Tests\Feature\Services\Payment\HitPay;

use App\Services\Order\PaymentStatus;
use App\Services\Payment\Charge;
use App\Services\Payment\HitPay\HitPayGateway;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-022 2026-12-04 addendum, decisions 3, 6, 9–12, 15, 17. Shapes from
 * HitPay's docs and the 2026-12-04 live tests (a Touch 'n Go direct link
 * is HTML-escaped; GET has no direct link; a charge carries our reference
 * as `order_reference_number`).
 */
class HitPayGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://api.hit-pay.com';

    private const LINK = 'https://m.tngdigital.com.my/s/cashier/index.html?bizNo=1&amp;timestamp=2';

    private function gateway(): HitPayGateway
    {
        return new HitPayGateway(self::BASE, 'key-123', 'salt-abc');
    }

    private function request(array $overrides = []): PaymentRequest
    {
        return new PaymentRequest(...array_merge([
            'payableUntil' => now()->addMinutes(30),
            'referenceId' => 'PG-ABC123',
            'charge' => Charge::myr(10190),
            'country' => 'MY',
            'channelCode' => 'tng_a',
            'channelProperties' => ['success_return_url' => 'https://pekangame.space/elsewhere'],
            'returnUrl' => 'https://pekangame.space/order/status/PG-ABC123',
            'description' => '100 Diamonds',
            'customer' => new PaymentCustomer(referenceId: 'PG-ABC123', givenNames: 'Ali', email: 'ali@example.com'),
            'customerReference' => 'PekanGame PG-ABC123',
        ], $overrides));
    }

    private function created(array $overrides = []): array
    {
        return array_merge([
            'id' => 'req-1', 'status' => 'pending', 'amount' => '101.90', 'currency' => 'myr', 'reference_number' => 'PG-ABC123',
            'url' => 'https://securecheckout.hit-pay.com/payment-request/@lwf/req-1/checkout',
            'direct_link' => ['direct_link_url' => self::LINK, 'direct_link_app_url' => null, 'expiry_time' => null],
        ], $overrides);
    }

    public function test_create_sends_one_direct_link_request_and_returns_the_wallet_link_never_the_hitpay_page(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests' => Http::response($this->created())]);

        $response = $this->gateway()->createPayment($this->request());

        $this->assertTrue($response->success);
        $this->assertSame(PaymentStatus::Pending, $response->status);
        $this->assertSame('req-1', $response->data['payment_request_id']);
        $this->assertSame([['type' => 'REDIRECT', 'descriptor' => 'WEB_URL', 'value' => html_entity_decode(self::LINK)]], $response->data['actions']);

        Http::assertSent(function (HttpRequest $r) {
            return $r->method() === 'POST'
                && $r->hasHeader('X-BUSINESS-API-KEY', 'key-123')
                && $r['amount'] === '101.90'
                && $r['currency'] === 'MYR'
                && $r['payment_methods'] === ['touch_n_go']
                && $r['generate_direct_link'] === 'true'
                && $r['reference_number'] === 'PG-ABC123'
                && $r['purpose'] === 'PekanGame PG-ABC123'
                && $r['redirect_url'] === 'https://pekangame.space/order/status/PG-ABC123'
                && $r['expires_after'] === '30 mins';
        });
    }

    public function test_get_returns_the_stored_direct_link_because_hitpay_does_not(): void
    {
        Http::fake([
            self::BASE.'/v1/payment-requests' => Http::response($this->created()),
            self::BASE.'/v1/payment-requests/req-1' => Http::response($this->created(['direct_link' => null])),
        ]);
        $this->gateway()->createPayment($this->request());

        $response = $this->gateway()->getPayment('req-1');

        $this->assertSame(html_entity_decode(self::LINK), $response->data['actions'][0]['value']);
        $this->assertEquals(Charge::myr(10190), $response->data['charge']);
        $this->assertDatabaseHas('payment_handoffs', ['gateway' => 'hitpay', 'payment_ref' => 'req-1', 'kind' => 'url']);
    }

    /** Curlec addendum, decision 8: a link the release before the neutral store wrote is still found. */
    public function test_get_still_reads_a_link_written_before_the_neutral_store(): void
    {
        \DB::table('hitpay_direct_links')->insert(['payment_request_id' => 'req-1', 'direct_link_url' => 'https://m.tngdigital.com.my/s/cashier/old', 'created_at' => now()]);
        Http::fake([self::BASE.'/v1/payment-requests/req-1' => Http::response($this->created(['direct_link' => null]))]);

        $this->assertSame('https://m.tngdigital.com.my/s/cashier/old', $this->gateway()->getPayment('req-1')->data['actions'][0]['value']);
    }

    public function test_no_direct_link_fails_the_create(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests' => Http::response($this->created(['direct_link' => null]))]);

        $response = $this->gateway()->createPayment($this->request());

        $this->assertFalse($response->success);
        $this->assertSame('no_direct_link', $response->errorCode);
    }

    public function test_grabpay_channel_asks_hitpay_for_grabpay_direct(): void
    {
        // Live probe 2026-12-11: `grabpay_direct` returns a direct link on partner-api.grab.com.
        Http::fake([self::BASE.'/v1/payment-requests' => Http::response($this->created([
            'direct_link' => ['direct_link_url' => 'https://partner-api.grab.com/grabpay/partner/v2/charge?x=1', 'direct_link_app_url' => null, 'expiry_time' => null],
        ]))]);

        $response = $this->gateway()->createPayment($this->request(['channelCode' => 'grab_a']));

        $this->assertTrue($response->success);
        Http::assertSent(fn (HttpRequest $r) => $r['payment_methods'] === ['grabpay_direct'] && $r['generate_direct_link'] === 'true');
    }

    public function test_an_unknown_channel_is_refused_before_any_call(): void
    {
        Http::fake();

        $this->assertSame('unsupported_channel', $this->gateway()->createPayment($this->request(['channelCode' => 'fpx']))->errorCode);
        Http::assertNothingSent();
    }

    public function test_the_middleware_test_probe_deletes_its_request_and_keeps_no_link(): void
    {
        Http::fake([
            self::BASE.'/v1/payment-requests' => Http::response($this->created()),
            self::BASE.'/v1/payment-requests/req-1' => Http::response(['success' => true]),
        ]);

        $this->assertTrue($this->gateway()->createPayment($this->request(['verifyChannel' => true]))->success);

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/v1/payment-requests/req-1'));
        $this->assertDatabaseCount('payment_handoffs', 0);
    }

    /** Decision 11. */
    public function test_status_mapping(): void
    {
        $cases = [
            ['completed', PaymentStatus::Paid, false, false],
            ['pending', PaymentStatus::Pending, false, false],
            ['failed', PaymentStatus::Pending, false, false],   // the customer can retry in the wallet
            ['expired', PaymentStatus::Failed, true, true],
            ['canceled', PaymentStatus::Failed, true, false],
            ['inactive', PaymentStatus::Failed, true, false],
        ];
        $sequence = Http::sequence();
        foreach ($cases as [$raw]) {
            $sequence->push($this->created(['status' => $raw, 'direct_link' => null]));
        }
        Http::fake([self::BASE.'/v1/payment-requests/req-1' => $sequence]);
        foreach ($cases as [$raw, $status, $final, $expiry]) {
            $response = $this->gateway()->getPayment('req-1');
            $this->assertSame([$status, $final, $expiry], [$response->status, $response->isFinalFailure(), $response->endedByExpiry()], $raw);
        }
    }

    public function test_a_paid_request_carries_the_fee_and_paid_time(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests/req-1' => Http::response($this->created([
            'status' => 'completed', 'direct_link' => null,
            'payments' => [['id' => 'ch-1', 'status' => 'succeeded', 'amount' => '101.90', 'currency' => 'myr', 'fees' => '1.94', 'created_at' => '2026-12-05T10:00:00+08:00']],
        ]))]);

        $data = $this->gateway()->getPayment('req-1')->data;

        $this->assertEquals([Charge::myr(10190), 194, strtotime('2026-12-05T10:00:00+08:00')], [$data['charge'], $data['fee_sen'], $data['paid_on']]);
    }

    /** ADR-154 2026-12-14 addendum: another currency is read in that currency, never as ringgit. */
    public function test_another_currency_is_read_in_its_own_currency(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests/req-1' => Http::response($this->created(['amount' => '9.65', 'currency' => 'sgd', 'direct_link' => null]))]);

        $charge = $this->gateway()->getPayment('req-1')->data['charge'];

        $this->assertEquals(new Charge('SGD', 965), $charge);
        $this->assertFalse(Charge::myr(965)->equals($charge));
    }

    private const PAYNOW_QR = '00020101021226550009SG.PAYNOW010120210201605883W0301004142026121414325252040000530370254041.005802SG6304ABCD';

    /** ADR-022 2026-12-14 addendum: PayNow's QR is drawn on our own page, never HitPay's checkout. */
    public function test_paynow_is_an_sgd_request_whose_qr_we_show_ourselves(): void
    {
        Http::fake([
            self::BASE.'/v1/payment-requests' => Http::response($this->created(['amount' => '9.65', 'currency' => 'sgd', 'direct_link' => null,
                'qr_code_data' => ['qr_code' => self::PAYNOW_QR, 'qr_code_expiry' => null, 'qr_image_mime' => null]])),
            // HitPay's GET never returns the QR (probe 2026-12-14), so it comes from the hand-off store.
            self::BASE.'/v1/payment-requests/req-1' => Http::response($this->created(['amount' => '9.65', 'currency' => 'sgd', 'direct_link' => null])),
        ]);

        $response = $this->gateway()->createPayment($this->request(['channelCode' => 'paynow_a', 'charge' => new Charge('SGD', 965), 'country' => 'SG']));

        $qr = [['type' => 'PRESENT_TO_CUSTOMER', 'descriptor' => 'QR_STRING', 'value' => self::PAYNOW_QR]];
        $this->assertTrue($response->success);
        $this->assertSame($qr, $response->data['actions']);
        $this->assertEquals(new Charge('SGD', 965), $response->data['charge']);
        $this->assertSame($qr, $this->gateway()->getPayment('req-1')->data['actions']);
        $this->assertDatabaseHas('payment_handoffs', ['gateway' => 'hitpay', 'payment_ref' => 'req-1', 'kind' => 'qr', 'target' => self::PAYNOW_QR]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BASE.'/v1/payment-requests' && $r['amount'] === '9.65' && $r['currency'] === 'SGD'
            && $r['payment_methods'] === ['paynow_online'] && $r['generate_qr'] === 'true' && ! isset($r['generate_direct_link']));
    }

    public function test_qrph_is_a_php_qr_and_gcash_a_php_direct_link(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests' => Http::sequence()
            ->push($this->created(['amount' => '153.00', 'currency' => 'php', 'direct_link' => null, 'qr_code_data' => ['qr_code' => '000201010212288600ph.ppmi.p2m']]))
            ->push($this->created(['amount' => '153.00', 'currency' => 'php', 'direct_link' => ['direct_link_url' => 'https://gcash.example/pay?x=1']]))]);

        $qrPh = $this->gateway()->createPayment($this->request(['channelCode' => 'qrph_a', 'charge' => new Charge('PHP', 15300)]));
        $gcash = $this->gateway()->createPayment($this->request(['channelCode' => 'gcash_a', 'charge' => new Charge('PHP', 15300)]));

        $this->assertSame('QR_STRING', $qrPh->data['actions'][0]['descriptor']);
        $this->assertSame('https://gcash.example/pay?x=1', $gcash->data['actions'][0]['value']);
        Http::assertSent(fn (HttpRequest $r) => $r['payment_methods'] === ['qrph_netbank'] && $r['currency'] === 'PHP' && $r['generate_qr'] === 'true');
        Http::assertSent(fn (HttpRequest $r) => $r['payment_methods'] === ['gcash'] && $r['currency'] === 'PHP' && $r['generate_direct_link'] === 'true');
    }

    public function test_a_qr_method_with_no_qr_fails_the_create(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests' => Http::response($this->created(['currency' => 'sgd', 'direct_link' => null]))]);

        $response = $this->gateway()->createPayment($this->request(['channelCode' => 'paynow_a', 'charge' => new Charge('SGD', 965)]));

        $this->assertSame('no_qr_code', $response->errorCode);
    }

    /** A method is charged in its one currency: Touch 'n Go in SGD, or PayNow in MYR, never reaches HitPay. */
    public function test_a_method_in_the_wrong_currency_is_refused_before_hitpay(): void
    {
        Http::fake();

        $this->assertSame('unsupported_currency', $this->gateway()->createPayment($this->request(['charge' => new Charge('SGD', 965)]))->errorCode);
        $this->assertSame('unsupported_currency', $this->gateway()->createPayment($this->request(['channelCode' => 'paynow_a']))->errorCode);
        Http::assertNothingSent();
    }

    /** A foreign charge's fee currency is unconfirmed (decision 15's PR): it is never cast to sen. */
    public function test_a_foreign_charge_carries_its_currency_and_no_fee(): void
    {
        $event = $this->gateway()->parseWebhookEvent([
            'id' => 'ch-3', 'status' => 'succeeded', 'amount' => 9.65, 'currency' => 'sgd', 'fixed_fee' => 0, 'discount_fee' => 0.2,
            'all_inclusive_fee' => 0.2, 'payment_request_id' => 'req-3', 'order_reference_number' => 'PG-SG1',
        ]);

        $this->assertEquals(new Charge('SGD', 965), $event->charge);
        $this->assertNull($event->feeSen);
    }

    /** After our own DELETE a GET is 404: an unreachable answer, never read as Failed. */
    public function test_a_404_is_not_an_answer(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests/req-1' => Http::response(['message' => 'No query results'], 404)]);

        $this->assertFalse($this->gateway()->getPayment('req-1')->success);
    }

    /** Decision 9: the wallet link outlives a DELETE, so cancel never deletes. */
    public function test_cancel_never_calls_hitpay(): void
    {
        Http::fake();

        $this->assertFalse($this->gateway()->cancelPayment('req-1')->success);
        Http::assertNothingSent();
    }

    public function test_webhook_signature_is_an_hmac_of_the_raw_body(): void
    {
        $body = '{"id":"req-1","status":"completed"}';
        $signed = Request::create('/api/webhooks/hitpay', 'POST', server: ['HTTP_HITPAY_SIGNATURE' => hash_hmac('sha256', $body, 'salt-abc')], content: $body);
        $forged = Request::create('/api/webhooks/hitpay', 'POST', server: ['HTTP_HITPAY_SIGNATURE' => hash_hmac('sha256', $body, 'other')], content: $body);

        $this->assertTrue($this->gateway()->verifyWebhookSignature($signed));
        $this->assertFalse($this->gateway()->verifyWebhookSignature($forged));
        $this->assertFalse((new HitPayGateway(self::BASE, 'key-123', ''))->verifyWebhookSignature($signed));
    }

    public function test_parses_a_completed_payment_request_event(): void
    {
        $event = $this->gateway()->parseWebhookEvent([
            'id' => 'req-1', 'status' => 'completed', 'reference_number' => 'PG-ABC123', 'amount' => '101.90', 'currency' => 'myr',
            'payments' => [['id' => 'ch-1', 'status' => 'succeeded', 'amount' => '101.90', 'fees' => '1.94', 'created_at' => '2026-12-05T10:00:00+08:00']],
        ]);

        $this->assertEquals(['PG-ABC123', 'req-1', PaymentStatus::Paid, Charge::myr(10190), 194], [$event->referenceId, $event->paymentRequestId, $event->status, $event->charge, $event->feeSen]);
    }

    /** Test 5: a charge can land after its request is gone; our reference is `order_reference_number`. */
    /** A charge as HitPay really sends it (read on prod 2026-12-05): no `all_inclusive_fee`, so the fee is fixed + discount. */
    public function test_a_real_charge_without_an_all_inclusive_fee_takes_fixed_plus_discount(): void
    {
        $event = $this->gateway()->parseWebhookEvent([
            'id' => 'ch-2', 'status' => 'succeeded', 'amount' => 252.82, 'currency' => 'myr', 'fixed_fee' => 0, 'discount_fee' => 4.8,
            'net_amount' => 248.02, 'admin_fee' => 0, 'payment_request_id' => 'req-2', 'order_reference_number' => 'PG-REAL1',
        ]);

        $this->assertEquals([PaymentStatus::Paid, Charge::myr(25282), 480], [$event->status, $event->charge, $event->feeSen]);
    }

    public function test_parses_a_charge_event(): void
    {
        $event = $this->gateway()->parseWebhookEvent([
            'id' => 'ch-1', 'status' => 'succeeded', 'amount' => 1, 'currency' => 'myr', 'fixed_fee' => 0, 'discount_fee' => 0.01,
            'all_inclusive_fee' => 0.01, 'payment_request_id' => 'req-1', 'order_reference_number' => 'PG-ABC123', 'reference_number' => null,
            'closed_at' => '2026-12-04T12:41:32+08:00',
        ]);

        $this->assertEquals(['PG-ABC123', 'req-1', PaymentStatus::Paid, Charge::myr(100), 1], [$event->referenceId, $event->paymentRequestId, $event->status, $event->charge, $event->feeSen]);
    }

    /** ADR-022 2026-12-11 PayLater addendum, decision 4: probe 2026-12-11, `grabpay_paylater` gives a direct link like GrabPay. */
    public function test_paylater_channel_asks_hitpay_for_grabpay_paylater(): void
    {
        Http::fake([self::BASE.'/v1/payment-requests' => Http::response($this->created([
            'direct_link' => ['direct_link_url' => 'https://partner-api.grab.com/grabpay/partner/v2/charge?x=2', 'direct_link_app_url' => null, 'expiry_time' => null],
        ]))]);

        $response = $this->gateway()->createPayment($this->request(['channelCode' => 'paylater_grab_a']));

        $this->assertTrue($response->success);
        Http::assertSent(fn (HttpRequest $r) => $r['payment_methods'] === ['grabpay_paylater'] && $r['generate_direct_link'] === 'true');
    }

    /** ADR-154 2026-12-27 addendum: QR Ph's partner bank was down; GCash carries the same rate. */
    public function test_the_php_rate_is_read_through_gcash_when_qr_ph_is_down(): void
    {
        $asked = [];
        Http::fake(function (HttpRequest $r) use (&$asked) {
            if ($r->method() === 'DELETE') {
                return Http::response(['message' => 'deleted']);
            }
            $asked[] = $method = $r['payment_methods'][0];

            return $method === 'qrph_netbank'
                ? Http::response('', 502)
                : Http::response(['id' => 'probe-2', 'qr_code_data' => ['qr_currency' => 'php', 'fx_rate' => '15.41']], 201);
        });

        $this->assertSame('15.41', $this->gateway()->dailyRate('PHP'));
        $this->assertSame(['qrph_netbank', 'gcash_qr'], array_values(array_unique($asked)));
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/probe-2'));
    }

    public function test_a_php_rate_no_method_gives_names_each_one_that_failed(): void
    {
        Http::fake(fn () => Http::response('', 502));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no PHP rate.*qrph_netbank HTTP 502.*gcash_qr HTTP 502/');
        $this->gateway()->dailyRate('PHP');
    }

    public function test_the_daily_rate_probe_refuses_a_rate_in_another_currency_and_still_deletes_its_request(): void
    {
        Http::fake([
            self::BASE.'/v1/payment-requests' => Http::response(['id' => 'probe-1', 'qr_code_data' => ['qr_currency' => 'php', 'fx_rate' => '15.3']], 201),
            self::BASE.'/v1/payment-requests/probe-1' => Http::response(['message' => 'deleted']),
        ]);

        try {
            $this->gateway()->dailyRate('SGD');
            $this->fail('A PHP rate was accepted as SGD.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no SGD rate', $e->getMessage());
        }

        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/probe-1'));
    }
}
