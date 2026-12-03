<?php

namespace App\Services\Clipper\OAuth;

use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\TikTok\TikTokApi;
use App\Services\Clip\Platform\TikTok\TikTokRefused;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ADR-148 PR 7: the two OAuth round trips of PekanClip, Google sign-in (M6, M7) and connecting
 * TikTok (M4), and the short-lived values that tie each to the browser that started it (M5).
 *
 * - `state`: random, single use, 10 minutes, in the cache with what the callback needs.
 * - Google: the start request carries a browser nonce (kept in the page's sessionStorage); only
 *   its hash is stored. The callback never puts a bearer token in a URL: it hands the page a
 *   one-time code (60 s) that is exchanged with the same nonce, so a callback URL replayed into
 *   someone else's browser signs nobody in (login CSRF).
 * - TikTok: the state is bound to the signed-in clipper who asked for it.
 */
final class ClipperOAuthService
{
    private const STATE_TTL = 600;

    private const CODE_TTL = 60;

    private const TICKET_TTL = 600;

    public function __construct(
        private readonly GoogleSignIn $google,
        private readonly TikTokApi $tiktok,
        private readonly ClipperPlatformAccountService $accounts,
    ) {}

    public function startGoogle(string $nonce): string
    {
        $verifier = GoogleSignIn::newVerifier();
        $state = $this->put('state', ['purpose' => 'google', 'nonce' => self::hash($nonce), 'verifier' => $verifier], self::STATE_TTL);

        return $this->google->authorizeUrl($state, $verifier);
    }

    /** @return string the clippers-site URL the browser goes to next */
    public function googleCallback(?string $code, ?string $state, ?string $error): string
    {
        return $this->once($state, fn () => $this->finishGoogle($code, $state, $error));
    }

    private function finishGoogle(?string $code, ?string $state, ?string $error): string
    {
        $saved = $this->take('state', $state);
        if (($saved['purpose'] ?? null) !== 'google' || $error !== null || $code === null) {
            return self::site('/login', ['error' => 'google_cancelled']);
        }

        try {
            $identity = $this->google->verifiedIdentity($code, $saved['verifier']);
        } catch (RuntimeException $e) {
            Log::warning('Clipper Google sign-in failed', ['error' => $e->getMessage()]);

            return self::site('/login', ['error' => 'google_failed']);
        }
        if ($identity === null) {
            return self::site('/login', ['error' => 'google_unverified']);
        }

        $email = Str::lower(trim($identity['email']));
        $user = AffiliateUser::query()->where('email', $email)->first();
        if ($user !== null) {
            $clipper = $user->clipperOwner();
            // S1: a partner's email is refused like any failure, never signed in or revealed.
            if ($clipper === null) {
                Log::info('Clipper Google sign-in for a partner email', ['affiliate_user_id' => $user->id]);

                return self::site('/login', ['error' => 'google_failed']);
            }
            if (! $clipper->isActive() || ! $user->is_active) {
                return self::site('/login', ['error' => 'suspended']);
            }
            // S2: Google has proven the mailbox, so a pending sign-up is verified now.
            if ($clipper->email_verified_at === null) {
                $clipper->forceFill(['email_verified_at' => now()])->save();
            }

            return self::site('/auth/google', ['code' => $this->put('code', ['nonce' => $saved['nonce'], 'user_id' => $user->id], self::CODE_TTL)]);
        }

        if (! PlatformSettings::current()->clipper_signups_open) {
            return self::site('/login', ['error' => 'signups_closed']);
        }

        return self::site('/auth/google', ['code' => $this->put('code', ['nonce' => $saved['nonce'], 'email' => $email, 'name' => $identity['name']], self::CODE_TTL)]);
    }

    /**
     * The page trades the one-time code, with its nonce, for a sign-in or a sign-up ticket (M7).
     *
     * @return array{user: AffiliateUser}|array{signup: array{ticket: string, email: string, display_name: ?string}}|null
     */
    public function exchangeGoogle(string $code, string $nonce): ?array
    {
        $saved = $this->take('code', $code);
        if ($saved === null || ! hash_equals($saved['nonce'], self::hash($nonce))) {
            return null;
        }

        if (isset($saved['user_id'])) {
            $user = AffiliateUser::query()->find($saved['user_id']);
            $clipper = $user?->clipperOwner();

            return $clipper !== null && $clipper->isActive() && $user->is_active ? ['user' => $user] : null;
        }

        $ticket = $this->put('ticket', ['nonce' => $saved['nonce'], 'email' => $saved['email']], self::TICKET_TTL);

        return ['signup' => ['ticket' => $ticket, 'email' => $saved['email'], 'display_name' => $saved['name']]];
    }

    /** M7: the Google-verified email a sign-up form carries, once. */
    public function takeSignupEmail(string $ticket, string $nonce): ?string
    {
        $saved = $this->take('ticket', $ticket);

        return $saved !== null && hash_equals($saved['nonce'], self::hash($nonce)) ? $saved['email'] : null;
    }

    public function startTikTok(Clipper $clipper): string
    {
        return $this->tiktok->authorizeUrl($this->put('state', ['purpose' => 'tiktok', 'clipper_id' => $clipper->id], self::STATE_TTL));
    }

    /** @return string the clippers-site accounts page, with `connected` or an `error` code */
    public function tiktokCallback(?string $code, ?string $state, ?string $error): string
    {
        return $this->once($state, fn () => $this->finishTikTok($code, $state, $error));
    }

    private function finishTikTok(?string $code, ?string $state, ?string $error): string
    {
        $saved = $this->take('state', $state);
        if (($saved['purpose'] ?? null) !== 'tiktok') {
            return self::site('/accounts', ['error' => 'connect_expired']);
        }
        if ($error !== null || $code === null) {
            return self::site('/accounts', ['error' => 'connect_cancelled']);
        }
        $clipper = Clipper::query()->find($saved['clipper_id']);
        if ($clipper === null || ! $clipper->isActive()) {
            return self::site('/accounts', ['error' => 'suspended']);
        }

        try {
            $granted = $this->tiktok->exchangeCode($code);
        } catch (TikTokRefused|ClipPlatformUnavailable $e) {
            Log::warning('TikTok connect: code exchange failed', ['clipper_id' => $clipper->id, 'error' => $e->getMessage()]);

            return self::site('/accounts', ['error' => 'connect_failed']);
        }
        $tokens = $granted['tokens'];

        // M4: the user may untick a scope on TikTok's screen; both are needed, or nothing is kept.
        if (array_diff(TikTokApi::SCOPES, $tokens->scopes) !== []) {
            $this->tiktok->revoke($tokens->accessToken);

            return self::site('/accounts', ['error' => 'scope_missing']);
        }

        try {
            $profile = $this->tiktok->userInfo($tokens->accessToken);
            $this->accounts->connect($clipper, 'tiktok', $granted['open_id'], $profile['display_name'], $profile['avatar_url'], $tokens);
        } catch (ClipRefused $e) {
            $this->tiktok->revoke($tokens->accessToken);

            return self::site('/accounts', ['error' => $e->reason]);
        } catch (TikTokRefused|ClipPlatformUnavailable $e) {
            Log::warning('TikTok connect: profile read failed', ['clipper_id' => $clipper->id, 'error' => $e->getMessage()]);
            $this->tiktok->revoke($tokens->accessToken);

            return self::site('/accounts', ['error' => 'connect_failed']);
        }

        return self::site('/accounts', ['connected' => 'tiktok']);
    }

    /**
     * A callback answered once per state. Found in the live Sandbox test (2026-12-03): the browser
     * hit the TikTok callback twice, and the second hit, finding its state spent, showed "expired"
     * over a connection that had worked. Now a repeat within two minutes gets the first answer,
     * and the lock makes two hits at the same moment wait for each other rather than race.
     *
     * @param  callable(): string  $run
     */
    private function once(?string $state, callable $run): string
    {
        if ($state === null || $state === '' || strlen($state) > 128) {
            return $run();
        }

        return Cache::lock("clip-oauth-callback:{$state}", 30)->block(20, function () use ($state, $run) {
            $done = Cache::get("clip-oauth-done:{$state}");
            if (is_string($done)) {
                return $done;
            }
            $url = $run();
            Cache::put("clip-oauth-done:{$state}", $url, 120);

            return $url;
        });
    }

    /** @param  array<string, mixed>  $value */
    private function put(string $kind, array $value, int $ttl): string
    {
        $key = Str::random(48);
        Cache::put("clip-oauth-{$kind}:{$key}", $value, $ttl);

        return $key;
    }

    /** Single use: read and forget. */
    private function take(string $kind, ?string $key): ?array
    {
        if ($key === null || $key === '' || strlen($key) > 128) {
            return null;
        }
        $value = Cache::pull("clip-oauth-{$kind}:{$key}");

        return is_array($value) ? $value : null;
    }

    private static function hash(string $nonce): string
    {
        return hash('sha256', $nonce);
    }

    /** @param  array<string, string>  $query */
    private static function site(string $path, array $query): string
    {
        return rtrim((string) config('services.clippers.url'), '/').$path.'?'.http_build_query($query);
    }
}
