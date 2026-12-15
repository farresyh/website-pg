import type { MembershipOfferPlan, MembershipReward } from "@/lib/membership";

/**
 * The signed-out /membership comparison (v3.1). Display only: the real price
 * is always computed server-side at checkout. A plan's quota is spent in
 * member prices (ADR-027 decision 7) and an order past it gets the discount
 * on the quota's share (ADR-027 2026-12-07 addendum), so the spend is
 * converted before the cap. The pass costs its lowest real charge, payment
 * fee included, and is counted inside what the customer pays.
 */
export const SPEND_PICKS_RM = [100, 300, 600];
export const SPEND_DEFAULT_RM = 300;

export interface PlanEstimate {
  plan: MembershipOfferPlan;
  savingRm: number;
  chargeRm: number;
  /** The month's top-ups at member price, plus the pass. */
  paidRm: number;
  /** The monthly spend where the saving covers the pass; null if the cap comes first. */
  breakEvenRm: number | null;
}

export function estimatePlan(plan: MembershipOfferPlan, spendRm: number): PlanEstimate {
  const rate = (plan.realSavingsPercent ?? 0) / 100;
  // In the plan's own currency's major units (the offer's currency; Malaysia until PR 7).
  const chargeRm = plan.lowestCharge.minor / 100;
  const quotaRm = plan.quota.minor / 100;
  const savingRm = rate >= 1 ? 0 : (Math.min(spendRm * (1 - rate), quotaRm) * rate) / (1 - rate);
  const breakEvenRm = rate > 0 ? chargeRm / rate : null;

  return {
    plan,
    savingRm,
    chargeRm,
    paidRm: spendRm - savingRm + chargeRm,
    breakEvenRm: breakEvenRm !== null && breakEvenRm * (1 - rate) <= quotaRm ? Math.ceil(breakEvenRm) : null,
  };
}

/** One column per plan; `best` is the cheapest month, or null when no pass beats paying the regular price. */
export function comparePlans(plans: MembershipOfferPlan[], spendRm: number): { estimates: PlanEstimate[]; best: PlanEstimate | null } {
  const estimates = plans.map((plan) => estimatePlan(plan, spendRm));
  const cheapest = estimates.reduce<PlanEstimate | null>((low, e) => (low === null || e.paidRm < low.paidRm ? e : low), null);

  return { estimates, best: cheapest !== null && cheapest.paidRm < spendRm ? cheapest : null };
}

/** The hero's "Under N sen a day": the next 5 sen above the cheapest pass's daily fee (minor units). */
export function perDayCeilingSen(feeMinor: number): number {
  return Math.floor(feeMinor / 30 / 5) * 5 + 5;
}

/**
 * "≈ N free diamonds": the saving spent on the reference game's packages at
 * the regular price, dearest first, as many of each as fit. 0 when none fits.
 */
export function rewardAmount(reward: MembershipReward, savingRm: number): number {
  let left = Math.round(savingRm * 100);
  let amount = 0;
  for (const p of reward.packages) {
    const price = Math.round(p.regularRm * 100);
    if (price <= 0) continue;
    const n = Math.floor(left / price);
    amount += n * p.amount;
    left -= n * price;
  }
  return amount;
}
