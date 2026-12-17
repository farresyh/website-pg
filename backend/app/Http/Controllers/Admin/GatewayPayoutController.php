<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AcceptPaymentSettlementRequest;
use App\Http\Requests\Admin\ConfirmPayoutBankDateRequest;
use App\Http\Requests\Admin\SyncGatewayPayoutsRequest;
use App\Http\Requests\Admin\UndoAcceptPaymentSettlementRequest;
use App\Models\GatewayPayout;
use App\Models\PaymentGateway;
use App\Models\PaymentSettlement;
use App\Services\Accounting\GatewayPayoutSyncService;
use App\Services\Accounting\SettlementAcceptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * ADR-022 2026-12-10 addendum: a synced gateway's payouts on the Payment
 * Settlements page (pending payouts read-only, Sync now, Confirm bank date),
 * and the Accept of a settlement that does not reconcile (every gateway).
 */
class GatewayPayoutController extends Controller
{
    public function __construct(private readonly GatewayPayoutSyncService $payouts) {}

    /** Decisions 11 and 12: the gateway's payouts from the last sync, the unrecorded ones first. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['gateway' => ['required', 'string']]);
        $gateway = (string) $request->query('gateway');

        $rows = GatewayPayout::query()
            ->where('gateway', $gateway)
            ->where(fn ($q) => $q->whereNull('payment_settlement_id')->orWhere('gateway_created_at', '>=', now()->subDays(45)))
            ->orderByRaw('payment_settlement_id IS NULL DESC')
            ->orderByDesc('gateway_created_at')
            ->get();

        return response()->json([
            'last_synced_at' => PaymentGateway::query()->where('gateway_key', $gateway)->value('last_synced_at'),
            'payouts' => $rows->map(fn (GatewayPayout $p) => [
                'id' => $p->id,
                'external_id' => $p->external_id,
                'currency' => $p->currency,
                'amount_sen' => $p->amount_sen,
                'status' => $p->status,
                'is_paid' => $this->payouts->isPaid($p),
                'arrival_date' => $p->arrival_date?->toDateString(),
                'created_at' => $p->gateway_created_at?->toIso8601String(),
                'payment_settlement_id' => $p->payment_settlement_id,
                'needs_bank_date' => $p->payment_settlement_id === null && GatewayPayoutSyncService::needsBankDate($p),
                'unrecordable_reason' => $p->unrecordable_reason,
            ])->values(),
        ]);
    }

    /** Decision 5: Sync now, the same run as the daily task. */
    public function sync(SyncGatewayPayoutsRequest $request): JsonResponse
    {
        try {
            $result = $this->payouts->sync($request->validated('gateway'));
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['gateway' => ['The payouts could not be read: '.$e->getMessage()]]);
        }

        return response()->json($result);
    }

    /** Decision 3: the founder records a boundary payout on the date it is on the bank statement. */
    public function confirm(ConfirmPayoutBankDateRequest $request, GatewayPayout $gatewayPayout): JsonResponse
    {
        try {
            $this->payouts->confirmBankDate($gatewayPayout, Carbon::parse($request->validated('bank_date')), $request->user()->id);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['bank_date' => ['The payout could not be read from the gateway: '.$e->getMessage()]]);
        }

        return response()->json($gatewayPayout->fresh()->load('settlement'));
    }

    /** Decision 8. */
    public function accept(AcceptPaymentSettlementRequest $request, PaymentSettlement $settlement, SettlementAcceptService $accept): JsonResponse
    {
        return response()->json($accept->accept($settlement, $request->validated('note'), $request->user()->id));
    }

    /** Decision 8: Super Admin only (route gate), in an open month. */
    public function undoAccept(UndoAcceptPaymentSettlementRequest $request, PaymentSettlement $settlement, SettlementAcceptService $accept): JsonResponse
    {
        return response()->json($accept->undo($settlement, $request->validated('reason'), $request->user()->id));
    }
}
