/**
 * ADR-147 decision 8: the backend sends instants in UTC; the storefront shows
 * them in one display timezone, Malaysia time today. A storefront for another
 * country changes this one place.
 */
export const DISPLAY_TIME_ZONE = "Asia/Kuala_Lumpur";

/** "00:30" in the display timezone, 24-hour. */
export function formatDisplayTime(iso: string): string {
  return new Intl.DateTimeFormat("en-GB", { timeZone: DISPLAY_TIME_ZONE, hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(new Date(iso));
}
