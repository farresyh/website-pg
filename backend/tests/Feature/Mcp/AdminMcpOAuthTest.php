<?php

namespace Tests\Feature\Mcp;

use App\Models\AdminUser;
use App\Models\McpCall;
use App\Models\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** ADR-155: the whole connection, as the Claude app makes it, and every gate on the way. */
class AdminMcpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        config([
            'passport.private_key' => $private,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
            'mcp.admin_url' => 'https://admin.example.test',
        ]);
        PlatformSettings::current()->update(['mcp_enabled' => true]);
        $this->withHeader('Referer', 'http://localhost:3000/');
        $this->verifier = Str::random(64);
    }

    public function test_the_founder_connects_and_the_agent_reads_health(): void
    {
        $clientId = $this->register();

        // Signed out: off to the admin panel's own login, which comes back here.
        $this->get($this->authorizeUrl($clientId))
            ->assertRedirectContains('https://admin.example.test/login?next='.rawurlencode(url('/oauth/authorize?client_id=')));

        $admin = $this->signIn();
        $this->get($this->authorizeUrl($clientId))->assertOk()->assertSee('read-only')->assertSee($admin->email);

        // A wrong code issues nothing.
        $this->post('/oauth/authorize', $this->approval($clientId, '000000'))->assertSessionHasErrors('code');
        $this->assertDatabaseCount('oauth_auth_codes', 0);

        $redirect = $this->post('/oauth/authorize', $this->approval($clientId, $this->totp($admin, 1)))->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?code=', $redirect);
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('xyz', $query['state']);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code' => $query['code'],
            'code_verifier' => $this->verifier,
        ])->assertOk()->assertJsonPath('expires_in', 3600)->json();
        $this->assertArrayHasKey('refresh_token', $token);

        $this->flushSession();
        auth()->forgetGuards();

        $tools = $this->mcp($token['access_token'], 'tools/list')->assertOk()->json('result.tools.*.name');
        $this->assertContains('system-health', $tools);

        $result = $this->mcp($token['access_token'], 'tools/call', ['name' => 'system-health', 'arguments' => []])->assertOk();
        $this->assertArrayHasKey('database', json_decode($result->json('result.content.0.text'), true));
        $this->assertSame('system-health', McpCall::query()->sole()->tool);

        // The switch, and an admin who stops being super_admin, end it on the next call.
        $admin->update(['role' => 'admin']);
        $this->mcp($token['access_token'], 'tools/list')->assertForbidden();
        $admin->update(['role' => 'super_admin']);
        PlatformSettings::current()->update(['mcp_enabled' => false]);
        $this->mcp($token['access_token'], 'tools/list')->assertForbidden();
    }

    public function test_the_allow_page_shows_again_for_a_client_allowed_before(): void
    {
        $clientId = $this->register();
        $admin = $this->signIn();
        $this->get($this->authorizeUrl($clientId))->assertOk();
        $this->post('/oauth/authorize', $this->approval($clientId, $this->totp($admin, 1)))->assertRedirect();

        $this->get($this->authorizeUrl($clientId))->assertOk()->assertSee('Code from your authenticator app');
    }

    public function test_only_an_active_super_admin_with_mfa_may_allow(): void
    {
        $clientId = $this->register();

        foreach ([['role' => 'admin'], ['mfa_enabled' => false, 'mfa_required' => false]] as $i => $attributes) {
            $this->signIn($attributes + ['email' => "a{$i}@example.test"]);
            $this->get($this->authorizeUrl($clientId))->assertForbidden();
            $this->post('/oauth/authorize', $this->approval($clientId, '123456'))->assertForbidden();
            $this->post('/api/logout');
            auth()->forgetGuards();
        }
    }

    public function test_a_login_older_than_seven_days_signs_in_again(): void
    {
        $clientId = $this->register();
        $this->signIn();
        session()->put('authenticated_at', now()->subDays(8)->timestamp);

        $this->get($this->authorizeUrl($clientId))->assertRedirectContains('https://admin.example.test/login?next=');
    }

    public function test_switched_off_refuses_the_allow_page(): void
    {
        $clientId = $this->register();
        $this->signIn();
        PlatformSettings::current()->update(['mcp_enabled' => false]);

        $this->get($this->authorizeUrl($clientId))->assertForbidden();
    }

    public function test_only_claude_callbacks_may_register(): void
    {
        foreach (['https://claude.ai.evil.test/cb', 'https://evil.test/cb'] as $uri) {
            $this->postJson('/oauth/register', ['client_name' => 'x', 'redirect_uris' => [$uri]])
                ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        }
        $this->postJson('/oauth/register', ['client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost:33418/callback']])->assertSuccessful();
    }

    public function test_mcp_refuses_a_call_without_a_token(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    }

    public function test_settings_list_the_agent_and_revoke_ends_it(): void
    {
        $clientId = $this->register();
        $admin = $this->signIn();
        $this->get($this->authorizeUrl($clientId));
        $redirect = $this->post('/oauth/authorize', $this->approval($clientId, $this->totp($admin, 1)))->headers->get('Location');
        parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);
        $token = $this->postJson('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'code' => $query['code'], 'code_verifier' => $this->verifier])->json('access_token');

        $this->getJson('/api/settings/mcp')->assertOk()->assertJsonPath('mcp_enabled', true)
            ->assertJsonPath('agents.0.client_id', $clientId)->assertJsonPath('agents.0.name', 'Claude');
        // The switch takes a step-up; Revoke does not.
        $this->putJson('/api/settings/mcp', ['mcp_enabled' => false])->assertForbidden();
        $this->deleteJson("/api/settings/mcp/agents/{$clientId}")->assertOk()->assertJsonCount(0, 'agents');

        $this->mcp($token, 'tools/list')->assertUnauthorized();
    }

    public function test_a_client_never_allowed_is_pruned_after_a_day(): void
    {
        $kept = $this->register();
        $this->travel(2)->days();
        $fresh = $this->register();

        $this->artisan('app:prune-mcp-oauth')->assertSuccessful();

        $this->assertDatabaseMissing('oauth_clients', ['id' => $kept]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $fresh]);
    }

    private function register(): string
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::CALLBACK]])
            ->assertSuccessful()->json('client_id');
    }

    private function authorizeUrl(string $clientId): string
    {
        return '/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    private function approval(string $clientId, string $code): array
    {
        return ['state' => 'xyz', 'client_id' => $clientId, 'auth_token' => session('authToken'), 'code' => $code];
    }

    private function signIn(array $attributes = []): AdminUser
    {
        $admin = AdminUser::factory()->superAdmin()->create($attributes + [
            'password' => 'secret-password',
            'mfa_required' => true,
            'mfa_enabled' => true,
            'mfa_secret' => (new Google2FA)->generateSecretKey(32),
        ]);
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'secret-password'])->assertOk();
        if ($admin->mfa_enabled) {
            $this->postJson('/api/login/mfa', ['code' => $this->totp($admin)])->assertOk();
        }

        return $admin;
    }

    private function totp(AdminUser $admin, int $stepOffset = 0): string
    {
        $g = new Google2FA;

        return $g->oathTotp($admin->refresh()->mfa_secret, $g->getTimestamp() + $stepOffset);
    }

    private function mcp(string $token, string $method, array $params = [])
    {
        auth()->forgetGuards(); // each real call resolves the admin afresh

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }
}
