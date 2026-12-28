import { formatRm } from "./money.ts";
import type { ResellerRow, ResellerTopups } from "./resellers";

/** At this many days or fewer, a balance is about to run out. */
const LOW_DAYS = 3;

type Row = Pick<ResellerRow, "is_active" | "topups">;

/** Only an active reseller with an order pace can run out. */
export function isRunningLow({ is_active, topups }: Row): boolean {
  return is_active && topups?.days_left != null && topups.days_left <= LOW_DAYS;
}

/** How long the balance lasts, or null when there is nothing useful to say. */
export function daysLeftLabel({ is_active, topups }: Row): string | null {
  if (!is_active || !topups) return null;
  const days = topups.days_left;
  if (days === null) return "Too few orders to say";
  if (days < 1) return "Less than a day left";
  if (days > 30) return "Over 30 days left";
  return `About ${days} ${days === 1 ? "day" : "days"} left`;
}

const DAY_MS = 86_400_000;

/** Whole Malaysia calendar days, so yesterday evening is "yesterday". */
function calendarDay(at: number): number {
  return Math.floor((at + 8 * 3_600_000) / DAY_MS);
}

export function lastTopupLabel({ last_at, last_sen }: ResellerTopups, now = Date.now()): string {
  if (last_at === null) return "none yet";
  const days = calendarDay(now) - calendarDay(new Date(last_at).getTime());
  const when = days <= 0 ? "today" : days === 1 ? "yesterday" : `${days} days ago`;
  return last_sen === null ? when : `${when}, ${formatRm(last_sen)}`;
}
