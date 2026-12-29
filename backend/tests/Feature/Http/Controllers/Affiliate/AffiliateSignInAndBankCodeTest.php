<?php

namespace Tests\Feature\Http\Controllers\Affiliate;

use App\Models\AdminUser;
use App\Models\Affiliate;
use App\Models\AffiliateBankChange;
use App\Models\AffiliateImpersonationSession;
use App\Models\AffiliateUser;
use App\Services\Auth\PortalSignIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * ADR-159 2026-12-29 addendum: an affiliate signs in like a reseller, and its
 * payout bank details change only with an emailed code, never while held after a
 * password reset, and never by an admin impersonating the login.
 */
class AffiliateSignInAndBankCodeTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = ['Origin' => 'http://localhost:3002', 'X-Portal' => '1'];

    private const NEW_BANK = ['bank_name' => 'CIMB', 'bank_account_no' => '99887766', 'bank_account_holder' => 'Ohaha Sdn Bhd'];

    private Affiliate $affiliate;

    private AffiliateUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.resend.api_key' => 'test-key', 'services.reseller_portal.url' => 'https://partner.example.test']);
        Http::fake();

        $this->affiliate = Affiliate::query()->create(['business_name' => 'OhahaStore', 'email' => 'owner@ohaha.test', 'status' => 'active', 'markup_pct' => 0]);
        $this->affiliate->forceFill(['bank_name' => 'Maybank', 'bank_account_no' => '1111222233', 'bank_account_holder' => 'Ohaha'])->save();
        $this->user = AffiliateUser::query()->create([
            'owner_type' => 'affiliate', 'owner_id' => $this->affiliate->id,
            'name' => 'Siti', 'email' => 'siti@ohaha.test', 'password' => Hash::make('old-password'), 'is_active' => true,
        ]);
    }

    private function signIn(string $password = 'old-password'): string
    {
        return $this->postJson('/api/affiliate/login', ['email' => 'siti@ohaha.test', 'password' => $password], self::PORTAL)
            ->assertOk()->assertJsonPath('token', null)->getCookie(PortalSignIn::COOKIE, false)->getValue();
    }

    /** @param array<string, mixed> $body */
    private function portal(string $cookie, string $method, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withCredentials()->withUnencryptedCookie(PortalSignIn::COOKIE, $cookie)
            ->json($method, "/api/affiliate{$path}", $body, self::PORTAL);
    }

    /** @return Collection<int, array<string, mixed>> the body of every email sent */
    private function emails(): Collection
    {
        return Http::recorded()->map(fn (array $pair) => (array) json_decode($pair[0]->body(), true));
    }

    private function answerCode(string $cookie): void
    {
        $this->portal($cookie, 'POST', '/email-code')->assertOk();
        $subject = (string) $this->emails()->pluck('subject')->last(fn (?string $s) => str_contains((string) $s, 'partner portal code'));
        $this->portal($cookie, 'POST', '/email-code/verify', ['code' => substr($subject, 0, 6)])->assertOk();
    }

    private function resetPassword(): void
    {
        $this->postJson('/api/affiliate/set-password', [
            'token' => Password::broker('affiliate_users')->createToken($this->user), 'email' => 'siti@ohaha.test',
            'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertOk();
    }

    public function test_the_portal_gets_the_sign_in_as_a_cookie_that_lasts_two_idle_days(): void
    {
        $cookie = $this->signIn();

        $this->travel(47)->hours();
        $this->portal($cookie, 'GET', '/dashboard')->assertOk();
        $this->travel(49)->hours();
        $this->portal($cookie, 'GET', '/dashboard')->assertUnauthorized();
    }

    public function test_every_bank_change_needs_its_own_code(): void
    {
        $cookie = $this->signIn();
        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertForbidden()->assertJsonPath('code', 'email_code_required');
        $this->assertSame('Maybank', $this->affiliate->refresh()->bank_name);

        $this->answerCode($cookie);
        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertOk()->assertJsonPath('bank_name', 'CIMB');
        $this->assertSame('99887766', $this->affiliate->refresh()->bank_account_no);

        $this->portal($cookie, 'PUT', '/profile/bank', [...self::NEW_BANK, 'bank_name' => 'RHB'])
            ->assertForbidden()->assertJsonPath('code', 'email_code_required');
    }

    /** A sign-in opened before this release still carries a bearer token: it needs the code too. */
    public function test_an_older_bearer_sign_in_needs_the_code_too(): void
    {
        $token = $this->user->createToken('affiliate')->plainTextToken;

        $this->withToken($token)->putJson('/api/affiliate/profile/bank', self::NEW_BANK)->assertForbidden()->assertJsonPath('code', 'email_code_required');
        $this->withToken($token)->postJson('/api/affiliate/email-code')->assertOk();
    }

    public function test_a_refused_form_does_not_use_up_the_code(): void
    {
        $cookie = $this->signIn();
        $this->answerCode($cookie);

        // The three fields are one account (ADR-058 2026-11-16), and none may be blank (item 34).
        $this->portal($cookie, 'PUT', '/profile/bank', ['bank_name' => 'RHB'])
            ->assertUnprocessable()->assertJsonValidationErrors(['bank_account_no', 'bank_account_holder']);
        $this->portal($cookie, 'PUT', '/profile/bank', [...self::NEW_BANK, 'bank_name' => ''])->assertJsonValidationErrors('bank_name');
        $this->assertSame(0, AffiliateBankChange::query()->count());

        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertOk();
    }

    public function test_a_bank_change_is_recorded_and_the_affiliate_and_admins_are_emailed(): void
    {
        AdminUser::factory()->create(['email' => 'boss@pekangame.test']);
        $cookie = $this->signIn();
        $this->answerCode($cookie);
        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertOk();

        $change = AffiliateBankChange::query()->sole();
        $this->assertSame('1111222233', $change->old_bank_account_no);
        $this->assertSame('99887766', $change->new_bank_account_no);
        $this->assertSame($this->user->id, $change->affiliate_user_id);
        $this->assertNull($change->impersonation_session_id);

        $to = $this->emails()->reject(fn (array $mail) => str_contains((string) ($mail['subject'] ?? ''), 'portal code'))->toJson();
        foreach (['siti@ohaha.test', 'owner@ohaha.test', 'boss@pekangame.test'] as $email) {
            $this->assertStringContainsString($email, $to);
        }
    }

    public function test_saving_the_same_bank_details_records_nothing(): void
    {
        $this->affiliate->forceFill(self::NEW_BANK)->save();
        $cookie = $this->signIn();
        $this->answerCode($cookie);

        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertOk();

        $this->assertSame(0, AffiliateBankChange::query()->count());
    }

    public function test_an_admin_impersonating_the_login_cannot_change_the_bank_or_ask_for_a_code(): void
    {
        $token = $this->user->createToken('impersonation:admin#1', ['impersonate'], now()->addHour());
        AffiliateImpersonationSession::query()->create([
            'admin_user_id' => AdminUser::factory()->create()->id, 'affiliate_id' => $this->affiliate->id,
            'personal_access_token_id' => $token->accessToken->id, 'started_at' => now(),
        ]);
        $token->accessToken->forceFill(['email_code_at' => now(), 'fresh_code_at' => now()])->save();
        $this->withToken($token->plainTextToken);

        $this->putJson('/api/affiliate/profile/bank', self::NEW_BANK)->assertForbidden()->assertJsonPath('code', 'impersonating');
        $this->postJson('/api/affiliate/email-code')->assertForbidden();
        $this->postJson('/api/affiliate/email-code/verify', ['code' => '123456'])->assertForbidden();
        $this->putJson('/api/affiliate/profile', ['phone' => '+60111'])->assertOk();

        $this->assertSame('Maybank', $this->affiliate->refresh()->bank_name);
    }

    public function test_a_password_reset_holds_the_bank_details_for_a_day_and_tells_everyone(): void
    {
        AdminUser::factory()->create(['email' => 'founder@pekangame.test', 'is_active' => true]);
        $this->resetPassword();

        $cookie = $this->signIn('new-password');
        $this->answerCode($cookie);
        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertForbidden()->assertJsonPath('code', 'password_reset_hold');
        $this->portal($cookie, 'PUT', '/profile', ['phone' => '+60111'])->assertOk();

        $sent = $this->emails()->toJson();
        foreach (['siti@ohaha.test', 'owner@ohaha.test', 'founder@pekangame.test', 'payout bank details'] as $part) {
            $this->assertStringContainsString($part, $sent);
        }
        $this->assertStringNotContainsString('API key', $sent);

        $this->travel(25)->hours();
        $this->answerCode($cookie);
        $this->portal($cookie, 'PUT', '/profile/bank', self::NEW_BANK)->assertOk();
    }

    public function test_a_first_password_starts_no_hold(): void
    {
        $this->user->forceFill(['password' => null])->save();
        $this->resetPassword();

        $this->assertNull($this->user->refresh()->actions_held_until);
    }

    public function test_a_super_admin_with_step_up_sees_the_hold_and_ends_it_early(): void
    {
        $this->resetPassword();
        $other = Affiliate::query()->create(['business_name' => 'Other', 'status' => 'active', 'markup_pct' => 0]);
        $this->actingAsSteppedUp(AdminUser::factory()->create(['role' => 'super_admin']));

        $this->assertNotNull($this->getJson("/api/affiliates/{$this->affiliate->id}")->assertOk()->json('users.0.actions_held_until'));
        $this->postJson("/api/affiliates/{$other->id}/users/{$this->user->id}/release-hold")->assertNotFound();
        $this->postJson("/api/affiliates/{$this->affiliate->id}/users/{$this->user->id}/release-hold")->assertOk();

        $this->assertNull($this->user->refresh()->actions_held_until);
    }
}
