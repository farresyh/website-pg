<?php

namespace Tests\Feature\Payments;

use App\Http\Controllers\Payments\PaymentHandoffController;
use App\Models\PaymentHandoff;
use App\Services\Payment\Charge;
use App\Services\Payment\PaymentCustomer;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR-022 2026-12-11 Curlec addendum, decisions 8 and 9: the gateway-neutral
 * hand-off store, the page that posts a gateway's form, and the return.
 */
class PaymentHandoffTest extends TestCase
{
    use RefreshDatabase;

    private const EGHL = 'https://securepay.e-ghl.com/IPG/Payment.aspx';

    public function test_the_first_handoff_wins_so_a_replay_hands_back_the_same_place(): void
    {
        $first = PaymentHandoff::remember('curlec', 'order_1', PaymentHandoff::KIND_URL, 'https://m.tngdigital.com.my/s/cashier/a');
        $again = PaymentHandoff::remember('curlec', 'order_1', PaymentHandoff::KIND_URL, 'https://m.tngdigital.com.my/s/cashier/b');

        $this->assertSame($first->token, $again->token);
        $this->assertSame('https://m.tngdigital.com.my/s/cashier/a', $again->target);
        $this->assertSame(43, strlen($first->token));
    }

    public function test_the_same_payment_ref_on_two_gateways_is_two_handoffs(): void
    {
        PaymentHandoff::remember('hitpay', 'x', PaymentHandoff::KIND_URL, 'https://a.example/1');
        PaymentHandoff::remember('curlec', 'x', PaymentHandoff::KIND_URL, 'https://a.example/2');

        $this->assertSame('https://a.example/1', PaymentHandoff::for('hitpay', 'x')->target);
        $this->assertSame('https://a.example/2', PaymentHandoff::for('curlec', 'x')->target);
    }

    public function test_a_url_handoff_is_its_target_and_a_form_handoff_is_our_page(): void
    {
        $url = PaymentHandoff::remember('curlec', 'o1', PaymentHandoff::KIND_URL, 'https://m.tngdigital.com.my/s/cashier/a');
        $form = PaymentHandoff::remember('curlec', 'o2', PaymentHandoff::KIND_FORM, self::EGHL, ['Amount' => '1.00']);

        $this->assertSame('https://m.tngdigital.com.my/s/cashier/a', $url->actionUrl());
        $this->assertSame(route('payments.handoff', ['token' => $form->token]), $form->actionUrl());
    }

    public function test_form_fields_are_encrypted_at_rest(): void
    {
        PaymentHandoff::remember('curlec', 'o2', PaymentHandoff::KIND_FORM, self::EGHL, ['CustEmail' => 'buyer@example.com']);

        $this->assertStringNotContainsString('buyer@example.com', (string) \DB::table('payment_handoffs')->value('fields'));
    }

    public function test_a_url_handoff_redirects_without_caching(): void
    {
        $handoff = PaymentHandoff::remember('curlec', 'o1', PaymentHandoff::KIND_URL, 'https://m.tngdigital.com.my/s/cashier/a');

        $this->get("/api/payments/handoff/{$handoff->token}")
            ->assertRedirect('https://m.tngdigital.com.my/s/cashier/a')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_form_handoff_is_our_own_page_posting_only_to_the_gateway_host(): void
    {
        $handoff = PaymentHandoff::remember('curlec', 'o2', PaymentHandoff::KIND_FORM, self::EGHL, [
            'Amount' => '1.00',
            'HashValue' => 'abc"><script>alert(1)</script>',
        ]);

        $response = $this->get("/api/payments/handoff/{$handoff->token}")->assertOk();

        $hash = base64_encode(hash('sha256', PaymentHandoffController::SUBMIT_SCRIPT, true));
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('form-action https://securepay.e-ghl.com;', $csp);
        $this->assertStringContainsString("script-src 'sha256-{$hash}'", $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);

        $html = $response->getContent();
        $this->assertStringContainsString('action="'.self::EGHL.'"', $html);
        $this->assertStringContainsString('name="Amount" value="1.00"', $html);
        // A field value is escaped, never markup.
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        // The one script is exactly the hashed text.
        $this->assertSame(1, substr_count($html, '<script>'));
        $this->assertStringContainsString('<script>'.PaymentHandoffController::SUBMIT_SCRIPT.'</script>', $html);
    }

    public function test_a_handoff_can_be_opened_again(): void
    {
        $handoff = PaymentHandoff::remember('curlec', 'o2', PaymentHandoff::KIND_FORM, self::EGHL, ['Amount' => '1.00']);

        $this->get("/api/payments/handoff/{$handoff->token}")->assertOk();
        $this->get("/api/payments/handoff/{$handoff->token}")->assertOk();
    }

    public function test_an_unknown_token_goes_home(): void
    {
        $this->get('/api/payments/handoff/'.str_repeat('a', 43))->assertRedirect(rtrim((string) config('services.storefront.url'), '/'));
    }

    public function test_the_return_ignores_the_body_and_goes_to_the_stored_page(): void
    {
        $handoff = PaymentHandoff::remember('curlec', 'o1', PaymentHandoff::KIND_URL, 'https://m.tngdigital.com.my/x', null, 'https://pekangame.space/order/status/PG-1');

        $this->post("/api/payments/return/{$handoff->token}", [
            'razorpay_payment_id' => 'pay_1',
            'redirect' => 'https://evil.example',
        ])->assertStatus(303)->assertRedirect('https://pekangame.space/order/status/PG-1');

        $this->get("/api/payments/return/{$handoff->token}")->assertStatus(303)->assertRedirect('https://pekangame.space/order/status/PG-1');
    }

    public function test_the_return_of_an_unknown_token_goes_home(): void
    {
        $this->post('/api/payments/return/'.str_repeat('b', 43))->assertStatus(303)->assertRedirect(rtrim((string) config('services.storefront.url'), '/'));
    }

    /** ADR-022 2026-12-19 Fiuu addendum, decision 5. */
    public function test_a_seamless_handoff_is_our_page_its_fields_never_run_and_only_fiuu_is_reachable(): void
    {
        config(['services.fiuu.merchant_id' => 'pekangame', 'services.fiuu.verify_key' => 'verify-1', 'services.fiuu.secret_key' => 'secret-1']);
        $created = app(PaymentGatewayFactory::class)->make('fiuu')->createPayment(new PaymentRequest(
            referenceId: 'PG-ABC123', charge: Charge::myr(110), country: 'MY', channelCode: 'tng_f',
            payableUntil: now()->addMinutes(15), returnUrl: 'https://pekangame.com/order/status/PG-ABC123',
            customer: new PaymentCustomer(referenceId: 'PG-ABC123', givenNames: '</script><script>alert(1)</script>', email: 'a@example.com', mobileNumber: '+60123456789'),
        ));

        $page = $this->get($created->data['actions'][0]['value'])->assertOk();

        $hash = base64_encode(hash('sha256', PaymentHandoffController::SEAMLESS_SCRIPT, true));
        $this->assertSame("default-src 'none'; style-src 'unsafe-inline'; script-src 'sha256-{$hash}'; connect-src https://www.onlinepayment.com.my; form-action https://m.tngdigital.com.my https://partner-api.grab.com https://pay.fiuu.com; base-uri 'none'; frame-ancestors 'none'", $page->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $page->headers->get('Referrer-Policy'));
        $html = $page->getContent();
        $this->assertStringContainsString('<script type="application/json" id="handoff-data">', $html);
        // A customer's name cannot close the data block.
        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
        $this->assertStringContainsString('"allow":["m.tngdigital.com.my/","partner-api.grab.com/","pay.fiuu.com/RMS/tng/"],"method":"POST"', $html);
        $this->assertStringNotContainsString('verify-1', $html);
        $this->assertStringNotContainsString('secret-1', $html);
        $this->assertStringNotContainsString('verify-1', json_encode($created->data));
    }

    public function test_any_handoff_past_its_payment_window_sends_the_customer_to_the_status_page(): void
    {
        $handoff = PaymentHandoff::remember('curlec', 'o1', PaymentHandoff::KIND_FORM, self::EGHL, ['Amount' => '1.00'], 'https://pekangame.com/order/status/PG-1', null, now()->addMinute());

        $this->get("/api/payments/handoff/{$handoff->token}")->assertOk();
        $this->travel(2)->minutes();
        $this->get("/api/payments/handoff/{$handoff->token}")->assertRedirect('https://pekangame.com/order/status/PG-1');
    }
}
