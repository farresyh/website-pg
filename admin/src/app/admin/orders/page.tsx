"use client";

/**
 * ORD-1..7 — list with ORD-2's status filters + search (ORD-1), a
 * detail view (ORD-6: customer info, game/package, payment info,
 * supplier response), and a single "Resend Delivery" action (ADR-017)
 * that folds ORD-7's original plain retry into the same flow — the
 * package picker defaults to the order's own package (a same-package
 * resend behaves like the old "Retry Delivery" button did), with the
 * option to swap to a different same-game package. The plain
 * `POST /api/orders/{order}/retry-delivery` endpoint (ADR-014) still
 * exists on the backend, just no longer has its own separate button
 * here — two buttons for "try to fix a failed delivery" was more
 * confusing than useful (founder feedback, docs/prd.md §14). "Issue
 * Voucher" (ORD-7's other resolution path, ADR-004) sits alongside
 * Resend Delivery, hidden once `order.voucher` is already set (at
 * most one per order). ADR-026 (ORD-10): a `needs_review` order gets
 * the same Resend Delivery action plus a new "Mark as Delivered…" —
 * "Issue Voucher" is deliberately never shown for this state (decision
 * 4c), the one exit this feature does not open. Export (ORD-5) remains
 * a later pass.
 *
 * This file loads the data, listens for pushes and picks list or detail; the
 * three parts are OrderFilters, OrdersTable and OrderDetailView (ADR-157).
 */

import { Suspense, useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Button } from "@/components/ui/button";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { getEcho } from "@/lib/echo";
import { useReconcileOnResume } from "@/lib/useReconcileOnResume";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { type OrderSummary, listOrders, getOrderSummary, exportOrders } from "@/lib/orders";
import OrderFilters, { useOrderFilters } from "@/components/orders/OrderFilters";
import OrdersTable from "@/components/orders/OrdersTable";
import OrderDetailView, { useOrderDetail } from "@/components/orders/OrderDetailView";
import OrderSummaryCards from "@/components/orders/OrderSummaryCards";

// ADR-092: cards poll on this interval while the page is open — the one
// piece of "proactive" behaviour kept from the dropped WhatsApp-alert
// idea, cheap because it's a single grouped-count query, not the full
// paginated list.
const SUMMARY_POLL_MS = 60_000;

export default function OrdersPage() {
  return (
    <Suspense fallback={<p className="text-sm text-ink-muted">Loading…</p>}>
      <OrdersPageInner />
    </Suspense>
  );
}

/** Wrapped in Suspense above — useSearchParams() (ORD-6 deep-link from Customer Analytics) requires it. */
function OrdersPageInner() {
  const router = useRouter();
  // Read in an effect, not render body — see UserDropdown.tsx for why.
  const session = useClientSession();

  const filters = useOrderFilters(session);
  const { orderFilters } = filters;
  const detail = useOrderDetail(session);
  const { selected, error, openOrder, onStatusUpdated, refreshOpenOrder } = detail;
  const [exporting, setExporting] = useState(false);
  const [summary, setSummary] = useState<OrderSummary | null>(null);

  /**
   * ADR-108 decision 9 (ORD-5) — respects every filter currently active
   * on the screen (status/search/source/game/date-range), not just the
   * page an admin happens to be viewing.
   */
  async function handleExport() {
    const s = getClientSession();
    if (!s) return;
    setExporting(true);
    try {
      await exportOrders(orderFilters);
      notify.success("Orders exported");
    } catch (err) {
      notify.error("Export failed", err instanceof ApiError ? err.message : "Could not export orders.");
    } finally {
      setExporting(false);
    }
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // The one list loader (ADR-104 2026-11-26 addendum): a filter change and
  // Refresh show the reload; the push listener and the resume hook refresh
  // quietly. The newest request wins whichever path fired it.
  const orders = useListQuery(session ? JSON.stringify(orderFilters) : null, () => listOrders(orderFilters));
  const page = orders.data;
  const lastUpdatedAt = orders.updatedAt;
  const listError = listErrorMessage(orders.error, "Could not load orders.");
  const { refresh: refreshOrderList } = orders;

  /**
   * ADR-047 addendum (2026-09-19) — replaces Resend Delivery's own bounded
   * poll and Retry Delivery's complete fire-and-forget gap. `OrderObserver`
   * already broadcasts `OrderStatusUpdated` on every payment/delivery
   * status write (including the ones `FulfillOrderJob`/
   * `ResendOrderDeliveryJob` make once a queued action actually lands),
   * now also on this admin-wide private channel — refreshes the list on
   * any change, and the open order's own detail (+ resolves whichever
   * action is being watched, if any) when the changed order is the one
   * currently open. No in-flight gating needed, same reasoning Backups'
   * own conversion used: a subscription costs nothing while idle, unlike
   * an interval timer. If Reverb is unreachable, an admin can still hit
   * "Refresh" manually — the same accepted degrade every other converted
   * admin screen has (closed by the reconcile-on-resume hook below).
   *
   * 2026-09-28 addendum: deps deliberately exclude `orderFilters` — a
   * filter change used to leave()+resubscribe() this channel same as
   * every other filter tweak, a needless private-channel re-auth for a
   * subscription that has nothing to do with which filters are active.
   * Subscribes once per session; refreshOrderList() always reads the current filters.
   */
  useEffect(() => {
    if (!session || !process.env.NEXT_PUBLIC_REVERB_APP_KEY) return;

    const channel = getEcho().private("admin-orders");
    channel.listen(".order.status.updated", (payload: { order_number: string }) => {
      refreshOrderList();
      onStatusUpdated(payload.order_number);
    });

    return () => {
      getEcho().leave("admin-orders");
    };
  }, [session, refreshOrderList, onStatusUpdated]);

  useReconcileOnResume(
    useCallback(() => {
      if (!session) return;
      refreshOrderList();
      refreshOpenOrder();
    }, [session, refreshOrderList, refreshOpenOrder]),
  );

  // ADR-092: decoupled from the listOrders() effect above — the six
  // counts don't depend on search/filter/page, and shouldn't be
  // refetched by them; this effect owns its own 60s poll instead.
  useEffect(() => {
    if (!session) return;

    let cancelled = false;
    const fetchSummary = () => {
      getOrderSummary()
        .then((s) => {
          if (!cancelled) setSummary(s);
        })
        .catch(() => {
          // Silent — the cards just keep showing their last-known counts.
        });
    };

    fetchSummary();
    const interval = setInterval(fetchSummary, SUMMARY_POLL_MS);
    return () => {
      cancelled = true;
      clearInterval(interval);
    };
  }, [session]);

  if (selected) return <OrderDetailView order={selected} detail={detail} session={session} />;

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-page-title font-semibold text-ink">Orders</h1>
          <p className="mt-1 text-sm text-ink-muted">
            Every order created via checkout — real customer purchases only.
          </p>
        </div>
        {/* ADR-108 decision 10 (layout) — Refresh + last-updated + Export CSV, top-right, matching the founder's own mockup. */}
        <div className="flex items-center gap-3">
          {lastUpdatedAt && (
            <span className="flex items-center gap-1.5 text-theme-xs text-ink-muted">
              <span className="size-1.5 rounded-full bg-success-ink" />
              Updated {lastUpdatedAt.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}
            </span>
          )}
          <Button size="small" variant="outlined" onClick={orders.reload}>
            Refresh
          </Button>
          <Button size="small" variant="outlined" onClick={handleExport} disabled={exporting}>
            {exporting ? "Exporting…" : "Export Excel"}
          </Button>
        </div>
      </div>

      {(error ?? listError) && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error ?? listError}
        </p>
      )}

      {/* ADR-092 2026-11-26 addendum: cards count paid orders, so a click shows paid orders. */}
      <OrderSummaryCards
        summary={summary}
        activeStatus={filters.status}
        onSelect={(next) => {
          filters.setStatus(next);
          filters.setPayment("paid");
        }}
      />

      <OrderFilters filters={filters} />

      <OrdersTable
        page={page}
        loading={orders.loading}
        hiddenColumns={filters.hiddenColumns}
        onOpen={(id) => session && openOrder(id)}
        setPageNumber={filters.setPageNumber}
      />
    </div>
  );
}
