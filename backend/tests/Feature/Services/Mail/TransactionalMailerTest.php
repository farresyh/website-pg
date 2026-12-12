<?php

namespace Tests\Feature\Services\Mail;

use App\Services\Mail\TransactionalMailer;
use App\Services\Mail\MailSendException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ADR-027 2026-12-12 addendum: built against Resend's API reference
 * (resend.com/docs/api-reference/emails/send-email) — POST
 * {base_url}/emails, Bearer auth, `from` ("Name <email>"), `to` (list),
 * `subject`, `html`. Never hits the real API: Http::fake() only.
 */
class TransactionalMailerTest extends TestCase
{
    private function mailer(): TransactionalMailer
    {
        return new TransactionalMailer(
            baseUrl: 'https://api.resend.com',
            apiKey: 're_test_fake_key',
            fromEmail: 'no-reply@send.fixfastapp.com',
            fromName: 'FixFastApp',
            timeoutSeconds: 5,
            connectTimeoutSeconds: 2,
        );
    }

    public function test_sends_the_otp_email_with_the_correct_request_shape(): void
    {
        Http::fake(['api.resend.com/emails' => Http::response(['success' => true], 200)]);

        $this->mailer()->sendOtpEmail('member@example.com', '123456');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.resend.com/emails'
                && $request->hasHeader('Authorization', 'Bearer re_test_fake_key')
                // ADR-116 2026-12-06 addendum, decision 7: a customer email goes out in its brand's name.
                && $request['from'] === 'PekanGame <no-reply@send.fixfastapp.com>'
                && $request['to'] === ['member@example.com']
                && str_contains($request['html'], '123456');
        });
    }

    /**
     * Production, 2026-10-30: the OTP landed in spam. Gmail shows the code in the subject of an OTP email it
     * recognises, and a subject naming the brand and carrying the code is the form it trusts.
     */
    public function test_the_otp_subject_carries_the_code_and_names_the_brand(): void
    {
        Http::fake(['api.resend.com/emails' => Http::response(['success' => true], 200)]);

        $this->mailer()->sendOtpEmail('member@example.com', '123456');

        Http::assertSent(fn ($request) => str_starts_with($request['subject'], '123456 is your ')
            && str_ends_with($request['subject'], ' verification code')
            && ! str_contains($request['subject'], 'Your verification code'));
    }

    public function test_an_email_without_a_brand_goes_out_under_the_configured_sender_name(): void
    {
        Http::fake(['api.resend.com/emails' => Http::response(['success' => true], 200)]);

        $this->mailer()->send('admin@example.com', 'Alert', '<p>x</p>');

        Http::assertSent(fn ($request) => $request['from'] === 'FixFastApp <no-reply@send.fixfastapp.com>');
    }

    /** ADR-116 2026-12-06 second addendum, D: an affiliate edits its store name, so it is cleaned before it names the sender. */
    public function test_a_brand_sender_name_is_cleaned_to_one_short_line(): void
    {
        Http::fake(['api.resend.com/emails' => Http::response(['success' => true], 200)]);

        $this->mailer()->send('a@example.com', 'S', 'B', "Pajo\r\nBcc: x@evil.test \"<Store>\"");
        $this->mailer()->send('a@example.com', 'S', 'B', str_repeat('A', 100));
        $this->mailer()->send('a@example.com', 'S', 'B', " \n\t ");

        $senders = collect(Http::recorded())->map(fn ($pair) => $pair[0]['from'])->all();

        $this->assertSame([
            'Pajo Bcc: x@evil.test Store <no-reply@send.fixfastapp.com>',
            str_repeat('A', 64).' <no-reply@send.fixfastapp.com>',
            'FixFastApp <no-reply@send.fixfastapp.com>',
        ], $senders);
    }

    public function test_throws_when_the_mail_api_returns_a_non_success_response(): void
    {
        Http::fake(['api.resend.com/emails' => Http::response(['success' => false, 'error' => ['message' => 'Invalid API key']], 401)]);

        $this->expectException(MailSendException::class);

        $this->mailer()->sendOtpEmail('member@example.com', '123456');
    }

    public function test_throws_on_a_network_failure(): void
    {
        Http::fake(['api.resend.com/emails' => fn () => throw new ConnectionException('timed out')]);

        $this->expectException(MailSendException::class);

        $this->mailer()->sendOtpEmail('member@example.com', '123456');
    }
}
