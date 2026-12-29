<?php

use App\Http\Controllers\Admin\AffiliateController;
use App\Http\Controllers\Admin\AffiliateImpersonationController;
use App\Http\Controllers\Admin\AffiliateMembershipTierController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\ClipReviewController;
use App\Http\Controllers\Admin\ClipTermsController;
use App\Http\Controllers\Admin\EventPromoController;
use App\Http\Controllers\Admin\PartnerApplicationController;
use App\Http\Controllers\Admin\PartnerSupplierController;
use App\Http\Controllers\Admin\PekanClipController;
use App\Http\Controllers\Admin\RebateController;
use App\Http\Controllers\Admin\ResellerApiKeyController;
use App\Http\Controllers\Admin\ResellerController;
use App\Http\Controllers\Admin\ResellerTierController;
use App\Http\Controllers\Admin\ResellerWalletController;
use App\Http\Controllers\Admin\ResellerWebhookController;
use App\Http\Controllers\Admin\ResellerWhatsAppGroupController;
use App\Http\Controllers\Admin\WhatsAppPendingLinkController;
use Illuminate\Support\Facades\Route;

/*
| Affiliates, resellers, manual suppliers' partner page, campaigns and PekanClip. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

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
    // ADR-158: the page's second tab. `check` stays above `{eventPromo}`.
    Route::get('/event-promos', [EventPromoController::class, 'index']);
    Route::post('/event-promos', [EventPromoController::class, 'store']);
    Route::get('/event-promos/check', [EventPromoController::class, 'check']);
    Route::get('/event-promos/{eventPromo}', [EventPromoController::class, 'show']);
    Route::patch('/event-promos/{eventPromo}', [EventPromoController::class, 'update']);
    Route::post('/event-promos/{eventPromo}/end', [EventPromoController::class, 'end']);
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

// ADR-058 58b (RES-1..6) — admin Affiliate Management. Same
// super_admin tier as Settings / Membership (platform-wide business
// config, no supplier-integration dependency so deliberately not
// under /middleware). The affiliate PORTAL auth (58a) is a separate
// guard entirely, see the /affiliate prefix in routes/api/partners.php.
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
        // ADR-159 decision 8: end the 24-hour wait after a password reset early.
        Route::post('/{affiliate}/users/{affiliateUser}/release-hold', [AffiliateController::class, 'releaseHold'])->middleware(['admin.role:super_admin', 'mfa.stepup']);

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
        // ADR-159 decision 17: ordering in the portal, for this one reseller.
        Route::put('/{reseller}/portal-ordering', [ResellerController::class, 'updatePortalOrdering'])->middleware('mfa.stepup');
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
        // ADR-159 decision 8: end the 24-hour wait after a password reset early.
        Route::post('/{reseller}/users/{affiliateUser}/release-hold', [ResellerController::class, 'releaseHold'])->middleware(['admin.role:super_admin', 'mfa.stepup']);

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
