<?php

use App\Http\Controllers\Admin\BlacklistController;
use App\Http\Controllers\Admin\CsAnswersController;
use App\Http\Controllers\Admin\CsAssistantSettingsController;
use App\Http\Controllers\Admin\CsEvalController;
use App\Http\Controllers\Admin\CsHandoverController;
use App\Http\Controllers\Admin\CsKnowledgeController;
use App\Http\Controllers\Admin\MembershipController as AdminMembershipController;
use App\Http\Controllers\Admin\MembershipPlanController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Admin\VoucherController;
use App\Services\Region\Region;
use Illuminate\Support\Facades\Route;

/*
| Vouchers, reviews, blacklist, membership and CS knowledge. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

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
    // ADR-158: what an affiliate's balance can still pay, for the create form.
    Route::get('/affiliates/{affiliate}/available', [VoucherController::class, 'availableBalance']);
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
    // ADR-136 decision 33: the assistant's settings, and what it answered.
    Route::get('/assistant-settings', [CsAssistantSettingsController::class, 'show']);
    Route::put('/assistant-settings', [CsAssistantSettingsController::class, 'update']);
    Route::get('/answers', [CsAnswersController::class, 'index']);
    Route::patch('/answers/{draft}/wrong', [CsAnswersController::class, 'mark']);
    // ADR-136 2026-12-26 addendum, decisions 8 and 9: chats waiting for staff, and the group told about them.
    Route::get('/handovers', [CsHandoverController::class, 'index']);
    Route::post('/handovers/{handover}/give-back', [CsHandoverController::class, 'giveBack']);
    Route::get('/staff-groups', [CsHandoverController::class, 'groups']);
    Route::post('/staff-groups', [CsHandoverController::class, 'linkGroup']);
    Route::patch('/staff-groups/{group}/status', [CsHandoverController::class, 'updateGroupStatus']);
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
