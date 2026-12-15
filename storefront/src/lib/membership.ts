import { z } from "zod";
import { trackingContext } from "@/lib/tracking/track";
import { apiFetch } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";
import { catalogCache, safeRead } from "@/lib/cache";
import { moneyOr, type Money } from "@/lib/money";

/**
 * ADR-027's 2026-08-29 addendum, decisions 23/24/25/27 — the
 * /membership page's data layer: send/verify OTP (email, not
 * WhatsApp), then the dashboard (status/quota/order history). ADR-044:
 * schemas are the source of truth for wire shapes below.
 */

/**
 * ADR-154 2026-12-15 PR 5 addendum (5c): every membership amount comes as a
 * money object in the membership's currency. Optional while the backend also
 * sends the old `*_sen` key (deploy skew); `moneyOr()` falls back to it.
 */
const MoneyWireSchema = z.object({ minor: z.number(), currency: z.string(), display: z.string() });
const OptionalMoney = MoneyWireSchema.optional();

const VerifyOtpWireSchema = z.object({ token: z.string() });

export function sendOtp(email: string) {
  return apiFetch<{ message: string }>("/api/membership/otp/send", { method: "POST", body: { email } });
}

/**
 * ADR-055 decision 3: the upsell card's tier data — `name`/`fee_sen`/
 * `discount_percent` per tier, no `quota_sen`/`id`/timestamps, `[]`
 * when the membership kill switch is off.
 */
const MembershipPlanWireSchema = z.object({
  name: z.string(),
  fee_sen: z.number(),
  fee_money: OptionalMoney,
  discount_percent: z.number(),
});

export interface MembershipPlan {
  name: string;
  fee: Money;
  discountPercent: number;
}

/**
 * The membership tier list, doubling as the storefront-wide "is
 * membership enabled" flag (`[]` when the kill switch is off — ADR-055).
 * Storefront-wide config, not per-user, so it joins the `catalog`
 * Data-Cache tag (ADR-071 PR1). A failed read reads as "off", never an
 * error. PR2 lifts the server read into `SiteConfigProvider` so
 * `SiteHeader` / `BottomNav` stop each re-fetching it per navigation.
 */
export async function listPlans(): Promise<MembershipPlan[]> {
  const path = "/api/membership/plans";
  return safeRead(
    "listPlans",
    async () => {
      const raw = await apiFetch<unknown>(path, { next: catalogCache });
      const wire = parseResponse(z.array(MembershipPlanWireSchema), raw, "MembershipPlanWire[]", path);
      return wire.map((plan) => ({
        name: plan.name,
        fee: moneyOr(plan.fee_money, plan.fee_sen),
        discountPercent: plan.discount_percent,
      }));
    },
    [],
  );
}

/** ADR-055 2026-11-07 addendum: what the signed-out /membership page shows. */
const MembershipOfferWireSchema = z.object({
  plans: z.array(
    z.object({
      id: z.number(),
      name: z.string(),
      fee_sen: z.number(),
      lowest_charge_sen: z.number(),
      quota_sen: z.number(),
      fee_money: OptionalMoney,
      lowest_charge_money: OptionalMoney,
      quota_money: OptionalMoney,
      real_savings_percent: z.number().nullable(),
    }),
  ),
  is_primary_brand: z.boolean(),
  // Optional for deploy skew: a backend without it shows the RM saving only.
  reward: z
    .object({ unit: z.string(), packages: z.array(z.object({ amount: z.number(), regular_sen: z.number() })) })
    .nullable()
    .optional()
    .default(null),
});

export interface MembershipOfferPlan {
  id: number;
  name: string;
  fee: Money;
  /** The fee plus the cheapest active payment channel's fee. */
  lowestCharge: Money;
  quota: Money;
  realSavingsPercent: number | null;
}

export interface MembershipOffer {
  plans: MembershipOfferPlan[];
  /** The mascot is PekanGame's: another brand never shows it. */
  isPrimaryBrand: boolean;
  /** The reference game's plain packages ("140 Diamonds"), dearest first; null = show the RM saving only. */
  reward: MembershipReward | null;
}

export interface MembershipReward {
  unit: string;
  packages: { amount: number; regularRm: number }[];
}

/** Null on a backend blip: the page then falls back to the plain email form. */
export async function getMembershipOffer(): Promise<MembershipOffer | null> {
  const path = "/api/membership/offer";
  return safeRead(
    "getMembershipOffer",
    async () => {
      const raw = await apiFetch<unknown>(path, { next: catalogCache });
      const wire = parseResponse(MembershipOfferWireSchema, raw, "MembershipOfferWire", path);
      return {
        plans: wire.plans.map((plan) => ({
          id: plan.id,
          name: plan.name,
          fee: moneyOr(plan.fee_money, plan.fee_sen),
          lowestCharge: moneyOr(plan.lowest_charge_money, plan.lowest_charge_sen),
          quota: moneyOr(plan.quota_money, plan.quota_sen),
          // A package priced under its own markup rule could read negative; a plan never adds to the price.
          realSavingsPercent: plan.real_savings_percent === null ? null : Math.max(0, plan.real_savings_percent),
        })),
        isPrimaryBrand: wire.is_primary_brand,
        reward: wire.reward && {
          unit: wire.reward.unit,
          packages: wire.reward.packages.map((p) => ({ amount: p.amount, regularRm: p.regular_sen / 100 })),
        },
      };
    },
    null,
  );
}

export async function verifyOtp(email: string, code: string): Promise<string> {
  const raw = await apiFetch<unknown>("/api/membership/otp/verify", { method: "POST", body: { email, code } });
  const wire = parseResponse(VerifyOtpWireSchema, raw, "VerifyOtpWire", "/api/membership/otp/verify");
  return wire.token;
}

const MembershipWireSchema = z.object({
  tier_name: z.string(),
  status: z.string(),
  expires_at: z.string(),
  cycle_started_at: z.string(),
  quota_remaining_sen: z.number(),
  quota_remaining_money: OptionalMoney,
  // ADR-027 2026-12-07 addendum; optional for deploy skew.
  quota_resets_at: z.string().nullable().optional().default(null),
  // Optional so a storefront deployed before the backend still parses /me (deploy skew).
  whatsapp_reminder: z
    .object({ available: z.boolean(), on: z.boolean(), opt_in_code: z.string().nullable() })
    .optional()
    .default({ available: false, on: false, opt_in_code: null }),
});

const OrderHistoryRowWireSchema = z.object({
  order_number: z.string(),
  game: z.object({ name: z.string(), slug: z.string() }).nullable(),
  package_name: z.string().nullable(),
  final_amount: z.number(),
  final_amount_money: OptionalMoney,
  payment_status: z.string(),
  delivery_status: z.string(),
  created_at: z.string().nullable(),
});

const MeWireSchema = z.object({
  email: z.string(),
  membership: MembershipWireSchema.nullable(),
  order_history: z.array(OrderHistoryRowWireSchema),
});

export interface MembershipDashboard {
  tierName: string;
  status: string;
  expiresAt: string;
  cycleStartedAt: string;
  /** In the membership's own currency (the region it was bought in). */
  quotaRemaining: Money;
  /** When the cycle reset refills the quota. */
  quotaResetsAt: string | null;
  whatsappReminder: MembershipWhatsAppReminderState;
}

/** ADR-068 2026-11-29 addendum: the code is present only while an opt-in is possible and not on. */
/**
 * The quota a checkout can price against, in ringgit, or null. The checkout
 * sells in Malaysia until PR 7, and a membership works only in its own
 * region (ADR-154 2026-12-15 PR 5 addendum, point 8), so a quota held in
 * another currency is not shown there.
 */
export function checkoutQuotaRm(membership: MembershipDashboard | null | undefined): number | null {
  return membership && membership.quotaRemaining.currency === "MYR" ? membership.quotaRemaining.minor / 100 : null;
}

export interface MembershipWhatsAppReminderState {
  available: boolean;
  on: boolean;
  optInCode: string | null;
}

export interface MembershipOrderHistoryRow {
  orderNumber: string;
  gameName: string | null;
  packageName: string | null;
  finalAmount: Money;
  paymentStatus: string;
  deliveryStatus: string;
  createdAt: string | null;
}

export interface MembershipMe {
  /** ADR-068 decision 16 — the member's OTP-verified email; the checkout contact email is bound to this. */
  email: string;
  membership: MembershipDashboard | null;
  orderHistory: MembershipOrderHistoryRow[];
}

/**
 * ADR-022 multi-gateway review addendum, decision 8: on the way back from the
 * wallet, the server asks the gateway once and reports the latest attempt's
 * status (`pending`, `paid`, `failed`, `expired`), or null when there is none.
 */
export async function getCheckoutStatus(token: string): Promise<string | null> {
  const path = "/api/membership/checkout-status";
  const raw = await apiFetch<unknown>(path, { token });
  return parseResponse(z.object({ status: z.string().nullable() }), raw, "CheckoutStatusWire", path).status;
}

export async function getMe(token: string): Promise<MembershipMe> {
  const raw = await apiFetch<unknown>("/api/membership/me", { token });
  const wire = parseResponse(MeWireSchema, raw, "MeWire", "/api/membership/me");

  return {
    email: wire.email,
    membership:
      wire.membership !== null
        ? {
            tierName: wire.membership.tier_name,
            status: wire.membership.status,
            expiresAt: wire.membership.expires_at,
            cycleStartedAt: wire.membership.cycle_started_at,
            quotaRemaining: moneyOr(wire.membership.quota_remaining_money, wire.membership.quota_remaining_sen),
            quotaResetsAt: wire.membership.quota_resets_at,
            whatsappReminder: {
              available: wire.membership.whatsapp_reminder.available,
              on: wire.membership.whatsapp_reminder.on,
              optInCode: wire.membership.whatsapp_reminder.opt_in_code,
            },
          }
        : null,
    orderHistory: wire.order_history.map((row) => ({
      orderNumber: row.order_number,
      gameName: row.game?.name ?? null,
      packageName: row.package_name,
      finalAmount: moneyOr(row.final_amount_money, row.final_amount),
      paymentStatus: row.payment_status,
      deliveryStatus: row.delivery_status,
      createdAt: row.created_at,
    })),
  };
}

/**
 * ADR-068 decision 6 — the authenticated subscribe view's data source:
 * full plan rows (unlike the anonymous, narrow `listPlans()`), the
 * caller's current plan, and a per-plan relation the UI uses to label
 * and gate each option (`downgrade` is shown but disabled — S5).
 */
const SubscribePlanWireSchema = z.object({
  id: z.number(),
  name: z.string(),
  fee_sen: z.number(),
  quota_sen: z.number(),
  fee_money: OptionalMoney,
  quota_money: OptionalMoney,
  discount_percent: z.number(),
  // 2026-09-20 addendum: the real price-level savings against a real
  // catalog package — never show discount_percent (a "% cut off markup"
  // config value, not a price-level savings figure) to a customer.
  // Null only when the catalog has no active packages at all.
  real_savings_percent: z.number().nullable(),
  relation: z.enum(["renew", "upgrade", "downgrade", "subscribe"]),
});

const SubscribeOptionsWireSchema = z.object({
  current_plan_id: z.number().nullable(),
  plans: z.array(SubscribePlanWireSchema),
});

export type SubscribeRelation = z.infer<typeof SubscribePlanWireSchema>["relation"];

export interface SubscribePlan {
  id: number;
  name: string;
  fee: Money;
  quota: Money;
  discountPercent: number;
  realSavingsPercent: number | null;
  relation: SubscribeRelation;
}

export interface SubscribeOptions {
  currentPlanId: number | null;
  plans: SubscribePlan[];
}

export async function getSubscribeOptions(token: string): Promise<SubscribeOptions> {
  const raw = await apiFetch<unknown>("/api/membership/subscribe-options", { token });
  const wire = parseResponse(SubscribeOptionsWireSchema, raw, "SubscribeOptionsWire", "/api/membership/subscribe-options");
  return {
    currentPlanId: wire.current_plan_id,
    plans: wire.plans.map((plan) => ({
      id: plan.id,
      name: plan.name,
      fee: moneyOr(plan.fee_money, plan.fee_sen),
      quota: moneyOr(plan.quota_money, plan.quota_sen),
      discountPercent: plan.discount_percent,
      realSavingsPercent: plan.real_savings_percent,
      relation: plan.relation,
    })),
  };
}

const SubscribeWireSchema = z.object({
  subscription_number: z.string(),
  checkout_url: z.string().nullable(),
  fee_sen: z.number(),
  total_charged_sen: z.number(),
  fee_money: OptionalMoney,
  total_charged_money: OptionalMoney,
});

export interface SubscribeResult {
  subscriptionNumber: string;
  checkoutUrl: string | null;
  fee: Money;
  totalCharged: Money;
}

/**
 * ADR-068 decision 5 — start a self-serve subscription payment. `planId`
 * is the only monetary input (the fee is read server-side, ORD-9);
 * `idempotencyKey` is client-generated and reused across a retry of the
 * same attempt, mirroring checkout. Returns the CHIP checkout URL to
 * redirect to.
 */
export async function subscribe(
  token: string,
  planId: number,
  paymentMethod: string,
  idempotencyKey: string,
  fpxBankCode: string | null = null,
): Promise<SubscribeResult> {
  const path = "/api/membership/subscribe";
  const raw = await apiFetch<unknown>(path, {
    method: "POST",
    token,
    body: {
      membership_plan_id: planId,
      payment_method: paymentMethod,
      idempotency_key: idempotencyKey,
      // ADR-130: sent for FPX only; the backend refuses it on any other channel.
      fpx_bank_code: fpxBankCode ?? undefined,
      // ADR-151 decision 12: attribution context for the server-side purchase.
      tracking: trackingContext(),
    },
  });
  const wire = parseResponse(SubscribeWireSchema, raw, "SubscribeWire", path);
  return {
    subscriptionNumber: wire.subscription_number,
    checkoutUrl: wire.checkout_url,
    fee: moneyOr(wire.fee_money, wire.fee_sen),
    totalCharged: moneyOr(wire.total_charged_money, wire.total_charged_sen),
  };
}
