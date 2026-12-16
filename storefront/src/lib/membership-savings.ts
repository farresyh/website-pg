import { formatIn, type Money } from "./money.ts";

/**
 * 2026-09-20 addendum — the one savings formula every customer-facing
 * membership badge must share. Before this, `discount_percent` (a "%
 * cut off package markup" admin config value) leaked into `/membership`'s
 * subscribe screen as if it were the real price-level savings a customer
 * gets — the mismatch that started this addendum. The real number is
 * always `(1 - memberPrice/standardPrice) * 100`, computed here once.
 *
 * Both prices are the server's, in one currency (ADR-154 PR 7b addendum,
 * point 11); a pair in two currencies saves nothing that can be shown.
 */
export interface Savings {
  /** Rounded to the nearest whole percent, e.g. 8 for "8%". */
  percent: number;
  /** What is saved, in the prices' currency. */
  amount: Money;
}

export function calculateSavings(standard: Money, member: Money): Savings | null {
  if (standard.currency !== member.currency || standard.minor <= 0 || member.minor >= standard.minor) return null;

  const minor = standard.minor - member.minor;
  const percent = Math.round((minor / standard.minor) * 100);

  return percent > 0 ? { percent, amount: { minor, currency: standard.currency, display: formatIn(standard.currency, minor) } } : null;
}

/**
 * The retail "Rule of 100" pricing-psychology threshold: below a 100
 * reference price the percentage digit reads larger than the amount,
 * and vice versa at or above it — so a compact badge shows whichever
 * number reads bigger. `reference` is the standard price, never the
 * saving. `from` is RM100 in the region's currency (the branding's
 * `region.display`, converted from MYR by the backend, PR 7b addendum
 * point 15); with none (a closed region), the percent.
 */
export function formatSavingsBadge(reference: Money, savings: Savings, from: Money | null): string {
  const showAmount = from !== null && from.currency === reference.currency && reference.minor >= from.minor;
  return showAmount ? savings.amount.display : `${savings.percent}%`;
}
