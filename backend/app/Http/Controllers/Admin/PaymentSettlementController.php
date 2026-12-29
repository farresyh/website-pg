<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdatePaymentSettlementRequest;
use App\Http\Requests\Admin\UploadPaymentSettlementRequest;
use App\Models\PaymentSettlement;
use App\Models\SettledTransaction;
use App\Services\Accounting\SettlementRecheckService;
use App\Services\Accounting\SettlementReconciliationService;
use App\Services\Payment\PaymentGatewayFactory;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-110 PR-B, fills ADR-083 decision 7 — "CHIP Settlements" screen.
 * Deliberately under `/admin/accounting` (not `/middleware`), same
 * reasoning as `SupplierTransferController`'s own doc comment: this is
 * a bookkeeping/reconciliation action, not a supplier/payment
 * *integration* one.
 */
class PaymentSettlementController extends Controller
{
    /** A settlement's computed status (ADR-110), plus `accepted`, the founder's Accept of a variance (ADR-022 2026-12-10 addendum). */
    private const STATUSES = ['pending', 'matched', 'variance', 'accepted'];

    public function __construct(private readonly SettlementReconciliationService $reconciliation) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:'.implode(',', self::STATUSES)]]);
        $perPage = (int) $request->query('per_page', 25);
        $gateway = fn ($q) => $q->when($request->filled('gateway'), fn ($q) => $q->where('gateway', $request->query('gateway')));

        // ADR-022 2026-12-05 review, decision 1: one page, a tab per gateway.
        // ADR-083 2026-12-07 addendum: the strip counts the whole gateway; `status` narrows only the list.
        $counts = PaymentSettlement::query()->tap($gateway)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            ...PaymentSettlement::query()
                ->tap($gateway)
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
                ->orderByDesc('date_from')->orderByDesc('id')
                ->paginate($perPage)
                ->withQueryString()
                ->toArray(),
            'gateways' => app(PaymentGatewayFactory::class)->settlementGateways(),
            'status_counts' => collect(self::STATUSES)->mapWithKeys(fn (string $s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'latest_to' => PaymentSettlement::query()->tap($gateway)->max('date_to'),
        ]);
    }

    /**
     * `paid_but_not_settled` and `settled_but_unpaid` are recomputed live on every view (never
     * stored) — see `SettlementReconciliationService::paidButNotSettled()`'s
     * own doc comment for why a snapshot frozen at upload time would go
     * stale.
     */
    public function show(Request $request, PaymentSettlement $settlement): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 25);
        $waiting = $this->reconciliation->paidButNotSettled($settlement->date_from, $settlement->date_to, $settlement->gateway, max(1, (int) $request->query('waiting_page', 1)));

        return response()->json([
            'settlement' => $settlement,
            'gateway_name' => app(PaymentGatewayFactory::class)->displayName($settlement->gateway),
            // ADR-022 2026-12-10 addendum: an uploaded file, or a payout read from the gateway (no file to attach).
            'settlement_source' => collect(app(PaymentGatewayFactory::class)->settlementGateways())->firstWhere('key', $settlement->gateway)['settlement_source'] ?? 'upload',
            'transactions' => $settlement->transactions()->orderByDesc('settled_on')->orderByDesc('id')->paginate($perPage)->withQueryString(),
            'paid_but_not_settled' => $waiting['rows'],
            'paid_but_not_settled_total' => $waiting['total'],
            'paid_but_not_settled_last_page' => $waiting['last_page'],
            'settled_but_unpaid' => $this->reconciliation->settledButUnpaid($settlement),
            // ADR-022 2026-12-29 addendum: rows whose payment another settled row already covers.
            'settled_twice' => $settlement->transactions()->settledTwice()->orderBy('id')->pluck('id'),
        ]);
    }

    /** ADR-135 decision 13: Re-check with CHIP, through the record's own paid seam. */
    public function recheck(SettledTransaction $chipSettledTransaction, SettlementRecheckService $recheck): JsonResponse
    {
        $result = $recheck->recheck($chipSettledTransaction);

        return response()->json($result, $result['outcome'] === 'chip_unreachable' ? 502 : 200);
    }

    /**
     * ADR-083 2026-09-28 addendum — cross-window date-range view: matched
     * CHIP transactions across every upload window that falls inside
     * `settled_on` between `from`/`to`, not one window's own drill-down.
     * No new table — `chip_settled_transactions` is already indexed on
     * `settled_on` and dedup-safe by its own unique `transaction_id`
     * (ADR-110), so a cross-window read here carries no double-count
     * risk. Each row also carries its parent settlement's window
     * (`settlement_id`/`date_from`/`date_to`) so the frontend can link
     * back to "View Window".
     */
    public function transactions(Request $request): JsonResponse
    {
        $from = $request->filled('from') ? CarbonImmutable::parse($request->query('from'))->startOfDay() : null;
        $to = $request->filled('to') ? CarbonImmutable::parse($request->query('to'))->endOfDay() : null;
        $perPage = (int) $request->query('per_page', 20);

        return response()->json(
            SettledTransaction::query()
                ->with('paymentSettlement')
                ->when($request->filled('gateway'), fn ($q) => $q->where('gateway', $request->query('gateway')))
                ->when($from, fn ($q) => $q->where('settled_on', '>=', $from))
                ->when($to, fn ($q) => $q->where('settled_on', '<=', $to))
                ->orderByDesc('settled_on')->orderByDesc('id')
                ->paginate($perPage)
                ->withQueryString(),
        );
    }

    public function store(UploadPaymentSettlementRequest $request): JsonResponse
    {
        $result = $this->reconciliation->ingest($request->file('file'), $request->user()->id);

        return response()->json([
            'settlement' => $result->settlement,
            'newly_matched_count' => $result->newlyMatchedCount,
            'newly_unmatched_count' => $result->newlyUnmatchedCount,
            'already_reconciled_skipped_count' => $result->alreadyReconciledSkippedCount,
            'unmatched_transaction_ids' => $result->unmatchedTransactionIds,
            'paid_but_not_settled' => $result->paidButNotSettled,
            'paid_but_not_settled_total' => $result->paidButNotSettledTotal,
        ], 201);
    }

    /** §16 item 120: attach the original .xlsx to a settlement uploaded before files were kept. */
    public function attachFile(UploadPaymentSettlementRequest $request, PaymentSettlement $settlement): JsonResponse
    {
        return response()->json($this->reconciliation->attachOriginal($settlement, $request->file('file')));
    }

    /** §16 item 120: the original CHIP settlement file, under the name it was uploaded with. */
    public function downloadFile(PaymentSettlement $settlement): StreamedResponse
    {
        abort_if($settlement->file_path === null, 404, 'This settlement has no stored file.');

        return Storage::disk(config('filesystems.accounting_disk'))->download($settlement->file_path, $settlement->original_filename);
    }

    /**
     * ADR-110 PR-B addendum (automatic reconciliation) — only
     * `actual_bank_amount_sen` (a purely optional founder annotation)
     * and `variance_note` (a free-text note) are writable here.
     * `status` is fully computed at ingest and never touched by this
     * endpoint.
     */
    public function update(UpdatePaymentSettlementRequest $request, PaymentSettlement $settlement): JsonResponse
    {
        $settlement->update($request->validated());

        return response()->json($settlement->fresh());
    }
}
