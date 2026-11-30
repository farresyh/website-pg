<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Withdrawal\CompleteWithdrawalRequest;
use App\Http\Requests\Withdrawal\RejectWithdrawalRequest;
use App\Models\Affiliate;
use App\Models\Withdrawal;
use App\Services\Affiliate\AffiliateStatementService;
use App\Services\Affiliate\AffiliateWithdrawalService;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Ledger\LedgerOwnerType;
use App\Services\Ledger\LedgerService;
use App\Services\Withdrawal\WithdrawalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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

    public function index(): JsonResponse
    {
        $withdrawals = Withdrawal::query()->orderBy('created_at', 'desc')->get();

        $stats = collect(WithdrawalStatus::cases())->mapWithKeys(function (WithdrawalStatus $status) use ($withdrawals) {
            $matching = $withdrawals->where('status', $status);

            return [$status->value => [
                'count' => $matching->count(),
                'total' => (int) $matching->sum('amount'),
            ]];
        });

        $approvedByOwner = Withdrawal::query()
            ->where('owner_type', LedgerOwnerType::Affiliate->value)
            ->whereIn('owner_id', $withdrawals->where('owner_type', LedgerOwnerType::Affiliate->value)->pluck('owner_id')->unique())
            ->whereIn('status', [WithdrawalStatus::Approved->value, WithdrawalStatus::Completed->value])
            ->orderBy('id')
            ->get()
            ->groupBy('owner_id');

        $names = Affiliate::withTrashed()
            ->whereIn('id', $withdrawals->where('owner_type', LedgerOwnerType::Affiliate->value)->pluck('owner_id')->unique())
            ->pluck('business_name', 'id');

        $withdrawals = $withdrawals->map(fn (Withdrawal $w) => [
            ...$w->toArray(),
            'affiliate' => $w->owner_type === LedgerOwnerType::Affiliate->value
                ? ['id' => $w->owner_id, 'name' => $names[$w->owner_id] ?? null]
                : null,
            'bank_details_changed_since_last_approval' => $this->bankDetailsChangedSinceLastApproval(
                $w,
                $approvedByOwner->get($w->owner_id) ?? collect(),
            ),
        ]);

        return response()->json([
            'stats' => $stats,
            'withdrawals' => $withdrawals,
        ]);
    }

    /** ADR-132 decision 10: affiliates left without a ticket this month, and stale Pending tickets. */
    public function payoutRun(AffiliateWithdrawalService $payouts): JsonResponse
    {
        return response()->json($payouts->worklist());
    }

    /**
     * ADR-059 addendum, 2026-09-26: a real "did the payout destination just
     * change" signal for the admin approving/reviewing a request — compares
     * against the owner's most recently admin-approved (or completed)
     * withdrawal, never the current profile (which a withdrawal always
     * snapshots at request time anyway, so it could never differ from
     * itself). `null` when there's no prior approved withdrawal to compare
     * against (this owner's first-ever payout) or this isn't an
     * affiliate-owned withdrawal (the platform owner has no bank-detail
     * override risk to warn about).
     *
     * `$approvedForOwner` is this owner's own Approved/Completed withdrawals
     * (ascending by id), pre-fetched once in `index()` for every affiliate
     * owner in the current page — avoids one extra query per row.
     *
     * @param  Collection<int, Withdrawal>  $approvedForOwner
     */
    private function bankDetailsChangedSinceLastApproval(Withdrawal $withdrawal, Collection $approvedForOwner): ?bool
    {
        if ($withdrawal->owner_type !== LedgerOwnerType::Affiliate->value) {
            return null;
        }

        $lastApproved = $approvedForOwner
            ->filter(fn (Withdrawal $candidate) => $candidate->id < $withdrawal->id)
            ->last();

        if ($lastApproved === null) {
            return null;
        }

        return $lastApproved->bank_name !== $withdrawal->bank_name
            || $lastApproved->bank_account_no !== $withdrawal->bank_account_no
            || $lastApproved->bank_account_holder !== $withdrawal->bank_account_holder;
    }

    /**
     * WTH-5: at/above the configured threshold, approval requires a
     * Super Admin who did not request this withdrawal. Below threshold,
     * any admin.role user may approve — including their own request.
     *
     * Two admins can call this for the same Withdrawal at nearly the
     * same time (e.g. both viewing the same pending row). Without a
     * lock, both would read status=Pending before either commits, both
     * pass the checks, and both write a ledger debit for one request —
     * same double-processing risk class as the fix already applied to
     * OrderFulfillmentService::fulfill(). The Withdrawal row itself is
     * locked here (not just the ledger_accounts row LedgerService
     * already locks inside withdraw()) because the thing that must be
     * serialized per-request is "has this specific withdrawal already
     * been approved," not just "is there enough balance."
     */
    public function approve(Request $request, Withdrawal $withdrawal): JsonResponse
    {
        $admin = $request->user();

        $withdrawal = DB::transaction(function () use ($withdrawal, $admin) {
            $locked = Withdrawal::query()->lockForUpdate()->findOrFail($withdrawal->id);

            if ($locked->status !== WithdrawalStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => ['Only a pending withdrawal can be approved.'],
                ]);
            }

            $threshold = config('withdrawals.maker_checker_threshold_sen');

            if ($locked->amount >= $threshold) {
                if ($admin->role !== 'super_admin') {
                    throw ValidationException::withMessages([
                        'amount' => ['Withdrawals at or above the maker-checker threshold require Super Admin approval.'],
                    ]);
                }

                if ($admin->id === $locked->requested_by) {
                    throw ValidationException::withMessages([
                        'approved_by' => ['A different Super Admin must approve this withdrawal.'],
                    ]);
                }
            }

            try {
                $this->ledger->withdraw(
                    $locked->owner_type,
                    $locked->owner_id,
                    $locked->amount,
                    referenceType: 'withdrawal',
                    referenceId: $locked->id,
                    createdBy: $admin->id,
                );
            } catch (InsufficientBalanceException $e) {
                throw ValidationException::withMessages(['amount' => [$e->getMessage()]]);
            }

            $locked->update([
                'status' => WithdrawalStatus::Approved,
                'approved_by' => $admin->id,
            ]);

            return $locked;
        });

        return response()->json($withdrawal->fresh());
    }

    /**
     * Only valid from Pending for MVP — an Approved withdrawal already
     * has its ledger debit written; reversing that is a deliberately
     * deferred edge case (see docs/prd.md §14).
     *
     * Same TOCTOU risk class as approve() (see its doc comment): without
     * a row lock, a reject() racing an approve() on the same Pending
     * withdrawal could both read status=Pending before either commits —
     * approve() debits the ledger and marks Approved, then reject()'s
     * unconditional update() overwrites that to Rejected, leaving a
     * withdrawal that says "rejected" while the ledger already paid it
     * out. Locking the row here (and re-checking status after acquiring
     * the lock) serializes the two the same way approve() does.
     */
    public function reject(RejectWithdrawalRequest $request, Withdrawal $withdrawal): JsonResponse
    {
        $admin = $request->user();
        $adminNote = $request->validated('admin_note');

        $withdrawal = DB::transaction(function () use ($withdrawal, $admin, $adminNote) {
            $locked = Withdrawal::query()->lockForUpdate()->findOrFail($withdrawal->id);

            if ($locked->status !== WithdrawalStatus::Pending) {
                throw ValidationException::withMessages([
                    'status' => ['Only a pending withdrawal can be rejected.'],
                ]);
            }

            $locked->update([
                'status' => WithdrawalStatus::Rejected,
                'approved_by' => $admin->id,
                'admin_note' => $adminNote,
            ]);

            return $locked;
        });

        return response()->json($withdrawal->fresh());
    }

    /** ADR-083 2026-11-25 addendum, decision 7: `AffiliateWithdrawalService::recordPayout()` is the one writer. */
    public function complete(CompleteWithdrawalRequest $request, Withdrawal $withdrawal, AffiliateWithdrawalService $payouts): JsonResponse
    {
        $paid = $payouts->recordPayout($withdrawal, $request->validated('transferred_on'), $request->validated('bank_reference'), $request->file('proof'));

        return response()->json($paid->fresh());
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
