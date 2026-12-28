<?php

use App\Exceptions\ResellerApi\ResellerApiException;
use App\Exceptions\ResellerApi\ResellerApiRejectionLog;
use App\Http\Middleware\AllowActiveCustomDomainCors;
use App\Http\Middleware\AllowCorsCredentials;
use App\Http\Middleware\EnsureAccountType;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureAdminSessionFresh;
use App\Http\Middleware\EnsureAffiliateWritable;
use App\Http\Middleware\EnsureBrandJokiEnabled;
use App\Http\Middleware\EnsureBrandMembershipEnabled;
use App\Http\Middleware\EnsureBrandVerifiedEmailEnabled;
use App\Http\Middleware\EnsureNotJokiCatalog;
use App\Http\Middleware\EnsureResellerApiKey;
use App\Http\Middleware\RefuseImpersonation;
use App\Http\Middleware\RequireMfaStepUp;
use App\Http\Middleware\RequirePortalEmailCode;
use App\Http\Middleware\ResolveStorefrontBrand;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetAffiliateContext;
use App\Http\Middleware\UsePortalCookie;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // ADR-047 decision 3: admin private-channel auth must run through this
    // app's real auth boundary (`auth:sanctum`, as every admin route in
    // routes/api.php), so it is registered explicitly at
    // `POST /api/broadcasting/auth` rather than the framework's unprefixed
    // default. Since ADR-121 that boundary is the admin cookie session.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum', 'admin.session']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Item 26 (found 2026-09-24, fixed 2026-09-28): this API-only
        // backend has no named `login` route, but ApplicationBuilder's own
        // withMiddleware() unconditionally wires a default
        // `redirectGuestsTo(fn () => route('login'))` *before* this
        // closure runs — so an unauthenticated request that doesn't send
        // `Accept: application/json` (any plain `curl`, not a real
        // frontend) crashes 500 with `RouteNotFoundException` instead of a
        // clean 401, inside Authenticate::redirectTo()'s call to
        // route('login'), well before shouldRenderJsonWhen() below ever
        // gets a chance to run. Overriding it to always return null is
        // correct everywhere in this app — nothing here has a login page
        // to redirect to.
        $middleware->redirectGuestsTo(fn () => null);

        // ADR-125 decision 32: a customer's game password is sent exactly
        // as typed; CheckoutInputValidator trims the non-secret fields
        // itself.
        $middleware->trimStrings(except: ['credentials.*']);
        // The admin's replacement of a secret field (ADR-124) is a
        // password too; this route takes nothing else to trim.
        TrimStrings::skipWhen(fn (Request $request) => $request->is('api/orders/*/credentials'));

        // ADR-121: Sanctum SPA mode. Only requests from a stateful origin
        // (the admin app, config/sanctum.php) get cookies, a session and
        // CSRF checks; every other caller (storefront, portal, Reseller
        // API, webhooks) is untouched.
        $middleware->statefulApi();
        // ADR-159: the partner portal's sign-in cookie, before any `auth:affiliate`.
        $middleware->api(prepend: [UsePortalCookie::class]);

        // ADR-078 decision 1: runs before the framework's HandleCors
        // (prepended to the global stack) so it can add an active custom
        // affiliate-domain (ADR-060) to `cors.allowed_origins` for this
        // request. Gated on the `Origin` header — a non-CORS request does
        // no work. See the middleware's own doc comment for why this is
        // not a rebound CorsService.
        $middleware->prepend(AllowActiveCustomDomainCors::class);
        // ADR-121: CORS credentials for the admin origin only.
        $middleware->prepend(AllowCorsCredentials::class);
        // PRD §16 item 110: HSTS / Referrer-Policy / Permissions-Policy.
        $middleware->append(SecurityHeaders::class);

        // Production is Laravel Forge (native nginx → php-fpm, ADR-066) with
        // Cloudflare proxying `api.pekangame.space` (ADR-020 decision 8 /
        // the 2026-09-06 Cloudflare cutover). The immediate peer nginx sees
        // is a Cloudflare edge IP, so trust exactly Cloudflare's published
        // ranges (plus loopback for local health checks) — NOT `*`, which
        // would let any caller spoof `X-Forwarded-For` and defeat the
        // per-IP rate limiters, the FRAUD-4 checkout velocity guard, and
        // the auth/impersonation audit logs. Cloudflare always appends the
        // true connecting IP as the right-most `X-Forwarded-For` entry, so
        // Symfony's right-to-left walk past trusted proxies lands on the
        // real client; `$request->ip()`/`secure()`/`getHost()` are then
        // correct everywhere with no per-call-site change.
        //
        // Ranges from https://www.cloudflare.com/ips/ (fetched 2026-09-06).
        // Cloudflare changes these rarely; re-check on any real-IP anomaly.
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '::1',
            // Cloudflare IPv4
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
            // Cloudflare IPv6
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ], headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->alias([
            'admin.role' => EnsureAdminRole::class,
            // ADR-126 F1: no Games & Packages write route touches a joki package.
            'not.joki' => EnsureNotJokiCatalog::class,
            // ADR-126 addendum decision 1: the `/joki` page's endpoints.
            'brand.joki' => EnsureBrandJokiEnabled::class,
            // ADR-121: the 7-day cap on an admin cookie login, and the
            // step-up gate on the five dangerous actions.
            'admin.session' => EnsureAdminSessionFresh::class,
            'mfa.stepup' => RequireMfaStepUp::class,
            // ADR-159: an emailed code before a portal order (`once`), or a key, webhook or payout-bank change (`each`).
            'portal.code' => RequirePortalEmailCode::class,
            // ADR-159 2026-12-29 addendum: never for an admin impersonating the login.
            'portal.own' => RefuseImpersonation::class,
            // ADR-058 (58a): activates ADR-057's tenant scope from the
            // authenticated affiliate_user. Always paired with
            // `auth:affiliate` on affiliate-portal routes.
            'affiliate.context' => SetAffiliateContext::class,
            // RES-5 (ADR-058 2026-11-16 addendum): a deactivated affiliate's
            // portal is read-only; on the whole affiliate portal group.
            'affiliate.writable' => EnsureAffiliateWritable::class,
            // ADR-072 decision 4 / PR-G: the owner_type gate —
            // `account.type:affiliate` / `account.type:reseller` — on
            // every `affiliate`-guard route (both the existing Affiliate
            // portal and the new Reseller wallet portal).
            'account.type' => EnsureAccountType::class,
            // ADR-060 (2026-09-06 addendum): resolves the storefront brand
            // from `X-Storefront-Host` on the public storefront routes.
            // Inert without the header (falls back to Affiliate::primary()).
            'storefront.brand' => ResolveStorefrontBrand::class,
            // ADR-080 decision 1/2: the single 403 gate for the
            // /membership sales & write surface (OTP send/verify,
            // subscribe-options, subscribe). `plans` and `me` are
            // deliberately outside it.
            'membership.enabled' => EnsureBrandMembershipEnabled::class,
            // ADR-141 decision 2: OTP send/verify — Membership OR Night Market.
            'verified-email.enabled' => EnsureBrandVerifiedEmailEnabled::class,
        ]);

        // ADR-080: `ThrottleRequests` sits in the framework's default
        // middleware-priority list, so without this a route's
        // `['membership.enabled', 'throttle:*']` array can still run the
        // limiter first — a disabled brand's requests would then burn a
        // rate-limit bucket before the 403. Pin the gate ahead of it.
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: EnsureBrandMembershipEnabled::class,
        );
        // The gate judges the brand the request came from, so the brand
        // resolver must run first. Pinning the gate above put it ahead of
        // ResolveStorefrontBrand, which judged an affiliate's domain by the
        // platform brand (found by ADR-127 PR E's scenario).
        // ADR-141: the OTP routes' gate sits ahead of the membership gate (so
        // ahead of the throttle too), and the brand resolver ahead of both.
        // Re-pinning a class moves it, so the resolver is pinned last, once.
        $middleware->prependToPriorityList(
            before: EnsureBrandMembershipEnabled::class,
            prepend: EnsureBrandVerifiedEmailEnabled::class,
        );
        $middleware->prependToPriorityList(
            before: EnsureBrandVerifiedEmailEnabled::class,
            prepend: ResolveStorefrontBrand::class,
        );
        // Same trap for the Reseller API (ADR-074 2026-10-13 addendum): its
        // limiters key on the Reseller that EnsureResellerApiKey resolves,
        // so auth must run before the throttle.
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: EnsureResellerApiKey::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // ADR-156 decision 2: a Reseller API rejection is a planned 4xx
        // answer, never a server error, so it is not reported (an ERROR with
        // a stack trace per keyless scanner hit). A known reseller's
        // rejection is still logged once, by ResellerApiRejectionLog below.
        $exceptions->dontReport(ResellerApiException::class);

        // ADR-084 PR-1 decision 3 — the Reseller API's uniform 4xx
        // envelope: `{ error: <STABLE_CODE>, message, details? }`. Our own
        // `ResellerApiException` renders everywhere; the framework
        // exceptions it can't throw itself (validation, throttle, a bad
        // route/method) are mapped only on the `api/reseller/*` path so no
        // other API surface changes shape.
        // Every rejection is logged here for a known reseller (PRD §16 item 73).
        $exceptions->render(function (Throwable $e, Request $request) {
            $rejection = match (true) {
                $e instanceof ResellerApiException => $e,
                ! $request->is('api/reseller/*') => null,
                $e instanceof ValidationException => ResellerApiException::validationFailed($e->errors()),
                $e instanceof ThrottleRequestsException => ResellerApiException::rateLimited(),
                $e instanceof MethodNotAllowedHttpException => ResellerApiException::methodNotAllowed(),
                $e instanceof NotFoundHttpException => ResellerApiException::notFound(),
                default => null,
            };

            if ($rejection === null) {
                return null;
            }

            ResellerApiRejectionLog::record($request, $rejection);
            $response = $rejection->toResponse();

            return $e instanceof ThrottleRequestsException ? $response->withHeaders($e->getHeaders()) : $response;
        });
    })->create();
