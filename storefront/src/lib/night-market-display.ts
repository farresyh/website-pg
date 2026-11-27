import type { NightMarketCard } from "@/lib/night-market";

/**
 * ADR-141 decisions 4, 22 and 25: the Night Market page's pure display
 * rules, kept apart from the fetchers so `node --test` can run them.
 */

/** Why this card was dealt, in the customer's words (decision 22). */
export function cardReason(card: NightMarketCard): string {
  if (card.kind === "upsize") return "One size up from your usual";
  if (card.kind === "usual") return `Because you often top up ${card.game.name}`;
  return "Popular this week";
}

/** The badge on the card's picture: the bigger pack and the "try this" card only. */
export function cardBadge(card: NightMarketCard): string | null {
  if (card.kind === "upsize") return "Bigger pack";
  if (card.kind === "try") return "Try this";
  return null;
}

/** Whole days, hours and minutes until `iso`, never negative. */
export function timeLeft(iso: string, now: number): { days: number; hours: number; minutes: number; done: boolean } {
  const ms = Math.max(0, new Date(iso).getTime() - now);
  const minutes = Math.floor(ms / 60_000);
  return { days: Math.floor(minutes / 1440), hours: Math.floor((minutes % 1440) / 60), minutes: minutes % 60, done: ms === 0 };
}

/**
 * Decision 25: from 16:00 on Friday (Malaysia) until it opens at 20:00,
 * the storefront says it opens tonight. Malaysia has no DST: UTC+8.
 */
export function opensTonight(now: Date): boolean {
  const my = new Date(now.getTime() + 8 * 3600_000);
  return my.getUTCDay() === 5 && my.getUTCHours() >= 16 && my.getUTCHours() < 20;
}

/** Whether Night Market is open at `now`: Friday 20:00 to Sunday 23:59, Malaysia (decision 4). */
export function isOpen(now: Date): boolean {
  const my = new Date(now.getTime() + 8 * 3600_000);
  const day = my.getUTCDay();
  return (day === 5 && my.getUTCHours() >= 20) || day === 6 || day === 0;
}
