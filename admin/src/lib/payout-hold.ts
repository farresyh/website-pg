/**
 * ADR-158 decision 28: an affiliate's payout opens at 00:10 on the 1st
 * (Malaysia time) without the money its open promos hold. True when a promo
 * made now is still open on a 1st.
 */
export function holdsAcrossPayout(endsAt: string | null, now: Date = new Date()): boolean {
  if (!endsAt) return false;
  const month = (ms: number) => new Date(ms + 8 * 3_600_000).toISOString().slice(0, 7);
  // One that ends at midnight on the 1st is closed before the payout runs.
  return month(Date.parse(endsAt) - 1) > month(now.getTime());
}
