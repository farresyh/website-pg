<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Withdrawal\CompleteWithdrawalRequest;
use App\Http\Requests\Withdrawal\RejectWithdrawalRequest;
use App\Http\Requests\Withdrawal\UpdateTransferFeeRequest;
use App\Models\Affiliate;
use App\Models\Withdrawal;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Affiliate\AffiliateWithdrawalService;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalPayoutService;
use App\Services\Withdrawal\WithdrawalPresenter;
use App\Services\Withdrawal\WithdrawalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WTH-1..5 — reviews withdrawal requests (the platform opens one per affiliate
 * each month, ADR-132). The platform owner no longer requests one here
 * (ADR-083 2026-10-10 addendum, decision 17): money leaving to a director
 * is an Envelope Ledger repayment or dividend.
 */
class WithdrawalController extends Controller
{
    public function __construct(private readonly LedgerService $ledger) {}

    /**
     * ADR-148 W10: one owner's tickets: affiliates on the PekanGame Withdrawals page (the
     * default), clippers on the PekanClip Payouts page.
     */
    public function index(Request $request): JsonResponse
    {
        $owner = $request->query('owner_type') === LedgerOwnerType::Clipper->value ? LedgerOwnerType::Clipper : LedgerOwnerType::Affiliate;
        $withdrawals = Withdrawal::query()->where('owner_type', $owner->value)->orderBy('created_at', 'desc')->get();

        $stats = collect(WithdrawalStatus::cases())->mapWithKeys(function (WithdrawalStatus $status) use ($withdrawals) {
            $matching = $withdrawals->where('status', $status);

            return [$status->value => [
                'count' => $matching->count(),
                'total' => (int) $matching->sum('amount'),
            ]];
        });

        return response()->json([
            'stats' => $stats,
            'withdrawals' => WithdrawalPresenter::rows($withdrawals)->values(),
        ]);
    }

    /** ADR-132 decision 10: affiliates left without a ticket this month, and stale Pending tickets. */
    public function payoutRun(AffiliateWithdrawalService $payouts): JsonResponse
    {
        return response()->json($payouts->worklist());
    }

    /** WTH-5, ADR-148 S14: `WithdrawalPayoutService::approve()` (a clipper ticket is re-planned first). */
    public function approve(Request $request, Withdrawal $withdrawal, WithdrawalPayoutService $payouts): JsonResponse
    {
        return response()->json($payouts->approve($withdrawal, $request->user())->fresh());
    }

    public function reject(RejectWithdrawalRequest $request, Withdrawal $withdrawal, WithdrawalPayoutService $payouts): JsonResponse
    {
        return response()->json($payouts->reject($withdrawal, $request->user(), $request->validated('admin_note'))->fresh());
    }

    /** ADR-083 2026-11-25 addendum, decision 7; ADR-148 S15, S16: `WithdrawalPayoutService::recordPayout()` is the one writer. */
    public function complete(CompleteWithdrawalRequest $request, Withdrawal $withdrawal, WithdrawalPayoutService $payouts): JsonResponse
    {
        $fee = $request->validated('transfer_fee_sen');
        $paid = $payouts->recordPayout($withdrawal, $request->user(), $request->validated('transferred_on'), $request->validated('bank_reference'), $request->file('proof'), $fee === null ? null : (int) $fee);

        return response()->json($paid->fresh());
    }

    /** ADR-148 decision 39: the TT fee on a Pending clipper ticket, audited. */
    public function updateTransferFee(UpdateTransferFeeRequest $request, Withdrawal $withdrawal, WithdrawalPayoutService $payouts): JsonResponse
    {
        return response()->json($payouts->updateTransferFee($withdrawal, (int) $request->validated('transfer_fee_sen'), $request->user())->fresh());
    }

    public function downloadProof(Withdrawal $withdrawal): StreamedResponse
    {
        $path = $withdrawal->proof_path ?? abort(404);

        return Storage::disk(config('filesystems.accounting_disk'))->download($path, "withdrawal-{$withdrawal->id}-payout-proof.".pathinfo($path, PATHINFO_EXTENSION));
    }

    /** ADR-152 decision 7: the statement of the month a monthly ticket pays (`payout_period` − 1). */
    public function downloadStatement(Withdrawal $withdrawal, string $format, AffiliateStatementService $statements): Response
    {
        if ($withdrawal->owner_type !== LedgerOwnerType::Affiliate->value || $withdrawal->payout_period === null) {
            abort(404);
        }
        $affiliate = Affiliate::withTrashed()->findOrFail($withdrawal->owner_id);

        return $statements->download($affiliate, CarbonImmutable::parse($withdrawal->payout_period.'-01')->subMonthNoOverflow()->format('Y-m'), $format);
    }
}
