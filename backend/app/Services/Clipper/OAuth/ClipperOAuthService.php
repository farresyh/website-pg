<?php

namespace App\Services\Clipper\OAuth;

use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Models\PlatformSettings;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\ClipRefused;
use App\Services\Clip\Platform\ClipPlatformOAuth;
use App\Services\Clip\Platform\ClipPlatformRefused;
use App\Services\Clip\Platform\ClipPlatformUnavailable;
use App\Services\Clip\Platform\PlatformGrantRevoker;
use App\Services\Clipper\ClipperAccountService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * ADR-148 PR 7: the two OAuth round trips of PekanClip, Google sign-in (M6, M7) and connecting
 * a platform account (M4; one flow for every platform through ClipPlatformOAuth, Y11), and the short-lived values that tie each to the browser that started it (M5).
 *
 * - `state`: random, single use, 10 minutes, in the cache with what the callback needs.
 * - Google: the start request carries a browser nonce (kept in the page's sessionStorage); only
 *   its hash is stored. The callback never puts a bearer token in a URL: it hands the page a
 *   one-time code (60 s) that is exchanged with the same nonce, so a callback URL replayed into
 *   someone else's browser signs nobody in (login CSRF).
 * - A platform connect: the same pattern (security review 2026-12-06, connect CSRF). The state is bound to
 *   the signed-in clipper who asked for it and to a nonce from their tab. The callback exchanges
 *   nothing: it hands the page a one-time connect code, and only the tab that started (its
 *   nonce, and the same clipper's bearer token) can finish. A connect link sent to someone else
 *   therefore lands in their browser and connects nobody's TikTok to anybody.
 */
final class ClipperOAuthService
{
    private const STATE_TTL = 600;

    private const CODE_TTL = 60;

    private const TICKET_TTL = 600;

    public function __construct(
        private readonly GoogleSignIn $google,
        private readonly ClipperPlatformAccountService $accounts,
        private readonly ClipperAccountService $clipperAccounts,
        private readonly PlatformGrantRevoker $grants,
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
            // Revises S2 (security review 2026-12-06): a pending sign-up was typed by someone who
            // never proved the mailbox; its owner does not inherit that profile. It is discarded
            // and the owner signs up below with their own answers.
            if ($clipper->email_verified_at !== null || ! $this->clipperAccounts->discardPending($clipper)) {
                return self::site('/auth/google', ['code' => $this->put('code', ['nonce' => $saved['nonce'], 'user_id' => $user->id], self::CODE_TTL)]);
            }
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

    public function startConnect(Clipper $clipper, string $platform, ClipPlatformOAuth $oauth, string $nonce): string
    {
        return $oauth->authorizeUrl($this->put('state', ['purpose' => "connect:{$platform}", 'clipper_id' => $clipper->id, 'nonce' => self::hash($nonce)], self::STATE_TTL));
    }

    /** @return string the clippers-site accounts page, with a one-time `{platform}` code or an `error` code */
    public function connectCallback(string $platform, ?string $code, ?string $state, ?string $error): string
    {
        return $this->once($state, function () use ($platform, $code, $state, $error) {
            $saved = $this->take('state', $state);
            if (($saved['purpose'] ?? null) !== "connect:{$platform}") {
                return self::site('/accounts', ['error' => 'connect_expired']);
            }
            if ($error !== null || $code === null) {
                return self::site('/accounts', ['error' => 'connect_cancelled']);
            }

            return self::site('/accounts', [$platform => $this->put('connect', [...$saved, 'code' => $code], self::CODE_TTL)]);
        });
    }

    /**
     * The tab that started the connect finishes it, as the same clipper (see the class comment).
     *
     * @throws ClipRefused with the accounts page's error code
     */
    public function finishConnect(Clipper $clipper, string $platform, ClipPlatformOAuth $oauth, string $connectCode, string $nonce): void
    {
        $saved = $this->take('connect', $connectCode);
        if ($saved === null || $saved['purpose'] !== "connect:{$platform}" || $saved['clipper_id'] !== $clipper->id || ! hash_equals($saved['nonce'], self::hash($nonce))) {
            throw new ClipRefused('connect_expired', 'This connection expired. Start again.');
        }
        if (! $clipper->isActive()) {
            throw new ClipRefused('suspended', 'This account is not active.');
        }

        try {
            $tokens = $oauth->exchangeCode($saved['code']);
        } catch (ClipPlatformRefused|ClipPlatformUnavailable $e) {
            Log::warning('Clip platform connect: code exchange failed', ['platform' => $platform, 'clipper_id' => $clipper->id, 'error' => $e->getMessage()]);

            throw new ClipRefused('connect_failed', 'The platform did not complete the connection. Try again.');
        }

        // M4: the user may untick a scope on the platform's screen; all are needed, or nothing is kept.
        $account = null;
        $release = function () use ($clipper, $platform, $tokens, &$account) {
            $this->grants->revoke($clipper->id, $platform, $tokens->accessToken, $tokens->refreshToken, $account['external_id'] ?? null);
        };
        if (array_diff($oauth->scopes(), $tokens->scopes) !== []) {
            $release();

            throw new ClipRefused('scope_missing', 'Allow every permission on the platform\'s screen, then try again.');
        }

        try {
            $account = $oauth->account($tokens);
            $this->accounts->connect($clipper, $platform, $account['external_id'], $account['display_name'], $account['avatar_url'], $tokens);
        } catch (ClipRefused $e) {
            $release();

            throw $e;
        } catch (ClipPlatformRefused|ClipPlatformUnavailable $e) {
            Log::warning('Clip platform connect: profile read failed', ['platform' => $platform, 'clipper_id' => $clipper->id, 'error' => $e->getMessage()]);
            $release();

            throw new ClipRefused('connect_failed', 'The platform did not complete the connection. Try again.');
        }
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
