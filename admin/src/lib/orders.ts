import type { JokiOrderDetail } from "@/lib/joki";
import { apiFetch, apiDownload } from "@/lib/api-client";
import { todayInKL } from "@/lib/date-range";
import type { Game } from "@/lib/games";
import type { Voucher } from "@/lib/vouchers";
import type { CustomerLogin } from "@/lib/order-credentials";


/**
 * ORD-1..7 — list + detail + retry-delivery (ORD-7 / ADR-014) +
 * resend (ADR-017's package-swap counterpart) + issueVoucherFromOrder
 * (ORD-7's other resolution path). Export (ORD-5, ADR-108 decision 9)
 * finally built; see backend/app/Http/Controllers/Admin/OrderController.php.
 */
export interface OrderListItem {
  id: number;
  order_number: string;
  customer_email: string;
  player_id: string;
  server_id: string | null;
  selling_price: number;
  transaction_fee: number;
  final_amount: number;
  platform_profit: number;
  payment_status: "pending" | "paid" | "failed";
  delivery_status: "not_started" | "processing" | "delivered" | "failed" | "needs_review" | "pending" | "partially_delivered";
  payment_method: string | null;
  /** The method that took the payment ("GrabPay"); null for a voucher cover, a wallet order or an old order. */
  payment_channel_label?: string | null;
  created_at: string;
  paid_at?: string | null;
  delivered_at?: string | null;
  game: { id: number; name: string } | null;
  package: { id: number; name: string; supplier_package_ref?: string; catalog_code?: string | null } | null;
  supplier_id: number | null;
  supplier_product_ref?: string | null;
  // Which brand's storefront this order belongs to (always set — every
  // order has an affiliate, ADR-061) and, for a wallet order placed via
  // the Reseller API/Bot (ADR-074/075), which Reseller account placed
  // it — mutually informative, never both meaningfully "the source" at
  // once: a wallet order's affiliate is always the platform's own
  // primary brand (ADR-073 decision 5), so wallet_reseller is the one
  // that actually answers "where did this order come from".
  // ADR-108 decision 5 — is_primary rides along so the Source column can
  // tell a genuine partner Affiliate apart from the primary brand's own
  // order (both carry a non-null affiliate).
  affiliate: { id: number; business_name: string; is_primary: boolean } | null;
  wallet_reseller: { id: number; business_name: string } | null;
  // ADR-102 decision 12 — small compensation badges next to the
  // existing payment/delivery status tags, computed server-side (cheap
  // correlated-subquery booleans, never an N+1 per row) from the same
  // underlying facts decision 11's Order Detail cards show. An order
  // can carry more than one at once (e.g. paid with a voucher AND
  // later had a compensation voucher issued) — deliberately not folded
  // into `delivery_status`, an orthogonal axis (ADR-102 decision 12).
  has_used_voucher: boolean;
  has_compensation_voucher: boolean;
  has_wallet_refund: boolean;
  // ADR-024 addendum (2026-09-17, restore-only): true once this order's
  // own voucher redemption is 'restored' — independent of
  // has_compensation_voucher, which stays false for a full-cover-by-
  // voucher order (it restores the original voucher, but its own cash
  // portion is 0, so no new voucher is minted). Also gates the "Issue
  // Voucher…"/"Restore Voucher…" button off, same reasoning as `voucher`.
  has_voucher_restored: boolean;
}

/**
 * ADR-017 decision #4: one row per admin resend attempt — the
 * "Delivery Logs" history table renders this, most recent first.
 *
 * ADR-106 decision 2: widened beyond admin resends — `attempt_type`
 * discriminates which write site produced a given row. `initial` is
 * the durable counterpart to what DeliveryLogsTable.tsx used to
 * synthesize live from mutable Order columns; `manual_confirm` is
 * markDeliveredManually()'s own attempt. `price_diff_sen` is `null`
 * for both (decision 4 — no live-cost comparison is ever made on a
 * first attempt or a manual confirmation), genuinely different from a
 * resend's real `0` diff.
 */
export interface OrderResendAttempt {
  id: number;
  // ADR-106 addendum (2026-09-21): set for a combo leg's own attempt, null for an order-level one.
  order_delivery_leg_id?: number | null;
  attempt_type: "initial" | "retry" | "resend" | "manual_confirm" | "late_failure_reopen";
  package: { id: number; name: string; supplier_package_ref?: string } | null;
  cost_price_sen: number;
  standard_selling_price_sen: number;
  price_diff_sen: number | null;
  // 2026-09-15 bugfix: "pending" self-corrects to success/failed the
  // moment the real async outcome resolves — see
  // OrderFulfillmentService::resolvePendingResendAttempt().
  outcome: "success" | "failed" | "pending";
  supplier_response?: Record<string, unknown> | null;
  note: string | null;
  triggered_by: string | null;
  created_at: string;
}

/**
 * ADR-094 decision 12 (Phase 4): one row per real outbound supplier
 * call a combo order makes — empty for every ordinary single-supplier
 * order. `component_package`/`supplier` are always present once a leg
 * exists (both required at creation, decision 1).
 */
export interface OrderDeliveryLeg {
  id: number;
  leg_number: number;
  status: "not_started" | "processing" | "delivered" | "failed" | "needs_review" | "pending";
  supplier_reference: string | null;
  failure_reason: string | null;
  delivered_at: string | null;
  /** supplier_package_ref (2026-09-16 addendum): the actual SKU this leg submitted — distinct from `supplier_reference` above, which is the supplier's own transaction/response id, not the product code. */
  component_package: { id: number; name: string; denomination: number | null; supplier_package_ref: string | null } | null;
  supplier: { id: number; name: string } | null;
}

export interface OrderPaymentReceipt {
  id: number;
  email: string;
  // Paid after the order failed: the receipt shows the amount only.
  after_failure: boolean;
  status: "queued" | "sent" | "failed";
  attempts: number;
  error: string | null;
  sent_at: string | null;
  created_at: string;
}

export interface CustomerNotification {
  id: number;
  event: "voucher_issued" | "voucher_restored" | "delivered_receipt" | "status_card" | "optin_reply" | "supplier_order_post" | "supplier_sla_reminder" | string;
  // ADR-125 decision 53: "bot" goes to a WhatsApp group (`chat_id`), never a phone: a supplier's group,
  // or since the ADR-116 2026-11-14 addendum a reseller's (events starting `bot_`).
  session: "customer_support" | "bot";
  phone: string | null;
  chat_id: string | null;
  // ADR-116 2026-11-03 addendum: the checkout phone this `@lid` chat was verified as, if tied.
  verified_phone?: string | null;
  // ADR-116 2026-11-14 addendum: unknown (may have been sent), expired, superseded.
  status: "queued" | "sent" | "failed" | "skipped" | "unknown" | "expired" | "superseded";
  attempts: number;
  error: string | null;
  sent_at: string | null;
  created_at: string;
}

export interface OrderDetail extends OrderListItem {
  reference_number: string | null;
  /** ADR-154 decision 28: where the customer bought, and the currency charged. Every RM field is the MYR book. */
  region: string;
  currency: string;
  /** A foreign order's money as the customer paid it, formatted ("S$3.36"); null for a Malaysian order. */
  charge: { selling: string; promo: string; voucher: string; fee: string; final: string } | null;
  /** What the gateway paid in MYR (sen) and the FX difference against the booked MYR; null until settled. */
  settlement: { settled_sen: number; fx_sen: number } | null;
  customer_phone: string | null;
  cost_price: number;
  standard_selling_price: number;
  affiliate_markup_pct: string;
  wholesale_markup_pct?: string | null;
  voucher_discount: number | null;
  /** ADR-118: a promo code's discount, already taken off `selling_price`. */
  promo_discount_sen: number;
  promo_code: { id: number; code: string } | null;
  /** ADR-118 V6: the KOL this order counts for, redeemed here or earlier. */
  attributed_promo_code: { id: number; code: string; campaign: { id: number; name: string } | null } | null;
  affiliate_profit: number;
  pricing_basis: PricingBasis;
  member_discount_percent: string | null;
  // ADR-105 decision 3 — the package's own markup_percent at checkout
  // time, frozen for a Member-basis order only (null for every other
  // basis); OrderResendService reconciles a resend against this instead
  // of the target package's current one.
  markup_percent: string | null;
  normal_selling_price: number | null;
  membership: { id: number; email: string; membership_plan: { name: string } } | null;
  /** ADR-141 decision 27: the Night Market card the order used; null for every other basis. */
  night_market_card: { id: number; week_key: string; cut_permille: number; is_upsize: boolean } | null;
  payment_ref: string | null;
  /** ADR-022 multi-gateway review addendum, decision 13: the gateway's key and its name for people. */
  payment_gateway: string | null;
  payment_gateway_name: string | null;
  supplier_ref: string | null;
  supplier_response: Record<string, unknown> | null;
  // Full Game shape (not the list endpoint's {id,name} projection) —
  // ADR-017's resend gate needs player_validator_enabled/profile_id.
  game: Game | null;
  supplier: { id: number; name: string; currency?: string } | null;
  // affiliate/wallet_reseller inherited from OrderListItem — non-null
  // wallet_reseller here is also the signal the order detail screen
  // uses to swap "Issue Voucher" for "Refund to Wallet" (ADR-073
  // decision 5/7), never both.
  // ADR-073 decision 7: computed server-side (not a stored column) —
  // true once a wallet_refund ledger entry exists for this order.
  wallet_refunded: boolean;
  // ADR-102 decision 11 (b) — the underlying LedgerEntry's own
  // amount/created_at, not just the boolean above. Null whenever
  // wallet_refunded is false.
  wallet_refund: { amount: number; created_at: string } | null;
  // ADR-124: null when the order has no customer login. Absent on sandbox orders.
  customer_login?: CustomerLogin | null;
  resend_attempts: OrderResendAttempt[];
  // VCH-7: null until VoucherController::storeFromOrder() has been
  // called for this order — the unique index on vouchers.order_id
  // guarantees at most one. This is the COMPENSATION voucher (issued
  // because this order failed) — see paid_with_voucher below for the
  // other, unrelated direction.
  voucher: Voucher | null;
  // ADR-102 decision 11 (a) — the voucher this order was PAID WITH
  // (orders.voucher_id, set at checkout) — a real, distinct fact from
  // `voucher` above, never exposed anywhere before this ADR.
  paid_with_voucher: Voucher | null;
  // This order's redemption of paid_with_voucher. `restored_amount` is what
  // was given back — all of it for a failed order, the undelivered share
  // for a partially delivered one (ADR-094 decision 34).
  voucher_redemption: { amount: number; restored_amount: number | null; status: string } | null;
  // ADR-094 decision 12: empty for every ordinary order.
  delivery_legs: OrderDeliveryLeg[];
  // ADR-103 decision 17: true with or without seeded legs. Decide on this,
  // not on `delivery_legs`: a paid combo can have none yet.
  is_combo: boolean;
  // ADR-116 decision 9 — WhatsApp messages sent (or skipped) to the customer.
  customer_notifications: CustomerNotification[];
  // ADR-116 2026-12-06 addendum, decision 12 — the payment receipt email; null when none was written.
  payment_receipt: OrderPaymentReceipt | null;
  // ADR-094 decision 30 — failed or partially_delivered, and not yet
  // compensated: gates Issue Voucher / Refund to Wallet.
  compensable: boolean;
  // ADR-108 2026-10-04 addendum — profit actually credited to the ledger
  // for this order (corrections included); null when it earned nothing.
  // platform_profit / affiliate_profit are the expected (planned) figures.
  earned_profit: { platform: number; affiliate: number } | null;
  // ADR-018: a sandbox order — never reaches the ledger.
  is_test: boolean;
  // The exact amounts compensating would use (a formula, never typed —
  // decision 33). Null when not compensable, or no amount is derivable.
  compensation_preview: CompensationPreview | null;
  // ADR-026 addendum (2026-09-16), renamed by ADR-102 decision 3/5 —
  // computed server-side from the persisted error_code (Digiflazz's
  // own rc table / Gamevion's duplicate_reference), never a second
  // hand-copied rc list here. The raw signal: drives the Resend
  // Delivery futility warning text.
  delivery_retry_unsafe_with_same_reference: boolean;
  // ADR-102 decision 3, folded by ADR-103 decision 8 — the SCOPED rule
  // that actually disables the Resend/Retry button and requires a
  // logged override_reason to proceed anyway: non-combo only from
  // needs_review; combo via an OR-rollup across legs (unsafe if any
  // leg is currently needs_review with its own unsafe flag set).
  resend_unsafe_to_override: boolean;
  // ADR-102 2026-10-05 addendum — a needs_review order the supplier can
  // safely be asked about: Check from Supplier shows, and Confirm Failed
  // asks the supplier first (no override).
  supplier_askable: boolean;
  // ADR-125 decisions 8/42: a manual supplier's order — confirmed through
  // the Manual Queue actions, never Mark Delivered or Check from Supplier.
  is_manual_supplier?: boolean;
  /** ADR-126: the Joki card; null for every non-joki order. */
  joki?: JokiOrderDetail | null;
  // ADR-107 decision 3, generalized by ADR-111 decision 7 — true once ANY
  // order (not just combo) delivered with a reconciled negative
  // platform_profit, or a material drift from the pre-reconciliation
  // estimate (never blocks delivery; this is the after-the-fact
  // visibility signal instead, so an admin notices without watching
  // every resend).
  profit_reconciled_flagged: boolean;
  // ADR-102 2026-11-15 addendum — supplier results that arrived after the
  // order (or a combo leg) was final. "success" may mean the player has the
  // item; "failure" may mean they don't.
  late_supplier_results?: LateSupplierResult[];
  // ADR-102 2026-12-01 addendum — delivered, not a combo, and the supplier
  // failed it late on the reference that delivered it: shows Reopen.
  reopenable_after_late_failure?: boolean;
  // ADR-102 2026-12-01 combo addendum — the combo legs Reopen shows on.
  reopenable_leg_ids?: number[];
  // ADR-111 addendum (2026-09-22) — one Cost Price figure, not two
  // competing ones (`cost_price` catalog snapshot vs the internal
  // `real_cost_price_sen`): whichever cost actually produced the
  // stored `platform_profit` above, so Selling Price − Cost Price −
  // Affiliate Profit always reconciles to it. `cost_basis` says which
  // one — 'real' (the supplier's own actual price), 'mixed' (combo
  // only — some legs real, one or more fell back to catalog), or
  // 'estimated' (catalog snapshot, either not yet delivered or the
  // real-cost-reconciliation flag was off at delivery time).
  effective_cost_price: number;
  cost_basis: "real" | "mixed" | "estimated";
  // ADR-134 decision 13: the rate that cost is at — "landed" (what the supplier deposit cost) or "market" (orders before ADR-134, which read high).
  cost_rate: "market" | "landed";
  // ADR-106 2026-11-02 addendum: Delivery Logs' "Cost vs checkout", one
  // entry per delivered unit (the order, or a combo leg), keyed to the
  // attempt row that delivered it. Absent on older API shapes.
  cost_vs_checkout?: CostVsCheckout[];
}

export interface CostVsCheckout {
  attempt_id: number;
  order_delivery_leg_id: number | null;
  cost_vs_checkout_sen: number;
  cost_basis: "real" | "mixed" | "estimated";
}

export interface OrderPage {
  data: OrderListItem[];
  current_page: number;
  last_page: number;
  total: number;
}

export type OrderStatusFilter =
  | "all"
  | "need_action"
  | "failed"
  | "needs_review"
  | "processing"
  | "completed"
  | "today";

/** ADR-092 2026-11-26 addendum: the page defaults to paid; "all" sends nothing. */
export type OrderPaymentFilter = "paid" | "pending" | "failed";

/** ADR-108 decision 5 — single-select, mirrors the Source column's own 3 states. */
export type OrderSourceFilter = "reseller" | "affiliate" | "direct";

/** ADR-126 decision 25: login = has a customer login; joki = the Fixed basis; top-up = neither. */
export type OrderTypeFilter = "topup" | "login" | "joki";

export interface OrderListFilters {
  status?: OrderStatusFilter;
  payment?: OrderPaymentFilter;
  search?: string;
  page?: number;
  source?: OrderSourceFilter;
  type?: OrderTypeFilter;
  gameId?: number;
  dateFrom?: string;
  dateTo?: string;
  /** ADR-154 decision 28: 'MY' | 'SG' | 'PH'. */
  region?: string;
}

function buildOrderFilterQuery(params: OrderListFilters): URLSearchParams {
  const query = new URLSearchParams();
  if (params.status && params.status !== "all") query.set("status", params.status);
  if (params.payment) query.set("payment", params.payment);
  if (params.search) query.set("search", params.search);
  if (params.page) query.set("page", String(params.page));
  if (params.source) query.set("source", params.source);
  if (params.type) query.set("type", params.type);
  if (params.gameId) query.set("game_id", String(params.gameId));
  if (params.dateFrom) query.set("date_from", params.dateFrom);
  if (params.dateTo) query.set("date_to", params.dateTo);
  if (params.region) query.set("region", params.region);

  return query;
}

export function listOrders(params: OrderListFilters = {}) {
  const qs = buildOrderFilterQuery(params).toString();

  return apiFetch<OrderPage>(`/api/orders${qs ? `?${qs}` : ""}`);
}

/**
 * ADR-108 decision 9 (ORD-5) — a file download via apiDownload(). Respects every
 * filter listOrders() does, via the same buildOrderFilterQuery(). Since
 * the 2026-10-04 addendum the file is an Excel workbook (Summary + Orders).
 */
export async function exportOrders(params: OrderListFilters = {}): Promise<void> {
  const qs = buildOrderFilterQuery(params).toString();
  await apiDownload(`/api/orders/export${qs ? `?${qs}` : ""}`, `orders-${todayInKL()}.xlsx`);
}

/**
 * ADR-092: the six Orders KPI-card counts, one lean grouped-count read
 * decoupled from listOrders()'s paginated fetch — polled on an interval
 * by the page itself, never recomputed by search/filter changes.
 */
export interface OrderSummary {
  need_action: number;
  needs_review: number;
  processing: number;
  completed: number;
  today: number;
  all: number;
}

export function getOrderSummary() {
  return apiFetch<OrderSummary>("/api/orders/summary");
}

export function getOrder(id: number) {
  return apiFetch<OrderDetail>(`/api/orders/${id}`);
}

/**
 * ADR-017: queues ResendOrderDeliveryJob against a (possibly
 * different, same-game-only) package — backend rejects (422) unless
 * delivery_status is already "failed" and the package belongs to the
 * order's own game. The admin UI's package picker defaults to the
 * order's own `package_id`, so a same-package call here reproduces
 * ORD-7's original plain "Retry Delivery" behavior (the two buttons
 * were merged into one flow, founder feedback 2026-07-27) — the plain
 * `POST /api/orders/{order}/retry-delivery` endpoint (ADR-014) still
 * exists on the backend, just isn't called from this UI anymore.
 */
/**
 * ADR-105 2026-10-06 decision 12/15 — what one resend to this package
 * would record, computed by the backend's OrderResendService::preflight().
 * The modal shows it; it never re-derives a profit or a guard itself.
 */
export interface ResendImpact {
  cost_price: number;
  cost_diff: number;
  affiliate_profit: number;
  platform_profit: number;
  override_required: boolean;
  blocked_reason: string | null;
}

export interface ResendOption {
  id: number;
  name: string;
  supplier_package_ref: string | null;
  impact: ResendImpact;
}

export function getResendOptions(id: number) {
  return apiFetch<{ data: ResendOption[] }>(`/api/orders/${id}/resend-options`).then((r) => r.data);
}

export function resendOrderDelivery(
  id: number,
  values: {
    package_id: number;
    note?: string;
    override_reason?: string;
    // ADR-102 decision 10 — an optional correction to a customer-typo'd
    // Player ID/Server ID, applied before resubmitting.
    player_id?: string;
    server_id?: string;
  },
) {
  return apiFetch<{ message: string }>(`/api/orders/${id}/resend`, { method: "POST", body: values });
}

/**
 * ADR-017 decision #6: re-validates the order's own player_id/server_id
 * before the resend button is actionable, for games with a validator
 * profile assigned — reuses the same public, no-auth endpoint
 * (ADR-011) the storefront wizard already calls (storefront/src/lib/checkout.ts).
 * Writes a `player_validations` row the backend's own resend guard
 * then checks (same server-side enforcement CheckoutController uses).
 */
export interface ValidatePlayerForResendResult {
  status: "invalid" | "region_unknown" | "wrong_region" | "valid";
  nickname: string | null;
  country_code?: string | null;
  redirect_game?: { slug: string; name: string } | null;
}

export function validatePlayerForResend(gameId: number, playerId: string, serverId?: string | null) {
  return apiFetch<ValidatePlayerForResendResult>(`/api/games/${gameId}/validate-player`, {
    method: "POST",
    body: { player_id: playerId, server_id: serverId || undefined },
  });
}

/**
 * ADR-014's plain retry (no package swap) — the counterpart to
 * resendOrderDelivery() above. ADR-094 decision 10: this is the ONLY
 * retry path that actually works for a combo order — resendOrderDelivery()
 * always rejects one (422, "use the ordinary Resend Delivery retry
 * instead"), since its package-swap tool assumes exactly one
 * supplier_product_ref to copy onto the Order, meaningless for a
 * multi-leg combo. The orders page routes combo orders (`is_combo`) here
 * instead of opening ResendDeliveryModal.
 */
export function retryOrderDelivery(id: number, values: { override_reason?: string } = {}) {
  return apiFetch<{ message: string }>(`/api/orders/${id}/retry-delivery`, { method: "POST", body: values });
}

/**
 * ORD-7's other resolution path (ADR-004: retry-delivery or voucher,
 * never a cash refund). The backend computes the amount itself
 * (ADR-094 decision 33 — `OrderDetail.compensation_preview`); a typed
 * amount is refused. Rejects (422) unless the order is `failed` or
 * `partially_delivered` and not yet compensated.
 *
 * ADR-024 addendum (2026-09-17, restore-only): a full-cover-by-voucher
 * order has a genuinely zero cash portion — the backend restores the
 * order's original voucher but mints no new one, and the response
 * reflects that (`restored_only: true`, `voucher: null`) instead of
 * pretending a Voucher was created. `IssueVoucherModal` decides its
 * own title/copy from `OrderDetail`'s already-known amount before the
 * request even fires; this return shape is what the success handler
 * branches on afterwards.
 */
/**
 * ADR-094 decision 33 — the undelivered share of what the customer
 * paid: `cash_sen` comes back as a new voucher (or a wallet credit),
 * `voucher_restore_sen` goes back onto the voucher the order paid with.
 */
export interface CompensationPreview {
  instrument: "voucher" | "wallet";
  cash_sen: number;
  voucher_restore_sen: number;
  total_sen: number;
}

export interface IssueVoucherResult {
  restored_only: boolean;
  voucher: Voucher | null;
}

export function issueVoucherFromOrder(id: number, values: { reason?: string } = {}) {
  return apiFetch<IssueVoucherResult>(`/api/orders/${id}/voucher`, { method: "POST", body: values });
}

/**
 * ADR-073 decision 7: the wallet-order counterpart to
 * issueVoucherFromOrder() above — replaces it entirely (never offered
 * alongside) whenever `wallet_reseller` is set. Credits the undelivered
 * share of `final_amount` (all of it for a failed order) back into that
 * Reseller's wallet balance; no cash ever leaves the platform.
 */
export function refundOrderToWallet(id: number) {
  return apiFetch<OrderDetail>(`/api/orders/${id}/refund-to-wallet`, { method: "POST" });
}

/**
 * ADR-026 decision 4a — the one needs_review exit that isn't a retry.
 * `supplier_ref` is required: Gamevion's dashboard has no
 * reference-number search (confirmed live, ADR-026's Context), so the
 * admin must cross-reference by date range + player ID + game and
 * paste back the real invoice number they find there. Backend rejects
 * (422) unless delivery_status is already "needs_review".
 */
export interface MarkOrderDeliveredValues {
  supplier_ref: string;
  /** ADR-127 PR D: what the supplier charged, in its own currency; the real cost and the drawdown. */
  supplier_price: number;
  note?: string;
}

export function markOrderDelivered(id: number, values: MarkOrderDeliveredValues) {
  return apiFetch<OrderDetail>(`/api/orders/${id}/mark-delivered`, { method: "POST", body: values });
}

/**
 * ADR-026 addendum (2026-09-16) — the other needs_review exit decision
 * 4c's own text always assumed existed: lands the order on plain
 * `failed`, unblocking the existing Issue Voucher action (a
 * deliberately separate second step, not collapsed into this one).
 * `note` is required — an admin's own "I've confirmed this genuinely
 * failed" claim, same discipline as markOrderDelivered() but for the
 * opposite outcome. Backend rejects (422) unless delivery_status is
 * already "needs_review". On a combo with a delivered leg it lands on
 * `partially_delivered` instead (ADR-094 decision 31).
 */
export function confirmOrderDeliveryFailed(id: number, values: { note: string }) {
  return apiFetch<OrderDetail>(`/api/orders/${id}/confirm-failed`, { method: "POST", body: values });
}

/** ADR-102 2026-12-01 addendum — Delivered → Failed after a late supplier failure (super admin). */
export function reopenOrderAfterLateFailure(id: number, values: { note: string; leg_id?: number }) {
  return apiFetch<OrderDetail>(`/api/orders/${id}/reopen-after-late-failure`, { method: "POST", body: values });
}

/**
 * ADR-096 — a single supplier/gateway status-check response, shown
 * verbatim as a receipt of what the manual-poll button just did. `type`
 * distinguishes a plain order (one `outcome`/`data` pair) from a combo
 * order (one entry per still-Pending leg, decision 3 — one button
 * checks every leg in one call).
 */
export interface ManualCheckResult {
  type: "plain" | "combo";
  outcome?: string;
  applied?: boolean;
  data?: unknown;
  error_code?: string | null;
  error_message?: string | null;
  legs?: Array<{
    leg_number: number;
    outcome: string;
    applied: boolean;
    data?: unknown;
    error_code?: string | null;
    error_message?: string | null;
  }>;
}

export interface ManualCheckSupplierResponse {
  result: ManualCheckResult;
  delivery_status: OrderDetail["delivery_status"];
  delivered_at: string | null;
  supplier_ref: string | null;
}

export interface ManualCheckGatewayResponse {
  result: ManualCheckResult;
  payment_status: OrderDetail["payment_status"];
  paid_at: string | null;
}

/**
 * ADR-096 decision 5 — synchronous on purpose: the raw supplier
 * response is shown the moment this resolves, not via a queued job's
 * delayed result. A 422 (cooldown active) carries `retry_after_seconds`
 * on the thrown ApiError's `.payload`.
 */
export function checkOrderSupplier(id: number) {
  return apiFetch<ManualCheckSupplierResponse>(`/api/orders/${id}/check-supplier`, { method: "POST" });
}

/** ADR-096 — the payment-side counterpart to checkOrderSupplier() above. */
export function checkOrderGateway(id: number) {
  return apiFetch<ManualCheckGatewayResponse>(`/api/orders/${id}/check-gateway`, { method: "POST" });
}

/** ADR-125 decision 8: one row of the Manual Queue (Pending or NeedsReview on a manual supplier). */
export interface ManualQueueItem {
  id: number;
  order_number: string;
  game: string | null;
  package: string | null;
  supplier: string | null;
  player_id: string;
  delivery_status: "pending" | "needs_review";
  supplier_id: number;
  paid_at: string | null;
  is_stale: boolean;
  login_wiped: boolean;
  cost_price: number;
  selling_price: number;
}

export function listManualQueue() {
  return apiFetch<ManualQueueItem[]>(`/api/manual-queue`);
}

/** ADR-125 decision 36: realCostSen null = the agreed cost; any other value needs a reason. */
export function confirmManualDelivered(id: number, values: { supplier_id: number; real_cost_sen?: number | null; reason?: string | null }) {
  return apiFetch<{ order_number: string; delivery_status: string }>(`/api/orders/${id}/manual/delivered`, { method: "POST", body: values });
}

/** ADR-126 decision 18: `supplierId` is the supplier on screen; the backend refuses if the order has moved. */
export function confirmManualFailed(id: number, supplierId: number, reason: string) {
  return apiFetch<{ order_number: string; delivery_status: string }>(`/api/orders/${id}/manual/failed`, { method: "POST", body: { supplier_id: supplierId, reason } });
}

/** ADR-125 decision 42: before any compensation only; the reason is required. */
export function correctManualToDelivered(id: number, values: { supplier_id: number; real_cost_sen?: number | null; reason: string }) {
  return apiFetch<{ order_number: string; delivery_status: string }>(`/api/orders/${id}/manual/correct-to-delivered`, { method: "POST", body: values });
}

export interface LateSupplierResult {
  outcome: "success" | "failure";
  leg_id: number | null;
  leg_number: number | null;
  supplier_reference: string;
  created_at: string | null;
}

/** ADR-102 2026-11-15 addendum: a late Success means the credit may already be with the player. */
export function hasLateSupplierSuccess(order: Pick<OrderDetail, "late_supplier_results">): boolean {
  return (order.late_supplier_results ?? []).some((r) => r.outcome === "success");
}

/**
 * Every `App\Services\Pricing\PricingBasis` value. The backend's
 * PricingBasisLabelsTest fails when a case is missing here, and the
 * Record below fails tsc when one has no label (ADR-141 decision 27:
 * an unknown basis used to fall through to "Standard").
 */
export type PricingBasis = "standard" | "member" | "reseller-wallet" | "affiliate" | "fixed" | "night-market";

export const PRICING_BASIS_TAGS: Record<PricingBasis, { label: string; severity: "secondary" | "info" | "warn" | "success" | "danger" | "contrast" }> = {
  standard: { label: "Standard", severity: "secondary" },
  member: { label: "Member", severity: "info" },
  "reseller-wallet": { label: "Reseller Wallet", severity: "warn" },
  affiliate: { label: "Wholesale Tier", severity: "warn" },
  fixed: { label: "Joki", severity: "contrast" },
  "night-market": { label: "Night Market", severity: "success" },
};

