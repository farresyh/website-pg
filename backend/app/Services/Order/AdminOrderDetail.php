<?php

namespace App\Services\Order;

use App\Models\JokiAssignment;
use App\Models\JokiProgressUpdate;
use App\Models\JokiTier;
use App\Models\LateSupplierResult;
use App\Models\Order;
use App\Models\OrderCredential;
use App\Models\PaymentMethod;
use App\Models\SettledTransaction;
use App\Models\WhatsappContact;
use App\Services\Fulfillment\LateFailureReopenService;
use App\Services\Fulfillment\OrderFulfillmentException;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Fulfillment\ResendSafety;
use App\Services\Fulfillment\SupplierDeliveryCheckService;
use App\Services\Payment\PaymentGatewayFactory;
use Illuminate\Http\JsonResponse;

/** Everything the admin Order Detail screen shows about one order. */
final class AdminOrderDetail
{
    public function __construct(
        private readonly OrderSettlementService $settlement,
        private readonly PaymentGatewayFactory $gateways,
    ) {}

    /**
     * The one shape every order-detail response returns — OrderController::show()
     * and every mutating action that hands back the updated order
     * (markDelivered, refundToWallet) all funnel through here so they
     * can never drift apart on which relations/fields the frontend's
     * `OrderDetail` type expects (the exact bug markDelivered()'s own
     * doc comment already records once).
     */
    public function response(Order $order): JsonResponse
    {
        $order->load([
            'game', 'package', 'supplier', 'affiliate', 'voucher', 'voucherRedemption',
            // ADR-102 decision 11 (a) — the voucher this order was PAID
            // WITH, distinct from `voucher` above (the compensation
            // voucher issued because this order failed). Powers the
            // Order Detail "Voucher Used to Pay" refund-information card.
            'paidWithVoucher',
            // ADR-118 V18: the KOL code behind `promo_discount_sen`.
            'promoCode:id,code',
            'attributedPromoCode:id,code,campaign_id',
            'attributedPromoCode.campaign:id,name',
            // ADR-073 decision 7: which Reseller (wallet) account placed
            // this order, if any — the admin detail screen swaps "Issue
            // Voucher" for "Refund to Wallet" when this is set.
            'walletReseller:id,business_name',
            // ADR-027 Phase 6: the member (if any) this order priced
            // against — email + tier name, so admin can see who and
            // which plan without a separate lookup. Note this
            // membership's own email can genuinely differ from the
            // order's own customer_email (identity comes from the
            // session token, not the checkout contact form).
            'membership.membershipPlan',
            // ADR-141 decision 27: the card's week, dealt cut and upsize flag for the Night Market block.
            'nightMarketCard:id,week_key,cut_permille,is_upsize',
            // ADR-017 decision #4: "Delivery Logs" — every resend
            // attempt, most recent first, alongside the package it
            // actually used (may differ from the order's own).
            'resendAttempts' => fn ($query) => $query->with('package:id,name')->latest(),
            // ADR-094 decision 12 (2026-09-15 Phase 4): empty for every
            // ordinary single-supplier order — populated only for a
            // combo order, one row per real outbound supplier call,
            // for the detail screen's leg-breakdown table.
            // supplier_package_ref (2026-09-16 addendum): the leg
            // breakdown's own "Supplier Ref" column is the leg's
            // supplier_reference (the supplier's transaction/response
            // id), which doesn't tell admin WHICH product SKU was
            // submitted for that leg — real gap when two components
            // share a denomination across suppliers.
            // ADR-111 addendum: cost_price added — Order::costBasis()/
            // effectiveCostPriceSen() need each leg's live catalog cost
            // as the fallback figure alongside its own real_cost_price_sen.
            'deliveryLegs.componentPackage:id,name,denomination,standard_selling_price,supplier_package_ref,cost_price',
            'deliveryLegs.supplier:id,name',
            // ADR-116 decision 9: every WhatsApp message sent (or not) to the
            // customer about this order, so the admin knows when to step in.
            'customerNotifications' => fn ($query) => $query->select(['id', 'order_id', 'session', 'event', 'phone', 'chat_id', 'status', 'attempts', 'error', 'sent_at', 'created_at'])->oldest(),
            // ADR-116 2026-12-06 addendum, decision 12 (Q21): the payment receipt email's status.
            'paymentReceipt:id,order_id,email,after_failure,status,attempts,error,sent_at,created_at',
        ]);

        // §16 item 84: the Refund cards show `display_status` (expiry is `expires_at` alone).
        $order->voucher?->append('display_status');
        $order->paidWithVoucher?->append('display_status');

        // ADR-116 2026-11-03 addendum decision 8: a chat now tied to a phone shows it.
        $chatIds = $order->customerNotifications->pluck('chat_id')->filter()->unique();
        $verified = $chatIds->isEmpty() ? collect() : WhatsappContact::query()->whereIn('chat_id', $chatIds)->whereNotNull('phone')->pluck('phone', 'chat_id');
        $order->customerNotifications->each(fn ($row) => $row->setAttribute('verified_phone', $row->chat_id !== null ? $verified->get($row->chat_id) : null));

        return response()->json([
            ...$order->toArray(),
            // ADR-073 decision 7: computed, not a stored column — lets
            // the frontend disable/hide the Refund to Wallet button on
            // a fresh page load too, not just right after a successful
            // action in the same session.
            'wallet_refunded' => $order->isAlreadyRefundedToWallet(),
            // ADR-022 multi-gateway review addendum, decision 13: which gateway took the payment, by name.
            'payment_gateway_name' => $order->payment_gateway !== null ? $this->gateways->displayName($order->payment_gateway) : null,
            'payment_channel_label' => PaymentMethod::paidThroughLabel(PaymentMethod::channelIndex(), $order->channel_code, $order->payment_method) ?? PaymentMethod::orderMethodLabel($order->payment_method),
            // ADR-154 decision 28: a foreign order's money as the customer paid it (the RM columns are its MYR book),
            // and what the gateway paid for it with its FX difference once settled. Null for a Malaysian order.
            'charge' => $order->chargeDisplay(),
            'settlement' => SettledTransaction::forOrders([$order->id])[$order->id] ?? null,
            // ADR-124: the customer's game login, never a secret value
            // (those come only from OrderCredentialController::reveal()).
            'customer_login' => OrderCredential::query()->where('order_id', $order->id)->first()?->adminSummary(),
            // ADR-125 decisions 8/42 + 47: drives the Manual Queue actions
            // and hides "Check from Supplier" for a supplier with no API.
            'is_manual_supplier' => $order->supplier !== null && ! $order->supplier->isApiBacked(),
            // ADR-102 decision 11 (b) — the underlying LedgerEntry's own
            // amount/created_at, not just the boolean above: the "Wallet
            // Refund" card needs to show more than a yes/no.
            'wallet_refund' => ($entry = $order->walletRefundLedgerEntry()) !== null ? [
                'amount' => $entry->amount,
                'created_at' => $entry->created_at?->toISOString(),
            ] : null,
            // ADR-102 decision 12 — the same three badge booleans
            // index() computes via cheap correlated subqueries, mirrored
            // here from already-loaded relations/values (free — no
            // extra query) so OrderDetail (which extends the list's
            // shape) never has to special-case a field only present on
            // one of the two endpoints.
            'has_used_voucher' => $order->voucherRedemption !== null,
            'has_compensation_voucher' => $order->voucher !== null,
            'has_wallet_refund' => $entry !== null,
            // ADR-024 addendum (2026-09-17, restore-only) — the 4th
            // compensation badge: true once this order's own redemption
            // is 'restored', independent of has_compensation_voucher
            // (a full-cover-by-voucher order restores but mints no new
            // voucher, so that one alone would stay false forever).
            'has_voucher_restored' => $order->voucherRedemption?->status === 'restored',
            // ADR-094 decision 30 — gates Issue Voucher / Refund to Wallet;
            // the preview is the exact amount settle() would use.
            'compensable' => $compensable = $order->delivery_status->isCompensable() && ! $order->isAlreadyCompensated(),
            'compensation_preview' => $compensable ? $this->compensationPreview($order) : null,
            // ADR-026 addendum (2026-09-16), renamed by ADR-102 decision
            // 3/5 — drives the "Resending is unlikely to change this
            // outcome" warning next to the Resend Delivery button,
            // computed server-side so the frontend never hand-copies
            // Digiflazz's own rc table.
            'delivery_retry_unsafe_with_same_reference' => ResendSafety::unsafeWithSameReference($order),
            // ADR-102 decision 3 — the SCOPED rule (non-combo: NeedsReview
            // only; combo: regardless of Failed/NeedsReview) that
            // actually disables the Resend/Retry button and requires a
            // logged override reason to proceed anyway.
            'resend_unsafe_to_override' => ResendSafety::needsOverride($order),
            // ADR-103 decision 17: true with or without seeded legs, so the
            // panel never offers a plain order's actions on a combo.
            'is_combo' => $order->isCombo(),
            // ADR-102 2026-10-05 addendum, decisions 4/6 — a needs_review
            // order the supplier can safely be asked about: shows Check
            // from Supplier, and Confirm Failed asks the supplier first.
            'supplier_askable' => $order->delivery_status === DeliveryStatus::NeedsReview
                && SupplierDeliveryCheckService::canAskAboutNeedsReview($order),
            // ADR-107 decision 3, generalized by ADR-111 decision 7 — true
            // once ANY order (not just combo) delivered with a reconciled
            // negative platform_profit, or a material drift from the
            // pre-reconciliation estimate (never blocks delivery; this is
            // the after-the-fact visibility signal instead). Drives the
            // Order Detail "Profit Adjusted" info card.
            'profit_reconciled_flagged' => $order->hasReconciledProfitFlag(),
            // ADR-102 2026-11-15 addendum: supplier results that arrived after
            // the order or a combo leg was final. Drives the Order Detail
            // banner and the warning in the settle and resend modals.
            'late_supplier_results' => $order->lateSupplierResults()->with('leg:id,leg_number')->orderBy('id')->get()
                ->map(fn (LateSupplierResult $r) => [
                    'outcome' => $r->outcome->value,
                    'leg_id' => $r->order_delivery_leg_id,
                    'leg_number' => $r->leg?->leg_number,
                    'supplier_reference' => $r->supplier_reference,
                    'created_at' => $r->created_at?->toISOString(),
                ])->all(),
            // ADR-108 2026-10-04 addendum — what the ledger holds for this
            // order (null: earned nothing). platform_profit/affiliate_profit
            // above stay the expected figures.
            'earned_profit' => EarnedProfit::of($order),
            // ADR-102 2026-12-01 addendum: shows Reopen on the late-result banner.
            'reopenable_after_late_failure' => $order->delivery_status === DeliveryStatus::Delivered
                && ! $order->isCombo()
                && LateFailureReopenService::evidence($order) !== null,
            // ADR-102 2026-12-01 combo addendum (C5): the legs Reopen shows on.
            'reopenable_leg_ids' => $order->isCombo() ? LateFailureReopenService::reopenableLegIds($order) : [],
            // ADR-111 addendum — one "Cost Price" figure, not two
            // competing columns (raw `cost_price` catalog snapshot vs
            // `real_cost_price_sen`): whichever cost actually went into
            // the currently-stored `platform_profit`, plus a basis label
            // so the figure is never ambiguous to read. Reverse-calculate
            // Selling Price − Cost Price − Affiliate Profit and it always
            // equals Platform Profit.
            'effective_cost_price' => $order->effectiveCostPriceSen(),
            'cost_basis' => $order->costBasis(),
            // ADR-106 2026-11-02 addendum: Delivery Logs' "Cost vs checkout", per delivered unit.
            'cost_vs_checkout' => $order->costVsCheckout(),
            // ADR-134 decision 13: the rate that cost is at — `market` (before ADR-134) or `landed` (what the deposit cost).
            'cost_rate' => $order->cost_rate,
            // ADR-126 decisions 10, 16: the Joki card — what was bought, who
            // has it, every Assign and progress update, and the rank model
            // for the progress picker.
            'joki' => $order->isJoki() ? $this->jokiDetail($order) : null,
        ]);
    }

    /** Null when no amount is derivable (a leg without a frozen price) — settle() refuses those too. */
    private function compensationPreview(Order $order): ?array
    {
        try {
            return $this->settlement->preview($order);
        } catch (OrderFulfillmentException) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function jokiDetail(Order $order): array
    {
        $joki = $order->jokiOrder;

        return [
            'from_rank' => $joki?->from_rank,
            'to_rank' => $joki?->to_rank,
            'current_rank' => $joki?->current_rank,
            'current_rank_at' => $joki?->current_rank_at?->toISOString(),
            'is_express' => (bool) $joki?->is_express,
            'role' => $joki?->role,
            'hero_request' => $joki?->hero_request,
            'play_window' => $joki?->play_window,
            'payout_share_pct' => $joki?->payout_share_pct,
            'is_with_penjoki' => (bool) $order->supplier?->isPenjoki(),
            'assignments' => $order->jokiAssignments()->with(['fromSupplier:id,name', 'toSupplier:id,name'])->get()->map(fn (JokiAssignment $a) => [
                'from' => $a->fromSupplier?->name,
                'to' => $a->toSupplier?->name,
                'by' => $a->assigned_by,
                'at' => $a->created_at?->toISOString(),
            ]),
            'progress' => JokiProgressUpdate::query()->where('order_id', $order->id)->oldest('id')->get()->map(fn (JokiProgressUpdate $u) => [
                'rank' => $u->rank['label'] ?? null,
                'by' => $u->actor,
                'channel' => $u->channel,
                'at' => $u->created_at?->toISOString(),
            ]),
            'tiers' => JokiTier::query()->orderBy('sort_order')->get(['id', 'name', 'kind', 'divisions', 'stars_per_division', 'mythic_from_stars']),
        ];
    }
}
