<?php

namespace Tests\Feature\Http\Controllers\ResellerPortal;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateUser;
use App\Models\Reseller;
use App\Models\ResellerApiKey;
use App\Services\Auth\PortalSignIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** ADR-159: a reseller's sign-in cookie, the emailed code, and the wait after a password reset. */
class PortalSignInAndCodeTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = ['Origin' => 'http://localhost:3002', 'X-Portal' => '1'];

    private AffiliateUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.resend.api_key' => 'test-key', 'services.reseller_portal.url' => 'https://partner.example.test']);
        Http::fake();

        $reseller = Reseller::query()->create(['business_name' => 'Acme', 'email' => 'boss@acme.test', 'is_active' => true]);
        $this->user = AffiliateUser::query()->create([
            'owner_type' => 'reseller', 'owner_id' => $reseller->id,
            'name' => 'Ali', 'email' => 'ali@acme.test', 'password' => Hash::make('old-password'), 'is_active' => true,
        ]);
    }

    /** @param array<string, string> $headers */
    private function login(array $headers = self::PORTAL, string $password = 'old-password'): TestResponse
    {
        return $this->postJson('/api/affiliate/login', ['email' => 'ali@acme.test', 'password' => $password], $headers);
    }

    private function signIn(string $password = 'old-password'): string
    {
        return $this->login(password: $password)->assertOk()->getCookie(PortalSignIn::COOKIE, false)->getValue();
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function portal(string $cookie, string $method, string $path, array $body = [], array $headers = self::PORTAL): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withCredentials()->withUnencryptedCookie(PortalSignIn::COOKIE, $cookie)
            ->json($method, "/api/reseller-portal{$path}", $body, $headers);
    }

    private function emailedCode(): string
    {
        $subjects = Http::recorded()->map(fn (array $pair) => (string) (json_decode($pair[0]->body(), true)['subject'] ?? ''));
        preg_match('/^(\d{6}) is your/', (string) $subjects->last(fn (string $s) => str_contains($s, 'partner portal code')), $m);

        return $m[1];
    }

    private function answerCode(string $cookie): void
    {
        $this->portal($cookie, 'POST', '/email-code')->assertOk();
        $this->portal($cookie, 'POST', '/email-code/verify', ['code' => $this->emailedCode()])->assertOk();
    }

    public function test_the_portal_gets_the_sign_in_as_a_cookie_scripts_cannot_read(): void
    {
        $response = $this->login()->assertOk()->assertJsonPath('token', null);
        $cookie = $response->getCookie(PortalSignIn::COOKIE, false);

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertNull($cookie->getDomain());
        $response->assertHeader('Access-Control-Allow-Credentials', 'true');

        $this->portal($cookie->getValue(), 'GET', '/wallet')->assertOk();
    }

    public function test_the_cookie_is_worth_nothing_to_another_site(): void
    {
        $cookie = $this->signIn();

        $this->portal($cookie, 'GET', '/wallet', headers: ['Origin' => 'http://localhost:3002'])->assertUnauthorized();
        $this->portal($cookie, 'GET', '/wallet', headers: ['Origin' => 'http://localhost:3001', 'X-Portal' => '1'])->assertUnauthorized();
        $this->portal($cookie, 'GET', '/wallet', headers: ['X-Portal' => '1'])->assertUnauthorized();
        $this->getJson('/api/catalog/storefront-status', ['Origin' => 'http://localhost:3001'])->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_an_affiliate_keeps_the_bearer_sign_in(): void
    {
        $affiliate = Affiliate::query()->create(['business_name' => 'OhahaStore', 'status' => 'active', 'markup_pct' => 0]);
        AffiliateUser::query()->create(['owner_type' => 'affiliate', 'owner_id' => $affiliate->id, 'name' => 'Siti', 'email' => 'siti@ohaha.test', 'password' => Hash::make('old-password'), 'is_active' => true]);

        $response = $this->postJson('/api/affiliate/login', ['email' => 'siti@ohaha.test', 'password' => 'old-password'], self::PORTAL)->assertOk();

        $this->assertNotEmpty($response->json('token'));
        $this->assertNull($response->getCookie(PortalSignIn::COOKIE, false));
    }

    public function test_a_sign_in_lasts_while_used_and_ends_after_two_idle_days(): void
    {
        $cookie = $this->signIn();

        foreach (range(1, 4) as $_) {
            $this->travel(47)->hours();
            $this->portal($cookie, 'GET', '/wallet')->assertOk();
        }

        $this->travel(49)->hours();
        $this->portal($cookie, 'GET', '/wallet')->assertUnauthorized();
    }

    public function test_a_sign_in_in_daily_use_still_ends_after_thirty_days(): void
    {
        $cookie = $this->signIn();

        foreach (range(1, 29) as $_) {
            $this->travel(1)->days();
            $this->portal($cookie, 'GET', '/wallet')->assertOk();
        }

        $this->travel(25)->hours();
        $this->portal($cookie, 'GET', '/wallet')->assertUnauthorized();
    }

    public function test_signing_out_ends_the_token_and_clears_the_cookie(): void
    {
        $cookie = $this->signIn();

        $response = $this->withCredentials()->withUnencryptedCookie(PortalSignIn::COOKIE, $cookie)->postJson('/api/affiliate/logout', [], self::PORTAL)->assertOk();

        $this->assertTrue($response->getCookie(PortalSignIn::COOKIE, false)->isCleared());
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_each_api_key_needs_its_own_code_but_revoking_needs_none(): void
    {
        $cookie = $this->signIn();
        $this->portal($cookie, 'POST', '/api-keys', ['name' => 'One'])->assertForbidden()->assertJsonPath('code', 'email_code_required');

        $this->answerCode($cookie);
        $id = $this->portal($cookie, 'POST', '/api-keys', ['name' => 'One'])->assertCreated()->json('id');
        $this->portal($cookie, 'POST', '/api-keys', ['name' => 'Two'])->assertForbidden();
        $this->portal($cookie, 'PATCH', "/api-keys/{$id}", ['allowed_ips' => []])->assertForbidden();
        $this->portal($cookie, 'POST', '/webhook', ['url' => 'https://example.com/hook'])->assertForbidden();

        $this->portal($cookie, 'DELETE', "/api-keys/{$id}")->assertNoContent();
        $this->assertSame(1, ResellerApiKey::query()->count());
    }

    public function test_a_refused_form_does_not_use_up_the_code(): void
    {
        $cookie = $this->signIn();
        $this->answerCode($cookie);

        $this->portal($cookie, 'POST', '/api-keys', ['name' => ''])->assertUnprocessable();
        $this->portal($cookie, 'POST', '/api-keys', ['name' => 'One'])->assertCreated();
    }

    public function test_a_code_works_only_in_the_sign_in_that_asked_for_it(): void
    {
        $owner = $this->signIn();
        $thief = $this->signIn();
        $this->portal($owner, 'POST', '/email-code')->assertOk();

        $this->portal($thief, 'POST', '/email-code/verify', ['code' => $this->emailedCode()])->assertUnprocessable();
        $this->portal($owner, 'POST', '/email-code/verify', ['code' => $this->emailedCode()])->assertOk();
        $this->portal($owner, 'POST', '/email-code/verify', ['code' => $this->emailedCode()])->assertUnprocessable();
    }

    public function test_codes_are_limited_per_login_not_per_sign_in(): void
    {
        foreach (range(1, 5) as $_) {
            $this->travel(2)->minutes();
            $this->portal($this->signIn(), 'POST', '/email-code')->assertOk();
        }

        $this->travel(2)->minutes();
        $this->portal($this->signIn(), 'POST', '/email-code')->assertTooManyRequests();
    }

    public function test_ordering_asks_once_and_its_code_opens_no_key(): void
    {
        Route::middleware(['api', 'auth:affiliate', 'portal.code:once'])->post('/api/reseller-portal/_once', fn () => ['ok' => true]);
        $cookie = $this->signIn();
        $this->portal($cookie, 'POST', '/_once')->assertForbidden();

        $this->answerCode($cookie);
        $this->portal($cookie, 'POST', '/_once')->assertOk();
        $this->travel(1)->days();
        $this->portal($cookie, 'POST', '/_once')->assertOk();
        $this->portal($cookie, 'POST', '/api-keys', ['name' => 'One'])->assertForbidden();
        $this->portal($this->signIn(), 'POST', '/_once')->assertForbidden();
    }

    public function test_a_password_reset_holds_keys_for_a_day_and_tells_everyone(): void
    {
        AdminUser::factory()->create(['email' => 'founder@pekangame.test', 'is_active' => true]);
        $this->reset();

        $cookie = $this->signIn('new-password');
        $this->answerCode($cookie);
        $this->portal($cookie, 'POST', '/api-keys', ['name' => 'One'])->assertForbidden()->assertJsonPath('code', 'password_reset_hold');
        $this->portal($cookie, 'GET', '/wallet')->assertOk();

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->body())->implode("\n");
        foreach (['ali@acme.test', 'boss@acme.test', 'founder@pekangame.test'] as $email) {
            $this->assertStringContainsString($email, $sent);
        }

        $this->travel(25)->hours();
        $this->answerCode($cookie);
        $this->portal($cookie, 'POST', '/api-keys', ['name' => 'One'])->assertCreated();
    }

    public function test_a_super_admin_with_step_up_ends_the_hold_early(): void
    {
        $this->reset();
        $path = "/api/resellers/{$this->user->owner_id}/users/{$this->user->id}/release-hold";

        $this->actingAsSteppedUp(AdminUser::factory()->create(['role' => 'super_admin']));
        $this->postJson($path)->assertOk();

        $this->assertNull($this->user->refresh()->actions_held_until);
    }

    public function test_a_first_password_starts_no_hold(): void
    {
        $this->user->forceFill(['password' => null])->save();
        $this->reset();

        $this->assertNull($this->user->refresh()->actions_held_until);
    }

    private function reset(): void
    {
        $this->postJson('/api/affiliate/set-password', [
            'token' => Password::broker('affiliate_users')->createToken($this->user), 'email' => 'ali@acme.test',
            'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertOk();
    }
}
