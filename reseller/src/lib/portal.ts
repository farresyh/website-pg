import { apiFetch, apiUpload, downloadFile } from "@/lib/api-client";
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
  /** ADR-118 V18: a KOL promo's discount (owned brands only today). */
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

/** ADR-149: the Reports page, one read. Earnings are null for an owned brand (no markup). */
export type KpiChange = { pct: number | null; direction: "up" | "down" | "flat" | "new" } | null;

export interface ReportSummary {
  sales: number;
  orders: number;
  avg_order_value: number;
  earnings: number | null;
  customers: number;
  repeat_customer_pct: number;
  compare: {
    previous_range: { from: string; to: string; until: string | null };
    changes: Record<"sales" | "orders" | "avg_order_value" | "earnings" | "customers", KpiChange>;
  } | null;
}

export type CustomerSegmentKey = "vip" | "frequent" | "dormant" | "new" | "one_time" | "none";

export interface ReportResponse {
  summary: ReportSummary;
  trend: { date: string; sales: number; orders: number }[];
  busy_hours: { hour: number; orders: number }[];
  highlights: {
    best_day: { date: string; sales: number; orders: number } | null;
    biggest_order: { order_number: string; amount: number; game_name: string | null; package_name: string | null } | null;
  };
  games: { game_name: string; image_url: string | null; sales: number; orders: number; earnings: number | null; pct_of_sales: number }[];
  products: { game_name: string; product_name: string; sales: number; orders: number; earnings: number | null }[];
  /** One row per category; the name comes from the backend (ADR-022 2026-12-11 PayLater addendum, decision 10). */
  payment_methods: { payment_method: string; payment_method_label: string; sales: number; orders: number; pct_of_sales: number }[];
  customers: {
    segments: Record<CustomerSegmentKey, number>;
    new_customers: number;
    returning_customers: number;
    top: { customer_email: string; customer_name: string | null; segment: CustomerSegmentKey | null; orders_count: number; total_spent: number; last_order_at: string }[];
  };
  outcome: { total: number; by_status: Record<DeliveryStatus, number>; success_rate_pct: number };
}

export function getReport(token: string, range: { from?: string; to?: string }, compare: "previous" | "month_to_date" | null) {
  const query = new URLSearchParams();
  if (range.from) query.set("from", range.from);
  if (range.to) query.set("to", range.to);
  if (compare) query.set("compare", compare);
  return apiFetch<ReportResponse>(`/api/affiliate/reports?${query.toString()}`, { token });
}

export function getSubscription(token: string) {
  return apiFetch<SubscriptionResponse>("/api/affiliate/subscription", { token });
}

// --- 59c: Profile + Withdrawal + Impersonation ---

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

export function updateProfile(
  token: string,
  body: Partial<
    Pick<
      AffiliateProfile,
      | "contact_name"
      | "phone"
      | "bank_name"
      | "bank_account_no"
      | "bank_account_holder"
    >
  >,
) {
  return apiFetch<AffiliateProfile>("/api/affiliate/profile", {
    method: "PUT",
    token,
    body,
  });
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

/**
 * ADR-060 PR-5 — the affiliate's branded-storefront custom domains.
 * Provider-opaque: the backend already sanitised every string, the UI
 * just renders `dns.cname_target` (a platform alias) and any extra
 * `verification` records. Never names a hosting provider.
 */
export type AffiliateDomainStatus = "pending" | "active" | "failed" | "suspended";

export interface AffiliateDomainRow {
  id: number;
  hostname: string;
  status: AffiliateDomainStatus;
  is_primary: boolean;
  /** ADR-060 second 2026-10-30 addendum: the domain this www address redirects to; null for an ordinary domain. */
  redirects_to: string | null;
  /** ADR-131: serves the store once Active, takes payments once PekanGame approves the domain. */
  payments_approved: boolean;
  verification: { type: string; domain: string; value: string }[];
  last_checked_at: string | null;
  verified_at: string | null;
  last_error: string | null;
}

export interface DomainsResponse {
  domains: AffiliateDomainRow[];
  max_domains: number;
  /** Domains the affiliate chose; the www redirects we add are not counted. */
  domains_used: number;
  writable: boolean;
  dns: { cname_target: string; apex_a_record: string };
}

export function getDomains(token: string) {
  return apiFetch<DomainsResponse>("/api/affiliate/domains", { token });
}

export type AddDomainResult = AffiliateDomainRow & {
  /** The www redirect added with it, or null; `www_error` says why when it could not be. */
  www: AffiliateDomainRow | null;
  www_error: string | null;
};

export function addDomain(token: string, hostname: string, withWww: boolean) {
  return apiFetch<AddDomainResult>("/api/affiliate/domains", {
    method: "POST",
    token,
    body: { hostname, with_www: withWww },
  });
}

/** Add, retry or convert the www redirect of one domain. */
export function addWwwRedirect(token: string, id: number) {
  return apiFetch<AffiliateDomainRow>(`/api/affiliate/domains/${id}/www`, { method: "POST", token });
}

export function recheckDomain(token: string, id: number) {
  return apiFetch<AffiliateDomainRow>(`/api/affiliate/domains/${id}/recheck`, {
    method: "POST",
    token,
  });
}

export function setPrimaryDomain(token: string, id: number) {
  return apiFetch<AffiliateDomainRow>(`/api/affiliate/domains/${id}/primary`, {
    method: "POST",
    token,
  });
}

export function removeDomain(token: string, id: number) {
  return apiFetch<void>(`/api/affiliate/domains/${id}`, { method: "DELETE", token });
}

/**
 * ADR-060 PR-6 — the portal "Storefront" screen (Branding / Hero /
 * Catalog / Pricing tabs). Every write is `assertWritable`-gated on the
 * backend; each response carries `writable` so the UI degrades to
 * read-only for a deactivated affiliate. Money math (the markup preview)
 * is computed server-side and only rendered here (foundation-security.md).
 */

export interface StorefrontBrandingResponse {
  branding: {
    store_name: string;
    description: string | null;
    logo_url: string | null;
    favicon_url: string | null;
    /** ADR-150: the theme id; the old preset + mode pair is no longer read. */
    theme?: string | null;
    support_email: string | null;
    support_phone: string | null;
    telegram_contact_link: string | null;
    social_links: Record<string, string> | null;
  };
  seo: {
    ga_measurement_id: string | null;
    fb_pixel_id: string | null;
    tiktok_pixel_id: string | null;
  };
  writable: boolean;
}

export function getStorefrontBranding(token: string) {
  return apiFetch<StorefrontBrandingResponse>("/api/affiliate/storefront/branding", { token });
}

export function updateStorefrontBranding(
  token: string,
  body: {
    store_name: string;
    theme?: string | null;
    description?: string | null;
    support_email?: string | null;
    support_phone?: string | null;
    telegram_contact_link?: string | null;
    social_links?: Record<string, string>;
  },
) {
  return apiFetch<StorefrontBrandingResponse>("/api/affiliate/storefront/branding", {
    method: "PUT",
    token,
    body,
  });
}

export function updateStorefrontSeo(
  token: string,
  body: { ga_measurement_id?: string | null; fb_pixel_id?: string | null; tiktok_pixel_id?: string | null },
) {
  return apiFetch<{ ga_measurement_id: string | null; fb_pixel_id: string | null; tiktok_pixel_id: string | null }>(
    "/api/affiliate/storefront/seo",
    { method: "PUT", token, body },
  );
}

export function uploadStorefrontLogo(token: string, file: File) {
  const form = new FormData();
  form.append("image", file);
  return apiUpload<StorefrontBrandingResponse>("/api/affiliate/storefront/branding/logo", form, { token });
}

export function deleteStorefrontLogo(token: string) {
  return apiFetch<StorefrontBrandingResponse>("/api/affiliate/storefront/branding/logo", {
    method: "DELETE",
    token,
  });
}

export function uploadStorefrontFavicon(token: string, file: File) {
  const form = new FormData();
  form.append("image", file);
  return apiUpload<StorefrontBrandingResponse>("/api/affiliate/storefront/branding/favicon", form, { token });
}

export function deleteStorefrontFavicon(token: string) {
  return apiFetch<StorefrontBrandingResponse>("/api/affiliate/storefront/branding/favicon", {
    method: "DELETE",
    token,
  });
}

export interface StorefrontHeroSlide {
  id: number;
  eyebrow: string | null;
  /** Nullable since the 2026-09-19 addendum — an asset-only slide needs neither title nor CTA. */
  title: string | null;
  description: string | null;
  image_url: string | null;
  price_from_sen: number | null;
  primary_cta_label: string | null;
  primary_cta_href: string | null;
  secondary_cta_label: string | null;
  secondary_cta_href: string | null;
  is_active: boolean;
  sort_order: number;
}

export interface StorefrontHeroSlidesResponse {
  slides: StorefrontHeroSlide[];
  max_slides: number;
  writable: boolean;
}

export interface HeroSlideInput {
  eyebrow?: string;
  title?: string;
  description?: string;
  price_from_sen?: number | null;
  primary_cta_label?: string;
  primary_cta_href?: string;
  secondary_cta_label?: string;
  secondary_cta_href?: string;
  is_active: boolean;
  sort_order: number;
}

function heroFormData(input: HeroSlideInput, image: File | null): FormData {
  const form = new FormData();
  for (const [key, value] of Object.entries(input)) {
    // An empty string is "left blank" the same as undefined/null — omit it
    // rather than sending "", so the backend stores real NULL, not "".
    if (value !== undefined && value !== null && value !== "") form.append(key, String(value));
  }
  // The backend `boolean` rule needs a literal "1"/"0", not "true".
  form.set("is_active", input.is_active ? "1" : "0");
  if (image) form.append("image", image);
  return form;
}

export function getStorefrontHeroSlides(token: string) {
  return apiFetch<StorefrontHeroSlidesResponse>("/api/affiliate/storefront/hero-slides", { token });
}

export function createStorefrontHeroSlide(token: string, input: HeroSlideInput, image: File) {
  return apiUpload<StorefrontHeroSlide>(
    "/api/affiliate/storefront/hero-slides",
    heroFormData(input, image),
    { token },
  );
}

export function updateStorefrontHeroSlide(
  token: string,
  id: number,
  input: HeroSlideInput,
  image: File | null,
) {
  const form = heroFormData(input, image);
  form.append("_method", "PUT"); // Laravel method spoofing — multipart can't be a real PUT
  return apiUpload<StorefrontHeroSlide>(`/api/affiliate/storefront/hero-slides/${id}`, form, { token });
}

export function setStorefrontHeroSlideStatus(token: string, id: number, isActive: boolean) {
  return apiFetch<StorefrontHeroSlide>(`/api/affiliate/storefront/hero-slides/${id}/status`, {
    method: "PATCH",
    token,
    body: { is_active: isActive },
  });
}

export function deleteStorefrontHeroSlide(token: string, id: number) {
  return apiFetch<void>(`/api/affiliate/storefront/hero-slides/${id}`, { method: "DELETE", token });
}

export interface StorefrontGame {
  id: number;
  name: string;
  slug: string;
  category: string | null;
  is_visible: boolean;
}

export interface StorefrontGamesResponse {
  games: StorefrontGame[];
  writable: boolean;
}

export function getStorefrontGames(token: string, search = "") {
  const query = search ? `?search=${encodeURIComponent(search)}` : "";
  return apiFetch<StorefrontGamesResponse>(`/api/affiliate/storefront/games${query}`, { token });
}

export function setStorefrontGameVisibility(token: string, gameId: number, isVisible: boolean) {
  return apiFetch<StorefrontGamesResponse>(`/api/affiliate/storefront/games/${gameId}`, {
    method: "PUT",
    token,
    body: { is_visible: isVisible },
  });
}

export interface StorefrontPricing {
  markup_pct: number;
  effective_markup_pct: number;
  /** Null = the platform has set no ceiling, so the brand cannot raise its own markup. */
  max_markup_pct: number | null;
  wholesale_rate_active: boolean;
  /** ADR-061 2026-10-30: an owned brand prices as the platform and has no markup to set. */
  is_owned: boolean;
}

export interface MarkupPreviewRow {
  game_name: string | null;
  package_name: string;
  customer_price_sen: number;
  your_margin_sen: number;
}

export interface MarkupPreview {
  markup_pct: number;
  rows: MarkupPreviewRow[];
  wholesale_rate_active: boolean;
}

export function getStorefrontPricing(token: string) {
  return apiFetch<StorefrontPricing>("/api/affiliate/storefront/pricing", { token });
}

export function updateStorefrontMarkup(token: string, markupPct: number) {
  return apiFetch<StorefrontPricing>("/api/affiliate/storefront/pricing", {
    method: "PUT",
    token,
    body: { markup_pct: markupPct },
  });
}

export function previewStorefrontMarkup(token: string, markupPct: number) {
  return apiFetch<MarkupPreview>("/api/affiliate/storefront/pricing/preview", {
    method: "POST",
    token,
    body: { markup_pct: markupPct },
  });
}

/** ADR-133: the account's own first-run checklist (an affiliate's or a reseller's). */
/** ADR-075 2026-11-14 addendum, decision 4: whether the WhatsApp bot is degraded (reseller accounts only). */
export function getBotStatus(token: string) {
  return apiFetch<{ degraded: boolean }>("/api/reseller-portal/bot-status", { token });
}

export function getOnboarding(token: string, ownerType: OwnerType) {
  return apiFetch<Onboarding>(ownerType === "reseller" ? "/api/reseller-portal/onboarding" : "/api/affiliate/onboarding", { token });
}
