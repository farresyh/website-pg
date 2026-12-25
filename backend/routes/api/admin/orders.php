<?php

use App\Http\Controllers\Admin\JokiAdminController;
use App\Http\Controllers\Admin\JokiAssignmentController;
use App\Http\Controllers\Admin\ManualQueueController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\OrderCredentialController;
use Illuminate\Support\Facades\Route;

/*
| Orders, customer logins, joki and the manual queue. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

// ORD-1..7 — list + detail, plus retryDelivery (ORD-7's resolve
// action, ADR-014). Makes a real order's outcome visible in the
// Admin Panel and gives an operator a way to act on a failure.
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

// ADR-102 2026-12-01 addendum — the one exit from delivered: it undoes money, so super admin only.
Route::middleware('admin.role:super_admin')->prefix('orders')->group(function () {
    Route::post('/{order}/reopen-after-late-failure', [OrderController::class, 'reopenAfterLateFailure']);
});

// ADR-124 decisions 5 and 6: a customer's game login. Super Admin only,
// behind step-up; the reveal limit runs after step-up so a step-up
// prompt doesn't spend it.
Route::middleware(['admin.role:super_admin', 'mfa.stepup'])->prefix('orders/{order}/credentials')->group(function () {
    Route::post('/reveal', [OrderCredentialController::class, 'reveal'])->middleware('throttle:credential-reveal');
    Route::put('/', [OrderCredentialController::class, 'replace']);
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
