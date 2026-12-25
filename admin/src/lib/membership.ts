import { apiFetch } from "@/lib/api-client";
import { formatRm } from "@/lib/money";

/** ADR-027's 2026-08-29 addendum — /admin/membership's data layer. */

export interface MembershipPlan {
  id: number;
  name: string;
  fee_sen: number;
  quota_sen: number;
  discount_percent: string;
  /** ADR-154 2026-12-15 PR 5 addendum, points 9–10: the plan's price in SGD / PHP, minor units. */
  prices?: MembershipPlanPrice[];
}

export interface MembershipPlanPrice {
  currency: string;
  fee_minor: number;
  quota_minor: number;
}

export function updateMembershipPlanPrice(planId: number, currency: string, values: Omit<MembershipPlanPrice, "currency">) {
  return apiFetch<MembershipPlanPrice>(`/api/membership-plans/${planId}/prices/${currency}`, { method: "PUT", body: values });
}

export type UpdateMembershipPlanValues = Pick<MembershipPlan, "name" | "fee_sen" | "quota_sen" | "discount_percent">;

export function getMembershipPlans() {
  return apiFetch<MembershipPlan[]>("/api/membership-plans");
}

export function updateMembershipPlan(planId: number, values: UpdateMembershipPlanValues) {
  return apiFetch<MembershipPlan>(`/api/membership-plans/${planId}`, { method: "PUT", body: values });
}

/** The /membership comparison's "≈ N free diamonds" game; null turns the line off. */
export function updateMembershipRewardGame(gameId: number | null) {
  return apiFetch<{ membership_reward_game_id: number | null }>("/api/membership-plans/reward-game", {
    method: "PATCH",
    body: { membership_reward_game_id: gameId },
  });
}

export function updateMembershipEnabled(enabled: boolean) {
  return apiFetch<{ membership_enabled: boolean }>("/api/membership-plans/enabled", {
    method: "PATCH",
    body: { membership_enabled: enabled },
  });
}

/**
 * `package_name: null` (with every other field absent) is the "no active
 * packages to preview against" state — a consistent single shape, not a
 * bare JSON null (see MembershipPlanController::preview()'s own comment
 * on why).
 */
export type MembershipPricingPreview =
  | { package_name: null }
  | {
      package_name: string;
      package_markup_percent: number;
      discount_percent: number;
      effective_markup_percent: number;
      normal_price_sen: number;
      member_price_sen: number;
      margin_forgone_sen: number;
      savings_percent: number;
    };

/**
 * Founder ask, 2026-08-29: preview an in-progress (unsaved) discount_percent
 * against one real sample package before "Save Tier" — the markup%
 * breakdown (package markup -> discount -> effective markup) as well as
 * the final prices, so "kos yang ditanggung" is visible before saving.
 * Backend computes this via the same PricingService/MembershipPricingService
 * CatalogController itself uses, never re-derived here.
 */
export function previewMembershipPricing(discountPercent: number) {
  const query = new URLSearchParams({ discount_percent: String(discountPercent) });
  return apiFetch<MembershipPricingPreview>(`/api/membership-plans/preview?${query}`);
}

/**
 * ADR-027 continued addendum decision 15 / Phase 6.5 (grilled
 * 2026-08-29) — the member registry + record-payment half of
 * /admin/membership. Effective status is computed server-side (a lapsed
 * member whose `expired` flip hasn't been swept yet still reads expired).
 */

export type MembershipStatus = "active" | "expired";

/** ADR-061 decision 5: an internal, membership-enabled brand a membership can belong to. */
export interface MembershipBrand {
  id: number;
  business_name: string;
}

export function listMembershipBrands() {
  return apiFetch<MembershipBrand[]>("/api/memberships/brands");
}

export interface MembershipListItem {
  id: number;
  affiliate_id: number;
  brand_name: string | null;
  email: string;
  plan_id: number;
  plan_name: string | null;
  status: MembershipStatus;
  cycle_started_at: string | null;
  expires_at: string | null;
  /** In the membership's own currency (ADR-154 PR 5, point 9); used/total are null when the plan has no price in it. */
  quota_remaining: MoneyJson;
  quota_used: MoneyJson | null;
  quota_total: MoneyJson | null;
  orders_count: number;
  /** ADR-068 2026-11-29 addendum: the WhatsApp reminder opt-in (`stopped` = STOP or replaced by a newer number). */
  whatsapp_reminder: "on" | "stopped" | "none" | null;
}

export interface MembershipPage {
  data: MembershipListItem[];
  current_page: number;
  last_page: number;
  total: number;
}

export type MembershipStatusFilter = "all" | "active" | "expired";

export function listMemberships(
  params: { status?: MembershipStatusFilter; planId?: number; search?: string; page?: number; affiliateId?: number } = {},
) {
  const query = new URLSearchParams();
  if (params.status && params.status !== "all") query.set("status", params.status);
  if (params.planId) query.set("plan_id", String(params.planId));
  if (params.search) query.set("search", params.search);
  if (params.page) query.set("page", String(params.page));
  if (params.affiliateId) query.set("affiliate_id", String(params.affiliateId));
  const qs = query.toString();

  return apiFetch<MembershipPage>(`/api/memberships${qs ? `?${qs}` : ""}`);
}

export interface RecordMembershipPaymentValues {
  affiliate_id: number;
  email: string;
  membership_plan_id: number;
  amount_sen: number;
  reason?: string | null;
  idempotency_key: string;
}

export function recordMembershipPayment(values: RecordMembershipPaymentValues) {
  return apiFetch<MembershipListItem>("/api/memberships/record-payment", {
    method: "POST",
    body: values,
  });
}

// --- ADR-068 PR-3: per-member detail (/admin/membership/[id]) ---

/** The API's money object: `display` is formatted by the backend's `Money::format`. */
export interface MoneyJson {
  minor: number;
  currency: string;
  display: string;
}

/** "used / total", or what is left when the plan has no price in the membership's currency. */
export function formatMemberQuota(m: Pick<MembershipListItem, "quota_remaining" | "quota_used" | "quota_total">): string {
  // `display` is the customer's look ("RM100.00"); the admin prints ringgit its own way.
  // No-break space: in the narrow Members column "RM" must not part from its figure.
  const show = (money: MoneyJson) => (money.currency === "MYR" ? formatRm(money.minor).replace(" ", "\u00a0") : money.display);
  return m.quota_used && m.quota_total ? `${show(m.quota_used)} / ${show(m.quota_total)}` : `${show(m.quota_remaining)} left`;
}

export function formatMemberDate(iso: string | null): string {
  if (!iso) return "—";
  return new Date(iso).toLocaleDateString("en-MY", { day: "numeric", month: "short", year: "numeric" });
}

export interface MemberFeePayment {
  id: number;
  date: string | null;
  plan_name: string | null;
  amount_sen: number;
  /** "Admin — {name}" or "Self-serve". */
  source: string;
  reason: string | null;
  ledger_entry_id: number | null;
}

export type MemberCheckoutAttemptStatus = "pending" | "paid" | "failed" | "expired";

export interface MemberCheckoutAttempt {
  id: number;
  subscription_number: string;
  date: string | null;
  plan_name: string | null;
  status: MemberCheckoutAttemptStatus;
  fee_sen: number;
  total_charged_sen: number;
  channel_code: string;
}

/** Email rows use the first four; a WhatsApp row can also be `expired`, `unknown` or `superseded` (the outbox's states). */
export type MemberReminderStatus = "queued" | "sent" | "failed" | "skipped" | "expired" | "unknown" | "superseded";

/**
 * One renewal reminder: an email (ADR-068 2026-10-13 addendum: H-3 `before`,
 * H+1 `after`) or the WhatsApp one (2026-11-29 addendum: `final`, the day before).
 */
export interface MemberReminder {
  id: string;
  channel: "email" | "whatsapp";
  kind: "before" | "after" | "final";
  period_ends_at: string | null;
  status: MemberReminderStatus;
  attempts: number;
  error: string | null;
  sent_at: string | null;
  created_at: string | null;
}

export interface MembershipDetail {
  member: MembershipListItem & { member_since: string | null };
  fee_payments: MemberFeePayment[];
  checkout_attempts: MemberCheckoutAttempt[];
  reminders: MemberReminder[];
  orders_summary: {
    count: number;
    total_spent_sen: number;
    margin_forgone_sen: number;
  };
}

export function getMembershipDetail(id: number) {
  return apiFetch<MembershipDetail>(`/api/memberships/${id}`);
}
