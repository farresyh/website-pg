<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Controllers\ClientErrorController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Payments\PaymentHandoffController;
use App\Http\Controllers\ResellerApi\BalanceController as ResellerApiBalanceController;
use App\Http\Controllers\ResellerApi\CatalogController as ResellerApiCatalogController;
use App\Http\Controllers\ResellerApi\OrderController as ResellerApiOrderController;
use App\Http\Controllers\SellerRelay\SellerRelayController;
use App\Http\Controllers\Webhooks\DigiflazzWebhookController;
use App\Http\Controllers\Webhooks\GamevionWebhookController;
use App\Http\Controllers\Webhooks\OpenWaWebhookController;
use App\Http\Controllers\Webhooks\PaymentWebhookController;
use App\Http\Middleware\EnsureResellerApiKey;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Support\Facades\Route;

// ADR-019: the only mutating auth-adjacent route with no throttle,
// unlike /checkout and /validate-player. Tighter than either
// (5/minute/IP, not 10) — this is a brute-force/credential-stuffing
// target, not a genuine-retry-tolerant customer action.
//
// Explicit `login` prefix — found live, 2026-08-27: ThrottleRequests'
// default key is sha1($route->getDomain().'|'.$request->ip()), which
// never includes the route path/URI at all. Every throttle:N,1 route
// with no prefix of its own shares that exact same bucket per
// IP, regardless of each route's own configured maxAttempts — a guest
// hitting /checkout, /client-errors, /validate-player etc. from the
// same IP silently eats into /login's 5/minute budget (and vice
// versa). Surfaced by the storefront-checkout E2E spec's own admin
// API login getting a genuine 429 after only 1 real login attempt,
// once the earlier playwright webServer-boot bug (see
// e2e/scripts/boot-backend.sh) stopped masking it. Every throttle:
// route in the API route files gets its own prefix for the same reason,
// not just this one.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,login');
// ADR-121: the admin app's cookie-session plumbing. The code step has its
// own bucket; wrong codes also count toward AccountLoginThrottle.
Route::get('/csrf-token', [AuthController::class, 'csrfToken'])->middleware('throttle:30,1,csrf-token');
Route::post('/login/mfa', [AuthController::class, 'loginMfa'])->middleware('throttle:5,1,login-mfa');

// ADR-014: unauthenticated infra probe, DB + queue connection only —
// no order/customer data ever touches this endpoint.
Route::get('/health', [HealthController::class, 'check']);
// PRD §16 item 95 — both OpenWA sessions `ready`, for a second UptimeRobot
// monitor. Throttled: each hit makes two calls to the gateway.
Route::get('/health/whatsapp', [HealthController::class, 'whatsapp'])->middleware('throttle:30,1,health-whatsapp');

// ADR-044 decision 8 — public (both admin's Bearer-token and
// storefront's guest context report here), throttled log sink for a
// zod response-schema mismatch. Not a general error-monitoring
// endpoint — see ClientErrorController's own doc comment.
Route::post('/client-errors', [ClientErrorController::class, 'store'])->middleware('throttle:30,1,client-errors');

// First match wins across these files too: a literal path must be registered before
// a `{parameter}` one that would also match it, so keep such a pair in one file.
require __DIR__.'/api/storefront.php';
require __DIR__.'/api/partners.php';
// ADR-148 (PekanClip): the clipper endpoints live in their own file.
Route::prefix('clipper')->group(base_path('routes/clipper.php'));

// ADR-121: `admin.session` caps a cookie login at 7 days. Admin bearer
// tokens are refused in AppServiceProvider, so this group is session-only
// for admins. `mfa.stepup` marks the dangerous actions
// (AdminMfaStepUpTest::test_exactly_these_routes_require_step_up pins the set).
Route::middleware(['auth:sanctum', 'admin.session'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/mfa/step-up', [MfaController::class, 'stepUp'])->middleware('throttle:5,1,mfa-step-up');
    Route::post('/mfa/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes'])->middleware('mfa.stepup');

    require __DIR__.'/api/admin/orders.php';
    require __DIR__.'/api/admin/reports.php';
    require __DIR__.'/api/admin/customers.php';
    require __DIR__.'/api/admin/accounting.php';
    require __DIR__.'/api/admin/partners.php';
    require __DIR__.'/api/admin/catalog.php';
    require __DIR__.'/api/admin/settings.php';
    require __DIR__.'/api/admin/middleware.php';
});

// Not behind auth:sanctum — a gateway isn't an admin user. Signature
// verification inside the controller is the auth mechanism (PAY-1).
// Rate-limited distinct from the general `api` group (which has no throttle
// enabled at all, per bootstrap/app.php) — bounds the cost of an unsigned
// flood before signature verification runs, without risking a real gateway
// retry burst getting throttled. Found absent, fresh audit, 2026-08-14.
// 600/min per gateway and IP (ADR-048 addendum, 2026-09-29, audit K-5).
// ADR-022 multi-gateway review, decision 10: one route for every declared
// gateway (`/webhooks/chip`, `/webhooks/hitpay`), so no URL changed.
Route::post('/webhooks/{gateway}', [PaymentWebhookController::class, 'handle'])
    ->whereIn('gateway', app(PaymentGatewayFactory::class)->keys())
    ->middleware('throttle:payment-webhook')
    ->name('webhooks.payment');

// ADR-022 2026-12-11 Curlec addendum, decisions 8 and 9: where checkout sends
// the customer to pay, and where the gateway sends them back (Curlec POSTs;
// on the API routes so no CSRF check answers 419). The token is the only key.
Route::get('/payments/handoff/{token}', [PaymentHandoffController::class, 'go'])
    ->where('token', '[A-Za-z0-9]{43}')
    ->middleware('throttle:60,1')
    ->name('payments.handoff');
Route::match(['get', 'post'], '/payments/return/{token}', [PaymentHandoffController::class, 'back'])
    ->where('token', '[A-Za-z0-9]{43}')
    ->middleware('throttle:60,1')
    ->name('payments.return');

// ADR-069 — Digiflazz async-delivery finalization (the ADR-032
// decision 4 half, deferred through ADR-032's own build and ADR-067).
// Not behind auth:sanctum: the X-Hub-Signature HMAC check IS the auth,
// with a config-driven IP allowlist as a second gate. Same throttle
// rationale as the CHIP route above. The reconcile poll
// (ReconcilePendingDeliveriesCommand::checkStalePending) remains the
// backstop for any missed callback.
Route::post('/webhooks/digiflazz', [DigiflazzWebhookController::class, 'handle'])
    ->middleware('throttle:600,1,webhook-digiflazz')
    ->name('webhooks.digiflazz');

// ADR-146 2026-12-10 addendum — the seller optimizer's Chrome extension.
// Not behind auth:sanctum: the device's bearer token (hashed in
// digiflazz_relay_devices) is the auth. During a run it polls about once a
// panel call (~75 a minute).
Route::post('/seller-relay/poll', [SellerRelayController::class, 'poll'])
    ->middleware('throttle:300,1,seller-relay')
    ->name('seller-relay.poll');

// ADR-137 decision 9 — Gamevion's `order.updated` webhook. Not behind
// auth:sanctum: the X-Gamevion-Signature HMAC (with a 5-minute timestamp
// window) IS the auth. The reconcile poll stays the backstop.
Route::post('/webhooks/gamevion', [GamevionWebhookController::class, 'handle'])
    ->middleware('throttle:600,1,webhook-gamevion')
    ->name('webhooks.gamevion');

// ADR-075 / PR-F build addendum — the Reseller Bot channel's inbound
// half (self-hosted OpenWA). Not behind auth:sanctum: the
// X-Webhook-Signature HMAC check IS the auth, additionally hard-
// restricted to 127.0.0.1 at the nginx layer (decision 4 — OpenWA is
// co-located on the same droplet, a strictly stronger posture than
// Digiflazz's soft/log-only IP check). Same throttle rationale as the
// webhook routes above.
Route::post('/webhooks/openwa', [OpenWaWebhookController::class, 'handle'])
    ->middleware('throttle:600,1,webhook-openwa')
    ->name('webhooks.openwa');

// ADR-074 — Reseller API channel. Not behind auth:sanctum:
// EnsureResellerApiKey (a bearer `reseller_api_keys` credential) is its
// own, deliberately separate auth boundary (decision 1) — never the
// portal-login `reseller` Sanctum guard. Rate-limited per Reseller
// account in two buckets, orders and reads (decision 4 + its 2026-10-13
// addendum; limiters in RateLimitServiceProvider).
Route::prefix('reseller/v1')->middleware(EnsureResellerApiKey::class)->group(function () {
    Route::middleware('throttle:reseller-api-reads')->group(function () {
        Route::get('/catalog', [ResellerApiCatalogController::class, 'index']);
        Route::get('/balance', [ResellerApiBalanceController::class, 'show']);
        Route::get('/orders', [ResellerApiOrderController::class, 'index']);
        Route::get('/orders/{orderNumber}', [ResellerApiOrderController::class, 'show']);
    });
    Route::post('/orders', [ResellerApiOrderController::class, 'store'])->middleware('throttle:reseller-api-orders');
});
