<?php

use App\Http\Controllers\Admin\AccountingEvidenceController;
use App\Http\Controllers\Admin\AccountingOverviewController;
use App\Http\Controllers\Admin\AccountingTaskController;
use App\Http\Controllers\Admin\BudgetEnvelopeController;
use App\Http\Controllers\Admin\ChartOfAccountsController;
use App\Http\Controllers\Admin\GatewayPayoutController;
use App\Http\Controllers\Admin\MonthCloseController;
use App\Http\Controllers\Admin\PaymentSettlementController;
use App\Http\Controllers\Admin\SupplierBalanceReadingController;
use App\Http\Controllers\Admin\SupplierTransferController;
use App\Http\Controllers\Admin\TransactionRegisterController;
use App\Http\Controllers\Admin\WithdrawalController;
use Illuminate\Support\Facades\Route;

/*
| Withdrawals and Accounting. Included from routes/api.php inside its admin group (`auth:sanctum` + `admin.session`).
*/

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

// ADR-083 decision 2 (PR-1) — "Record Supplier Transfer": the supplier
// funding ledger. Deliberately under /accounting, not /middleware —
// this is a bookkeeping action (money we sent to fund a supplier's
// account), not a supplier-integration one, same reasoning as
// Membership. Nested under {supplier} like the reseller wallet
// is under {reseller}.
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
    // Its 2026-12-29 addendum, decision 15: the overview, month-close, export and statement routes answer 202 with one of these when the work is long.
    Route::get('/tasks/{task}', [AccountingTaskController::class, 'show']);
    Route::get('/tasks/{task}/file', [AccountingTaskController::class, 'file']);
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
