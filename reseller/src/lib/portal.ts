import { apiFetch, downloadFile } from "@/lib/api-client";
import type { Onboarding, OwnerType } from "@/lib/onboarding";

/**
 * ADR-059 59a read layer. Mirrors
 * `backend/app/Http/Controllers/Affiliate/*` + `AffiliateEarningsService`.
 * This client only forwards the bearer token and renders whatever the
 * backend returns — no money math here (foundation-security.md).
 */

export type PaymentStatus = "pending" | "paid" | "failed";
export type DeliveryStatus =
  | "not_started"
  | "processing"
  | "pending"
  | "needs_review"
  | "delivered"
  | "failed"
  | "partially_delivered";
export type SubscriptionStatus = "active" | "grace" | "lapsed";

export interface SubscriptionSnapshot {
  tier_name: string;
  status: SubscriptionStatus;
  monthly_fee_sen: number;
  next_charge_at: string | null;
  grace_until: string | null;
}

export interface DashboardStats {
  /** An owned brand has no wholesale tier (ADR-061 2026-10-30). */
  is_owned: boolean;
  earnings_balance: number;
  today: { orders: number; sales: number };
  this_month: { orders: number; sales: number };
  subscription: SubscriptionSnapshot | null;
}

/**
 * ADR-072 decision 5 / PR-G: the reseller-portal (wallet) `Order`
 * screens reuse this exact same shape, over a narrower backend response
 * (`ResellerPortal\OrderController`) — every affiliate-only field
 * (`reference_number`, `affiliate_profit`, the customer/money detail
 * fields) is simply absent from that response, never present-but-zero.
 */
export interface OrderListItem {
  order_number: string;
  reference_number?: string | null;
  game: { name: string; slug: string } | null;
  package_name: string | null;
  final_amount: number;
  /** Item 229: an owned brand's foreign order as its customer paid it (`final_amount` stays the RM book); null in Malaysia. */
  charge?: { final: string; fee: string } | null;
  // What the affiliate was actually credited (ADR-108 2026-10-04
  // addendum) — null when the order earned nothing (failed, unpaid…).
  affiliate_profit?: number | null;
  payment_status: PaymentStatus;
  delivery_status: DeliveryStatus;
  /** ADR-147: set (UTC) while a paid order waits for its supplier's cutoff to end. */
  held_until?: string | null;
  /** Wallet-order compensation is separate from delivery status. */
  wallet_refunded?: boolean;
  wallet_refund?: { amount_sen: number; refunded_at: string | null } | null;
  /** Affiliate-storefront compensation is separate from delivery status. */
  has_compensation_voucher?: boolean;
  has_voucher_restored?: boolean;
  paid_at?: string | null;
  created_at: string | null;
}

export interface OrderDetail extends OrderListItem {
  customer_email?: string | null;
  customer_name?: string | null;
  customer_phone?: string | null;
  player_id: string | null;
  server_id: string | null;
  affiliate_markup_pct?: number;
  voucher_discount?: number;
  /** ADR-118 V18: a promo code's discount (KOL codes on owned brands, event promos on any). */
  promo_discount?: number;
  transaction_fee?: number;
  payment_method?: string | null;
  delivered_at: string | null;
}

export interface Paginated<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface LedgerEntry {
  id: number;
  type: string;
  amount: number;
  reference_type: string | null;
  reference_id: number | null;
  /** Only present on the Reseller wallet ledger (reference_type "order") — not the Affiliate earnings ledger. */
  order_number?: string | null;
  /** ADR-139 decision 43: only on a Reseller wallet_rebate line. */
  rebate?: { period: string; kind: "step" | "adjustment"; step: number; threshold_sen: number | null } | null;
  reason: string | null;
  created_at: string | null;
}

export interface EarningsResponse {
  balance: number;
  entries: Paginated<LedgerEntry>;
}

export interface SubscriptionResponse {
  subscription:
    | (SubscriptionSnapshot & {
        current_period_started_at: string | null;
      })
    | null;
  charge_history: Array<{ id: number; amount: number; charged_at: string | null }>;
}

export interface OrderFilters {
  payment_status?: PaymentStatus;
  delivery_status?: DeliveryStatus;
  search?: string;
  page?: number;
  per_page?: number;
}

export function getDashboard(token: string) {
  return apiFetch<DashboardStats>("/api/affiliate/dashboard", { token });
}

/**
 * ADR-072 decision 5 / PR-G: both account types have an Orders screen,
 * over two different (but response-compatible) backend endpoints —
 * `ownerType` picks which one. `search` has no reseller-portal
 * equivalent (the backend endpoint doesn't accept it) — silently
 * ignored rather than sent for a reseller session.
 */
export function listOrders(
  token: string,
  ownerType: "affiliate" | "reseller",
  filters: OrderFilters = {},
) {
  const params = new URLSearchParams();
  if (filters.payment_status) params.set("payment_status", filters.payment_status);
  if (filters.delivery_status) params.set("delivery_status", filters.delivery_status);
  if (filters.search && ownerType === "affiliate") params.set("search", filters.search);
  if (filters.page) params.set("page", String(filters.page));
  if (filters.per_page) params.set("per_page", String(filters.per_page));
  const query = params.toString();

  const base = ownerType === "affiliate" ? "/api/affiliate/orders" : "/api/reseller-portal/orders";

  return apiFetch<Paginated<OrderListItem>>(`${base}${query ? `?${query}` : ""}`, { token });
}

/**
 * How many orders each delivery tab holds: the server's `total` for that
 * filter (one row per request), never a count of loaded rows.
 */
export async function countOrdersByDelivery(
  token: string,
  ownerType: "affiliate" | "reseller",
  statuses: DeliveryStatus[],
): Promise<Record<DeliveryStatus | "all", number>> {
  const keys: (DeliveryStatus | undefined)[] = [undefined, ...statuses];
  const totals = await Promise.all(
    keys.map((status) => listOrders(token, ownerType, { delivery_status: status, per_page: 1 }).then((r) => r.total)),
  );
  return Object.fromEntries(keys.map((status, i) => [status ?? "all", totals[i]])) as Record<DeliveryStatus | "all", number>;
}

export function getOrder(token: string, ownerType: "affiliate" | "reseller", orderNumber: string) {
  const base = ownerType === "affiliate" ? "/api/affiliate/orders" : "/api/reseller-portal/orders";

  return apiFetch<OrderDetail>(`${base}/${encodeURIComponent(orderNumber)}`, { token });
}

export function getEarnings(token: string, page = 1) {
  return apiFetch<EarningsResponse>(`/api/affiliate/earnings?page=${page}`, { token });
}

/** ADR-158 decision 15: an event promo this affiliate's balance pays for. An admin makes it; the portal only reads. */
export interface EventPromoRow {
  id: number;
  name: string;
  code: string;
  discount_percent: number;
  starts_at: string;
  ends_at: string;
  budget_sen: number;
  status: "scheduled" | "live" | "used_up" | "ended";
  used_sen: number;
  held_sen: number;
  orders: number;
  sales_sen: number;
  /** Commission kept on its delivered orders, after the discount; can be negative. */
  earned_sen: number;
}

export interface EventPromosResponse {
  /** The balance less open payouts, held promos and the tier fee still to come. */
  available_sen: number;
  held_sen: number;
  promos: EventPromoRow[];
}

export function getEventPromos(token: string) {
  return apiFetch<EventPromosResponse>("/api/affiliate/event-promos", { token });
}

export function getSubscription(token: string) {
  return apiFetch<SubscriptionResponse>("/api/affiliate/subscription", { token });
}

export interface AffiliateProfile {
  business_name: string;
  contact_name: string | null;
  email: string | null;
  phone: string | null;
  bank_name: string | null;
  bank_account_no: string | null;
  bank_account_holder: string | null;
  /** False while the affiliate is deactivated (RES-5): the portal is read-only. */
  writable: boolean;
}

export type WithdrawalStatus = "pending" | "approved" | "rejected" | "completed";

export interface WithdrawalRow {
  id: number;
  amount: number;
  bank_name: string;
  bank_account_no: string;
  bank_account_holder: string;
  status: WithdrawalStatus;
  admin_note: string | null;
  created_at: string | null;
  processed_at: string | null;
  /** The KL day the payout transfer was sent, and the bank's reference (ADR-083 2026-11-25 addendum). */
  transferred_on: string | null;
  bank_reference: string | null;
}

export interface WithdrawalsResponse {
  balance: number;
  prefill: {
    bank_name: string | null;
    bank_account_no: string | null;
    bank_account_holder: string | null;
  };
  withdrawals: WithdrawalRow[];
  /** ADR-132: computed once on the server. Fee amount and date only. */
  payout: {
    min_payout_sen: number;
    reserved_for_fee_sen: number;
    fee_due_at: string | null;
    /** ADR-158: the balance its open event promos may still use, so not in this payout. */
    held_for_promos_sen: number;
    has_bank_details: boolean;
  };
}

export interface ImpersonationContext {
  session_id: number;
  admin_name: string | null;
  started_at: string | null;
}

export interface MeResponse {
  affiliate_user: {
    id: number;
    owner_type: "affiliate" | "reseller";
    owner_id: number;
    name: string;
    email: string;
    last_login_at: string | null;
  };
  affiliate: { id: number; business_name: string; status: string } | null;
  reseller: { id: number; business_name: string; is_active: boolean } | null;
  impersonation: ImpersonationContext | null;
}

export function getMe(token: string) {
  return apiFetch<MeResponse>("/api/affiliate/me", { token });
}

export function getProfile(token: string) {
  return apiFetch<AffiliateProfile>("/api/affiliate/profile", { token });
}

export function updateContact(token: string, body: { contact_name: string; phone: string }) {
  return apiFetch<AffiliateProfile>("/api/affiliate/profile", { method: "PUT", token, body });
}

/** The API answers `email_code_required` first; the shell's dialog takes the code and sends this again (ADR-159). */
export function updateBankDetails(token: string, body: { bank_name: string; bank_account_no: string; bank_account_holder: string }) {
  return apiFetch<AffiliateProfile>("/api/affiliate/profile/bank", { method: "PUT", token, body });
}

export function getWithdrawals(token: string) {
  return apiFetch<WithdrawalsResponse>("/api/affiliate/withdrawals", { token });
}

/** ADR-152: one Commission Statement per ended month with activity, newest first. */
export interface StatementMonth {
  month: string;
  label: string;
}

export function getStatements(token: string) {
  return apiFetch<{ data: StatementMonth[] }>("/api/affiliate/statements", { token });
}

export function downloadStatement(token: string, month: string, format: "pdf" | "csv") {
  const name = format === "pdf" ? `commission-statement-${month}.pdf` : `commission-orders-${month}.csv`;
  return downloadFile(`/api/affiliate/statements/${month}/${format}`, name, token);
}

export function endImpersonation(token: string) {
  return apiFetch<{ message: string }>("/api/affiliate/impersonation/end", {
    method: "POST",
    token,
  });
}

/** ADR-075 2026-11-14 addendum, decision 4: whether the WhatsApp bot is degraded (reseller accounts only). */
export function getBotStatus(token: string) {
  return apiFetch<{ degraded: boolean }>("/api/reseller-portal/bot-status", { token });
}

/** ADR-133: the account's own first-run checklist (an affiliate's or a reseller's). */
export function getOnboarding(token: string, ownerType: OwnerType) {
  return apiFetch<Onboarding>(ownerType === "reseller" ? "/api/reseller-portal/onboarding" : "/api/affiliate/onboarding", { token });
}
