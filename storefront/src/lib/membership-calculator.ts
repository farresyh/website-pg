import type { MembershipOfferPlan, MembershipReward } from "@/lib/membership";
import { toMajor } from "./money.ts";

/**
 * The signed-out /membership comparison (v3.1). Display only: the real price
 * is always computed server-side at checkout. A plan's quota is spent in
 * member prices (ADR-027 decision 7) and an order past it gets the discount
 * on the quota's share (ADR-027 2026-12-07 addendum), so the spend is
 * converted before the cap. The pass costs its lowest real charge, payment
 * fee included, and is counted inside what the customer pays.
 *
 * Every amount is in major units of the offer's currency (ADR-154 PR 7b
 * addendum, point 16): the spend picks come from the region, converted from
 * MYR by the backend (`branding.region.display`).
 */
export interface PlanEstimate {
  plan: MembershipOfferPlan;
  saving: number;
  charge: number;
  /** The month's top-ups at member price, plus the pass. */
  paid: number;
  /** The monthly spend where the saving covers the pass; null if the cap comes first. */
  breakEven: number | null;
}

export function estimatePlan(plan: MembershipOfferPlan, spend: number): PlanEstimate {
  const rate = (plan.realSavingsPercent ?? 0) / 100;
  const charge = toMajor(plan.lowestCharge);
  const quota = toMajor(plan.quota);
  const saving = rate >= 1 ? 0 : (Math.min(spend * (1 - rate), quota) * rate) / (1 - rate);
  const breakEven = rate > 0 ? charge / rate : null;

  return {
    plan,
    saving,
    charge,
    paid: spend - saving + charge,
    breakEven: breakEven !== null && breakEven * (1 - rate) <= quota ? Math.ceil(breakEven) : null,
  };
}

/** One column per plan; `best` is the cheapest month, or null when no pass beats paying the regular price. */
export function comparePlans(plans: MembershipOfferPlan[], spend: number): { estimates: PlanEstimate[]; best: PlanEstimate | null } {
  const estimates = plans.map((plan) => estimatePlan(plan, spend));
  const cheapest = estimates.reduce<PlanEstimate | null>((low, e) => (low === null || e.paid < low.paid ? e : low), null);

  return { estimates, best: cheapest !== null && cheapest.paid < spend ? cheapest : null };
}

/** The hero's "Under N sen a day": the next 5 minor units above the cheapest pass's daily fee. */
export function perDayCeilingMinor(feeMinor: number): number {
  return Math.floor(feeMinor / 30 / 5) * 5 + 5;
}

/**
 * "≈ N free diamonds": the saving spent on the reference game's packages at
 * the regular price, dearest first, as many of each as fit. 0 when none fits.
 * `savingMinor` is in the packages' currency.
 */
export function rewardAmount(reward: MembershipReward, savingMinor: number): number {
  let left = Math.round(savingMinor);
  let amount = 0;
  for (const p of reward.packages) {
    const price = p.regular.minor;
    if (price <= 0) continue;
    const n = Math.floor(left / price);
    amount += n * p.amount;
    left -= n * price;
  }
  return amount;
}
