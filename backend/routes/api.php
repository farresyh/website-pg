<?php

use App\Http\Controllers\Admin\AccountingEvidenceController;
use App\Http\Controllers\Admin\AccountingOverviewController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AffiliateController;
use App\Http\Controllers\Admin\AffiliateImpersonationController;
use App\Http\Controllers\Admin\AffiliateMembershipTierController;
use App\Http\Controllers\Admin\BlacklistController;
use App\Http\Controllers\Admin\BudgetEnvelopeController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\ChartOfAccountsController;
use App\Http\Controllers\Admin\ClipReviewController;
use App\Http\Controllers\Admin\ClipTermsController;
use App\Http\Controllers\Admin\CrawlerRuleController;
use App\Http\Controllers\Admin\CsEvalController;
use App\Http\Controllers\Admin\CsKnowledgeController;
use App\Http\Controllers\Admin\CsShadowController;
use App\Http\Controllers\Admin\CustomerAnalyticsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FaqController;
use App\Http\Controllers\Admin\GalleryImageController;
use App\Http\Controllers\Admin\GameContentController;
use App\Http\Controllers\Admin\GameSeoController;
use App\Http\Controllers\Admin\GatewayPayoutController;
use App\Http\Controllers\Admin\HeroSlideController as AdminHeroSlideController;
use App\Http\Controllers\Admin\JokiAdminController;
use App\Http\Controllers\Admin\JokiAssignmentController;
use App\Http\Controllers\Admin\ManualQueueController;
use App\Http\Controllers\Admin\McpSettingsController;
use App\Http\Controllers\Admin\MembershipController as AdminMembershipController;
use App\Http\Controllers\Admin\MembershipPlanController;
use App\Http\Controllers\Admin\MonthCloseController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\OrderCredentialController;
use App\Http\Controllers\Admin\PartnerApplicationController;
use App\Http\Controllers\Admin\PartnerSupplierController;
use App\Http\Controllers\Admin\PaymentSettlementController;
use App\Http\Controllers\Admin\PekanClipController;
use App\Http\Controllers\Admin\RebateController;
use App\Http\Controllers\Admin\RedirectController;
use App\Http\Controllers\Admin\ReportAssistantController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ResellerApiKeyController;
use App\Http\Controllers\Admin\ResellerController;
use App\Http\Controllers\Admin\ResellerTierController;
use App\Http\Controllers\Admin\ResellerWalletController;
use App\Http\Controllers\Admin\ResellerWebhookController;
use App\Http\Controllers\Admin\ResellerWhatsAppGroupController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Admin\SeoController as AdminSeoController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SupplierBalanceReadingController;
use App\Http\Controllers\Admin\SupplierTransferController;
use App\Http\Controllers\Admin\TransactionRegisterController;
use App\Http\Controllers\Admin\VoucherController;
use App\Http\Controllers\Admin\WhatsAppPendingLinkController;
use App\Http\Controllers\Admin\WithdrawalController;
use App\Http\Controllers\Affiliate\AffiliateAuthController;
use App\Http\Controllers\Affiliate\DashboardController as AffiliateDashboardController;
use App\Http\Controllers\Affiliate\DomainController as AffiliateDomainController;
use App\Http\Controllers\Affiliate\EarningsController as AffiliateEarningsController;
use App\Http\Controllers\Affiliate\ImpersonationController as AffiliateImpersonationEndController;
use App\Http\Controllers\Affiliate\OnboardingController as AffiliateOnboardingController;
use App\Http\Controllers\Affiliate\OrderController as AffiliateOrderController;
use App\Http\Controllers\Affiliate\ProfileController as AffiliateProfileController;
use App\Http\Controllers\Affiliate\ReportController as AffiliateReportController;
use App\Http\Controllers\Affiliate\StatementController as AffiliateStatementController;
use App\Http\Controllers\Affiliate\Storefront\BrandingController as AffiliateStorefrontBrandingController;
use App\Http\Controllers\Affiliate\Storefront\HeroSlideController as AffiliateStorefrontHeroSlideController;
use App\Http\Controllers\Affiliate\Storefront\PricingController as AffiliateStorefrontPricingController;
use App\Http\Controllers\Affiliate\Storefront\SeoController as AffiliateStorefrontSeoController;
use App\Http\Controllers\Affiliate\Storefront\StorefrontGameController as AffiliateStorefrontGameController;
use App\Http\Controllers\Affiliate\SubscriptionController as AffiliateSubscriptionController;
use App\Http\Controllers\Affiliate\WithdrawalController as AffiliateWithdrawalController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ClientErrorController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HeroSlideController;
use App\Http\Controllers\JokiCatalogController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\MembershipOtpController;
use App\Http\Controllers\Middleware\BackupController;
use App\Http\Controllers\Middleware\CurrencyRateController;
use App\Http\Controllers\Middleware\DeveloperToolController;
use App\Http\Controllers\Middleware\DismissedPackageController;
use App\Http\Controllers\Middleware\OffAtSupplierController;
use App\Http\Controllers\Middleware\OpsAccessController;
use App\Http\Controllers\Middleware\PaymentGatewayController;
use App\Http\Controllers\Middleware\PaymentMethodController;
use App\Http\Controllers\Middleware\PendingPriceChangeController;
use App\Http\Controllers\Middleware\PlayerRegionMappingController;
use App\Http\Controllers\Middleware\PlayerValidatorProfileController;
use App\Http\Controllers\Middleware\PriceSyncController;
use App\Http\Controllers\Middleware\RegionController;
use App\Http\Controllers\Middleware\RequestLogController;
use App\Http\Controllers\Middleware\SandboxOrderController;
use App\Http\Controllers\Middleware\SellerOptimizerController;
use App\Http\Controllers\Middleware\SupplierController;
use App\Http\Controllers\Middleware\SupplierProductController;
use App\Http\Controllers\Middleware\TrackingCredentialController;
use App\Http\Controllers\Middleware\WhatsAppOutboxController;
use App\Http\Controllers\NightMarketController;
use App\Http\Controllers\Onboarding\PartnerApplicationController as OnboardingApplicationController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PaymentMethodCatalogController;
use App\Http\Controllers\Payments\PaymentHandoffController;
use App\Http\Controllers\PlayerCheckController;
use App\Http\Controllers\PlayerValidationController;
use App\Http\Controllers\PromoCodeClickController;
use App\Http\Controllers\PublicResellerPriceListController;
use App\Http\Controllers\RecentPurchasesController;
use App\Http\Controllers\ResellerApi\BalanceController as ResellerApiBalanceController;
use App\Http\Controllers\ResellerApi\CatalogController as ResellerApiCatalogController;
use App\Http\Controllers\ResellerApi\OrderController as ResellerApiOrderController;
use App\Http\Controllers\ResellerPortal\ApiKeyController as ResellerPortalApiKeyController;
use App\Http\Controllers\ResellerPortal\BotStatusController as ResellerPortalBotStatusController;
use App\Http\Controllers\ResellerPortal\OnboardingController as ResellerPortalOnboardingController;
use App\Http\Controllers\ResellerPortal\OrderController as ResellerPortalOrderController;
use App\Http\Controllers\ResellerPortal\ProfileController as ResellerPortalProfileController;
use App\Http\Controllers\ResellerPortal\RebateController as ResellerPortalRebateController;
use App\Http\Controllers\ResellerPortal\WalletController as ResellerPortalWalletController;
use App\Http\Controllers\ResellerPortal\WalletReceiptController as ResellerPortalWalletReceiptController;
use App\Http\Controllers\ResellerPortal\WebhookController as ResellerPortalWebhookController;
use App\Http\Controllers\ReviewCatalogController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SellerRelay\SellerRelayController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\TrackOrderController;
use App\Http\Controllers\VoucherPreviewController;
use App\Http\Controllers\Webhooks\DigiflazzWebhookController;
use App\Http\Controllers\Webhooks\GamevionWebhookController;
use App\Http\Controllers\Webhooks\OpenWaWebhookController;
use App\Http\Controllers\Webhooks\PaymentWebhookController;
use App\Http\Middleware\EnsureResellerApiKey;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Region\Region;
use Illuminate\Support\Facades\Route;

// ADR-019: the only mutating auth-adjacent route with no throttle,
// unlike /checkout and /validate-player below. Tighter than either
// (5/minute/IP, not 10) — this is a brute-force/credential-stuffing
// target, not a genuine-retry-tolerant customer action.
//
// Explicit `login` prefix — found live, 2026-08-27: ThrottleRequests'
// default key is sha1($route->getDomain().'|'.$request->ip()), which
// never includes the route path/URI at all. Every throttle:N,1 route
// below with no prefix of its own shares that exact same bucket per
// IP, regardless of each route's own configured maxAttempts — a guest
// hitting /checkout, /client-errors, /validate-player etc. from the
// same IP silently eats into /login's 5/minute budget (and vice
// versa). Surfaced by the storefront-checkout E2E spec's own admin
// API login getting a genuine 429 after only 1 real login attempt,
// once the earlier playwright webServer-boot bug (see
// e2e/scripts/boot-backend.sh) stopped masking it. Every throttle:
// route in this file now gets its own prefix for the same reason,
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

// Guest checkout (ADR-011) — no Customer auth exists, deliberately not
// behind auth:sanctum. Money fields are still never client-trusted
// (ORD-9): CheckoutController resolves everything from stored
// Game/Package config, never from this request's own body.
// ADR-014: throttle:10,1 — 10/minute/IP, loose enough for a genuine
// customer retrying a failed attempt, tight enough to blunt a flood.
// ADR-014 addendum (2026-09-29): now the named `checkout` limiter —
// 10/min per IP+email, 60/min per IP (mobile CGNAT), AppServiceProvider.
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
// throttle prefix (see the note above on shared throttle keys).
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

// ADR-133 decisions 3–8: the public reseller application. No login. Stage 1 has its own tight
// limiter plus Turnstile and the admin's open switch; stage 2 is reached only through the single-use
// token emailed to the verified address.
Route::prefix('onboarding')->middleware('throttle:onboarding')->group(function () {
    Route::get('/status', [OnboardingApplicationController::class, 'status']);
    Route::post('/applications', [OnboardingApplicationController::class, 'store'])->middleware('throttle:onboarding-apply');
    Route::post('/verify-email', [OnboardingApplicationController::class, 'verify']);
    Route::get('/stage-two/{token}', [OnboardingApplicationController::class, 'show']);
    Route::put('/stage-two/{token}', [OnboardingApplicationController::class, 'update']);
    Route::post('/stage-two/{token}/documents', [OnboardingApplicationController::class, 'upload']);
    Route::delete('/stage-two/{token}/documents/{document}', [OnboardingApplicationController::class, 'destroyDocument'])->whereNumber('document');
    // ADR-133 2026-12-23 addendum: the self-serve Pay (first top-up at the tier's fixed amount).
    Route::put('/stage-two/{token}/password', [OnboardingApplicationController::class, 'setPassword'])->middleware('throttle:6,1,onboarding-password');
    Route::post('/stage-two/{token}/pay', [OnboardingApplicationController::class, 'pay'])->middleware('throttle:10,1,onboarding-pay');
});

// ADR-133 decision 8: a KYC file, through the 5-minute signed link the admin mints below.
Route::get('/partner-documents/{document}/file', [PartnerApplicationController::class, 'file'])
    ->middleware(['signed', 'throttle:30,1,partner-document-file'])
    ->name('partner-documents.file');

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
// the named `otp-request` limiter (registered in AppServiceProvider,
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
    // limiter (registered in AppServiceProvider — keyed on the bearer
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
    // brand resolution here only gates is_owned, never re-prices.
    Route::get('/reseller-price-list', [PublicResellerPriceListController::class, 'index']);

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

// ADR-058 (58a) — affiliate portal auth, on the separate `affiliate`
// Sanctum guard (config/auth.php). Own throttle buckets from day one:
// per the lesson above every throttle:N route needs its own prefix or
// it silently shares one per-IP bucket with every other prefixless one.
// ADR-148 (PekanClip): the clipper endpoints live in their own file.
Route::prefix('clipper')->group(base_path('routes/clipper.php'));

Route::prefix('affiliate')->group(function () {
    Route::post('/login', [AffiliateAuthController::class, 'login'])->middleware('throttle:5,1,affiliate-login');
    Route::post('/set-password', [AffiliateAuthController::class, 'setPassword'])->middleware('throttle:6,1,affiliate-set-password');
    // ADR-058 2026-11-12 addendum: per IP here; the broker adds 60 seconds per user.
    Route::post('/forgot-password', [AffiliateAuthController::class, 'forgotPassword'])->middleware('throttle:5,1,affiliate-forgot-password');

    // `auth:affiliate` rejects any token whose tokenable is not a
    // affiliate_users model; `affiliate.context` then activates ADR-057's
    // tenant scope from the authenticated user's owner_id.
    //
    // ADR-072 decision 4 / PR-G: `account.type:affiliate` is the
    // mandatory backend gate on every route below — a Reseller (wallet)
    // account's token can authenticate `auth:affiliate` (same guard,
    // decision 6) but must never reach an Affiliate-only endpoint like
    // Withdrawal/Subscription. `/logout` and `/me` are shared by both
    // account types (PR-G planning addendum decision 6) so stay outside
    // this gate.
    Route::middleware(['auth:affiliate'])->group(function () {
        Route::post('/logout', [AffiliateAuthController::class, 'logout']);
        Route::get('/me', [AffiliateAuthController::class, 'me']);

        // RES-5: `affiliate.writable` makes every write below refuse a deactivated affiliate
        // (read-only portal, ADR-058 2026-11-16 addendum); the two opt-outs are pinned by
        // RouteAccessTest.
        Route::middleware(['account.type:affiliate', 'affiliate.context', 'affiliate.writable'])->group(function () {
            // ADR-059 (59a) — affiliate portal read layer. Every route here
            // is scoped to the authenticated affiliate_user's own tenant by
            // `affiliate.context`; money reads go through
            // AffiliateEarningsService (decision 5).
            Route::get('/dashboard', [AffiliateDashboardController::class, 'show']);
            Route::get('/onboarding', [AffiliateOnboardingController::class, 'show']);
            Route::get('/orders', [AffiliateOrderController::class, 'index']);
            Route::get('/orders/{orderNumber}', [AffiliateOrderController::class, 'show']);
            Route::get('/earnings', [AffiliateEarningsController::class, 'index']);
            // ADR-149: the portal Reports page.
            Route::get('/reports', [AffiliateReportController::class, 'show']);
            Route::get('/subscription', [AffiliateSubscriptionController::class, 'show']);

            // ADR-059 (59c) — write surface: profile bank details + WTH-1..5
            // request side (approval stays admin) + the portal "Exit
            // impersonation" close.
            Route::get('/profile', [AffiliateProfileController::class, 'show']);
            Route::put('/profile', [AffiliateProfileController::class, 'update']);
            Route::get('/withdrawals', [AffiliateWithdrawalController::class, 'index']);
            // ADR-152: Commission Statements (a read, so a read-only affiliate still gets them).
            Route::get('/statements', [AffiliateStatementController::class, 'index']);
            Route::get('/statements/{month}/{format}', [AffiliateStatementController::class, 'show'])
                ->where(['month' => '\d{4}-\d{2}', 'format' => 'pdf|csv'])->middleware('throttle:30,1,document-pdf');
            Route::post('/impersonation/end', [AffiliateImpersonationEndController::class, 'end'])->withoutMiddleware('affiliate.writable');

            // ADR-060 PR-5 — self-serve custom-domain management (branded
            // storefront). Provider-opaque (addendum section C).
            Route::get('/domains', [AffiliateDomainController::class, 'index']);
            Route::post('/domains', [AffiliateDomainController::class, 'store']);
            Route::post('/domains/{domain}/recheck', [AffiliateDomainController::class, 'recheck']);
            Route::post('/domains/{domain}/www', [AffiliateDomainController::class, 'addWww']);
            Route::post('/domains/{domain}/primary', [AffiliateDomainController::class, 'setPrimary']);
            Route::delete('/domains/{domain}', [AffiliateDomainController::class, 'destroy']);

            // ADR-060 PR-6 — the portal "Storefront" screen's four tabs:
            // branding text + logo + pixels, hero slides, catalog
            // visibility, retail markup + live preview. Every write
            // is `affiliate.writable`-gated (deactivated = read-only).
            Route::prefix('storefront')->group(function () {
                Route::get('/branding', [AffiliateStorefrontBrandingController::class, 'show']);
                Route::put('/branding', [AffiliateStorefrontBrandingController::class, 'update']);
                Route::post('/branding/logo', [AffiliateStorefrontBrandingController::class, 'uploadLogo']);
                Route::delete('/branding/logo', [AffiliateStorefrontBrandingController::class, 'destroyLogo']);
                Route::post('/branding/favicon', [AffiliateStorefrontBrandingController::class, 'uploadFavicon']);
                Route::delete('/branding/favicon', [AffiliateStorefrontBrandingController::class, 'destroyFavicon']);

                Route::put('/seo', [AffiliateStorefrontSeoController::class, 'update']);

                Route::get('/hero-slides', [AffiliateStorefrontHeroSlideController::class, 'index']);
                Route::post('/hero-slides', [AffiliateStorefrontHeroSlideController::class, 'store']);
                Route::put('/hero-slides/{heroSlide}', [AffiliateStorefrontHeroSlideController::class, 'update']);
                Route::patch('/hero-slides/{heroSlide}/status', [AffiliateStorefrontHeroSlideController::class, 'updateStatus']);
                Route::delete('/hero-slides/{heroSlide}', [AffiliateStorefrontHeroSlideController::class, 'destroy']);

                Route::get('/games', [AffiliateStorefrontGameController::class, 'index']);
                Route::put('/games/{game}', [AffiliateStorefrontGameController::class, 'update']);

                Route::get('/pricing', [AffiliateStorefrontPricingController::class, 'show']);
                Route::put('/pricing', [AffiliateStorefrontPricingController::class, 'update']);
                Route::post('/pricing/preview', [AffiliateStorefrontPricingController::class, 'preview'])->withoutMiddleware('affiliate.writable');
            });
        });
    });
});

// ADR-072/073 PR-G — the Reseller (wallet) portal's own screens, on the
// SAME `affiliate` guard/login endpoint as above (decision 6) —
// `account.type:reseller` is the only new gate, layered on after auth,
// never a parallel auth mechanism. Scope is view + top-up + history
// only (planning addendum decision 2) — order *placement* stays
// exclusively the API (PR-E)/Bot (PR-F) channels.
Route::prefix('reseller-portal')->middleware(['auth:affiliate', 'account.type:reseller'])->group(function () {
    Route::get('/wallet', [ResellerPortalWalletController::class, 'show']);
    // ADR-135 decision 9: every call reaches CHIP, so each route has its own
    // bucket, matching the bot's 5 per minute for `.topupbaki`.
    Route::post('/wallet/topup', [ResellerPortalWalletController::class, 'topup'])->middleware('throttle:5,1,reseller-topup');
    Route::post('/wallet/topup/{reference}/resume', [ResellerPortalWalletController::class, 'resume'])->middleware('throttle:10,1,reseller-topup-resume');
    Route::post('/wallet/topup/{reference}/cancel', [ResellerPortalWalletController::class, 'cancel'])->middleware('throttle:5,1,reseller-topup-cancel');
    Route::get('/wallet/receipts/{number}', [ResellerPortalWalletReceiptController::class, 'show'])->middleware('throttle:30,1,document-pdf'); // ADR-152 decision 9: DomPDF is CPU-heavy
    // ADR-131 2026-11-26 addendum: the Billing tab.
    Route::get('/wallet/billing', [ResellerPortalWalletController::class, 'billing']);

    // ADR-139 decisions 16, 41: the Rebate page and its claim (portal only).
    Route::get('/rebate', [ResellerPortalRebateController::class, 'show']);
    Route::post('/rebate/claim', [ResellerPortalRebateController::class, 'claim'])->middleware('throttle:20,1,reseller-rebate-claim');

    Route::get('/orders', [ResellerPortalOrderController::class, 'index']);
    Route::get('/orders/{orderNumber}', [ResellerPortalOrderController::class, 'show']);

    Route::get('/profile', [ResellerPortalProfileController::class, 'show']);
    Route::get('/onboarding', [ResellerPortalOnboardingController::class, 'show']);
    // ADR-075 2026-11-14 addendum, decision 4: the portal's "bot degraded" banner.
    Route::get('/bot-status', [ResellerPortalBotStatusController::class, 'show']);

    // Full self-service (planning addendum decision 7) — capped at 5
    // active keys. Admin retains the same capability in parallel
    // (`/admin/resellers/{reseller}/api-keys*`), not removed.
    Route::get('/api-keys', [ResellerPortalApiKeyController::class, 'index']);
    Route::post('/api-keys', [ResellerPortalApiKeyController::class, 'store']);
    Route::patch('/api-keys/{api_key}', [ResellerPortalApiKeyController::class, 'update']);
    Route::delete('/api-keys/{api_key}', [ResellerPortalApiKeyController::class, 'destroy']);

    // ADR-084 PR-3 decision 4/10 — the single delivery-webhook endpoint:
    // URL + secret (shown once, rotatable), active toggle, dead-letter
    // delivery log. Admin has the same capability for support
    // (`/admin/resellers/{reseller}/webhook*`).
    Route::get('/webhook', [ResellerPortalWebhookController::class, 'show']);
    Route::post('/webhook', [ResellerPortalWebhookController::class, 'store']);
    Route::post('/webhook/rotate-secret', [ResellerPortalWebhookController::class, 'rotateSecret']);
    Route::patch('/webhook/status', [ResellerPortalWebhookController::class, 'updateStatus']);
    Route::delete('/webhook', [ResellerPortalWebhookController::class, 'destroy']);
    Route::get('/webhook/deliveries', [ResellerPortalWebhookController::class, 'deliveries']);
});

// ADR-121: `admin.session` caps a cookie login at 7 days. Admin bearer
// tokens are refused in AppServiceProvider, so this group is session-only
// for admins. `mfa.stepup` marks the dangerous actions
// (AdminMfaStepUpTest::test_exactly_these_routes_require_step_up pins the set).
Route::middleware(['auth:sanctum', 'admin.session'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/mfa/step-up', [MfaController::class, 'stepUp'])->middleware('throttle:5,1,mfa-step-up');
    Route::post('/mfa/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes'])->middleware('mfa.stepup');

    // AUTH-4 — Super Admin only, per PRD §3 Users & Roles.
    Route::middleware('admin.role:super_admin')->prefix('admin-users')->group(function () {
        Route::get('/', [AdminUserController::class, 'index']);
        Route::post('/', [AdminUserController::class, 'store'])->middleware('mfa.stepup');
        Route::put('/{admin_user}', [AdminUserController::class, 'update'])->middleware('mfa.stepup');
        Route::patch('/{admin_user}/status', [AdminUserController::class, 'updateStatus'])->middleware('mfa.stepup');
        Route::patch('/{admin_user}/require-mfa', [AdminUserController::class, 'requireMfa']);
    });

    // WTH-1..5 — Admin and Super Admin both operate this; the
    // maker-checker threshold check (WTH-5) is enforced inside
    // WithdrawalController::approve(), not at the route level, since
    // it depends on each withdrawal's own amount.
    Route::middleware('admin.role:super_admin,admin')->prefix('withdrawals')->group(function () {
        Route::get('/', [WithdrawalController::class, 'index']);
        Route::get('/payout-run', [WithdrawalController::class, 'payoutRun']);
        Route::patch('/{withdrawal}/approve', [WithdrawalController::class, 'approve'])->middleware('mfa.stepup');
        Route::patch('/{withdrawal}/reject', [WithdrawalController::class, 'reject']);
        Route::post('/{withdrawal}/complete', [WithdrawalController::class, 'complete'])->middleware('mfa.stepup');
        Route::patch('/{withdrawal}/transfer-fee', [WithdrawalController::class, 'updateTransferFee']);
        Route::get('/{withdrawal}/proof', [WithdrawalController::class, 'downloadProof']);
        // ADR-152 decision 7: the Commission Statement of the month this ticket pays.
        Route::get('/{withdrawal}/statement/{format}', [WithdrawalController::class, 'downloadStatement'])
            ->where('format', 'pdf|csv')->middleware('throttle:30,1,document-pdf');
    });

    // REV-1..5 (ADR-053) — PRD §3: "Admin ... manages orders, reports,
    // reviews, withdrawals (below threshold), vouchers (below
    // threshold)", so both roles, same tier as Orders/Vouchers.
    Route::middleware('admin.role:super_admin,admin')->prefix('reviews')->group(function () {
        Route::get('/', [AdminReviewController::class, 'index']);
        Route::post('/bulk-approve', [AdminReviewController::class, 'bulkApprove']);
        Route::patch('/{review}/approve', [AdminReviewController::class, 'approve']);
        Route::patch('/{review}/reject', [AdminReviewController::class, 'reject']);
    });

    // VCH-1..6 — Path A (store) is threshold-gated inside the
    // controller (VCH-6); Path B (storeFromOrder) never is, per the
    // founder's decision (docs/prd.md §14) — its amount is bounded by
    // what the customer actually paid, not an open admin choice.
    Route::middleware('admin.role:super_admin,admin')->group(function () {
        Route::prefix('vouchers')->group(function () {
            Route::get('/', [VoucherController::class, 'index']);
            // ADR-036 — admin-triggered voucher consolidation.
            Route::post('/merge', [VoucherController::class, 'merge']);
            Route::get('/{voucher}', [VoucherController::class, 'show']);
            Route::post('/', [VoucherController::class, 'store']);
        });
        Route::post('/orders/{order}/voucher', [VoucherController::class, 'storeFromOrder']);
    });

    // ADR-004 2026-11-12 addendum, decisions 6 and 8: money leaving the bank,
    // or gift credit turned into income — Super Admin, behind the step-up.
    Route::middleware('admin.role:super_admin')->prefix('vouchers')->group(function () {
        // ADR-153: which envelope pays marketing vouchers, and their default expiry.
        Route::patch('/marketing-settings', [VoucherController::class, 'updateMarketingSettings']);
        Route::patch('/{voucher}/revoke', [VoucherController::class, 'revoke'])->middleware('mfa.stepup');
        Route::post('/{voucher}/cash-refund', [VoucherController::class, 'refundInCash'])->middleware('mfa.stepup');
        Route::get('/{voucher}/cash-refund/proof', [VoucherController::class, 'downloadCashRefundProof']);
    });

    // ADR-007 / FRAUD-1..3 - internal blacklist, independent of any
    // supplier-provided one. "Remove" is deactivate(), never a hard
    // delete (see the migration's own doc comment for why).
    // Super Admin only, per PRD §3 Users & Roles ("Admin ... Cannot
    // modify ... blacklist rules") — fixed 2026-08-14, this route group
    // previously also let a regular Admin through.
    Route::middleware('admin.role:super_admin')->prefix('blacklist')->group(function () {
        Route::get('/', [BlacklistController::class, 'index']);
        Route::post('/', [BlacklistController::class, 'store']);
        Route::get('/{blacklist_entry}', [BlacklistController::class, 'show']);
        Route::patch('/{blacklist_entry}/deactivate', [BlacklistController::class, 'deactivate']);
    });

    // ORD-1..7 — list + detail, plus retryDelivery (ORD-7's resolve
    // action, ADR-014). Makes a real order's outcome visible in the
    // Admin Panel and gives an operator a way to act on a failure.
    // RPT-1..3 — see ReportService's doc comment for the grilled/pinned
    // sales & profit definitions. Same role tier as Orders/Withdrawals:
    // both already expose profit fields, Reports is read-only on top.
    // DASH-1..6 (ADR-045) — same read-only-overview role tier as
    // Reports, no reason to restrict further.
    Route::middleware('admin.role:super_admin,admin')->prefix('dashboard')->group(function () {
        Route::get('/health', [DashboardController::class, 'health']);
        Route::get('/supplier-buffers', [DashboardController::class, 'supplierBuffers']);
    });

    Route::middleware('admin.role:super_admin,admin')->prefix('reports')->group(function () {
        Route::get('/affiliates', [ReportController::class, 'affiliates']);
        Route::get('/regions', [ReportController::class, 'regions']);
        Route::get('/summary', [ReportController::class, 'summary']);
        Route::get('/trend', [ReportController::class, 'trend']);
        Route::get('/daily-breakdown', [ReportController::class, 'dailyBreakdown']);
        Route::get('/top-games', [ReportController::class, 'topGames']);
        Route::get('/breakdown/games', [ReportController::class, 'gameBreakdown']);
        Route::get('/breakdown/products', [ReportController::class, 'productBreakdown']);
        Route::get('/breakdown/payment-methods', [ReportController::class, 'paymentMethodBreakdown']);
        Route::get('/breakdown/affiliates', [ReportController::class, 'affiliateBreakdown']);
        Route::get('/breakdown/resellers', [ReportController::class, 'resellerBreakdown']);
        Route::get('/breakdown/channels', [ReportController::class, 'channelBreakdown']);
        Route::get('/breakdown/delivery-by-game', [ReportController::class, 'deliveryByGame']);
        Route::get('/accounting-bridge', [ReportController::class, 'accountingBridge']);
        Route::get('/failed-compensated', [ReportController::class, 'failedCompensated']);
        Route::get('/order-status-funnel', [ReportController::class, 'orderStatusFunnel']);
        Route::get('/busy-hours', [ReportController::class, 'busyHours']);
        Route::get('/highlights', [ReportController::class, 'highlights']);
        Route::get('/membership-breakdown', [ReportController::class, 'membershipBreakdown']);
        Route::get('/export', [ReportController::class, 'export']);
    });

    // ADR-087 decision 6/9 — super_admin only (stricter than the Reports
    // group above: this surface's read access is broader than any
    // single existing screen), own route rather than a Reports tab.
    // ADR-136 decisions 2, 10, 16, 17 (PR 2) — CS knowledge: only a
    // super_admin turns a suggestion into what the assistant may say.
    Route::middleware('admin.role:super_admin')->prefix('cs-knowledge')->group(function () {
        Route::get('/suggestions', [CsKnowledgeController::class, 'suggestions']);
        Route::post('/suggestions/{suggestion}/approve', [CsKnowledgeController::class, 'approve']);
        Route::post('/suggestions/{suggestion}/merge', [CsKnowledgeController::class, 'merge']);
        Route::post('/suggestions/{suggestion}/reject', [CsKnowledgeController::class, 'reject']);
        Route::post('/suggestions/{suggestion}/ignore-chat', [CsKnowledgeController::class, 'ignoreChat']);
        Route::get('/entries', [CsKnowledgeController::class, 'entries']);
        Route::post('/entries', [CsKnowledgeController::class, 'store']);
        Route::patch('/entries/{entry}', [CsKnowledgeController::class, 'update']);
        Route::patch('/entries/{entry}/archive', [CsKnowledgeController::class, 'archive']);
        Route::patch('/entries/{entry}/restore', [CsKnowledgeController::class, 'restore']);

        // ADR-136 decision 28 (PR 3a): the model test.
        Route::get('/eval-cases', [CsEvalController::class, 'cases']);
        Route::post('/eval-cases', [CsEvalController::class, 'storeCase']);
        Route::post('/eval-cases/import', [CsEvalController::class, 'importCases']);
        Route::patch('/eval-cases/{case}', [CsEvalController::class, 'updateCase']);
        Route::get('/eval-runs', [CsEvalController::class, 'runs']);
        Route::post('/eval-runs', [CsEvalController::class, 'startRun']);
        Route::get('/eval-runs/{run}', [CsEvalController::class, 'showRun']);
        Route::post('/eval-runs/{run}/results/{result}/pick', [CsEvalController::class, 'pick']);
        Route::post('/eval-runs/{run}/reveal', [CsEvalController::class, 'reveal']);
        // ADR-136 PR 3b: settings, Shadow drafts and their grades.
        Route::get('/assistant-settings', [CsShadowController::class, 'settings']);
        Route::put('/assistant-settings', [CsShadowController::class, 'updateSettings']);
        Route::get('/shadow-drafts', [CsShadowController::class, 'drafts']);
        Route::patch('/shadow-drafts/{draft}/grade', [CsShadowController::class, 'grade']);
        Route::get('/shadow-accuracy', [CsShadowController::class, 'accuracy']);
    });

    Route::middleware('admin.role:super_admin')->prefix('reports/assistant')->group(function () {
        Route::post('/ask', [ReportAssistantController::class, 'ask']);
    });

    Route::middleware('admin.role:super_admin,admin')->prefix('customer-analytics')->group(function () {
        Route::get('/summary', [CustomerAnalyticsController::class, 'summary']);
        Route::get('/customers', [CustomerAnalyticsController::class, 'customers']);
        Route::get('/customers/{email}', [CustomerAnalyticsController::class, 'show']);
        Route::get('/export', [CustomerAnalyticsController::class, 'export']);
    });

    // ADR-102 2026-12-01 addendum — the one exit from delivered: it undoes money, so super admin only.
    Route::middleware('admin.role:super_admin')->prefix('orders')->group(function () {
        Route::post('/{order}/reopen-after-late-failure', [OrderController::class, 'reopenAfterLateFailure']);
    });

    Route::middleware('admin.role:super_admin,admin')->prefix('orders')->group(function () {
        Route::get('/', [OrderController::class, 'index']);
        // ADR-092/ADR-108: registered before {order} so the literal
        // segment never gets swallowed by route-model binding.
        Route::get('/summary', [OrderController::class, 'summary']);
        Route::get('/export', [OrderController::class, 'export']);
        Route::get('/{order}', [OrderController::class, 'show']);
        Route::post('/{order}/retry-delivery', [OrderController::class, 'retryDelivery']);
        // ADR-105 2026-10-06 decision 15 — the resend modal's preview.
        Route::get('/{order}/resend-options', [OrderController::class, 'resendOptions']);
        Route::post('/{order}/resend', [OrderController::class, 'resend']);
        // ADR-096 — manual poll: a synchronous, read-only status-check
        // call, deliberately exempt from ADR-014's "never sync" rule.
        Route::post('/{order}/check-supplier', [OrderController::class, 'checkSupplier']);
        Route::post('/{order}/check-gateway', [OrderController::class, 'checkGateway']);
        // ADR-026 decision 4a — the one needs_review exit that isn't a retry.
        Route::post('/{order}/mark-delivered', [OrderController::class, 'markDelivered']);
        // ADR-026 addendum (2026-09-16) — the other needs_review exit
        // decision 4a's own text always assumed existed.
        Route::post('/{order}/confirm-failed', [OrderController::class, 'confirmFailed']);
        // ADR-073 decision 7 — the wallet-order counterpart to
        // /vouchers/{order} (VoucherController::storeFromOrder), never
        // both offered for the same order.
        Route::post('/{order}/refund-to-wallet', [OrderController::class, 'refundToWallet']);
        // ADR-125 decisions 8/42 — a manual supplier's order, confirmed by
        // any admin through ManualDeliveryService.
        Route::post('/{order}/manual/delivered', [ManualQueueController::class, 'delivered']);
        Route::post('/{order}/manual/failed', [ManualQueueController::class, 'failed']);
        Route::post('/{order}/manual/correct-to-delivered', [ManualQueueController::class, 'correctToDelivered']);
        // ADR-126 decision 16 — hand a joki order to a penjoki.
        Route::post('/{order}/joki/assign', [JokiAssignmentController::class, 'store']);
        // ADR-126 decision 10 — the admin's progress update.
        Route::post('/{order}/joki/progress', [JokiAssignmentController::class, 'progress']);
    });

    // ADR-126 decisions 23-24: Admin → Joki. Orders and Penjoki for every
    // admin; settings, the rank model and route packages super admin only.
    Route::middleware('admin.role:super_admin,admin')->prefix('joki-admin')->group(function () {
        Route::get('/orders', [JokiAdminController::class, 'orders']);
        Route::get('/summary', [JokiAdminController::class, 'summary']);
        Route::get('/penjoki', [JokiAdminController::class, 'penjoki']);
    });
    Route::middleware('admin.role:super_admin')->prefix('joki-admin')->group(function () {
        Route::get('/settings', [JokiAdminController::class, 'settings']);
        Route::put('/settings', [JokiAdminController::class, 'updateSettings']);
        Route::put('/tiers', [JokiAdminController::class, 'updateTiers']);
        Route::post('/routes', [JokiAdminController::class, 'storeRoute']);
        Route::put('/routes/{jokiRoute}', [JokiAdminController::class, 'updateRoute']);
    });
    Route::middleware('admin.role:super_admin,admin')->get('/manual-queue', [ManualQueueController::class, 'index']);
    Route::middleware('admin.role:super_admin,admin')->get('/manual-suppliers', [ManualQueueController::class, 'suppliers']);

    // ADR-124 decisions 5 and 6: a customer's game login. Super Admin only,
    // behind step-up; the reveal limit runs after step-up so a step-up
    // prompt doesn't spend it.
    Route::middleware(['admin.role:super_admin', 'mfa.stepup'])->prefix('orders/{order}/credentials')->group(function () {
        Route::post('/reveal', [OrderCredentialController::class, 'reveal'])->middleware('throttle:credential-reveal');
        Route::put('/', [OrderCredentialController::class, 'replace']);
    });

    // ADR-018: a middleware-only sandbox for exercising the real Order
    // lifecycle (status transitions, resend, Delivery Logs) without
    // touching real data or real money — fully separate from
    // /orders above, every query unconditionally scoped to is_test.
    // Super Admin only — this whole /middleware/* area is per PRD §3
    // (see admin/src/app/middleware/layout.tsx's own doc comment);
    // fixed 2026-08-14, previously also let a regular Admin through.
    Route::middleware('admin.role:super_admin')->prefix('middleware/sandbox')->group(function () {
        Route::get('/', [SandboxOrderController::class, 'index']);
        Route::post('/', [SandboxOrderController::class, 'store']);
        Route::get('/{order}', [SandboxOrderController::class, 'show']);
        Route::get('/{order}/resend-options', [SandboxOrderController::class, 'resendOptions']);
        Route::post('/{order}/resend', [SandboxOrderController::class, 'resend']);
        // ADR-026 decision 4a's sandbox counterpart.
        Route::post('/{order}/mark-delivered', [SandboxOrderController::class, 'markDelivered']);
        // ADR-026 addendum (2026-09-16) sandbox counterpart.
        Route::post('/{order}/confirm-failed', [SandboxOrderController::class, 'confirmFailed']);
        Route::delete('/{order}', [SandboxOrderController::class, 'destroy']);
        Route::delete('/', [SandboxOrderController::class, 'destroyAll']);
    });

    // ADR-046 — Supplier Management: SUPP-1/CRUD/SUPP-5 only (SUPP-2/3/4
    // deliberately not built here, already covered by Product Manager
    // below — see ADR-046's Context). Super Admin only — supplier
    // config, per PRD §3.
    Route::middleware('admin.role:super_admin')->prefix('middleware/suppliers')->group(function () {
        Route::get('/', [SupplierController::class, 'index']);
        Route::get('/available-drivers', [SupplierController::class, 'availableDrivers']);
        Route::get('/gamevion/games', [SupplierController::class, 'gamevionGames']);
        Route::post('/', [SupplierController::class, 'store'])->middleware('mfa.stepup');
        Route::put('/{supplier}', [SupplierController::class, 'update'])->middleware('mfa.stepup:api_config');
        Route::patch('/{supplier}/status', [SupplierController::class, 'updateStatus']);
        Route::delete('/{supplier}', [SupplierController::class, 'destroy']);
        Route::post('/{supplier}/refresh-balance', [SupplierController::class, 'refreshBalance']);
        Route::patch('/{supplier}/packages/status', [SupplierController::class, 'updatePackagesStatus']);
    });

    // ADR-110 PR-C — CHIP credential `.env`→DB migration. Super Admin
    // only, same boundary as `middleware/suppliers` above. No
    // create/delete: `gateway_key`'s value set is fixed by
    // PaymentGatewayFactory, not admin-defined.
    Route::middleware('admin.role:super_admin')->prefix('middleware/payment-gateways')->group(function () {
        Route::get('/', [PaymentGatewayController::class, 'index']);
        Route::put('/{gatewayKey}', [PaymentGatewayController::class, 'update'])->middleware('mfa.stepup');
        // ADR-022 2026-12-04 addendum, decision 25: an alert threshold, not a credential, so no step-up.
        Route::patch('/{gatewayKey}/settlement-alert', [PaymentGatewayController::class, 'updateSettlementAlert']);
    });

    // ADR-151 decision 14 — owned brands' server-side tracking secrets.
    Route::middleware('admin.role:super_admin')->prefix('middleware/tracking')->group(function () {
        Route::get('/', [TrackingCredentialController::class, 'index']);
        Route::put('/{affiliate}', [TrackingCredentialController::class, 'update'])->whereNumber('affiliate')->middleware('mfa.stepup');
    });

    // ADR-051 (MUI-9) — read-only Request Logs viewer. Super Admin
    // only, same boundary as every other supplier-facing screen here.
    Route::middleware('admin.role:super_admin')->prefix('middleware/request-logs')->group(function () {
        Route::get('/', [RequestLogController::class, 'index']);
        Route::get('/{request_log}', [RequestLogController::class, 'show']);
    });

    // ADR-116 2026-11-14 addendum, decision 12 — read-only WhatsApp outbox.
    Route::middleware('admin.role:super_admin')->get('middleware/whatsapp-outbox', [WhatsAppOutboxController::class, 'index']);

    // ADR-054 (DEV-1/2, MUI-11) — Developer raw API tester. Super
    // Admin only, same boundary as every other supplier-facing screen
    // here; also the one screen in this area whose real (non-dry-run)
    // calls can reach a live supplier API on demand.
    Route::middleware('admin.role:super_admin')->prefix('middleware/developer-tools')->group(function () {
        Route::post('/test', [DeveloperToolController::class, 'test']);
    });

    // MID-1..6/SUPP-3 — Price Sync Stage 2: browse the raw Gamevion
    // mirror (supplier_products), link a category group to a Game
    // once, then promote individual rows into real Packages.
    // Super Admin only — supplier config, per PRD §3; fixed 2026-08-14.
    Route::middleware('admin.role:super_admin')->prefix('middleware/supplier-products')->group(function () {
        Route::get('/categories', [SupplierProductController::class, 'categories']);
        Route::post('/categories/link', [SupplierProductController::class, 'linkCategory']);
        Route::get('/', [SupplierProductController::class, 'index']);
        Route::post('/{supplier_product}/promote', [SupplierProductController::class, 'promote']);
        // ADR-137 decision 21: point an existing package at this product.
        Route::post('/{supplier_product}/repoint', [SupplierProductController::class, 'repoint']);
    });

    // ADR-146: Digiflazz seller optimizer. Super Admin only.
    Route::middleware('admin.role:super_admin')->prefix('middleware/seller-optimizer')->group(function () {
        Route::get('/', [SellerOptimizerController::class, 'show']);
        Route::put('/settings', [SellerOptimizerController::class, 'updateSettings']);
        Route::put('/games/{game}/policy', [SellerOptimizerController::class, 'updatePolicy']);
        Route::get('/games/{game}/sellers', [SellerOptimizerController::class, 'gameSellers']);
        Route::post('/pins', [SellerOptimizerController::class, 'storePin']);
        Route::delete('/pins/{pin}', [SellerOptimizerController::class, 'destroyPin']);
        Route::post('/runs', [SellerOptimizerController::class, 'runNow']);
        Route::get('/runs', [SellerOptimizerController::class, 'runs']);
        Route::get('/runs/{run}/decisions', [SellerOptimizerController::class, 'decisions']);
        // 2026-12-10 addendum: the Chromes that relay its panel calls.
        Route::post('/devices', [SellerOptimizerController::class, 'storeDevice']);
        Route::delete('/devices/{device}', [SellerOptimizerController::class, 'destroyDevice']);
    });

    // ADR-015/ADR-016 — Price Sync: manual trigger + status polling,
    // the Pending Reactivation queue (SYNC-5/6), and the full Price
    // Sync Center (stat cards, Sync History + Sync Details modal,
    // Manually Dismissed Packages).
    // Super Admin only — supplier config, per PRD §3; fixed 2026-08-14.
    Route::middleware('admin.role:super_admin')->prefix('middleware/price-sync')->group(function () {
        Route::post('/', [PriceSyncController::class, 'store']);
        Route::get('/stats', [PriceSyncController::class, 'stats']);
        Route::get('/runs', [PriceSyncController::class, 'index']);
        Route::get('/runs/{price_sync_run}', [PriceSyncController::class, 'show']);
        Route::get('/runs/{price_sync_run}/details', [PriceSyncController::class, 'details']);

        // ADR-147 decision 20: replaces Pending Reactivation; a package resells by itself, so no Approve.
        Route::get('/off-at-supplier', [OffAtSupplierController::class, 'index']);
        Route::patch('/off-at-supplier/{package}/dismiss', [OffAtSupplierController::class, 'dismiss']);
        Route::post('/off-at-supplier/bulk-dismiss', [OffAtSupplierController::class, 'bulkDismiss']);

        Route::get('/dismissed-packages', [DismissedPackageController::class, 'index']);
        Route::patch('/dismissed-packages/{package}/restore', [DismissedPackageController::class, 'restore']);

        // ADR-025 decision #8
        Route::get('/pending-price-changes', [PendingPriceChangeController::class, 'index']);
        Route::patch('/pending-price-changes/{pending_price_change}/approve', [PendingPriceChangeController::class, 'approve']);
        Route::post('/pending-price-changes/approve-all', [PendingPriceChangeController::class, 'approveAll']);

        // ADR-033 addendum decision 1 — FX Rate History section.
        Route::get('/fx-rates', [CurrencyRateController::class, 'index']);
    });

    // ADR-154 2026-12-13 quote addendum: each foreign region's quote source and buffer, and its selling quote.
    Route::middleware('admin.role:super_admin')->prefix('middleware/regions')->group(function () {
        Route::get('/', [RegionController::class, 'index']);
        Route::put('/{region}', [RegionController::class, 'update']);
    });

    // ADR-028 + its 2026-08-22 addendum — Store Branding / Footer
    // Settings / Platform Settings, the three Settings-screen tabs.
    // Super Admin only, same tier as Price Sync/Payment Methods (both
    // are supplier/gateway/platform-wide config, per PRD §3).
    Route::middleware('admin.role:super_admin')->prefix('settings')->group(function () {
        Route::get('/', [SettingsController::class, 'index']);
        Route::put('/branding', [SettingsController::class, 'updateBranding']);
        // ADR-089: primary brand's logo/favicon — same upload pipeline
        // as the affiliate portal, gated admin-side instead.
        Route::post('/branding/logo', [SettingsController::class, 'uploadLogo']);
        Route::delete('/branding/logo', [SettingsController::class, 'destroyLogo']);
        Route::post('/branding/favicon', [SettingsController::class, 'uploadFavicon']);
        Route::delete('/branding/favicon', [SettingsController::class, 'destroyFavicon']);
        Route::put('/footer', [SettingsController::class, 'updateFooter']);
        Route::put('/platform', [SettingsController::class, 'updatePlatform']);
        // ADR-124 decision 10 — Customer Login Policy, behind step-up.
        Route::put('/customer-login-policy', [SettingsController::class, 'updateCustomerLoginPolicy'])->middleware('mfa.stepup');
        // ADR-039 2026-12-20 addendum — where every ops alert goes, behind step-up.
        Route::put('/alert-emails', [SettingsController::class, 'updateOpsAlertEmails'])->middleware('mfa.stepup');
        // ADR-131 decision 4 — the Purchase Balance limits.
        Route::put('/purchase-balance-policy', [SettingsController::class, 'updatePurchaseBalancePolicy'])->middleware('mfa.stepup');
        // ADR-142 decision 25: the reseller dormancy switch and its numbers.
        Route::put('/reseller-dormancy-policy', [SettingsController::class, 'updateResellerDormancyPolicy'])->middleware('mfa.stepup');
        // ADR-141 decisions 13 and 18: the Night Market switch and its price settings.
        Route::put('/night-market-policy', [SettingsController::class, 'updateNightMarketPolicy'])->middleware('mfa.stepup');
        // ADR-155 decision 14: the admin MCP switch, behind step-up; Revoke needs none.
        Route::get('/mcp', [McpSettingsController::class, 'show']);
        Route::put('/mcp', [McpSettingsController::class, 'update'])->middleware('mfa.stepup');
        Route::delete('/mcp/agents/{clientId}', [McpSettingsController::class, 'revoke']);
        Route::post('/platform/bulk-markup', [SettingsController::class, 'bulkMarkup']);
    });

    // ADR-027's 2026-08-29 addendum, decisions 14/15: /admin/membership's
    // backend — edit-only against the two fixed membership_plans rows,
    // same super_admin tier as Settings/Price Sync (deliberately not
    // under /middleware — no supplier-integration dependency).
    Route::middleware('admin.role:super_admin')->prefix('membership-plans')->group(function () {
        Route::get('/', [MembershipPlanController::class, 'index']);
        Route::get('/preview', [MembershipPlanController::class, 'preview']);
        Route::put('/{membershipPlan}', [MembershipPlanController::class, 'update']);
        Route::put('/{membershipPlan}/prices/{currency}', [MembershipPlanController::class, 'updatePrice'])->whereIn('currency', array_map(fn (Region $r) => $r->currency(), Region::foreign()));
        Route::patch('/enabled', [MembershipPlanController::class, 'updateEnabled']);
        Route::patch('/reward-game', [MembershipPlanController::class, 'updateRewardGame']);
    });

    // ADR-027 continued addendum decision 15 / Phase 6.5 (grilled
    // 2026-08-29): the member registry + fee collection half of
    // /admin/membership. Same super_admin tier as membership-plans.
    Route::middleware('admin.role:super_admin')->prefix('memberships')->group(function () {
        Route::get('/', [AdminMembershipController::class, 'index']);
        // ADR-061 decision 5: the brands a membership can be recorded
        // against — internal, membership-enabled affiliates only.
        Route::get('/brands', [AdminMembershipController::class, 'brands']);
        Route::post('/record-payment', [AdminMembershipController::class, 'recordPayment']);
        // ADR-068 decisions 14/15 — the per-member detail (state, fee
        // history, checkout attempts incl. pending/failed). Declared
        // after /brands so the static segment still wins.
        Route::get('/{membership}', [AdminMembershipController::class, 'show']);
    });

    // ADR-083 decision 2 (PR-1) — "Record Supplier Transfer": the supplier
    // funding ledger. Deliberately under /accounting, not /middleware —
    // this is a bookkeeping action (money we sent to fund a supplier's
    // account), not a supplier-integration one, same reasoning as
    // Membership above. Nested under {supplier} like the reseller wallet
    // is under {reseller}.
    // ADR-118 V15 (PR 4): the Campaigns page. Super admin only, like Accounting:
    // a campaign's fee schedule feeds the Monthly Summary. `settings` and
    // `margin-check` stay above `{campaign}` or they bind as an id.
    Route::middleware('admin.role:super_admin')->group(function () {
        Route::get('/campaigns', [CampaignController::class, 'index']);
        Route::post('/campaigns', [CampaignController::class, 'store']);
        Route::patch('/campaigns/settings', [CampaignController::class, 'updateSettings']);
        Route::get('/campaigns/margin-check', [CampaignController::class, 'marginCheck']);
        Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
        Route::patch('/campaigns/{campaign}', [CampaignController::class, 'update']);
        Route::post('/campaigns/{campaign}/fees', [CampaignController::class, 'storeFee']);
        Route::patch('/campaign-fees/{campaignFee}', [CampaignController::class, 'updateFee']);
        Route::get('/campaign-statements/{statement}/pdf', [CampaignController::class, 'statementPdf']);
        Route::post('/campaigns/{campaign}/codes', [CampaignController::class, 'storeCode']);
        // ADR-148 PR 3: a campaign's clip terms and the KOL's written OK (decisions 24, 27).
        Route::get('/campaigns/{campaign}/clip-terms', [ClipTermsController::class, 'show']);
        Route::put('/campaigns/{campaign}/clip-terms', [ClipTermsController::class, 'update']);
        Route::post('/campaigns/{campaign}/clip-terms/kol-oks', [ClipTermsController::class, 'storeKolOk']);
        Route::get('/campaigns/{campaign}/clip-terms/kol-oks/{kolOk}', [ClipTermsController::class, 'downloadKolOk']);
        Route::patch('/promo-codes/{promoCode}', [CampaignController::class, 'updateCode']);
    });

    // ADR-148 W10: the PekanClip panel. Any admin reads and reviews; money and account actions
    // and the settings are super admin. Payout tickets go through /withdrawals (owner-neutral).
    Route::middleware('admin.role:super_admin,admin')->prefix('pekanclip')->group(function () {
        Route::get('/clips', [PekanClipController::class, 'clips']);
        Route::get('/clippers', [PekanClipController::class, 'clippers']);
        Route::get('/payout-run', [PekanClipController::class, 'payoutRun']);
    });
    Route::middleware('admin.role:super_admin')->prefix('pekanclip')->group(function () {
        Route::get('/settings', [PekanClipController::class, 'settings']);
        Route::patch('/settings', [PekanClipController::class, 'updateSettings']);
        Route::post('/clippers/{clipper}/suspend', [PekanClipController::class, 'suspend']);
        Route::post('/clippers/{clipper}/reactivate', [PekanClipController::class, 'reactivate']);
        // Y10: a test clipper reaches YouTube before it opens.
        Route::post('/clippers/{clipper}/test', [PekanClipController::class, 'markTest']);
        // ADR-148 2026-12-06 addendum: close on the clipper's request (Terms §9).
        Route::post('/clippers/{clipper}/close', [PekanClipController::class, 'close']);
        // Decision 34, S12, K7, K8: restore an unavailable clip; spot-check any live clip.
        Route::post('/clips/{clip}/restore', [PekanClipController::class, 'restore']);
        Route::post('/clips/{clip}/send-to-review', [PekanClipController::class, 'sendToReview']);
    });

    // ADR-148 PR 4: the clip review queue (decisions 12, 30). Ops work, like Orders.
    Route::middleware('admin.role:super_admin,admin')->group(function () {
        Route::get('/clips/review-queue', [ClipReviewController::class, 'queue']);
        Route::post('/clips/{clip}/review', [ClipReviewController::class, 'decide']);
        Route::post('/clips/{clip}/ask-label', [ClipReviewController::class, 'askLabel']);
        Route::get('/clip-reviews/{review}/screenshot', [ClipReviewController::class, 'screenshot']);
    });

    Route::middleware('admin.role:super_admin')->prefix('accounting')->group(function () {
        Route::prefix('suppliers/{supplier}/transfers')->group(function () {
            Route::get('/', [SupplierTransferController::class, 'index']);
            Route::post('/', [SupplierTransferController::class, 'store']);
        });

        // ADR-083 2026-12-04 addendum, decision 10: supplier balance readings beside the ledger.
        Route::get('/supplier-balance-readings/latest', [SupplierBalanceReadingController::class, 'latest']);
        Route::get('/suppliers/{supplier}/balance-readings', [SupplierBalanceReadingController::class, 'index']);

        Route::get('/supplier-transfers/{supplierTransfer}/receipt', [SupplierTransferController::class, 'downloadReceipt']);
        // ADR-083 2026-09-15 addendum — correction actions, never an edit/delete on the transfer itself.
        Route::post('/supplier-transfers/{supplierTransfer}/adjust', [SupplierTransferController::class, 'adjust']);
        Route::post('/supplier-transfers/{supplierTransfer}/void', [SupplierTransferController::class, 'void']);
        // ADR-083 2026-09-28 addendum — "Edit Details": metadata-only correction (never the FX ledger amounts).
        Route::post('/supplier-transfers/{supplierTransfer}/correct', [SupplierTransferController::class, 'correct']);

        // ADR-083 decision 9 — Transaction Register: read-only, plus a
        // CSV export, across orders/supplier transfers/supplier
        // REFUND entries/Path-B vouchers.
        Route::get('/transactions', [TransactionRegisterController::class, 'index']);
        Route::get('/transactions/export', [TransactionRegisterController::class, 'export']);

        // ADR-110 PR-B, fills ADR-083 decision 7 — "CHIP Settlements":
        // upload a settlement .xlsx, match against orders/membership
        // subscriptions/reseller wallet top-ups, never re-count an
        // already-reconciled transaction (this ADR's own addendum).
        Route::get('/settlements', [PaymentSettlementController::class, 'index']);
        Route::post('/settlements', [PaymentSettlementController::class, 'store']);
        // ADR-083 2026-09-28 addendum — cross-window date-range view; must
        // stay ABOVE the {settlement} route below, or "transactions" gets
        // bound as a {settlement} id.
        Route::get('/settlements/transactions', [PaymentSettlementController::class, 'transactions']);
        // ADR-135 decision 13 — Re-check with CHIP for a settled payment not paid here.
        Route::post('/settlements/transactions/{chipSettledTransaction}/recheck', [PaymentSettlementController::class, 'recheck'])->middleware('mfa.stepup');
        // ADR-022 2026-12-10 addendum: a synced gateway's payouts; above {settlement} for the same reason.
        Route::get('/settlements/payouts', [GatewayPayoutController::class, 'index']);
        Route::post('/settlements/payouts/sync', [GatewayPayoutController::class, 'sync']);
        Route::post('/settlements/payouts/{gatewayPayout}/confirm', [GatewayPayoutController::class, 'confirm']);
        Route::post('/settlements/{settlement}/accept', [GatewayPayoutController::class, 'accept']);
        Route::post('/settlements/{settlement}/undo-accept', [GatewayPayoutController::class, 'undoAccept'])->middleware('admin.role:super_admin');
        Route::get('/settlements/{settlement}', [PaymentSettlementController::class, 'show']);
        Route::patch('/settlements/{settlement}', [PaymentSettlementController::class, 'update']);
        // §16 item 120 — the kept original .xlsx; attach is only for a settlement uploaded before files were kept.
        Route::get('/settlements/{settlement}/file', [PaymentSettlementController::class, 'downloadFile']);
        Route::post('/settlements/{settlement}/file', [PaymentSettlementController::class, 'attachFile']);

        // ADR-083 2026-10-10 addendum, decisions 9–14 — the month close (the only profit allocation) and its cash accounts.
        // Its preview also carries the Monthly Summary's journal lines (2026-11-25 Monthly Summary speed addendum, decision 2).
        // ADR-083 2026-11-25 addendum, decision 6: late proof or a written reason, allowed on a closed month.
        Route::post('/evidence', [AccountingEvidenceController::class, 'store']);
        Route::get('/evidence/{evidence}/file', [AccountingEvidenceController::class, 'download']);
        // ADR-083 2026-12-07 addendum: the Accounting Overview, the section's landing page.
        Route::get('/overview', [AccountingOverviewController::class, 'show']);
        Route::get('/month-close', [MonthCloseController::class, 'show']);
        Route::post('/month-close', [MonthCloseController::class, 'store']);
        Route::post('/month-close/{close}/reopen', [MonthCloseController::class, 'reopen']);
        // ADR-083 2026-11-25 addendum, decision 1: the accountant's pack (Super Admin, like the rest of accounting).
        Route::post('/month-close/{close}/pack', [MonthCloseController::class, 'rebuildPack']);
        Route::get('/month-end-packs/{pack}/download', [MonthCloseController::class, 'downloadPack']);
        // ADR-083 2026-12-09 addendum, decisions 8 and 25: the accountant's codes and names, and the year end.
        Route::get('/chart-of-accounts', [ChartOfAccountsController::class, 'show']);
        Route::put('/chart-of-accounts', [ChartOfAccountsController::class, 'update']);
        Route::post('/cash-accounts', [MonthCloseController::class, 'storeCashAccount']);
        Route::patch('/cash-accounts/{cashAccount}', [MonthCloseController::class, 'updateCashAccount']);

        // ADR-083 2026-09-28 "Envelope Ledger" addendum — discretionary,
        // director-controlled budget tracking (Capital Rolling, Marketing
        // Budget, etc.), separate from the operational Transaction
        // Register above. /export must stay ABOVE /envelopes/{budgetEnvelope}
        // or it gets bound as an envelope id.
        Route::get('/envelopes', [BudgetEnvelopeController::class, 'index']);
        Route::post('/envelopes', [BudgetEnvelopeController::class, 'store']);
        Route::get('/envelopes/export', [BudgetEnvelopeController::class, 'export']);
        // Rename and/or archive/reactivate — never a hard delete, see UpdateBudgetEnvelopeRequest's own doc comment.
        Route::patch('/envelopes/{budgetEnvelope}', [BudgetEnvelopeController::class, 'update']);
        Route::get('/envelopes/{budgetEnvelope}/entries', [BudgetEnvelopeController::class, 'entries']);
        // ADR-083 2026-10-10 addendum: every action is one posting with typed lines.
        Route::post('/envelope-postings', [BudgetEnvelopeController::class, 'storePosting']);
        Route::post('/envelope-postings/{posting}/void', [BudgetEnvelopeController::class, 'voidPosting']);
        // ADR-118 V12: a KOL campaign's balance after a payment, previewed on the posting form.
        Route::get('/campaigns/{campaign}/payment-preview', [BudgetEnvelopeController::class, 'campaignPaymentPreview']);
        Route::get('/envelope-postings/{posting}/receipt', [BudgetEnvelopeController::class, 'downloadReceipt']);
    });

    // ADR-058 58b (RES-1..6) — admin Affiliate Management. Same
    // super_admin tier as Settings / Membership (platform-wide business
    // config, no supplier-integration dependency so deliberately not
    // under /middleware). The affiliate PORTAL auth (58a) is a separate
    // guard entirely, see the /affiliate prefix above.
    Route::middleware('admin.role:super_admin')->group(function () {
        Route::prefix('affiliates')->group(function () {
            Route::get('/', [AffiliateController::class, 'index']);
            Route::post('/', [AffiliateController::class, 'store']);
            Route::get('/{affiliate}', [AffiliateController::class, 'show']);
            Route::put('/{affiliate}', [AffiliateController::class, 'update']);
            Route::patch('/{affiliate}/status', [AffiliateController::class, 'updateStatus']);
            Route::delete('/{affiliate}', [AffiliateController::class, 'destroy']);

            // ADR-056 decision 8 — wholesale-tier assignment + fee actions.
            Route::post('/{affiliate}/tier', [AffiliateController::class, 'assignTier']);
            Route::post('/{affiliate}/tier/charge', [AffiliateController::class, 'chargeTierFee']);
            Route::post('/{affiliate}/tier/reactivate', [AffiliateController::class, 'reactivateSubscription']);

            // Staff logins + the set-password invite (58a's AffiliateInviteService).
            Route::post('/{affiliate}/users', [AffiliateController::class, 'storeUser']);
            Route::post('/{affiliate}/users/{affiliateUser}/resend-invite', [AffiliateController::class, 'resendInvite']);

            // RES-4 impersonation.
            Route::post('/{affiliate}/impersonate', [AffiliateImpersonationController::class, 'store']);

            // ADR-060 PR-5 — custom-domain break-glass. Read-only list is
            // folded into `show`; the single write path is affiliate
            // self-serve (or the founder via RES-4 impersonation). No
            // add-domain form here (addendum section F).
            Route::post('/{affiliate}/domains/{affiliateDomain}/recheck', [AffiliateController::class, 'recheckDomain']);
            Route::put('/{affiliate}/domains/{affiliateDomain}/payments-approval', [AffiliateController::class, 'updateDomainPaymentsApproval'])->middleware('mfa.stepup');
            Route::delete('/{affiliate}/domains/{affiliateDomain}', [AffiliateController::class, 'removeDomain']);
        });

        Route::get('/affiliate-impersonation-sessions', [AffiliateImpersonationController::class, 'index']);
        Route::post('/affiliate-impersonation-sessions/{impersonation_session}/end', [AffiliateImpersonationController::class, 'end']);

        // ADR-056 decision 1 — the affiliate_membership_tiers CRUD ladder.
        Route::prefix('affiliate-tiers')->group(function () {
            Route::get('/', [AffiliateMembershipTierController::class, 'index']);
            Route::post('/', [AffiliateMembershipTierController::class, 'store']);
            Route::put('/{affiliate_tier}', [AffiliateMembershipTierController::class, 'update']);
            Route::delete('/{affiliate_tier}', [AffiliateMembershipTierController::class, 'destroy']);
        });
    });

    // ADR-072/073 PR-B — admin Reseller (prepaid-wallet) account
    // management: register account, assign tier, activate/deactivate.
    // Same super_admin tier as Affiliate Management above. Distinct from
    // `Affiliate` (whitelabel storefront partner) — see ADR-072 decision 1.
    Route::middleware('admin.role:super_admin')->group(function () {
        // ADR-133 decision 6: reseller applications (the public KYC form's admin side).
        Route::prefix('partner-applications')->group(function () {
            Route::get('/settings', [PartnerApplicationController::class, 'settings']);
            Route::put('/settings', [PartnerApplicationController::class, 'updateSettings']);
            Route::get('/', [PartnerApplicationController::class, 'index']);
            Route::post('/invite', [PartnerApplicationController::class, 'invite']);
            Route::get('/{partnerApplication}', [PartnerApplicationController::class, 'show']);
            Route::post('/{partnerApplication}/send-link', [PartnerApplicationController::class, 'sendLink']);
            Route::post('/{partnerApplication}/decline', [PartnerApplicationController::class, 'decline']);
            Route::post('/{partnerApplication}/documents-reviewed', [PartnerApplicationController::class, 'documentsReviewed']);
            Route::delete('/{partnerApplication}', [PartnerApplicationController::class, 'destroy'])->middleware('mfa.stepup');
            Route::post('/{partnerApplication}/documents/{document}/link', [PartnerApplicationController::class, 'fileLink']);
        });

        // ADR-139 decisions 17, 18 (PR 4a): the reseller rebate. A ladder version needs the step-up.
        Route::prefix('rebate')->group(function () {
            Route::get('/ladders', [RebateController::class, 'ladders']);
            Route::post('/ladders', [RebateController::class, 'storeLadder'])->middleware('mfa.stepup');
            Route::get('/months/{year}/{month}', [RebateController::class, 'month'])->whereNumber(['year', 'month']);
            Route::get('/months/{year}/{month}/export', [RebateController::class, 'export'])->whereNumber(['year', 'month']);
        });

        Route::prefix('resellers')->group(function () {
            Route::get('/', [ResellerController::class, 'index']);
            // ADR-133 2026-11-01: a real reseller comes from an application (Invite directly or the
            // public form); the plain create was removed. Test accounts use /internal.
            Route::post('/internal', [ResellerController::class, 'storeInternal'])->middleware('mfa.stepup');
            Route::get('/{reseller}', [ResellerController::class, 'show']);
            Route::put('/{reseller}', [ResellerController::class, 'update']);
            Route::patch('/{reseller}/status', [ResellerController::class, 'updateStatus']);
            Route::put('/{reseller}/balance-cap', [ResellerController::class, 'updateBalanceCap'])->middleware('mfa.stepup');
            Route::post('/{reseller}/tier', [ResellerController::class, 'assignTier']);
            // ADR-131 decision 12 — the only way to remove a Reseller (no bare DELETE).
            Route::get('/{reseller}/close-check', [ResellerController::class, 'closeCheck']);
            Route::post('/{reseller}/close', [ResellerController::class, 'close'])->middleware('mfa.stepup');
            // ADR-139 decision 36: in or out of the rebate programme, recorded with a reason.
            Route::patch('/{reseller}/rebate-eligibility', [RebateController::class, 'updateEligibility'])->middleware('mfa.stepup');

            // PR-G — this account's portal login (ADR-072 decision 5),
            // mirrors AffiliateController's own staff-login actions.
            Route::post('/{reseller}/users', [ResellerController::class, 'storeUser']);
            Route::post('/{reseller}/users/{affiliateUser}/resend-invite', [ResellerController::class, 'resendInvite']);

            // ADR-073 decision 3(b) (PR-C) — admin manual-credit. Self-serve
            // CHIP top-up (decision 3a) deferred to whichever PR first gives
            // a Reseller its own entry point (see ADR-073's build addendum).
            Route::get('/{reseller}/wallet', [ResellerWalletController::class, 'index']);
            Route::post('/{reseller}/wallet/credit', [ResellerWalletController::class, 'credit'])->middleware('mfa.stepup');

            // ADR-074 decision 1 (PR-E) — issue/revoke a Reseller API
            // credential. The plaintext key is only ever in store()'s
            // response.
            Route::get('/{reseller}/api-keys', [ResellerApiKeyController::class, 'index']);
            Route::post('/{reseller}/api-keys', [ResellerApiKeyController::class, 'store']);
            Route::patch('/{reseller}/api-keys/{api_key}', [ResellerApiKeyController::class, 'update']);
            Route::delete('/{reseller}/api-keys/{api_key}', [ResellerApiKeyController::class, 'destroy']);

            // ADR-084 PR-3 decision 10 — support-side view/set/rotate/
            // disable of this Reseller's delivery webhook + its delivery
            // log. The reseller self-manages the same from the portal.
            Route::get('/{reseller}/webhook', [ResellerWebhookController::class, 'show']);
            Route::post('/{reseller}/webhook', [ResellerWebhookController::class, 'store']);
            Route::post('/{reseller}/webhook/rotate-secret', [ResellerWebhookController::class, 'rotateSecret']);
            Route::patch('/{reseller}/webhook/status', [ResellerWebhookController::class, 'updateStatus']);
            Route::delete('/{reseller}/webhook', [ResellerWebhookController::class, 'destroy']);
            Route::get('/{reseller}/webhook/deliveries', [ResellerWebhookController::class, 'deliveries']);

            // ADR-075 / PR-F build addendum decision 3 — link/unlink a
            // WhatsApp group to this Reseller account. The pending list
            // (below) is platform-wide and shared with suppliers.
            Route::get('/{reseller}/whatsapp-groups', [ResellerWhatsAppGroupController::class, 'index']);
            Route::post('/{reseller}/whatsapp-groups', [ResellerWhatsAppGroupController::class, 'store']);
            Route::patch('/{reseller}/whatsapp-groups/{group}/status', [ResellerWhatsAppGroupController::class, 'updateStatus']);
        });

        Route::get('/whatsapp-groups/pending', WhatsAppPendingLinkController::class);

        // ADR-125 decision 60 — Admin → Partners → Suppliers: a manual
        // supplier's WhatsApp group, reply SLA and active switch. Creating
        // one and its funding mode stay in middleware/suppliers.
        Route::prefix('partner-suppliers')->group(function () {
            Route::get('/', [PartnerSupplierController::class, 'index']);
            Route::post('/{supplier}/whatsapp-group', [PartnerSupplierController::class, 'linkGroup']);
            Route::patch('/{supplier}/whatsapp-group/{group}/status', [PartnerSupplierController::class, 'updateGroupStatus']);
            Route::patch('/{supplier}/sla', [PartnerSupplierController::class, 'updateSla']);
            Route::patch('/{supplier}/status', [PartnerSupplierController::class, 'updateStatus']);
        });

        // ADR-073 decision 1 — the reseller_tiers CRUD ladder.
        Route::prefix('reseller-tiers')->group(function () {
            Route::get('/', [ResellerTierController::class, 'index']);
            Route::post('/', [ResellerTierController::class, 'store']);
            Route::put('/{reseller_tier}', [ResellerTierController::class, 'update']);
            Route::delete('/{reseller_tier}', [ResellerTierController::class, 'destroy']);
        });

        Route::get('/wallet-topup-receipts/{walletTopupReceipt}/download', [ResellerWalletController::class, 'downloadReceipt']);
    });

    // ADR-029 — SEO Management: Overview, Global Settings/Meta
    // Templates (one table, decision 2), Game SEO (decision 11),
    // Redirects (decision 3/9), Scripts (addendum 2 decision 13),
    // Crawler (addendum 2 decision 14). Same tier as Settings above —
    // decision 6, no affiliate self-service portal yet.
    Route::middleware('admin.role:super_admin')->prefix('seo')->group(function () {
        Route::get('/overview', [AdminSeoController::class, 'overview']);
        Route::get('/settings', [AdminSeoController::class, 'settings']);
        Route::put('/settings', [AdminSeoController::class, 'updateSettings']);
        // ADR-154 PR 7b-3 addendum: each foreign region's SEO text.
        Route::get('/regions', [AdminSeoController::class, 'regions']);
        Route::put('/regions/{region}', [AdminSeoController::class, 'updateRegion']);

        Route::get('/games', [GameSeoController::class, 'index']);
        Route::get('/games/{game}', [GameSeoController::class, 'show']);
        Route::put('/games/{game}', [GameSeoController::class, 'update']);
        // ADR-140 decision 6 and its 2026-12-17 addendum: one locale's content.
        Route::put('/games/{game}/content/{locale}', [GameContentController::class, 'update'])
            ->whereIn('locale', Region::locales());

        Route::get('/redirects', [RedirectController::class, 'index']);
        Route::post('/redirects', [RedirectController::class, 'store']);
        Route::put('/redirects/{redirect}', [RedirectController::class, 'update']);
        Route::delete('/redirects/{redirect}', [RedirectController::class, 'destroy']);
        // ADR-120 decision 13: platform-wide FAQ.
        Route::get('/faqs', [FaqController::class, 'index']);
        Route::post('/faqs', [FaqController::class, 'store']);
        Route::put('/faqs/{faq}', [FaqController::class, 'update']);
        Route::delete('/faqs/{faq}', [FaqController::class, 'destroy']);

        // ADR-101 decision 9: reverses ADR-029 addendum 2 decision 13 —
        // admin-authored free-text <script> injection (`/scripts` CRUD,
        // SeoScriptController) removed. It defeated any CSP allowlist by
        // design; GA/fb_pixel_id/tiktok_pixel_id (AffiliateSeoSettings,
        // above) already cover the only three vendors this was ever
        // actually used for. The dead `seo_scripts` table and model were
        // dropped by ADR-151 decision 18.

        Route::get('/crawler-rules', [CrawlerRuleController::class, 'index']);
        Route::post('/crawler-rules', [CrawlerRuleController::class, 'store']);
        Route::put('/crawler-rules/{crawler_rule}', [CrawlerRuleController::class, 'update']);
        Route::delete('/crawler-rules/{crawler_rule}', [CrawlerRuleController::class, 'destroy']);
    });

    // ADR-039 decision 9/10 — Database Backups: unified run history
    // (BAK-1/2), manual "Backup Now" trigger (BAK-3), download/delete
    // (BAK-4). Super Admin only, same tier as Settings/Price Sync — no
    // restore endpoint anywhere here (decision 5, CLI/artisan-only).
    Route::middleware('admin.role:super_admin')->prefix('middleware/backups')->group(function () {
        Route::get('/', [BackupController::class, 'index']);
        Route::get('/stats', [BackupController::class, 'stats']);
        Route::post('/', [BackupController::class, 'store']);
        Route::get('/{backup_run}', [BackupController::class, 'show']);
        Route::get('/{backup_run}/download', [BackupController::class, 'download']);
        Route::delete('/{backup_run}', [BackupController::class, 'destroy']);
    });

    // ADR-048 addendum — mints a short-lived (5 min) signed URL that
    // bootstraps the one `web`-guard session this backend ever creates
    // (OpsAccessController's own doc comment has the full story). Super
    // Admin only, same tier as every other /middleware/* route.
    Route::middleware('admin.role:super_admin')->prefix('middleware/ops')->group(function () {
        Route::post('/{target}/link', [OpsAccessController::class, 'mint']);
    });

    // SET-7/SET-11 — Payment Methods: per-channel activation/fee/gateway
    // management, replaces the config/checkout.php stopgap.
    // Super Admin only — payment gateway config, per PRD §3; fixed 2026-08-14.
    Route::middleware('admin.role:super_admin')->prefix('middleware/payment-methods')->group(function () {
        Route::get('/', [PaymentMethodController::class, 'index']);
        Route::patch('/{payment_method}/status', [PaymentMethodController::class, 'updateStatus']);
        Route::patch('/{payment_method}/fee', [PaymentMethodController::class, 'updateFee']);
        Route::patch('/{payment_method}/surfaces', [PaymentMethodController::class, 'updateSurfaces']);
        Route::patch('/{payment_method}/window', [PaymentMethodController::class, 'updateWindow']);
        Route::post('/{payment_method}/test', [PaymentMethodController::class, 'test']);
        Route::post('/{payment_method}/preview', [PaymentMethodController::class, 'preview']);
    });

    // MUI-5 — Validators: admin-created profiles, each bound to a real
    // backend implementation via `key` (PlayerValidatorRegistry).
    // Region-routing mappings are nested under the profile they
    // belong to, not a flat list — see PlayerValidatorProfileController's
    // doc comment for why (founder correction, 2026-07-25).
    // Super Admin only — supplier validator config, per PRD §3; fixed 2026-08-14.
    Route::middleware('admin.role:super_admin')->prefix('middleware/validators')->group(function () {
        Route::get('/', [PlayerValidatorProfileController::class, 'index']);
        Route::get('/available-keys', [PlayerValidatorProfileController::class, 'availableKeys']);
        Route::post('/', [PlayerValidatorProfileController::class, 'store']);
        Route::put('/{validator}', [PlayerValidatorProfileController::class, 'update']);
        Route::delete('/{validator}', [PlayerValidatorProfileController::class, 'destroy']);
        Route::post('/{validator}/test', [PlayerValidatorProfileController::class, 'test']);

        Route::post('/{validator}/mappings', [PlayerRegionMappingController::class, 'store']);
        Route::put('/{validator}/mappings/{mapping}', [PlayerRegionMappingController::class, 'update']);
        Route::delete('/{validator}/mappings/{mapping}', [PlayerRegionMappingController::class, 'destroy']);
    });

    // IMG-1/IMG-2 — Image Gallery: upload/browse/search/delete, feeds
    // Game.image_url / HeroSlide.image_url via copy-URL (see
    // GalleryImageController's doc comment).
    Route::middleware('admin.role:super_admin,admin')->prefix('gallery/images')->group(function () {
        Route::get('/', [GalleryImageController::class, 'index']);
        Route::post('/', [GalleryImageController::class, 'store']);
        Route::get('/{gallery_image}/references', [GalleryImageController::class, 'references']);
        Route::delete('/{gallery_image}', [GalleryImageController::class, 'destroy']);
    });

    // Hero Banner admin CRUD (docs/prd.md §14/§15 backlog).
    Route::middleware('admin.role:super_admin,admin')->prefix('hero-slides')->group(function () {
        Route::get('/', [AdminHeroSlideController::class, 'index']);
        Route::post('/', [AdminHeroSlideController::class, 'store']);
        Route::put('/{hero_slide}', [AdminHeroSlideController::class, 'update']);
        Route::patch('/{hero_slide}/status', [AdminHeroSlideController::class, 'updateStatus']);
        Route::delete('/{hero_slide}', [AdminHeroSlideController::class, 'destroy']);
    });

    // GAME-1..5/6/7 — Admin Games & Packages management.
    Route::middleware('admin.role:super_admin,admin')->group(function () {
        Route::get('/games', [GameController::class, 'index']);
        Route::post('/games', [GameController::class, 'store']);
        Route::post('/games/reorder', [GameController::class, 'reorder']);
        Route::put('/games/{game}/credential-schema', [GameController::class, 'updateCredentialSchema']);
        Route::get('/games/{game}', [GameController::class, 'show']);
        Route::put('/games/{game}', [GameController::class, 'update']);
        Route::delete('/games/{game}', [GameController::class, 'destroy']);
        Route::get('/games/{game}/packages', [GameController::class, 'packages']);
        Route::get('/packages/{package}/price-history', [PackageController::class, 'priceHistory']);

        // ADR-126 F1: joki keeps its own packages.
        Route::middleware('not.joki')->group(function () {
            Route::post('/games/{game}/packages/combo', [PackageController::class, 'storeCombo']);
            Route::post('/games/{game}/packages/manual', [PackageController::class, 'storeManual']);

            Route::put('/packages/{package}', [PackageController::class, 'update']);
            Route::patch('/packages/{package}/markup', [PackageController::class, 'updateMarkup']);
            Route::patch('/packages/{package}/cost', [PackageController::class, 'updateCost']);
            Route::patch('/packages/{package}/status', [PackageController::class, 'updateStatus']);
            Route::patch('/packages/{package}/denomination', [PackageController::class, 'updateDenomination']);
            Route::patch('/packages/{package}/catalog-code', [PackageController::class, 'updateCatalogCode']);
            Route::patch('/packages/{package}/combo-override', [PackageController::class, 'updateComboOverride']);
            Route::delete('/packages/{package}', [PackageController::class, 'destroy']);
        });
    });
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
// addendum; limiters in AppServiceProvider).
Route::prefix('reseller/v1')->middleware(EnsureResellerApiKey::class)->group(function () {
    Route::middleware('throttle:reseller-api-reads')->group(function () {
        Route::get('/catalog', [ResellerApiCatalogController::class, 'index']);
        Route::get('/balance', [ResellerApiBalanceController::class, 'show']);
        Route::get('/orders', [ResellerApiOrderController::class, 'index']);
        Route::get('/orders/{orderNumber}', [ResellerApiOrderController::class, 'show']);
    });
    Route::post('/orders', [ResellerApiOrderController::class, 'store'])->middleware('throttle:reseller-api-orders');
});
