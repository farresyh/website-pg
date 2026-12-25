<?php

use App\Http\Controllers\Admin\CustomerAnalyticsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\ReportAssistantController;
use App\Http\Controllers\Admin\ReportController;
use Illuminate\Support\Facades\Route;

/*
| Dashboard, Reports and Customer Analytics. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

// DASH-1..6 (ADR-045) — same read-only-overview role tier as
// Reports, no reason to restrict further.
Route::middleware('admin.role:super_admin,admin')->prefix('dashboard')->group(function () {
    Route::get('/health', [DashboardController::class, 'health']);
    Route::get('/supplier-buffers', [DashboardController::class, 'supplierBuffers']);
});

// RPT-1..3 — see ReportService's doc comment for the grilled/pinned
// sales & profit definitions. Same role tier as Orders/Withdrawals:
// both already expose profit fields, Reports is read-only on top.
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
Route::middleware('admin.role:super_admin')->prefix('reports/assistant')->group(function () {
    Route::post('/ask', [ReportAssistantController::class, 'ask']);
});

Route::middleware('admin.role:super_admin,admin')->prefix('customer-analytics')->group(function () {
    Route::get('/summary', [CustomerAnalyticsController::class, 'summary']);
    Route::get('/customers', [CustomerAnalyticsController::class, 'customers']);
    Route::get('/customers/{email}', [CustomerAnalyticsController::class, 'show']);
    Route::get('/export', [CustomerAnalyticsController::class, 'export']);
});
