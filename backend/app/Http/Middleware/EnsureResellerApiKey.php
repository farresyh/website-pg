<?php

namespace App\Http\Middleware;

use App\Exceptions\ResellerApi\ResellerApiException;
use App\Models\ResellerApiKey;
use App\Services\Reseller\ResellerAccountStatus;
use App\Services\Reseller\ResellerApiKeyService;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-074 decision 1: the Reseller API channel's own auth boundary — a
 * bearer `reseller_api_keys` credential, deliberately not the
 * portal-login `reseller` Sanctum guard ("can I view my dashboard" and
 * "can I spend real money placing orders" must never share one
 * credential).
 *
 * ADR-084 PR-1 decision 6: also enforces the optional per-key IP
 * allowlist and records `last_used_ip`. An empty / null allowlist means
 * "any IP" (opt-in) so a serverless or shared-infra reseller still works.
 * Every rejection is a stable `ResellerApiException` envelope, not a bare
 * `{message}`.
 *
 * On success, attaches the resolved `Reseller` to the request under the
 * `reseller` attribute — read it via the `ResellerApi\Controller` base
 * method.
 */
class EnsureResellerApiKey
{
    private const MAX_AUTH_FAILURES_PER_MINUTE = 20;

    public function __construct(private readonly ResellerApiKeyService $apiKeys) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Wave 3 PR-B: the account limiters run after this middleware
        // (ADR-074 2026-10-13 addendum), so failed auth is counted per IP
        // here instead — 20/min, then 429 until the minute is up.
        // Pre-release review (2026-09-29): the lockout only applies to
        // requests that fail auth — a valid key from a locked-out IP (a
        // reseller's one stale worker, a shared NAT) still goes through.
        // Brute-forcing a 48-char random key is infeasible, so the cost is only
        // one indexed hash lookup per locked-out request.
        $failureKey = 'reseller-api-auth-failed:'.$request->ip();

        // Resolves + stamps `last_used_at` / `last_used_ip` on a hit — the
        // stamp lands even for a request that is then rejected on the IP
        // allowlist below, which is exactly the anomaly signal a reseller
        // watches the portal for.
        $token = $request->bearerToken();
        $key = $token === null ? null : $this->apiKeys->resolve($token, $request->ip());

        if ($key === null) {
            if (RateLimiter::tooManyAttempts($failureKey, self::MAX_AUTH_FAILURES_PER_MINUTE)) {
                // bootstrap/app.php renders this as the standard RATE_LIMITED envelope, headers kept.
                throw new ThrottleRequestsException(headers: ['Retry-After' => RateLimiter::availableIn($failureKey)]);
            }

            RateLimiter::hit($failureKey);
            throw $token === null ? ResellerApiException::missingApiKey() : ResellerApiException::invalidApiKey();
        }

        // Lets bootstrap/app.php log a rejection below (or later) against this key.
        $request->attributes->set('reseller_api_key', $key);

        $reseller = $key->reseller;
        if ($reseller === null) {
            throw ResellerApiException::resellerInactive();
        }
        if (($denial = app(ResellerAccountStatus::class)->denial($reseller)) !== null) {
            throw ResellerApiException::resellerInactive($denial->message);
        }

        if (! self::ipAllowed($key, $request->ip())) {
            throw ResellerApiException::ipNotAllowed();
        }

        $request->attributes->set('reseller', $reseller);

        $response = $next($request);

        // ADR-161 decision 2: on every answer, an error too, so a test key left in a live system shows.
        if ($key->is_test) {
            $response->headers->set('X-Test-Mode', 'true');
        }

        return $response;
    }

    /**
     * @param  list<string>|null  $allowed  from `reseller_api_keys.allowed_ips`
     */
    private static function ipAllowed(ResellerApiKey $key, ?string $ip): bool
    {
        $allowed = $key->allowed_ips;

        if ($allowed === null || $allowed === []) {
            return true;
        }

        return $ip !== null && in_array($ip, $allowed, true);
    }
}
