<?php

namespace Tests\Feature\Payments;

use App\Http\Controllers\Payments\PaymentHandoffController;
use App\Models\PaymentHandoff;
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
}
