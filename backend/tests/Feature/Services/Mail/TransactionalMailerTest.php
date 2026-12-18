<?php

namespace Tests\Feature\Services\Mail;

use App\Jobs\AlertEmailFallbackJob;
use App\Models\PlatformSettings;
use App\Services\Mail\MailSendException;
use App\Services\Mail\PlunkProvider;
use App\Services\Mail\ResendProvider;
use App\Services\Mail\TransactionalMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * ADR-027 2026-12-19 addendum: Plunk first (POST {base}/v1/send, `from
 * {name, email}`, `body`), Resend as the fallback (POST {base}/emails,
 * `from` "Name <email>", `to` list, `html`). Never hits a real API:
 * Http::fake() only. The tests above the fallback section run with no
 * Plunk key, so they exercise Resend alone, as before.
 */
class TransactionalMailerTest extends TestCase
{
    use RefreshDatabase;

    private function mailer(string $plunkKey = ''): TransactionalMailer
    {
        return new TransactionalMailer(
            primary: new PlunkProvider('https://next-api.useplunk.com', $plunkKey, 5, 2),
            fallback: new ResendProvider('https://api.resend.com', 're_test_fake_key', 5, 2),
            fromEmail: 'no-reply@send.fixfastapp.com',
            fromName: 'FixFastApp',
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

    // ---- ADR-027 2026-12-19 addendum: Plunk first, Resend as the fallback ----

    private const PLUNK = 'next-api.useplunk.com/v1/send';

    private const RESEND = 'api.resend.com/emails';

    private function sentTo(string $host): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), $host))->count();
    }

    public function test_plunk_sends_first_in_its_own_request_shape(): void
    {
        Http::fake([self::PLUNK => Http::response(['success' => true], 200)]);

        $this->mailer('sk_plunk')->send('member@example.com', 'Hi', '<p>x</p>', 'SabiqMarket', 'receipt:1');

        Http::assertSent(fn ($r) => $r->url() === 'https://next-api.useplunk.com/v1/send'
            && $r->hasHeader('Authorization', 'Bearer sk_plunk')
            && $r->hasHeader('Idempotency-Key', 'receipt:1')
            && $r['from'] === ['name' => 'SabiqMarket', 'email' => 'no-reply@send.fixfastapp.com']
            && $r['to'] === 'member@example.com'
            && $r['body'] === '<p>x</p>');
        $this->assertSame(0, $this->sentTo('resend'));
    }

    /** Decision 2: any failure falls back, a request-level 422 included, and that one does not skip Plunk. */
    public function test_a_plunk_rejection_of_one_request_sends_through_resend_without_skipping_plunk(): void
    {
        Queue::fake();
        Http::fake([self::PLUNK => Http::response(['success' => false], 422), self::RESEND => Http::response(['id' => 'x'], 200)]);

        $this->mailer('sk_plunk')->send('member@example.com', 'Hi', '<p>x</p>');

        $this->assertSame(1, $this->sentTo('resend'));
        $this->assertFalse(Cache::has(TransactionalMailer::PRIMARY_SKIP_CACHE_KEY));
        Queue::assertNothingPushed();
    }

    /** Decision 3 and 6: an account-level failure skips Plunk for the window, with one alert for it. */
    public function test_a_disabled_plunk_project_skips_plunk_for_the_window_and_alerts_once(): void
    {
        Queue::fake();
        Http::fake([self::PLUNK => Http::response(['error' => ['code' => 'PROJECT_DISABLED']], 403), self::RESEND => Http::response(['id' => 'x'], 200)]);

        $this->mailer('sk_plunk')->send('a@example.com', 'One', '<p>1</p>');
        $this->mailer('sk_plunk')->send('b@example.com', 'Two', '<p>2</p>');

        $this->assertSame(1, $this->sentTo('useplunk'), 'the second email skips Plunk');
        $this->assertSame(2, $this->sentTo('resend'));
        Queue::assertPushed(AlertEmailFallbackJob::class, 1);

        $this->travel(TransactionalMailer::PRIMARY_SKIP_SECONDS + 1)->seconds();
        $this->mailer('sk_plunk')->send('c@example.com', 'Three', '<p>3</p>');
        $this->assertSame(2, $this->sentTo('useplunk'), 'Plunk is tried again after the window');
    }

    public function test_a_plunk_timeout_falls_back_and_skips_plunk(): void
    {
        Queue::fake();
        Http::fake([self::PLUNK => fn () => throw new ConnectionException('timed out'), self::RESEND => Http::response(['id' => 'x'], 200)]);

        $this->mailer('sk_plunk')->sendOtpEmail('member@example.com', '123456');

        $this->assertSame(1, $this->sentTo('resend'));
        $this->assertTrue(Cache::has(TransactionalMailer::PRIMARY_SKIP_CACHE_KEY));
    }

    public function test_a_409_to_a_keyed_plunk_request_is_already_accepted(): void
    {
        Http::fake([self::PLUNK => Http::response(['error' => ['code' => 'IDEMPOTENCY_KEY_REUSED']], 409)]);

        $this->mailer('sk_plunk')->send('member@example.com', 'Hi', '<p>x</p>', null, 'receipt:1');

        $this->assertSame(0, $this->sentTo('resend'));
    }

    public function test_it_throws_only_when_both_providers_fail(): void
    {
        Queue::fake();
        Http::fake([self::PLUNK => Http::response([], 500), self::RESEND => Http::response([], 500)]);

        $this->expectException(MailSendException::class);
        $this->expectExceptionMessage('Plunk: HTTP 500');

        $this->mailer('sk_plunk')->send('member@example.com', 'Hi', '<p>x</p>');
    }

    /** Decision 4: the panel switch off sends through Resend only. */
    public function test_the_panel_switch_off_sends_through_resend_only(): void
    {
        PlatformSettings::current()->update(['email_plunk_enabled' => false]);
        Http::fake([self::RESEND => Http::response(['id' => 'x'], 200)]);

        $this->mailer('sk_plunk')->send('member@example.com', 'Hi', '<p>x</p>');

        $this->assertSame(0, $this->sentTo('useplunk'));
        $this->assertSame(1, $this->sentTo('resend'));
    }

    /** The container wires Plunk first and one sender for both (decision 5). */
    public function test_the_container_sends_through_plunk_with_the_shared_sender(): void
    {
        config(['services.plunk.api_key' => 'sk_plunk', 'services.mail_sender.email' => 'noreply@pekangame.com']);
        Http::fake([self::PLUNK => Http::response(['success' => true], 200)]);

        app(TransactionalMailer::class)->send('member@example.com', 'Hi', '<p>x</p>');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'useplunk') && $r['from']['email'] === 'noreply@pekangame.com');
    }
}
