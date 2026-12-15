import type { OrderKind } from "./adapters.ts";

/**
 * ADR-151 decision 7 (S1): a browser `purchase` is sent only by the browser
 * that checked out. "Confirm Pay" leaves a marker; the order status page
 * sends `purchase` when the marker is there and the order is paid, then
 * marks it sent. A status page opened from a WhatsApp receipt or another
 * device finds no marker and sends nothing, so it can't steal the credit.
 *
 * Pure over a `Storage`-like object so it is testable without a browser.
 * The marker holds only what the server's order payload lacks (the promo
 * code typed and the order kind); the value always comes from the server.
 */

export interface MarkerStore {
  getItem(key: string): string | null;
  setItem(key: string, value: string): void;
  removeItem(key: string): void;
  readonly length: number;
  key(index: number): string | null;
}

export interface CheckoutMarker {
  state: "pending" | "sent";
  kind: OrderKind;
  coupon: string | null;
  at: number;
  /**
   * Membership only: its return URL (`/membership?checkout=success`) has no
   * reference and no order payload, so the subscribe response's
   * server-computed figures ride here (ADR-151 decision 7).
   */
  /** `valueRm` is in `currency`'s major units (MYR when absent: a marker set before ADR-154 5c). */
  detail?: { ref: string; valueRm: number; currency?: string; name: string };
}

const PREFIX = "pg_track:";
/** A marker older than this is dropped: CHIP payments settle in minutes. */
export const MARKER_TTL_MS = 7 * 24 * 60 * 60 * 1000;

function read(store: MarkerStore, key: string): CheckoutMarker | null {
  try {
    const raw = store.getItem(key);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as CheckoutMarker;
    return parsed && (parsed.state === "pending" || parsed.state === "sent") ? parsed : null;
  } catch {
    return null;
  }
}

/** Drops markers past their TTL, so storage never grows. */
function prune(store: MarkerStore, now: number): void {
  const stale: string[] = [];
  for (let i = 0; i < store.length; i += 1) {
    const key = store.key(i);
    if (!key?.startsWith(PREFIX)) continue;
    const marker = read(store, key);
    if (!marker || now - marker.at > MARKER_TTL_MS) stale.push(key);
  }
  stale.forEach((key) => store.removeItem(key));
}

export function markCheckout(
  store: MarkerStore,
  ref: string,
  kind: OrderKind,
  coupon: string | null,
  now = Date.now(),
  detail?: CheckoutMarker["detail"],
): void {
  try {
    prune(store, now);
    // An idempotent repeat of the same order keeps a sent marker sent. The
    // membership key is fixed, so a new subscription (another detail.ref)
    // replaces the old one.
    const existing = read(store, PREFIX + ref);
    if (existing?.state === "sent" && existing.detail?.ref === detail?.ref) return;
    store.setItem(PREFIX + ref, JSON.stringify({ state: "pending", kind, coupon, at: now, ...(detail ? { detail } : {}) } satisfies CheckoutMarker));
  } catch {
    // Storage blocked (private mode, quota): no browser purchase, nothing breaks.
  }
}

/**
 * The marker to send `purchase` with, claimed in the same step so a second
 * tab, a re-render or a refresh can't send it again. null = don't send.
 */
export function claimPurchase(store: MarkerStore, ref: string, now = Date.now()): CheckoutMarker | null {
  try {
    const marker = read(store, PREFIX + ref);
    if (!marker || marker.state !== "pending" || now - marker.at > MARKER_TTL_MS) return null;
    store.setItem(PREFIX + ref, JSON.stringify({ ...marker, state: "sent" } satisfies CheckoutMarker));
    return marker;
  } catch {
    return null;
  }
}
