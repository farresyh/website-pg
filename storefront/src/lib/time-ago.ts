/** ADR-141 decision 34: the recent-purchases ticker's age label. Pure, so it is unit-tested. */
const MINUTE = 60_000;

/** "just now", "3 min ago", "1 hour ago", "6 hours ago", "2 days ago": always the real age. */
export function timeAgo(iso: string, nowMs: number): string {
  const minutes = Math.max(0, Math.floor((nowMs - new Date(iso).getTime()) / MINUTE));
  if (minutes < 1) return "just now";
  if (minutes < 60) return `${minutes} min ago`;
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return `${hours} ${hours === 1 ? "hour" : "hours"} ago`;
  const days = Math.floor(hours / 24);
  return `${days} ${days === 1 ? "day" : "days"} ago`;
}
