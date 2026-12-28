<?php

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
use App\Http\Controllers\Middleware\SandboxWalletController;
use App\Http\Controllers\Middleware\SellerOptimizerController;
use App\Http\Controllers\Middleware\SupplierController;
use App\Http\Controllers\Middleware\SupplierProductController;
use App\Http\Controllers\Middleware\TrackingCredentialController;
use App\Http\Controllers\Middleware\WhatsAppOutboxController;
use Illuminate\Support\Facades\Route;

/*
| The /middleware area: suppliers, gateways, price sync, validators, backups, tools. Super admin only. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

// ADR-018 and ADR-160: test orders, on the services a real order uses, with a
// simulated supplier and play money. Every action refuses a real order.
Route::middleware('admin.role:super_admin')->prefix('middleware/sandbox')->group(function () {
    Route::get('/', [SandboxOrderController::class, 'index']);
    Route::post('/', [SandboxOrderController::class, 'store']);
    Route::delete('/', [SandboxOrderController::class, 'destroyAll']);
    Route::get('/balances', [SandboxWalletController::class, 'index']);
    Route::put('/balances/{reseller}', [SandboxWalletController::class, 'update']);
    Route::whereNumber('order')->prefix('{order}')->group(function () {
        Route::get('/', [SandboxOrderController::class, 'show']);
        Route::delete('/', [SandboxOrderController::class, 'destroy']);
        Route::get('/resend-options', [SandboxOrderController::class, 'resendOptions']);
        Route::post('/advance', [SandboxOrderController::class, 'advance']);
        Route::post('/replay', [SandboxOrderController::class, 'replay']);
        Route::post('/refund', [SandboxOrderController::class, 'refund']);
        Route::post('/mark-delivered', [SandboxOrderController::class, 'markDelivered']);
        Route::post('/confirm-failed', [SandboxOrderController::class, 'confirmFailed']);
    });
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
