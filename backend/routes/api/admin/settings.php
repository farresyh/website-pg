<?php

use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\McpSettingsController;
use App\Http\Controllers\Admin\SettingsController;
use Illuminate\Support\Facades\Route;

/*
| Settings and admin users. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

// AUTH-4 — Super Admin only, per PRD §3 Users & Roles.
Route::middleware('admin.role:super_admin')->prefix('admin-users')->group(function () {
    Route::get('/', [AdminUserController::class, 'index']);
    Route::post('/', [AdminUserController::class, 'store'])->middleware('mfa.stepup');
    Route::put('/{admin_user}', [AdminUserController::class, 'update'])->middleware('mfa.stepup');
    Route::patch('/{admin_user}/status', [AdminUserController::class, 'updateStatus'])->middleware('mfa.stepup');
    Route::patch('/{admin_user}/require-mfa', [AdminUserController::class, 'requireMfa']);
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
    // ADR-159 decision 17: ordering in the reseller portal, for everyone.
    Route::put('/portal-ordering', [SettingsController::class, 'updatePortalOrdering'])->middleware('mfa.stepup');
    // ADR-141 decisions 13 and 18: the Night Market switch and its price settings.
    Route::put('/night-market-policy', [SettingsController::class, 'updateNightMarketPolicy'])->middleware('mfa.stepup');
    // ADR-155 decision 14: the admin MCP switch, behind step-up; Revoke needs none.
    Route::get('/mcp', [McpSettingsController::class, 'show']);
    Route::put('/mcp', [McpSettingsController::class, 'update'])->middleware('mfa.stepup');
    Route::delete('/mcp/agents/{clientId}', [McpSettingsController::class, 'revoke']);
    Route::post('/platform/bulk-markup', [SettingsController::class, 'bulkMarkup']);
});
