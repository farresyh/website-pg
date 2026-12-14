"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { ApiError } from "@/lib/api-client";
import { getEcho } from "@/lib/echo";
import { useReconcileOnResume } from "@/lib/useReconcileOnResume";
import { checkOrderPayment, trackOrder, TrackedOrderSchema, type TrackedOrder } from "@/lib/track-order";

// Reverb (live since 2026-09-04, ADR-047) pushes every change; this poll is
// its backup when the WebSocket never connects or a push is missed. A fresh
// delivery usually resolves in the first minute, so poll fast then, then back
// off (ADR-071 PR3); the first minute stays below track-order's 20/minute.
const MAX_WATCH_MS = 6 * 60_000;
// A background tab is not polled; it is refetched on return (useReconcileOnResume).
const HIDDEN_RECHECK_MS = 20_000;
// After the window ends, give the gateway a moment before asking it once.
const WINDOW_END_GRACE_MS = 3_000;

function nextPollDelay(elapsedMs: number): number {
  if (elapsedMs < 60_000) return 4_000;
  if (elapsedMs < 180_000) return 10_000;
  return 20_000;
}

function retryAfterDelay(value: string | null): number {
  if (value !== null) {
    const seconds = Number(value);
    const delay = Number.isFinite(seconds) ? seconds * 1_000 : Date.parse(value) - Date.now();
    if (Number.isFinite(delay)) return Math.max(4_000, delay);
  }
  // A missing/unreadable header must not recreate a tight 429 loop.
  return 60_000;
}

export function isTerminal(order: TrackedOrder): boolean {
  return (
    order.payment_status === "failed" ||
    order.delivery_status === "delivered" ||
    order.delivery_status === "failed" ||
    order.delivery_status === "partially_delivered"
  );
}

/** Milliseconds until a Pending order's payment window ends; null when paid, ended or unknown. */
function windowLeft(order: TrackedOrder): number | null {
  if (order.payment_status !== "pending" || !order.payment_expires_at) return null;
  const left = Date.parse(order.payment_expires_at) - Date.now();
  return Number.isFinite(left) && left > 0 ? left : null;
}

/**
 * One order, kept current (ADR-022 2026-12-14 second addendum, decision 6):
 * - polls with backoff for 6 minutes, and while a Pending order's payment
 *   window is still open, however long it is;
 * - asks the gateway once on load (`checkPayment`, ADR-110 2026-10-29
 *   addendum: a cancelled bank login fails now) and once more when the
 *   window ends, since no gateway pushes an expiry;
 * - takes Reverb's push (public `order.{n}` channel, ADR-047) and refetches
 *   when the tab comes back (ADR-047 2026-09-28 addendum).
 */
export function useOrderWatch(orderNumber: string) {
  const [order, setOrder] = useState<TrackedOrder | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  // Until the server answers the load-time check we say "confirming", never "failed".
  const [confirming, setConfirming] = useState(false);
  const paymentChecked = useRef(false);
  const windowEndChecked = useRef(false);

  useEffect(() => {
    let cancelled = false;
    let timer: ReturnType<typeof setTimeout>;
    const startedAt = Date.now();

    async function poll() {
      if (document.hidden) {
        timer = setTimeout(poll, HIDDEN_RECHECK_MS);
        return;
      }
      try {
        const result = await trackOrder(orderNumber);
        if (cancelled) return;
        setOrder(result);
        setError(null);
        setLoading(false);

        const elapsed = Date.now() - startedAt;
        if (!isTerminal(result) && (elapsed < MAX_WATCH_MS || windowLeft(result) !== null)) {
          timer = setTimeout(poll, nextPollDelay(elapsed));
        }
      } catch (err) {
        if (cancelled) return;
        if (err instanceof ApiError && err.status === 429) {
          // Other tabs or visitors behind the same IP share the throttle:
          // keep the last good status and retry after the server's window.
          timer = setTimeout(poll, retryAfterDelay(err.retryAfter));
          return;
        }
        setError(err instanceof ApiError ? err.message : "Something went wrong. Try again in a moment.");
        setLoading(false);
      }
    }

    poll();
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [orderNumber]);

  // Once per page open, for an unpaid order.
  useEffect(() => {
    if (!order || order.payment_status !== "pending" || paymentChecked.current) return;
    paymentChecked.current = true;
    setConfirming(true);
    // No cleanup on purpose: `order` changes on every poll, which would
    // cancel this answer; a state update after unmount is harmless.
    checkOrderPayment(orderNumber)
      .then(setOrder)
      .catch(() => {}) // the poll still shows the order as it is
      .finally(() => setConfirming(false));
  }, [order, orderNumber]);

  // Once more when the payment window ends.
  const left = order ? windowLeft(order) : null;
  useEffect(() => {
    if (left === null || windowEndChecked.current) return;
    const timer = setTimeout(() => {
      windowEndChecked.current = true;
      checkOrderPayment(orderNumber)
        .then(setOrder)
        .catch(() => {});
    }, left + WINDOW_END_GRACE_MS);
    return () => clearTimeout(timer);
    // `left` shrinks on every poll; the timer is set once per expiry time.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [order?.payment_expires_at, orderNumber]);

  // Skipped where Reverb isn't configured (E2E, a preview without the
  // NEXT_PUBLIC_REVERB_* vars): the poll is a complete fallback on its own.
  useEffect(() => {
    if (!process.env.NEXT_PUBLIC_REVERB_APP_KEY) return;

    const channelName = `order.${orderNumber}`;
    getEcho()
      .channel(channelName)
      .listen(".order.status.updated", (payload: unknown) => {
        const parsed = TrackedOrderSchema.safeParse(payload);
        if (parsed.success) {
          setOrder(parsed.data);
          setError(null);
          setLoading(false);
        }
      });

    return () => {
      getEcho().leave(channelName);
    };
  }, [orderNumber]);

  // Best effort and silent: never touches loading or error.
  const reconcile = useCallback(() => {
    trackOrder(orderNumber)
      .then(setOrder)
      .catch(() => {});
  }, [orderNumber]);
  useReconcileOnResume(reconcile);

  return { order, setOrder, error, loading, confirming };
}
