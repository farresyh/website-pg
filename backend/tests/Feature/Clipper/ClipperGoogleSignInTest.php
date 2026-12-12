<?php

namespace Tests\Feature\Clipper;

use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\PlatformSettings;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clipper\ClipperAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ClipFixtures;
use Tests\TestCase;

/**
 * ADR-148 PR 7: "Sign in with Google" for clippers (decision 17, S1, S2, M5–M7). The callback
 * hands the page a one-time code that only the browser holding the nonce can exchange; a
 * partner's email never signs in; a new email goes to the sign-up form already verified.
 */
class ClipperGoogleSignInTest extends TestCase
{
    use ClipFixtures;
    use RefreshDatabase;

    private const NONCE = 'browser-nonce-0123456789abcdef';

    /** @var array<string, mixed> the ID token Google returns next */
    private array $claims = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google_signin' => ['client_id' => 'gid.apps.googleusercontent.com', 'client_secret' => 'gs', 'redirect_uri' => 'http://localhost:8000/api/clipper/oauth/google/callback'],
            'services.clippers.url' => 'https://clippers.test',
            'services.turnstile.secret_key' => 'ts',
            'services.resend.api_key' => 'sk_test',
        ]);
        Http::fake(fn (HttpRequest $r) => match (true) {
            str_contains($r->url(), 'oauth2.googleapis.com/token') => Http::response(['access_token' => 'g', 'id_token' => self::jwt($this->claims)]),
            default => Http::response(['success' => true]),
        });
        PlatformSettings::current()->update(['clipper_signups_open' => true]);
    }

    private function as(string $email, bool $verified = true): void
    {
        $this->claims = ['iss' => 'https://accounts.google.com', 'aud' => 'gid.apps.googleusercontent.com', 'exp' => time() + 600, 'sub' => '1', 'email' => $email, 'email_verified' => $verified, 'name' => 'Aina G'];
    }

    private static function jwt(array $claims): string
    {
        $b64 = fn (array $a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');

        return $b64(['alg' => 'RS256']).'.'.$b64($claims).'.sig';
    }

    /** Start, come back from Google, and return where the browser is sent. */
    private function roundTrip(string $nonce = self::NONCE): string
    {
        $url = $this->postJson('/api/clipper/oauth/google/start', ['nonce' => $nonce])->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['openid email profile', 'S256'], [$q['scope'], $q['code_challenge_method']]);

        return $this->get("/api/clipper/oauth/google/callback?code=gcode&state={$q['state']}")->assertRedirect()->headers->get('Location');
    }

    private static function code(string $location): string
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

        return $q['code'];
    }

    public function test_a_clipper_signs_in_with_google(): void
    {
        $clipper = $this->clipper();
        $this->as(strtoupper($clipper->login->email));

        $location = $this->roundTrip();
        $this->assertStringStartsWith('https://clippers.test/auth/google?code=', $location);

        $this->postJson('/api/clipper/oauth/google/exchange', ['code' => self::code($location), 'nonce' => self::NONCE])
            ->assertOk()->assertJsonPath('clipper.id', $clipper->id)->assertJsonStructure(['token']);
    }

    /**
     * Security review 2026-12-06 (revises S2): an unverified sign-up was typed by someone who never
     * proved the mailbox, so its owner signing in with Google does not inherit that profile (date
     * of birth, phone, country): it is discarded and the owner signs up with their own answers.
     */
    public function test_google_discards_an_unverified_sign_up_instead_of_adopting_it(): void
    {
        $pending = $this->clipper();
        $pending->forceFill(['email_verified_at' => null])->save();
        $email = $pending->login->email;
        $this->as($email);

        $this->postJson('/api/clipper/oauth/google/exchange', ['code' => self::code($this->roundTrip()), 'nonce' => self::NONCE])
            ->assertOk()->assertJsonPath('signup.email', $email);
        $this->assertNull(Clipper::query()->find($pending->id));
        $this->assertSame(0, AffiliateUser::query()->where('email', $email)->count());
    }

    public function test_the_code_works_once_and_only_with_the_nonce_that_started_it(): void
    {
        $this->as($this->clipper()->login->email);
        $code = self::code($this->roundTrip());

        // A callback URL replayed into someone else's browser: no nonce, no session (login CSRF).
        $this->postJson('/api/clipper/oauth/google/exchange', ['code' => $code, 'nonce' => 'another-browser-nonce-000'])->assertStatus(422);
        $this->postJson('/api/clipper/oauth/google/exchange', ['code' => $code, 'nonce' => self::NONCE])->assertStatus(422);

        $this->as(AffiliateUser::query()->first()->email);
        $this->postJson('/api/clipper/oauth/google/exchange', ['code' => self::code($this->roundTrip()), 'nonce' => self::NONCE])->assertOk();
    }

    public function test_a_partner_email_is_refused_like_any_failure(): void
    {
        $partner = AffiliateUser::query()->create(['owner_type' => AccountOwnerType::Affiliate->value, 'owner_id' => $this->primaryAffiliate()->id, 'name' => 'P', 'email' => 'partner@example.test', 'password' => 'x', 'is_active' => true]);
        $this->as($partner->email);

        $this->assertSame('https://clippers.test/login?error=google_failed', $this->roundTrip());
    }

    public function test_an_unverified_google_email_and_a_suspended_clipper_are_refused(): void
    {
        $clipper = $this->clipper();
        $this->as($clipper->login->email, verified: false);
        $this->assertSame('https://clippers.test/login?error=google_unverified', $this->roundTrip());

        app(ClipperAccountService::class)->suspend($clipper, 'Fraud');
        $this->as($clipper->login->email);
        $this->assertSame('https://clippers.test/login?error=suspended', $this->roundTrip());
    }

    public function test_a_new_email_signs_up_verified_and_signed_in_without_a_mail(): void
    {
        $this->as('new.clipper@gmail.com');
        $exchange = $this->postJson('/api/clipper/oauth/google/exchange', ['code' => self::code($this->roundTrip()), 'nonce' => self::NONCE])
            ->assertOk()->assertJsonPath('signup.email', 'new.clipper@gmail.com')->assertJsonPath('signup.display_name', 'Aina G');
        $form = [
            'display_name' => 'Aina Clips', 'phone' => '+62 812-3456-7890', 'country' => 'ID', 'language' => 'id',
            'date_of_birth' => now()->subYears(20)->toDateString(), 'accept_terms' => true, 'consent_cross_border' => true,
            'turnstile_token' => 'tok', 'google_ticket' => $exchange->json('signup.ticket'), 'nonce' => self::NONCE,
        ];

        $this->postJson('/api/clipper/register', [...$form, 'nonce' => 'another-browser-nonce-000'])->assertStatus(422)->assertJsonPath('reason', 'google_expired');
        // The ticket was spent by the wrong nonce: Google is needed again.
        $this->postJson('/api/clipper/register', $form)->assertStatus(422)->assertJsonPath('reason', 'google_expired');

        $exchange = $this->postJson('/api/clipper/oauth/google/exchange', ['code' => self::code($this->roundTrip()), 'nonce' => self::NONCE]);
        $this->postJson('/api/clipper/register', [...$form, 'google_ticket' => $exchange->json('signup.ticket')])
            ->assertCreated()->assertJsonStructure(['token', 'clipper' => ['id']]);

        $user = AffiliateUser::query()->where('email', 'new.clipper@gmail.com')->sole();
        $this->assertNotNull($user->clipperOwner()->email_verified_at);
        $this->assertNull($user->password);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.resend.com'));
    }

    public function test_a_new_email_is_refused_while_sign_ups_are_closed(): void
    {
        PlatformSettings::current()->update(['clipper_signups_open' => false]);
        $this->as('new.clipper@gmail.com');

        $this->assertSame('https://clippers.test/login?error=signups_closed', $this->roundTrip());
        $this->assertSame(0, Clipper::query()->count());
    }

    public function test_a_forged_or_reused_state_signs_nobody_in(): void
    {
        $this->get('/api/clipper/oauth/google/callback?code=gcode&state=forged')->assertRedirect('https://clippers.test/login?error=google_cancelled');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'googleapis'));
    }
}
