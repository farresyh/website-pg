<?php

use App\Http\Controllers\Admin\PartnerApplicationController;
use App\Http\Controllers\Affiliate\AffiliateAuthController;
use App\Http\Controllers\Affiliate\DashboardController as AffiliateDashboardController;
use App\Http\Controllers\Affiliate\DomainController as AffiliateDomainController;
use App\Http\Controllers\Affiliate\EarningsController as AffiliateEarningsController;
use App\Http\Controllers\Affiliate\EventPromoController as AffiliateEventPromoController;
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
use App\Http\Controllers\Auth\PortalEmailCodeController;
use App\Http\Controllers\Onboarding\PartnerApplicationController as OnboardingApplicationController;
use App\Http\Controllers\ResellerPortal\ApiKeyController as ResellerPortalApiKeyController;
use App\Http\Controllers\ResellerPortal\BotStatusController as ResellerPortalBotStatusController;
use App\Http\Controllers\ResellerPortal\OnboardingController as ResellerPortalOnboardingController;
use App\Http\Controllers\ResellerPortal\OrderController as ResellerPortalOrderController;
use App\Http\Controllers\ResellerPortal\OrderingController as ResellerPortalOrderingController;
use App\Http\Controllers\ResellerPortal\ProfileController as ResellerPortalProfileController;
use App\Http\Controllers\ResellerPortal\RebateController as ResellerPortalRebateController;
use App\Http\Controllers\ResellerPortal\WalletController as ResellerPortalWalletController;
use App\Http\Controllers\ResellerPortal\WalletReceiptController as ResellerPortalWalletReceiptController;
use App\Http\Controllers\ResellerPortal\WebhookController as ResellerPortalWebhookController;
use Illuminate\Support\Facades\Route;

/*
| The partner portal's API: the public reseller application, the affiliate portal and the reseller portal. Included from routes/api.php.
*/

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

// ADR-058 (58a) — affiliate portal auth, on the separate `affiliate`
// Sanctum guard (config/auth.php). Own throttle buckets from day one:
// per the lesson in routes/api.php every throttle:N route needs its own prefix or
// it silently shares one per-IP bucket with every other prefixless one.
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
            // ADR-158 decision 15: the promos its balance pays for, and what is free of it.
            Route::get('/event-promos', [AffiliateEventPromoController::class, 'index']);
            // ADR-149: the portal Reports page.
            Route::get('/reports', [AffiliateReportController::class, 'show']);
            Route::get('/subscription', [AffiliateSubscriptionController::class, 'show']);

            // ADR-059 (59c) — write surface: profile bank details + WTH-1..5
            // request side (approval stays admin) + the portal "Exit
            // impersonation" close.
            Route::get('/profile', [AffiliateProfileController::class, 'show']);
            Route::put('/profile', [AffiliateProfileController::class, 'update']);
            // ADR-159 2026-12-29 addendum: the payout bank account, and the emailed code it asks
            // for. An admin impersonating the login reaches none of the three.
            Route::middleware('portal.own')->group(function () {
                Route::put('/profile/bank', [AffiliateProfileController::class, 'updateBank'])->middleware('portal.code:each');
                Route::post('/email-code', [PortalEmailCodeController::class, 'store'])->middleware('throttle:5,1,affiliate-email-code');
                Route::post('/email-code/verify', [PortalEmailCodeController::class, 'verify'])->middleware('throttle:10,1,affiliate-email-code-verify');
            });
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
// never a parallel auth mechanism.
Route::prefix('reseller-portal')->middleware(['auth:affiliate', 'account.type:reseller'])->group(function () {
    // ADR-159 decision 4: the emailed code that `portal.code` routes ask for.
    Route::post('/email-code', [PortalEmailCodeController::class, 'store'])->middleware('throttle:5,1,reseller-email-code');
    Route::post('/email-code/verify', [PortalEmailCodeController::class, 'verify'])->middleware('throttle:10,1,reseller-email-code-verify');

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

    // ADR-159 decisions 10 to 17: ordering, closed until an admin opens it.
    Route::get('/ordering', [ResellerPortalOrderingController::class, 'show']);
    Route::get('/ordering/catalog', [ResellerPortalOrderingController::class, 'catalog']);
    Route::post('/ordering/quote', [ResellerPortalOrderingController::class, 'quote'])->middleware('throttle:20,1,reseller-order-quote');
    Route::post('/orders', [ResellerPortalOrderingController::class, 'store'])->middleware(['throttle:20,1,reseller-order-place', 'portal.code:once']);
    Route::get('/orders', [ResellerPortalOrderController::class, 'index']);
    Route::get('/orders/{orderNumber}', [ResellerPortalOrderController::class, 'show']);

    Route::get('/profile', [ResellerPortalProfileController::class, 'show']);
    Route::get('/onboarding', [ResellerPortalOnboardingController::class, 'show']);
    // ADR-075 2026-11-14 addendum, decision 4: the portal's "bot degraded" banner.
    Route::get('/bot-status', [ResellerPortalBotStatusController::class, 'show']);

    // Keys (capped, PR-G planning addendum decision 7) and the delivery webhook
    // (ADR-084 PR-3 decision 4/10): URL, secret shown once, on/off, delivery log.
    // Admin has the same for support (`/admin/resellers/{reseller}/api-keys*`, `/webhook*`).
    // ADR-161 decision 7: the same routes again for test mode, where a key spends
    // play money and a webhook carries made-up orders, so no emailed code is asked.
    $keysAndWebhook = function (bool $isTest): void {
        $code = $isTest ? [] : ['portal.code:each'];

        Route::get('/api-keys', [ResellerPortalApiKeyController::class, 'index'])->defaults('is_test', $isTest);
        Route::post('/api-keys', [ResellerPortalApiKeyController::class, 'store'])->defaults('is_test', $isTest)->middleware($code);
        Route::patch('/api-keys/{api_key}', [ResellerPortalApiKeyController::class, 'update'])->defaults('is_test', $isTest)->middleware($code);
        Route::delete('/api-keys/{api_key}', [ResellerPortalApiKeyController::class, 'destroy'])->defaults('is_test', $isTest);

        Route::get('/webhook', [ResellerPortalWebhookController::class, 'show'])->defaults('is_test', $isTest);
        Route::post('/webhook', [ResellerPortalWebhookController::class, 'store'])->defaults('is_test', $isTest)->middleware($code);
        Route::post('/webhook/rotate-secret', [ResellerPortalWebhookController::class, 'rotateSecret'])->defaults('is_test', $isTest)->middleware($code);
        Route::patch('/webhook/status', [ResellerPortalWebhookController::class, 'updateStatus'])->defaults('is_test', $isTest);
        Route::delete('/webhook', [ResellerPortalWebhookController::class, 'destroy'])->defaults('is_test', $isTest);
        Route::get('/webhook/deliveries', [ResellerPortalWebhookController::class, 'deliveries'])->defaults('is_test', $isTest);
    };

    $keysAndWebhook(false);

    Route::prefix('test-mode')->group(fn () => $keysAndWebhook(true));
});
