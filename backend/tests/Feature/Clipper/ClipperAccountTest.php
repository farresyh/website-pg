<?php

namespace Tests\Feature\Clipper;

use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\PlatformSettings;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clipper\ClipperAccountService;
use App\Services\Clipper\ClipperStatus;
use App\Services\Clipper\ClipperTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * ADR-148 PR 1 (2026-12-01 addendum S2–S6): PekanClip clipper accounts. Sign-up takes no
 * password: the emailed set-password link proves the mailbox and sets the password in one step,
 * so nobody can pre-register someone else's email with their own password.
 */
class ClipperAccountTest extends TestCase
{
    use RefreshDatabase;

    private const SENT = 'Check your email for a link to set your password.';

    private bool $turnstilePasses = true;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.resend.api_key' => 'sk_test',
            'services.clippers.url' => 'https://clippers.example.test',
            'services.reseller_portal.url' => 'https://partner.example.test',
            'services.turnstile.secret_key' => 'ts_secret',
        ]);
        Http::fake(fn (HttpRequest $r) => str_contains($r->url(), 'turnstile')
            ? Http::response(['success' => $this->turnstilePasses])
            : Http::response(['success' => true]));
        PlatformSettings::current()->update(['clipper_signups_open' => true]);
    }

    /** @return array<string, mixed> */
    private function signUp(array $overrides = []): array
    {
        return array_merge([
            'display_name' => 'Aina Clips', 'email' => 'Aina@Example.test', 'phone' => '+62 812-3456-7890',
            'country' => 'id', 'language' => 'id', 'date_of_birth' => now()->subYears(20)->toDateString(),
            'accept_terms' => true, 'consent_cross_border' => true, 'turnstile_token' => 'tok',
        ], $overrides);
    }

    /** @return list<string> bodies of the emails sent */
    private function mails(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.resend.com') || ! str_contains($pair[0]->url(), 'turnstile'))
            ->map(fn ($pair) => html_entity_decode((string) (json_decode($pair[0]->body(), true)['html'] ?? '')))
            ->values()->all();
    }

    /** @return array{token: string, email: string} */
    private function linkFrom(string $body): array
    {
        preg_match('#https://clippers\.example\.test/set-password\?([^"\s<]+)#', $body, $m);
        parse_str($m[1] ?? '', $query);

        return ['token' => (string) ($query['token'] ?? ''), 'email' => (string) ($query['email'] ?? '')];
    }

    private function verifiedClipper(string $email = 'aina@example.test'): AffiliateUser
    {
        $this->postJson('/api/clipper/register', $this->signUp(['email' => $email]))->assertStatus(202);
        $link = $this->linkFrom(last($this->mails()));
        $this->postJson('/api/clipper/set-password', [...$link, 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])->assertOk();

        return AffiliateUser::query()->where('email', $email)->firstOrFail();
    }

    private function partner(string $email): AffiliateUser
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'OhahaStore', 'status' => 'active', 'markup_pct' => 0]);

        return AffiliateUser::query()->create([
            'owner_type' => AccountOwnerType::Affiliate, 'owner_id' => $affiliate->id,
            'name' => 'Siti', 'email' => $email, 'password' => Hash::make('partner-pass'), 'is_active' => true,
        ]);
    }

    public function test_sign_up_creates_an_unverified_clipper_records_the_terms_and_mails_a_set_password_link(): void
    {
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(202)->assertJsonPath('message', self::SENT);

        $user = AffiliateUser::query()->where('email', 'aina@example.test')->firstOrFail();
        $this->assertSame(AccountOwnerType::Clipper, $user->owner_type);
        $this->assertNull($user->password);
        $clipper = $user->clipperOwner();
        $this->assertSame('ID', $clipper->country);
        $this->assertSame('6281234567890', $clipper->phone_normalized);
        $this->assertNull($clipper->email_verified_at);
        $this->assertNotNull($clipper->cross_border_consent_at);
        $this->assertDatabaseHas('clipper_terms_acceptances', ['clipper_id' => $clipper->id, 'terms_version' => ClipperTerms::VERSION]);

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame('aina@example.test', $this->linkFrom($mails[0])['email']);
        $this->assertStringContainsString('Tetapkan kata sandi', $mails[0]); // Indonesian, from the profile
        $this->assertStringContainsString('lang=id', $mails[0]); // the page opens in it too
    }

    public function test_the_link_sets_the_password_verifies_the_email_and_then_login_works(): void
    {
        $user = $this->verifiedClipper();
        $this->assertNotNull($user->clipperOwner()->email_verified_at);

        $this->postJson('/api/clipper/login', ['email' => 'aina@example.test', 'password' => 'new-password-1'])
            ->assertOk()->assertJsonStructure(['token', 'clipper' => ['id', 'display_name', 'email', 'country', 'language']]);
    }

    /** 2026-12-07 addendum: a clipper session lasts 30 days, past the 12-hour default; a partner's does not. */
    public function test_a_clipper_session_lasts_thirty_days_and_a_partner_session_twelve_hours(): void
    {
        $this->verifiedClipper();
        $clipper = $this->postJson('/api/clipper/login', ['email' => 'aina@example.test', 'password' => 'new-password-1'])->json('token');
        $partner = $this->partner('siti@ohaha.test')->createToken('affiliate')->plainTextToken;

        $this->travel(13)->hours();
        $this->withToken($clipper)->getJson('/api/clipper/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($partner)->getJson('/api/affiliate/me')->assertUnauthorized();

        $this->travel(30)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($clipper)->getJson('/api/clipper/me')->assertUnauthorized();
    }

    public function test_an_unverified_clipper_cannot_log_in(): void
    {
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(202);

        $this->postJson('/api/clipper/login', ['email' => 'aina@example.test', 'password' => 'anything-1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');
    }

    /** S4: a partner's email gets the same answer and nothing happens to the partner. */
    public function test_a_partner_email_gets_the_generic_answer_and_no_account(): void
    {
        $this->partner('siti@ohaha.test');

        $this->postJson('/api/clipper/register', $this->signUp(['email' => 'siti@ohaha.test']))->assertStatus(202)->assertJsonPath('message', self::SENT);

        $this->assertSame(0, Clipper::query()->count());
        $this->assertSame([], $this->mails());
    }

    /** Registering again before verifying resends the link and never changes the pending profile. */
    public function test_signing_up_again_while_unverified_resends_the_link_without_changing_anything(): void
    {
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(202);
        $this->travel(2)->minutes();
        $this->postJson('/api/clipper/register', $this->signUp(['display_name' => 'Someone Else', 'phone' => '0123456789']))->assertStatus(202);

        $this->assertSame(1, Clipper::query()->count());
        $this->assertSame('Aina Clips', Clipper::query()->first()->display_name);
        $this->assertCount(2, $this->mails());
    }

    /**
     * Security review 2026-12-06: anyone can type someone else's email and phone into the form.
     * A sign-up nobody verifies within the link's 24 hours is discarded, so it holds neither.
     */
    public function test_an_unverified_sign_up_is_discarded_after_its_link_expires(): void
    {
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(202);
        $pending = Clipper::query()->sole();

        $this->travel(23)->hours();
        $this->artisan('clipper:discard-unverified')->assertSuccessful();
        $this->assertSame(1, Clipper::query()->count());

        $this->travel(2)->hours();
        $this->artisan('clipper:discard-unverified')->assertSuccessful();
        $this->assertSame(0, Clipper::query()->count());
        $this->assertSame(0, AffiliateUser::query()->count());
        $this->assertDatabaseMissing('clipper_terms_acceptances', ['clipper_id' => $pending->id]);
        $this->assertDatabaseMissing('ledger_accounts', ['owner_type' => 'clipper', 'owner_id' => $pending->id]);

        // The email and phone are free again, for their owner.
        $this->postJson('/api/clipper/register', $this->signUp(['display_name' => 'The Real Aina']))->assertStatus(202);
        $this->assertSame('The Real Aina', Clipper::query()->sole()->display_name);
    }

    public function test_a_verified_clipper_is_never_discarded(): void
    {
        $this->verifiedClipper();
        $this->travel(30)->days();
        $this->artisan('clipper:discard-unverified')->assertSuccessful();
        $this->assertSame(1, Clipper::query()->count());
    }

    public function test_a_verified_clipper_signing_up_again_gets_the_generic_answer_and_no_mail(): void
    {
        $this->verifiedClipper();
        $before = count($this->mails());

        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(202)->assertJsonPath('message', self::SENT);

        $this->assertCount($before, $this->mails());
    }

    public function test_status_says_whether_sign_ups_are_open(): void
    {
        $this->getJson('/api/clipper/status')->assertOk()->assertJson(['open' => true, 'terms_version' => ClipperTerms::VERSION]);
        PlatformSettings::current()->update(['clipper_signups_open' => false]);
        $this->getJson('/api/clipper/status')->assertOk()->assertJsonPath('open', false);
    }

    /** ADR-148 SEO/GEO addendum G3: the first opening of sign-ups is the launch, recorded once. */
    public function test_the_launch_is_the_first_opening_of_sign_ups_and_is_never_cleared(): void
    {
        PlatformSettings::current()->forceFill(['clipper_signups_open' => false, 'clipper_launched_at' => null])->save();
        $this->getJson('/api/clipper/status')->assertJsonPath('launched', false);

        PlatformSettings::current()->update(['clipper_signups_open' => true]);
        $launched = PlatformSettings::current()->clipper_launched_at;
        $this->assertNotNull($launched);

        $this->travel(3)->days();
        PlatformSettings::current()->update(['clipper_signups_open' => false]);
        PlatformSettings::current()->update(['clipper_signups_open' => true]);
        $this->assertEquals($launched, PlatformSettings::current()->clipper_launched_at);
        $this->getJson('/api/clipper/status')->assertJsonPath('launched', true);
    }

    public function test_sign_up_is_refused_while_closed_without_turnstile_or_under_18(): void
    {
        PlatformSettings::current()->update(['clipper_signups_open' => false]);
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(403)->assertJsonPath('reason', 'signups_closed');

        PlatformSettings::current()->update(['clipper_signups_open' => true]);
        $this->turnstilePasses = false;
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(422)->assertJsonPath('reason', 'turnstile_failed');

        $this->turnstilePasses = true;
        $this->postJson('/api/clipper/register', $this->signUp(['date_of_birth' => now()->subYears(17)->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors('date_of_birth');
        $this->travel(61)->seconds(); // the sign-up throttle allows 3 a minute per IP
        $this->postJson('/api/clipper/register', $this->signUp(['accept_terms' => false]))->assertStatus(422)->assertJsonValidationErrors('accept_terms');

        $this->assertSame(0, Clipper::query()->count());
    }

    /** Consent addendum C8: Malaysia and Indonesia only (any case), and the acceptance records Terms v3. */
    public function test_sign_up_is_limited_to_malaysia_and_indonesia(): void
    {
        $this->postJson('/api/clipper/register', $this->signUp(['country' => 'SG']))
            ->assertStatus(422)->assertJsonValidationErrors('country');
        $this->assertSame(0, Clipper::query()->count());

        $this->postJson('/api/clipper/register', $this->signUp(['country' => 'my']))->assertStatus(202);
        $this->assertSame('MY', Clipper::query()->sole()->country);
        $this->assertDatabaseHas('clipper_terms_acceptances', ['terms_version' => ClipperTerms::VERSION]);
        $this->assertSame(3, ClipperTerms::VERSION);
    }

    /** S6: one phone number, one clipper, compared as read in its country (ADR-116 2026-12-13 second addendum). */
    public function test_a_phone_number_already_used_by_a_clipper_is_refused(): void
    {
        $this->postJson('/api/clipper/register', $this->signUp())->assertStatus(202);

        $this->postJson('/api/clipper/register', $this->signUp(['email' => 'other@example.test', 'phone' => '0812-3456-7890']))
            ->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    /** S3: each login endpoint accepts only its own account type, with the generic error. */
    public function test_a_clipper_cannot_use_the_partner_login_and_a_partner_cannot_use_the_clipper_login(): void
    {
        $this->verifiedClipper();
        $this->partner('siti@ohaha.test');

        $this->postJson('/api/affiliate/login', ['email' => 'aina@example.test', 'password' => 'new-password-1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');
        $this->postJson('/api/clipper/login', ['email' => 'siti@ohaha.test', 'password' => 'partner-pass'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');
    }

    public function test_a_clipper_token_is_refused_on_partner_routes_and_a_partner_token_on_clipper_routes(): void
    {
        $clipperToken = $this->verifiedClipper()->createToken('clipper')->plainTextToken;
        $partnerToken = $this->partner('siti@ohaha.test')->createToken('affiliate')->plainTextToken;

        $this->withToken($clipperToken)->getJson('/api/clipper/me')->assertOk()->assertJsonPath('clipper.email', 'aina@example.test');
        $this->withToken($clipperToken)->getJson('/api/affiliate/dashboard')->assertForbidden();
        $this->withToken($clipperToken)->getJson('/api/affiliate/me')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($partnerToken)->getJson('/api/clipper/me')->assertForbidden();
    }

    /** T12: the reset mail is really sent (forgotPassword runs it after the response). */
    public function test_forgot_password_mails_a_clipper_link_and_ignores_partners(): void
    {
        $this->verifiedClipper();
        $this->partner('siti@ohaha.test');
        $before = count($this->mails());

        $this->travel(2)->minutes();
        $this->postJson('/api/clipper/forgot-password', ['email' => 'aina@example.test'])->assertOk();
        $this->postJson('/api/clipper/forgot-password', ['email' => 'siti@ohaha.test'])->assertOk();

        $mails = array_slice($this->mails(), $before);
        $this->assertCount(1, $mails);
        $this->assertSame('aina@example.test', $this->linkFrom($mails[0])['email']);
    }

    /** The partner forgot-password never mails a clipper a portal link. */
    public function test_the_partner_forgot_password_ignores_a_clipper(): void
    {
        $this->verifiedClipper();
        $before = count($this->mails());

        $this->travel(2)->minutes();
        $this->postJson('/api/affiliate/forgot-password', ['email' => 'aina@example.test'])->assertOk();

        $this->assertCount($before, $this->mails());
    }

    /** A partner's reset token never works on the clipper set-password endpoint. */
    public function test_the_clipper_set_password_endpoint_refuses_a_partner(): void
    {
        $partner = $this->partner('siti@ohaha.test');
        $token = app('auth.password')->broker('affiliate_users')->createToken($partner);

        $this->postJson('/api/clipper/set-password', ['email' => 'siti@ohaha.test', 'token' => $token, 'password' => 'hijack-pass-1', 'password_confirmation' => 'hijack-pass-1'])
            ->assertStatus(422);
        $this->assertTrue(Hash::check('partner-pass', $partner->fresh()->password));
    }

    /** S5: suspending ends every session, denies the routes and refuses login. */
    public function test_suspending_a_clipper_deletes_tokens_denies_routes_and_refuses_login(): void
    {
        $user = $this->verifiedClipper();
        $token = $user->createToken('clipper')->plainTextToken;

        app(ClipperAccountService::class)->suspend($user->clipperOwner(), 'Fake views');

        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(ClipperStatus::Suspended, $user->clipperOwner()->status);
        $this->withToken($token)->getJson('/api/clipper/me')->assertUnauthorized();
        $this->postJson('/api/clipper/login', ['email' => 'aina@example.test', 'password' => 'new-password-1'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'This account is suspended.');

        // A token that survived some other way still meets the route gate.
        $this->app['auth']->forgetGuards();
        $stray = $user->createToken('clipper')->plainTextToken;
        $this->withToken($stray)->getJson('/api/clipper/me')->assertForbidden();
    }

    /** T12: the one owner-type match covers clippers. */
    public function test_owner_business_name_covers_a_clipper(): void
    {
        $this->assertSame('Aina Clips', $this->verifiedClipper()->ownerBusinessName());
    }

    public function test_every_authenticated_clipper_route_declares_the_clipper_account_type(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/clipper/') && in_array('auth:affiliate', $r->gatherMiddleware(), true));

        $this->assertNotEmpty($routes);
        $routes->each(fn ($r) => $this->assertContains('account.type:clipper', $r->gatherMiddleware(), $r->uri()));
    }
}
