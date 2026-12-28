<?php

use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\HeroSlideController;
use App\Http\Controllers\JokiCatalogController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MembershipOtpController;
use App\Http\Controllers\NightMarketController;
use App\Http\Controllers\PartnershipController;
use App\Http\Controllers\PaymentMethodCatalogController;
use App\Http\Controllers\PlayerCheckController;
use App\Http\Controllers\PlayerValidationController;
use App\Http\Controllers\PromoCodeClickController;
use App\Http\Controllers\PublicResellerPriceListController;
use App\Http\Controllers\RecentPurchasesController;
use App\Http\Controllers\ReviewCatalogController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\TrackOrderController;
use App\Http\Controllers\VoucherPreviewController;
use Illuminate\Support\Facades\Route;

/*
| The public storefront: checkout, tracking, reviews, membership and the catalog. Included from routes/api.php.
*/

// Guest checkout (ADR-011) — no Customer auth exists, deliberately not
// behind auth:sanctum. Money fields are still never client-trusted
// (ORD-9): CheckoutController resolves everything from stored
// Game/Package config, never from this request's own body.
// ADR-014: throttle:10,1 — 10/minute/IP, loose enough for a genuine
// customer retrying a failed attempt, tight enough to blunt a flood.
// ADR-014 addendum (2026-09-29): now the named `checkout` limiter —
// 10/min per IP+email, 60/min per IP (mobile CGNAT), RateLimitServiceProvider.
//
// ADR-060 PR-4c: `storefront.brand` resolves the `X-Storefront-Host`
// brand so checkout prices against THAT brand's wholesale tier +
// markup and attributes the order (hence the ledger profit split) to
// it. No header / a `primary_hosts` header → `Affiliate::primary()`,
// byte-identical to before. An unknown/suspended host 404s here too.
Route::post('/checkout', [CheckoutController::class, 'store'])->middleware(['throttle:checkout', 'storefront.brand']);

// ADR-024 decision #1's "Apply" button — read-only preview, never
// locks or spends a voucher's remaining balance (VoucherService::
// redeem() only ever runs inside the real /checkout call above). Same
// throttle as checkout: a bearer-code-guessing probe is exactly the
// abuse this rate limit exists to blunt, and the ownership-lock check
// inside VoucherService::preview() already keeps a wrong guess from
// revealing anything either way. 10 → 30/min/IP (ADR-014 addendum,
// 2026-09-29): mobile CGNAT puts many customers on one IP during a promo.
// ADR-060 PR-4c: `storefront.brand` — the discount preview prices the
// package against the `Host`-resolved brand, same as the real checkout.
Route::post('/vouchers/preview', [VoucherPreviewController::class, 'store'])->middleware(['throttle:30,1,voucher-preview', 'storefront.brand']);

// Bug fix, 2026-08-30: read-only Package Price/Transaction Fee/Voucher
// Discount/Total breakdown, fetched by the storefront's Order Summary
// sidebar and Review Modal on every package/channel/voucher change —
// see CheckoutController::previewTotal()'s own doc comment. Looser
// than checkout's per-customer 10/min: this is normal browsing
// telemetry (no gateway call, no guessable secret, unlike a voucher
// code), debounced client-side, but still worth a limit since it's a
// public unauthenticated endpoint doing real DB work.
// ADR-060 PR-4c: `storefront.brand` — the summary total must match what
// the real checkout charges for this brand (anti-divergence).
Route::post('/checkout/preview-totals', [CheckoutController::class, 'previewTotal'])->middleware(['throttle:30,1,checkout-preview-totals', 'storefront.brand']);

// ADR-118 V16: a `?promo=CODE` visit, sent once per browser tab. Its own
// throttle prefix (see the note in routes/api.php on shared throttle keys).
Route::post('/promo-clicks', [PromoCodeClickController::class, 'store'])->middleware(['throttle:60,1,promo-click', 'storefront.brand']);

// ADR-126 decision 12: the `/joki` page — the rank model, routes and
// public settings, and a live quote from the same JokiPricingService the
// checkout uses. 403 unless this brand sells joki (`brand.joki`). The
// quote's limit matches the review total's: the page re-quotes as ranks
// change. Joki itself is bought through `/checkout` with a `joki` block.
Route::middleware('storefront.brand')->prefix('joki')->group(function () {
    Route::get('/catalog', [JokiCatalogController::class, 'show'])->middleware('brand.joki');
    Route::post('/quote', [JokiCatalogController::class, 'quote'])->middleware(['brand.joki', 'throttle:30,1,joki-quote']);
});

// Public "Validate Player ID" lookup (ADR-011, same no-auth reasoning
// as checkout above) — backend half of the Player-ID Validation
// follow-up, docs/prd.md §14. Same throttle as checkout: this hits
// unofficial third-party provider APIs (ADR-005 addendum), tighter
// abuse-blunting matters more here than for a normal read endpoint.
// 10 → 30/min/IP (ADR-014 addendum, 2026-09-29) for mobile CGNAT; K-2's
// 8s chain deadline already bounds each call's cost.
Route::post('/games/{game}/validate-player', [PlayerValidationController::class, 'store'])->middleware('throttle:30,1,validate-player');

// ADR-123: the public Game ID Checker. Its own endpoint and limiter
// (5/min + 30/hour per IP), then Turnstile, a result cache, a cooldown
// and an hourly budget in PublicPlayerCheckService, so it can't spend
// the provider checkout depends on. Family listing lives in `catalog/`.
Route::post('/player-check/{slug}', [PlayerCheckController::class, 'check'])->middleware(['throttle:player-check', 'storefront.brand']);

// Public "Track Order" lookup (ADR-011) — order_number (12 random
// base-36 chars, ~4.7e18 space — see OrderNumberService; no longer a
// ULID) is high-entropy enough to be treated as proof of ownership on its own,
// same trust model as a courier tracking number. Read-only, but still
// throttled — a bit looser than checkout/validate since it's not
// hitting a third-party API, just blunting scraping/enumeration.
// `storefront.brand` (ADR-060) scopes the lookup to the brand whose
// storefront the request came in on — an order number is only valid on
// the storefront it was placed on (see Order::scopeForStorefrontBrand).
Route::get('/track-order/{orderNumber}', [TrackOrderController::class, 'show'])->middleware(['throttle:20,1,track-order', 'storefront.brand']);
Route::post('/track-order/{orderNumber}/check-payment', [TrackOrderController::class, 'checkPayment'])->middleware(['throttle:10,1,check-payment', 'storefront.brand']);
// ADR-022 2026-12-14 second addendum, decision 7: our own QR's image, while it can be paid.
Route::get('/track-order/{orderNumber}/qr.svg', [TrackOrderController::class, 'qr'])->middleware(['throttle:20,1,track-order-qr', 'storefront.brand']);

// ADR-053 (REV-1..5) — public guest review submission, same
// order_number-as-proof-of-ownership trust model as track-order above.
// reviews.order_id's own unique index is the real one-per-order
// guarantee; this throttle only blunts a flood, same convention as
// checkout/validate-player.
Route::post('/orders/{orderNumber}/review', [ReviewController::class, 'store'])->middleware(['throttle:10,1,review', 'storefront.brand']);

// ADR-027's 2026-08-29 addendum, decisions 23/26/27 — membership
// identity verification (email + OTP, no login/account). `send` uses
// the named `otp-request` limiter (registered in RateLimitServiceProvider,
// 3/hour keyed by email — not IP, unlike every other throttle: route
// in this file, since the abuse case is flooding one target inbox).
// `verify` gets a plain IP throttle same shape as checkout/validate
// -player; OtpService's own 5-attempt lockout is the real brute-force
// defense for a submitted code.
// ADR-060 (2026-09-06 addendum): every membership route resolves the
// storefront brand — the session-token brand check (MembershipController)
// compares against the resolved brand, not always the primary.
// ADR-080 decision 1/2: the sales & write surface (OTP send/verify,
// subscribe-options, subscribe) is gated by `membership.enabled` —
// listed BEFORE `throttle:*` so a disabled brand fails fast without
// consuming a rate-limit bucket. `plans` (returns []) and `me` (a
// member's read-only self-view) are deliberately left un-gated.
Route::middleware('storefront.brand')->group(function () {
    // ADR-141 decision 2: OTP is the neutral verified-email seam — open
    // on a brand with Membership OR Night Market.
    Route::post('/membership/otp/send', [MembershipOtpController::class, 'send'])
        ->middleware(['verified-email.enabled', 'throttle:otp-request']);
    Route::post('/membership/otp/verify', [MembershipOtpController::class, 'verify'])
        ->middleware(['verified-email.enabled', 'throttle:10,1,membership-verify']);
    // ADR-055 decision 3: the upsell card's tier data — public (no session
    // token), returns [] when the kill switch is off. Deliberately separate
    // from the admin-only membership-plans prefix (same controller family,
    // different gate — this route is on the public MembershipController).
    Route::get('/membership/plans', [MembershipController::class, 'plans']);
    Route::get('/membership/offer', [MembershipController::class, 'offer'])
        ->middleware('membership.enabled');

    // Decisions 13/24/25 — the /membership dashboard's data. Auth is the
    // session token (Authorization: Bearer), not auth:sanctum — resolved
    // inside the controller itself, same reasoning as the OTP routes above.
    // ADR-080 decision 1: intentionally NOT behind `membership.enabled` —
    // an existing member keeps read-only visibility of their own
    // membership state + order history even when the brand's Membership
    // toggle (or the global kill switch) is off.
    Route::get('/membership/me', [MembershipController::class, 'me']);
    // ADR-022 multi-gateway review addendum, decision 8: the member's return from the wallet asks the gateway once.
    Route::get('/membership/checkout-status', [MembershipController::class, 'checkoutStatus'])->middleware('throttle:30,1,membership-checkout-status');

    // ADR-068 — self-serve subscription payment. Both session-token gated
    // inside the controller. `subscribe` carries the `membership-subscribe`
    // limiter (registered in RateLimitServiceProvider — keyed on the bearer
    // token, one bucket per member session, so a shared NAT can't starve
    // other members).
    Route::get('/membership/subscribe-options', [MembershipController::class, 'subscribeOptions'])
        ->middleware('membership.enabled');
    Route::post('/membership/subscribe', [MembershipController::class, 'subscribe'])
        ->middleware(['membership.enabled', 'throttle:membership-subscribe']);

    // ADR-141 decisions 25 and 28: the Night Market cards (session-token
    // auth and the brand gate inside the controller).
    Route::get('/night-market/cards', [NightMarketController::class, 'show'])->middleware('throttle:60,1,night-market');
    Route::post('/night-market/cards', [NightMarketController::class, 'deal'])->middleware('throttle:10,1,night-market-deal');
    Route::post('/night-market/cards/reroll', [NightMarketController::class, 'reroll'])->middleware('throttle:10,1,night-market-deal');
    // Decision 26: "Email me when Night Market opens" (the WhatsApp opt-in is a message to the CS number).
    Route::get('/night-market/alerts', [NightMarketController::class, 'alerts'])->middleware('throttle:30,1,night-market-alerts');
    Route::put('/night-market/alerts', [NightMarketController::class, 'updateAlerts'])->middleware('throttle:10,1,night-market-alerts-update');
});

// Public game/package catalog (ADR-011) — the storefront's real data
// source, replacing storefront/src/lib/placeholder-data.ts (docs/prd.md
// §14/§15 NEXT SESSION pointer). A distinct `catalog/` prefix, not
// `/games`: that path is already GameController's admin-only,
// numeric-{id}-bound resource — same method+path can't serve two
// different auth rules, and public lookup is by slug, not id. No
// throttle: unlike checkout/validate-player this hits no third-party
// API and isn't money-moving, just a normal public read listing.
//
// ADR-060 (2026-09-06 addendum) — `storefront.brand` resolves the brand
// from `X-Storefront-Host`: branding / SEO (PR-2) and, since PR-4c, the
// per-brand `selling_price_sen` / `price_from_sen` in the catalog
// listings (priced against the brand's wholesale tier + markup, cached
// per brand). Inert without the header (falls back to Affiliate::primary());
// a header for an unknown/inactive host 404s before the controller
// (decision 2).
Route::prefix('catalog')->middleware('storefront.brand')->group(function () {
    Route::get('/games', [CatalogController::class, 'index']);
    Route::get('/games/{slug}', [CatalogController::class, 'show']);
    Route::get('/games/{slug}/packages', [CatalogController::class, 'packages']);
    Route::get('/games/{slug}/reviews', [ReviewCatalogController::class, 'gameReviews']);

    // ADR-123 decision 2: Game ID Checker families on this brand.
    Route::get('/player-check/families', [PlayerCheckController::class, 'families']);
    Route::get('/player-check/families/{slug}', [PlayerCheckController::class, 'family']);

    // Hero Banner (docs/prd.md §14/§15 backlog) — no secret-field
    // concern here (no cost/margin data on this model), grouped under
    // the same public "storefront content" prefix as games/packages.
    Route::get('/hero-slides', [HeroSlideController::class, 'index']);

    // ADR-022's newest addendum, decision 5 — gateway-agnostic active
    // channel listing, replacing the storefront's hardcoded
    // PLACEHOLDER_PAYMENT_CHANNELS.
    Route::get('/payment-methods', [PaymentMethodCatalogController::class, 'index']);

    // ADR-091 — public Reseller Price List page. Content is
    // platform-wide (reseller_tiers isn't an affiliate concept); the
    // brand resolution here only gates the primary brand, never re-prices.
    Route::get('/reseller-price-list', [PublicResellerPriceListController::class, 'index']);

    // ADR-133 2026-12-28 addendum: the public partnership page (what a reseller gets, how to join).
    Route::get('/partnership', [PartnershipController::class, 'index']);

    // Public approved reviews for storefront homepage
    Route::get('/reviews', [ReviewCatalogController::class, 'index']);

    // ADR-141 decision 34: the home page's recent-purchases ticker (game, package, time only).
    Route::get('/recent-purchases', [RecentPurchasesController::class, 'index']);

    // ADR-028 + its 2026-08-22 addendum — branding/footer/legal
    // content, replacing SiteFooter.tsx's hardcoded FOOTER_COLUMNS/
    // SOCIAL_LINKS and the three previously-nonexistent legal pages.
    Route::get('/branding', [BrandingController::class, 'show']);
    Route::get('/legal/{page}', [BrandingController::class, 'legal']);

    // ADR-029 — public SEO data: settings/templates/pixel IDs for
    // generateMetadata(), redirects for middleware.ts's in-memory
    // cache, crawler rules for app/robots.ts. `/seo/scripts` (addendum 2
    // decision 13) removed by ADR-101 decision 9 — see SeoController.
    Route::get('/seo/settings', [SeoController::class, 'settings']);
    Route::get('/seo/redirects', [SeoController::class, 'redirects']);
    Route::post('/seo/redirects/record-hit', [SeoController::class, 'recordRedirectHit'])->middleware('throttle:60,1,redirect-hit');
    Route::get('/seo/robots', [SeoController::class, 'robots']);
    Route::get('/seo/indexnow-key', [SeoController::class, 'indexNowKey']); // ADR-140 2026-12-17 addendum (2), decision 8
    Route::get('/seo/faqs', [SeoController::class, 'faqs']); // ADR-120 decision 13

    // ADR-060 PR-5 — the storefront `proxy.ts` hits this once per Host to
    // decide whether to serve the brand or the hard "store unavailable"
    // page. `storefront.brand` returns 200 for a primary / known-active
    // host and a coded 404 for an unknown / suspended one.
    // ADR-140 2026-12-17 addendum (2), decision 3: it also lists what the
    // brand serves in the region, for the proxy's real 404.
    Route::get('/storefront-status', [CatalogController::class, 'storefrontStatus']);
});
