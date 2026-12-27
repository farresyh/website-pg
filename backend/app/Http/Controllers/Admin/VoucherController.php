<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Voucher\CreateVoucherRequest;
use App\Http\Requests\Voucher\MergeVouchersRequest;
use App\Http\Requests\Voucher\RefundVoucherInCashRequest;
use App\Http\Requests\Voucher\RevokeVoucherRequest;
use App\Http\Requests\Voucher\StoreVoucherFromOrderRequest;
use App\Http\Requests\Voucher\UpdateMarketingVoucherSettingsRequest;
use App\Models\Affiliate;
use App\Models\BudgetEnvelope;
use App\Models\Campaign;
use App\Models\Order;
use App\Models\PlatformSettings;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\Affiliate\AffiliateFunds;
use App\Services\Fulfillment\OrderFulfillmentException;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Notification\CustomerNotificationService;
use App\Services\Supplier\SupplierOutcome;
use App\Services\Voucher\InvalidVoucherException;
use App\Services\Voucher\VoucherService;
use App\Support\CustomerPhone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * VCH-1..6. Two creation paths (see docs/prd.md §14 for the founder
 * decisions behind this split):
 * - Path A (store): standalone, admin-chosen amount, threshold-gated
 *   (VCH-6) — only a Super Admin may create one at/above the threshold.
 * - Path B (storeFromOrder): auto-computed refund for a failed order,
 *   never threshold-gated — the amount is bounded by what the customer
 *   actually paid (ORD-9 principle applied to refunds), not an open
 *   admin choice.
 * Only Path A is charged at issuance: to the platform on an owned brand, to the
 * affiliate's own balance on its brand (ADR-158 decision 16). Path B is the
 * customer's own cash already held (ADR-024 2026-10-12 addendum).
 */
class VoucherController extends Controller
{
    public function __construct(
        private readonly VoucherService $vouchers,
        private readonly CustomerNotificationService $notifications,
    ) {}

    public function index(): JsonResponse
    {
        $vouchers = Voucher::query()
            ->with('affiliate:id,business_name')
            ->withExists('mergesAsTarget')
            ->orderBy('created_at', 'desc')
            ->get()
            ->each->append(['display_status', 'charge', 'can_cash_refund']);

        // §16 item 84: active vs expired by `display_status`, since expiry is `expires_at` alone.
        $active = $vouchers->where('display_status', 'active');
        $expired = $vouchers->where('display_status', 'expired');

        // A merge target re-represents its sources' credit (ADR-036), so a
        // merge counts once as issued. `remaining` can't say what was spent:
        // a merge zeroes a source without spending it. Redemptions can.
        $issued = $vouchers->where('merges_as_target_exists', false);
        $spent = VoucherRedemption::query()
            ->selectRaw('voucher_id, SUM(amount - COALESCE(restored_amount, 0)) AS spent_sen')
            ->groupBy('voucher_id')
            ->pluck('spent_sen', 'voucher_id')
            ->filter(fn ($sen) => (int) $sen > 0);

        return response()->json([
            'stats' => [
                'active' => [
                    'count' => $active->count(),
                    'total' => (int) $active->sum('remaining'),
                ],
                'total_issued' => [
                    'count' => $issued->count(),
                    'total' => (int) $issued->sum('amount'),
                ],
                'total_used' => [
                    'count' => $spent->count(),
                    'total' => (int) $spent->sum(),
                ],
                'expired' => [
                    'count' => $expired->count(),
                    'total' => (int) $expired->sum('remaining'),
                ],
            ],
            'vouchers' => $vouchers,
            // ADR-153: the create form's defaults and pickers.
            'marketing' => $this->marketingSettings(),
        ]);
    }

    /** ADR-153 decisions 3 and 4: the envelope marketing vouchers are charged to, and the default expiry. Super Admin. */
    public function updateMarketingSettings(UpdateMarketingVoucherSettingsRequest $request): JsonResponse
    {
        PlatformSettings::current()->update($request->validated());

        Log::info('Marketing voucher settings updated', ['changes' => $request->validated(), 'admin_user_id' => $request->user()->id]);

        return response()->json($this->marketingSettings());
    }

    /** @return array<string, mixed> */
    private function marketingSettings(): array
    {
        $settings = PlatformSettings::current();

        return [
            'envelope_id' => $settings->marketing_voucher_envelope_id,
            'expiry_months' => $settings->marketing_voucher_expiry_months,
            'envelopes' => BudgetEnvelope::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'campaigns' => Campaign::query()->whereNull('ended_at')->orderByDesc('id')->get(['id', 'name', 'affiliate_id']),
        ];
    }

    /**
     * ADR-024 decision #9 — the voucher detail page: usage history is
     * `voucher_redemptions` rows (real audit trail, not reconstructed
     * from `remaining` alone), each with its own order link. Stat
     * cards are computed here rather than client-side so the admin
     * panel never has to duplicate this arithmetic.
     */
    public function show(Voucher $voucher): JsonResponse
    {
        $voucher->load([
            'affiliate:id,business_name',
            'redemptions.order:id,order_number',
            'sourceOrder:id,order_number',
            // ADR-004 2026-11-12 addendum: the cash payout, and who revoked.
            'cashRefund.creator:id,name',
            'revokedBy:id,name',
            // ADR-036 decision 6 — a merged voucher's real provenance:
            // which source codes it traces back to (mergesAsTarget), or
            // which merged code consumed this one (mergeAsSource).
            'mergesAsTarget.sourceVoucher:id,code',
            'mergeAsSource.targetVoucher:id,code',
            // ADR-116 decision 9 — did the customer get the code on WhatsApp.
            'customerNotifications' => fn ($query) => $query->select(['id', 'voucher_id', 'event', 'phone', 'status', 'attempts', 'error', 'sent_at', 'created_at'])->oldest(),
        ]);

        // A partly restored redemption (ADR-094 decision 34) still spent its unreturned share.
        $totalUsed = (int) $voucher->redemptions->sum(fn ($r) => $r->amount - ($r->restored_amount ?? 0));
        $restored = (int) $voucher->redemptions->where('status', 'restored')->sum('restored_amount');
        $pending = $voucher->redemptions->where('status', 'reserved')->count();
        $resolved = $voucher->redemptions->whereIn('status', ['committed', 'restored'])->count();
        $committed = $voucher->redemptions->where('status', 'committed')->count();

        return response()->json([
            'voucher' => $voucher->append(['display_status', 'charge', 'can_cash_refund']),
            // ADR-004 2026-11-12 addendum, decision 4: what the admin checks before a cash refund.
            'refund_source_orders' => $voucher->isCustomerCash()
                ? Order::query()->whereIn('id', $this->vouchers->sourceOrderIds($voucher))
                    ->with(['lateSupplierResults' => fn ($q) => $q->where('outcome', SupplierOutcome::Success->value)])
                    ->get(['id', 'order_number', 'delivery_status'])
                    ->map(fn (Order $o) => [
                        'id' => $o->id,
                        'order_number' => $o->order_number,
                        'delivery_status' => $o->delivery_status->value,
                        'late_supplier_result' => $o->lateSupplierResults->first()?->payload,
                    ])
                : [],
            'stats' => [
                'original' => $voucher->amount,
                'remaining' => $voucher->remaining,
                'total_used' => $totalUsed,
                'restored' => $restored,
                'pending' => $pending,
                // Of every redemption that's actually been resolved one
                // way or the other (committed or restored), what share
                // stuck (committed) rather than bounced back — undefined
                // (0) until at least one has resolved, never a divide-
                // by-zero.
                'success_rate' => $resolved > 0 ? (int) round($committed / $resolved * 100) : 0,
            ],
        ]);
    }

    /** ADR-158 decision 13: what of an affiliate's balance a new voucher may use, for the create form. Super Admin. */
    public function availableBalance(Affiliate $affiliate, AffiliateFunds $funds): JsonResponse
    {
        abort_unless($affiliate->paysForDiscounts(), 404);

        return response()->json(['available_sen' => $funds->availableSen($affiliate->id)]);
    }

    /**
     * ADR-035 — Path A double-submission guard. Two-layer shape,
     * identical to CheckoutController's own idempotency handling: a
     * fast-path lookup by idempotency_key first (cheap, friendly), the
     * DB unique constraint on vouchers.idempotency_key is the real
     * serialization point for a genuine concurrent double-submit. A
     * caught duplicate is a silent idempotent success — never a
     * warning to the admin — since only one Voucher genuinely exists
     * either way.
     */
    public function store(CreateVoucherRequest $request): JsonResponse
    {
        $data = $request->validated();
        $admin = $request->user();
        $threshold = config('vouchers.maker_checker_threshold_sen');

        $existing = Voucher::query()->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing !== null) {
            return response()->json($existing, 201);
        }

        if ($data['amount'] >= $threshold && $admin->role !== 'super_admin') {
            throw ValidationException::withMessages([
                'amount' => ['Vouchers at or above the maker-checker threshold require a Super Admin to create them.'],
            ]);
        }

        // ADR-158: it spends an affiliate's money, so the same people as an event promo.
        if ($admin->role !== 'super_admin' && Affiliate::query()->findOrFail($data['affiliate_id'])->paysForDiscounts()) {
            throw ValidationException::withMessages([
                'affiliate_id' => ['Only a Super Admin can make a voucher that an affiliate pays for.'],
            ]);
        }

        try {
            $voucher = $this->vouchers->issue(
                customerEmail: $data['customer_email'],
                amount: $data['amount'],
                reason: $data['reason'],
                expiresAt: $data['expires_at'] ?? null,
                createdBy: $admin->id,
                approvedBy: $data['amount'] >= $threshold ? $admin->id : null,
                // ADR-060 PR-4d: the brand this promo voucher is scoped to —
                // a required picker on the form, defaulting to the primary.
                affiliateId: $data['affiliate_id'],
                customerPhone: CustomerPhone::typed($data['customer_phone'] ?? null, $data['customer_phone_country'] ?? null),
                idempotencyKey: $data['idempotency_key'],
                campaignId: $data['campaign_id'] ?? null,
                agreementNote: $data['agreement_note'] ?? null,
            );
        } catch (UniqueConstraintViolationException) {
            // Lost a genuine race — a concurrent request with the same
            // key won the INSERT between our lookup above and now.
            $voucher = Voucher::query()->where('idempotency_key', $data['idempotency_key'])->firstOrFail();
        }

        // ADR-116: only with a phone; a standalone voucher without one stays admin-delivered.
        if ($voucher->customer_phone !== null) {
            $this->notifications->voucherIssued($voucher);
        }

        return response()->json($voucher, 201);
    }

    /**
     * ADR-036 — admin-triggered, opt-in merge of two or more active
     * vouchers belonging to the same customer into one new code. Not
     * maker-checker-gated (decision 7): a merge creates zero new
     * liability, a materially different risk profile from issuing a
     * genuinely new voucher — the mandatory `reason` field is the
     * audit control, not a second approver.
     */
    public function merge(MergeVouchersRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $voucher = $this->vouchers->merge(
                voucherIds: $data['voucher_ids'],
                reason: $data['reason'],
                mergedBy: $request->user()->id,
                expiresAt: $data['expires_at'] ?? null,
            );
        } catch (InvalidVoucherException $e) {
            throw ValidationException::withMessages([
                'voucher_ids' => [$e->getMessage()],
            ]);
        }

        return response()->json($voucher, 201);
    }

    /**
     * Issue Voucher for a Failed or PartiallyDelivered retail order — a
     * thin caller of OrderSettlementService (ADR-094 2026-10-04 addendum),
     * which owns the gate, the formula amount, restoring the voucher the
     * order paid with (ADR-024 decision 7, proportionally for a partial
     * delivery), the lock and the customer message. A wallet order is
     * compensated by Refund to Wallet instead (ADR-073 decision 7).
     */
    public function storeFromOrder(StoreVoucherFromOrderRequest $request, Order $order, OrderSettlementService $settlement): JsonResponse
    {
        if ($order->is_test) {
            abort(404);
        }

        if ($order->wallet_reseller_id !== null) {
            throw ValidationException::withMessages([
                'order' => ['This order belongs to a Reseller wallet — use Refund to Wallet instead of Issue Voucher.'],
            ]);
        }

        if (! $order->delivery_status->isCompensable()) {
            throw ValidationException::withMessages([
                'order' => ['A voucher can only be issued for an order with a failed or partial delivery.'],
            ]);
        }

        // ADR-024 addendum (2026-09-17): a restore-only order (nothing to
        // mint) is safe to click again — repeat the same answer, and the
        // (de-duplicated) message, which revives one skipped earlier.
        if ($order->voucher === null && $order->isVoucherRestored()) {
            $this->notifications->voucherRestored($order);

            return response()->json(['restored_only' => true, 'voucher' => null], 201);
        }

        try {
            $result = $settlement->settle($order, $request->user()->id, $request->validated('reason'));
        } catch (OrderFulfillmentException|UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'order' => ['A voucher has already been issued for this order.'],
            ]);
        }

        return response()->json([
            'restored_only' => $result->voucher === null,
            'voucher' => $result->voucher?->append('display_status'),
        ], 201);
    }

    /** ADR-004 2026-11-12 addendum, decision 8: gift credit only, with a reason (super_admin, step-up). */
    public function revoke(RevokeVoucherRequest $request, Voucher $voucher): JsonResponse
    {
        try {
            return response()->json($this->vouchers->revoke($voucher, $request->user()->id, $request->validated('reason')));
        } catch (InvalidVoucherException $e) {
            throw ValidationException::withMessages(['status' => [$e->getMessage()]]);
        }
    }

    /** ADR-004 2026-11-12 addendum: record a bank-transfer payout of a customer-cash voucher (super_admin, step-up). */
    public function refundInCash(RefundVoucherInCashRequest $request, Voucher $voucher): JsonResponse
    {
        $data = $request->validated();

        try {
            $refund = $this->vouchers->refundInCash(
                $voucher,
                $request->user()->id,
                $data['transferred_on'],
                [
                    'bank_name' => $data['bank_name'],
                    'bank_account_no' => $data['bank_account_no'],
                    'bank_account_holder' => $data['bank_account_holder'],
                    'bank_reference' => $data['bank_reference'],
                ],
                $request->file('proof'),
                $data['reason'],
            );
        } catch (InvalidVoucherException $e) {
            throw ValidationException::withMessages(['voucher' => [$e->getMessage()]]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['voucher' => ['This voucher has already been refunded.']]);
        }

        return response()->json(['cash_refund' => $refund, 'voucher' => $voucher->fresh()->append('display_status')], 201);
    }

    public function downloadCashRefundProof(Voucher $voucher): StreamedResponse
    {
        $refund = $voucher->cashRefund ?? abort(404);

        return Storage::disk(config('filesystems.accounting_disk'))->download($refund->proof_path, "voucher-{$voucher->code}-refund-proof.".pathinfo($refund->proof_path, PATHINFO_EXTENSION));
    }
}
