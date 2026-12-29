<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdjustSupplierTransferRequest;
use App\Http\Requests\Admin\CorrectSupplierTransferRequest;
use App\Http\Requests\Admin\StoreSupplierTransferRequest;
use App\Http\Requests\Admin\VoidSupplierTransferRequest;
use App\Models\Supplier;
use App\Models\SupplierTransfer;
use App\Services\Accounting\PaidFrom;
use App\Services\Accounting\PaymentRecordGuard;
use App\Services\Accounting\SupplierFundingService;
use App\Services\Accounting\TransferSpread;
use App\Services\Report\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-083 decision 2 (PR-1): "Record Supplier Transfer" admin UI. Placed
 * under `/admin` (not `/middleware`) — this is a bookkeeping/accounting
 * action, not a supplier-integration one, same reasoning as Membership
 * pricing landing on `/admin` (ADR's own decision 14 precedent). super_admin
 * only, same tier as the rest of this ADR family's screens.
 */
class SupplierTransferController extends Controller
{
    public function __construct(
        private readonly SupplierFundingService $funding,
        private readonly TransferSpread $spread,
    ) {}

    /**
     * ADR-083 2026-09-28 addendum: `from`/`to` (`Y-m-d`) + `status`
     * (`active`/`voided`) query params back the new dedicated Funding
     * History page's filters — same `from`/`to` parsing convention as
     * `TransactionRegisterController::rangeFromRequest()`.
     */
    public function index(Request $request, Supplier $supplier): JsonResponse
    {
        [$from, $toExclusive] = app(ReportService::class)->dateRangeFromDates(self::klDate($request->query('from')), self::klDate($request->query('to')));
        $voided = match ($request->query('status')) {
            'voided' => true,
            'active' => false,
            default => null,
        };
        $perPage = (int) $request->query('per_page', 20);

        return response()->json([
            'ledger_balance' => $supplier->supplierLedgerBalance(),
            'currency' => $supplier->currency,
            // ADR-083 2026-12-04 addendum, decision 10: the supplier's own balance only as a dated reading.
            'last_reading' => $supplier->latestBalanceReading?->toSummary(),
            'transfers' => $this->funding->transfers($supplier, $perPage, $from, $toExclusive, $voided),
            'paid_from_options' => collect(PaidFrom::cases())
                ->map(fn (PaidFrom $p) => ['value' => $p->value, 'label' => $p->label()])
                ->values(),
        ]);
    }

    public function store(StoreSupplierTransferRequest $request, Supplier $supplier): JsonResponse
    {
        $data = $request->validated();

        $this->spread->assertConfirmedIfOutside($this->spread->measure(
            $supplier,
            $data['transferred_on'],
            $data['amount_myr_sent'],
            $data['fee_myr'] ?? 0,
            number_format((float) $data['amount_foreign_received'] - (float) ($data['supplier_fee'] ?? 0), 4, '.', ''),
        ), (bool) ($data['confirm_spread'] ?? false));

        $transfer = $this->funding->recordTransfer(
            $supplier,
            $data['transferred_on'],
            $data['source_channel'],
            $data['amount_myr_sent'],
            $data['fee_myr'] ?? 0,
            $data['currency'],
            (string) $data['amount_foreign_received'],
            isset($data['supplier_fee']) ? (string) $data['supplier_fee'] : null,
            $data['reference_no'] ?? null,
            $request->file('receipt'),
            $request->user()->id,
            isset($data['paid_by']) ? PaidFrom::from($data['paid_by']) : null,
            PaymentRecordGuard::formKey($data['idempotency_key'] ?? null),
            $data['duplicate_reason'] ?? null,
        );

        Log::info('Supplier transfer recorded', [
            'supplier_id' => $supplier->id,
            'supplier_transfer_id' => $transfer->id,
            'amount_myr_sent' => $transfer->amount_myr_sent,
            'currency' => $transfer->currency,
            'amount_foreign_received' => $transfer->amount_foreign_received,
            'supplier_fee' => $transfer->supplier_fee,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json([
            'transfer' => $transfer,
            'ledger_balance' => $supplier->refresh()->supplierLedgerBalance(),
        ], 201);
    }

    public function downloadReceipt(SupplierTransfer $supplierTransfer): StreamedResponse
    {
        return $this->funding->downloadReceipt($supplierTransfer);
    }

    /**
     * ADR-083 2026-09-15 addendum — "Adjust": a partial, signed
     * correction against an already-recorded transfer. See
     * `SupplierFundingService::recordManualAdjustment()`.
     */
    public function adjust(AdjustSupplierTransferRequest $request, SupplierTransfer $supplierTransfer): JsonResponse
    {
        $entry = $this->funding->recordManualAdjustment(
            $supplierTransfer,
            (string) $request->validated('amount'),
            $request->validated('reason'),
            $request->user()->id,
        );

        Log::info('Supplier transfer manually adjusted', [
            'supplier_transfer_id' => $supplierTransfer->id,
            'amount' => $entry->amount,
            'reason' => $entry->reason,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json([
            'entry' => $entry,
            'ledger_balance' => $supplierTransfer->supplier->refresh()->supplierLedgerBalance(),
        ], 201);
    }

    /**
     * ADR-083 2026-09-15 addendum — "Void Entirely": the money behind
     * this transfer never reached the supplier at all. See
     * `SupplierFundingService::voidTransfer()`.
     */
    public function void(VoidSupplierTransferRequest $request, SupplierTransfer $supplierTransfer): JsonResponse
    {
        $entry = $this->funding->voidTransfer(
            $supplierTransfer,
            $request->validated('reason'),
            $request->user()->id,
        );

        Log::warning('Supplier transfer voided', [
            'supplier_transfer_id' => $supplierTransfer->id,
            'reversed_amount' => $entry->amount,
            'reason' => $entry->reason,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json([
            'transfer' => $supplierTransfer->fresh(),
            'entry' => $entry,
            'ledger_balance' => $supplierTransfer->supplier->refresh()->supplierLedgerBalance(),
        ], 201);
    }

    /**
     * ADR-083 2026-09-28 addendum — "Edit Details": a metadata-only
     * correction (RM sent/fee/channel/reference/receipt), never the FX
     * ledger amounts. Blocked on an already-voided transfer, same guard
     * as Adjust/Void — a voided transfer's own history is closed.
     */
    public function correct(CorrectSupplierTransferRequest $request, SupplierTransfer $supplierTransfer): JsonResponse
    {
        $data = $request->validated();
        $reason = $data['reason'];
        $confirmed = (bool) ($data['confirm_spread'] ?? false);
        unset($data['reason'], $data['receipt'], $data['confirm_spread']);

        if (array_intersect_key($data, array_flip(['amount_myr_sent', 'fee_myr', 'transferred_on'])) !== []) {
            $this->spread->assertConfirmedIfOutside($this->spread->measure(
                $supplierTransfer->supplier,
                $data['transferred_on'] ?? $supplierTransfer->transferred_on->toDateString(),
                (int) ($data['amount_myr_sent'] ?? $supplierTransfer->amount_myr_sent),
                (int) ($data['fee_myr'] ?? $supplierTransfer->fee_myr),
                $supplierTransfer->netForeignReceived(),
            ), $confirmed);
        }

        $correction = $this->funding->recordCorrection(
            $supplierTransfer,
            $data,
            $reason,
            $request->user()->id,
            $request->file('receipt'),
        );

        Log::info('Supplier transfer details corrected', [
            'supplier_transfer_id' => $supplierTransfer->id,
            'changes' => $correction->changes,
            'admin_user_id' => $request->user()->id,
        ]);

        return response()->json([
            'transfer' => $supplierTransfer->fresh(),
            'correction' => $correction,
        ], 201);
    }

    /**
     * Item 63 (2026-10-04): `from`/`to` are KL calendar dates — the same
     * day bounds Reports and Orders use (`ReportService::dateRangeFromDates()`,
     * exclusive upper bound). They used to be parsed as UTC days, cutting
     * at 08:00 KL. A malformed value means "no bound".
     */
    private static function klDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
