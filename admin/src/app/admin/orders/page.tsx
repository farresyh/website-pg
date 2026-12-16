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
 */

import { Suspense, useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
  Select,
  SelectTrigger,
  SelectValue,
  SelectIndicator,
  SelectPortal,
  SelectPositioner,
  SelectPopup,
  SelectList,
  SelectOption,
} from "@/components/ui/select";
import { Popover, PopoverPortal, PopoverPositioner, PopoverPopup } from "@/components/ui/popover";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { useDebouncedValue } from "@/hooks/useDebouncedValue";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { getEcho } from "@/lib/echo";
import { useReconcileOnResume } from "@/lib/useReconcileOnResume";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type OrderListItem,
  type OrderDetail,
  type OrderStatusFilter,
  type OrderSummary,
  type IssueVoucherResult,
  type OrderPaymentFilter,
  type OrderSourceFilter,
  type OrderTypeFilter,
  listOrders,
  getOrder,
  getOrderSummary,
  refundOrderToWallet,
  retryOrderDelivery,
  exportOrders,
} from "@/lib/orders";
import { type Game, listGames } from "@/lib/games";
import { type ReportRegion, listReportRegions } from "@/lib/reports";
import { paidThroughLabel } from "@/lib/payment-methods";
import { DATE_RANGE_PRESETS, type DateRangePreset, resolveDateRange } from "@/lib/date-range";
import ResendDeliveryModal from "@/components/orders/ResendDeliveryModal";
import IssueVoucherModal, { isRestoreOnly } from "@/components/orders/IssueVoucherModal";
import MarkDeliveredModal from "@/components/orders/MarkDeliveredModal";
import ConfirmFailedModal from "@/components/orders/ConfirmFailedModal";
import NeedsReviewBanner from "@/components/orders/NeedsReviewBanner";
import LateSupplierResultBanner from "@/components/orders/LateSupplierResultBanner";
import ReopenLateFailureModal from "@/components/orders/ReopenLateFailureModal";
import RefundInformationCards from "@/components/orders/RefundInformationCards";
import OrderDetailCards from "@/components/orders/OrderDetailCards";
import CustomerLoginCard from "@/components/orders/CustomerLoginCard";
import { StatusText, deliveryStatusSeverity, paymentStatusSeverity } from "@/components/orders/StatusText";
import { JokiOrderCard } from "@/components/joki/JokiOrderCard";
import OrderSummaryCards from "@/components/orders/OrderSummaryCards";
import DeliveryLogsTable from "@/components/orders/DeliveryLogsTable";
import ComboLegBreakdown from "@/components/orders/ComboLegBreakdown";
import ManualCheckButtons from "@/components/orders/ManualCheckButtons";
import ManualOrderActions from "@/components/orders/ManualOrderActions";

// ADR-092: cards poll on this interval while the page is open — the one
// piece of "proactive" behaviour kept from the dropped WhatsApp-alert
// idea, cheap because it's a single grouped-count query, not the full
// paginated list.
const SUMMARY_POLL_MS = 60_000;

const STATUS_FILTERS: { value: OrderStatusFilter; label: string }[] = [
  { value: "all", label: "All" },
  { value: "need_action", label: "Need Action" },
  // ADR-108 addendum 2026-10-09 — every failed delivery, compensated or
  // not (Need Action drops the compensated ones). A pill only, no KPI
  // card; Reports' "View failed orders" opens it via ?status=failed.
  { value: "failed", label: "Failed" },
  { value: "needs_review", label: "Needs Review" },
  // ADR-092 2026-11-26 addendum: in progress, processing + pending at the supplier.
  { value: "processing", label: "Processing" },
  { value: "completed", label: "Completed" },
  { value: "today", label: "Today" },
];

/**
 * ADR-092 2026-11-26 addendum: Paid by default, so unpaid checkouts stay
 * out of the list and the cards. Waiting is ADR-021's "may have paid,
 * CHIP hasn't said"; a `?payment=` deep link opens on it.
 */
const PAYMENT_FILTERS: { value: OrderPaymentFilter | "all"; label: string }[] = [
  { value: "paid", label: "Paid" },
  { value: "pending", label: "Waiting for payment" },
  { value: "failed", label: "Payment failed" },
  { value: "all", label: "All payments" },
];

/**
 * ADR-108 decision 5 — Source filter, single-select, mirrors the Source
 * column's own 3 states. "all" (not "") is the no-filter sentinel — this
 * Select component treats an empty-string value as "nothing selected"
 * and renders no label at all, unlike a native <select>'s placeholder.
 */
const SOURCE_FILTERS: { value: OrderSourceFilter | "all"; label: string }[] = [
  { value: "all", label: "All sources" },
  { value: "direct", label: "Direct" },
  { value: "affiliate", label: "Affiliate" },
  { value: "reseller", label: "Reseller" },
];

/** ADR-126 decision 25 — every order stays here; this narrows by kind. */
const TYPE_FILTERS: { value: OrderTypeFilter | "all"; label: string }[] = [
  { value: "all", label: "All types" },
  { value: "topup", label: "Top-up" },
  { value: "login", label: "Login" },
  { value: "joki", label: "Joki" },
];

/** ADR-108 decision 8 — every column hideable except Order # and Actions. */
const TOGGLEABLE_COLUMNS = [
  { key: "customer", label: "Customer" },
  { key: "game", label: "Game / Package" },
  { key: "source", label: "Source" },
  { key: "amount", label: "Final Amount" },
  { key: "payment", label: "Payment" },
  { key: "delivery", label: "Delivery" },
  { key: "date", label: "Date" },
] as const;
type ToggleableColumnKey = (typeof TOGGLEABLE_COLUMNS)[number]["key"];
const COLUMNS_STORAGE_KEY = "pekangame-admin-orders-columns";

function loadHiddenColumns(): Set<ToggleableColumnKey> {
  try {
    const raw = localStorage.getItem(COLUMNS_STORAGE_KEY);
    return raw ? new Set(JSON.parse(raw)) : new Set();
  } catch {
    return new Set();
  }
}

function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}


/**
 * ADR-108 decision 2 — at most one compensation Tag per row now,
 * replacing the old up-to-4-pill stack (a real order on prod showed
 * Voucher Paid + Voucher Issued + Restored simultaneously). Priority,
 * most-final-state wins: Restored > Wallet Refunded > Voucher Issued >
 * Voucher Paid (the least informative — just the payment method, not a
 * compensation outcome). Order Detail's own RefundInformationCards
 * still shows every independent fact in full; this only declutters the
 * list row.
 */
function primaryCompensationTag(
  order: Pick<OrderListItem, "has_voucher_restored" | "has_wallet_refund" | "has_compensation_voucher" | "has_used_voucher">,
): { label: string; severity: "secondary" | "warn" | "success" | "info" } | null {
  if (order.has_voucher_restored) return { label: "Restored", severity: "success" };
  if (order.has_wallet_refund) return { label: "Wallet Refunded", severity: "info" };
  if (order.has_compensation_voucher) return { label: "Voucher Issued", severity: "warn" };
  if (order.has_used_voucher) return { label: "Voucher Paid", severity: "secondary" };
  return null;
}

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
  const searchParams = useSearchParams();
  // Read in an effect, not render body — see UserDropdown.tsx for why.
  const session = useClientSession();

  // A deep link (?status=failed from Reports) opens on that pill.
  const [status, setStatus] = useState<OrderStatusFilter>(() => {
    const fromUrl = searchParams.get("status");
    return STATUS_FILTERS.find((f) => f.value === fromUrl)?.value ?? "all";
  });
  const [payment, setPayment] = useState<OrderPaymentFilter | "all">(() => PAYMENT_FILTERS.find((f) => f.value === searchParams.get("payment"))?.value ?? "paid");
  // Membership's "View orders" links here with ?search=.
  const [search, setSearch] = useState(() => searchParams.get("search") ?? "");
  const debouncedSearch = useDebouncedValue(search);
  const [pageNumber, setPageNumber] = useState(1);
  // ADR-108 decisions 5-7 — Source/Game/date-range, each orthogonal to
  // the status tab above (can combine with any of them, same as the
  // Reports page's own filter row).
  const [source, setSource] = useState<OrderSourceFilter | "all">("all");
  const [orderType, setOrderType] = useState<OrderTypeFilter | "all">(() => TYPE_FILTERS.find((f) => f.value === searchParams.get("type"))?.value ?? "all");
  const [gameId, setGameId] = useState<number | "all">("all");
  const [region, setRegion] = useState<string>("all");
  const [regions, setRegions] = useState<ReportRegion[]>([]);
  const [games, setGames] = useState<Game[]>([]);
  const [rangePreset, setRangePreset] = useState<DateRangePreset>("all");
  const [customFrom, setCustomFrom] = useState("");
  const [customTo, setCustomTo] = useState("");
  const { from: dateFrom, to: dateTo } = resolveDateRange(rangePreset, customFrom, customTo);
  // ADR-108 decision 8 — lazy initializer, same pattern ThemeContext.tsx
  // already uses for its own localStorage-backed preference (accepted
  // in this codebase over a setState-in-effect read).
  const [hiddenColumns, setHiddenColumns] = useState<Set<ToggleableColumnKey>>(() => loadHiddenColumns());
  const [columnsMenuOpen, setColumnsMenuOpen] = useState(false);
  const [columnsTriggerEl, setColumnsTriggerEl] = useState<HTMLElement | null>(null);
  function toggleColumn(key: ToggleableColumnKey) {
    setHiddenColumns((prev) => {
      const next = new Set(prev);
      if (next.has(key)) next.delete(key);
      else next.add(key);
      try {
        localStorage.setItem(COLUMNS_STORAGE_KEY, JSON.stringify([...next]));
      } catch {
        // per-viewer convenience only — a failed write just means the
        // preference doesn't persist this session, nothing to surface.
      }
      return next;
    });
  }
  const [exporting, setExporting] = useState(false);
  // Memoized so the fetch effect below can list this one value in its
  // deps instead of every individual field — a fresh object literal on
  // every render would otherwise refire the effect every render too.
  const orderFilters = useMemo(
    () => ({
      status,
      payment: payment === "all" ? undefined : payment,
      search: debouncedSearch || undefined,
      page: pageNumber,
      source: source === "all" ? undefined : source,
      type: orderType === "all" ? undefined : orderType,
      gameId: gameId === "all" ? undefined : gameId,
      dateFrom,
      dateTo,
      region: region === "all" ? undefined : region,
    }),
    [status, payment, debouncedSearch, pageNumber, source, orderType, gameId, dateFrom, dateTo, region],
  );
  // Adjusted during render (React's own pattern for "reset state when
  // other state changes"), not in an effect — resets pagination to 1
  // whenever the filter/search changes, without a synchronous setState
  // call inside an effect.
  const [paginationFilterKey, setPaginationFilterKey] = useState({ status, payment, search: debouncedSearch, source, orderType, gameId, dateFrom, dateTo, region });
  if (
    paginationFilterKey.status !== status ||
    paginationFilterKey.payment !== payment ||
    paginationFilterKey.search !== debouncedSearch ||
    paginationFilterKey.source !== source ||
    paginationFilterKey.orderType !== orderType ||
    paginationFilterKey.gameId !== gameId ||
    paginationFilterKey.dateFrom !== dateFrom ||
    paginationFilterKey.dateTo !== dateTo ||
    paginationFilterKey.region !== region
  ) {
    setPaginationFilterKey({ status, payment, search: debouncedSearch, source, orderType, gameId, dateFrom, dateTo, region });
    setPageNumber(1);
  }
  const [summary, setSummary] = useState<OrderSummary | null>(null);
  const [error, setError] = useState<string | null>(null);

  const [selected, setSelected] = useState<OrderDetail | null>(null);
  const [resendModalOpen, setResendModalOpen] = useState(false);
  const [resendMessage, setResendMessage] = useState<string | null>(null);
  const [voucherModalOpen, setVoucherModalOpen] = useState(false);
  const [markDeliveredModalOpen, setMarkDeliveredModalOpen] = useState(false);
  const [confirmFailedModalOpen, setConfirmFailedModalOpen] = useState(false);
  const [reopenModalOpen, setReopenModalOpen] = useState(false);
  const [reopenLegId, setReopenLegId] = useState<number | undefined>(undefined);
  const [refundingToWallet, setRefundingToWallet] = useState(false);
  // ADR-094 decision 10: a combo order's only working recovery path —
  // resendOrderDelivery() (package-swap) always 422s for a combo
  // (found live, 2026-09-15 smoke test), so combo orders get this
  // direct action instead of ResendDeliveryModal.
  const [retryingDelivery, setRetryingDelivery] = useState(false);
  const [retryMessage, setRetryMessage] = useState<string | null>(null);
  // ADR-102 decision 3 — the mandatory free-text reason required to
  // override a scoped-unsafe Retry (combo path only; the non-combo
  // Resend Delivery modal has its own copy of this field).
  const [retryOverrideReason, setRetryOverrideReason] = useState("");

  async function openOrder(id: number) {
    setSelected(null);
    setResendMessage(null);
    try {
      setSelected(await getOrder(id));
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not load this order.");
    }
  }

  /**
   * ADR-096 — re-fetches the currently open order in place (no
   * flash back to the list, unlike openOrder()'s own setSelected(null)
   * reset) after a manual "Check from Supplier"/"Check from Gateway"
   * applies an outcome. Silent on failure, same as handleResent()'s own
   * background poll — the admin can just click the button again.
   */
  async function refreshSelected() {
    const session = getClientSession();
    if (!session || !selected) return;
    try {
      setSelected(await getOrder(selected.id));
    } catch {
      // Silent — see doc comment above.
    }
  }

  // ADR-047 addendum (2026-09-19) — which order a just-fired queued action
  // (Resend Delivery / Retry Delivery) is waiting on a real outcome for,
  // and which one, so the `admin-orders` push listener below knows which
  // message state to resolve once `OrderStatusUpdated` actually arrives
  // for it. Replaces a bounded client-side poll (Resend Delivery had one;
  // Retry Delivery had none at all — see this ADR's addendum in docs/adr.md).
  const [, setPendingStatusWatch] = useState<{ orderId: number; action: "resend" | "retry" } | null>(null);

  function handleResent() {
    if (!session || !selected) return;
    setResendMessage("Resend queued — waiting for delivery outcome...");
    setPendingStatusWatch({ orderId: selected.id, action: "resend" });
  }

  /**
   * ADR-024 addendum (2026-09-17, restore-only) — `restored_only`
   * branches the success message and local state update: a full-cover
   * order restores its original voucher but mints no new one, so
   * `voucher` stays null and `has_voucher_restored` is what flips
   * (mirroring the backend's own `has_voucher_restored` badge) — that's
   * what hides the button on this same render, not `voucher`.
   */
  function handleVoucherIssued({ restored_only, voucher }: IssueVoucherResult) {
    notify.success(
      restored_only
        ? "Voucher restored"
        : `Voucher ${voucher?.code} issued`,
      restored_only ? "Order fully covered by voucher — no new voucher issued." : undefined,
    );
    setSelected((current) =>
      current
        ? { ...current, voucher, has_voucher_restored: restored_only || current.has_voucher_restored, compensable: false }
        : current,
    );
    // Settlement also moves profit and the paid-with voucher's balance —
    // reload the server's view rather than patching each field here.
    void refreshSelected();
  }

  function handleMarkedDelivered(updated: OrderDetail) {
    notify.success("Delivery confirmed manually", "Ledger profit credited.");
    setSelected(updated);
  }

  function handleReopened(updated: OrderDetail) {
    notify.warn("Order reopened", "Profit reversed and the supplier refund recorded. Resend it or issue a voucher.");
    setSelected(updated);
  }

  function handleConfirmedFailed(updated: OrderDetail) {
    notify.warn(
      updated.delivery_status === "partially_delivered"
        ? "Partially delivered"
        : "Delivery confirmed failed",
      updated.delivery_status === "partially_delivered"
        ? "Compensate the undelivered part below."
        : "Compensation is now available.",
    );
    setSelected(updated);
  }

  async function handleRefundToWallet() {
    const session = getClientSession();
    if (!session || !selected) return;
    setRefundingToWallet(true);
    try {
      const updated = await refundOrderToWallet(selected.id);
      notify.success(
        `Refunded ${formatRm(updated.wallet_refund?.amount ?? 0)}`,
        `To ${updated.wallet_reseller?.business_name}'s wallet.`,
      );
      setSelected(updated);
    } catch (err) {
      notify.stickyError("Refund failed", err instanceof ApiError ? err.message : "Could not refund to wallet.");
    } finally {
      setRefundingToWallet(false);
    }
  }

  /** ADR-094 decision 10 — the plain retry, no package picker (a combo can't swap package anyway). */
  async function handleRetryDelivery() {
    const session = getClientSession();
    if (!session || !selected) return;
    setRetryingDelivery(true);
    setRetryMessage(null);
    try {
      await retryOrderDelivery(selected.id, {
        override_reason: retryOverrideReason.trim() || undefined,
      });
      setRetryOverrideReason("");
      setRetryMessage("Delivery retry queued — waiting for outcome...");
      setPendingStatusWatch({ orderId: selected.id, action: "retry" });
    } catch (err) {
      notify.error("Could not queue the retry", err instanceof ApiError ? err.message : "Retry failed.");
    } finally {
      setRetryingDelivery(false);
    }
  }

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

  // Read inside the push listener below without re-subscribing every time
  // an admin opens a different order — the effect's own deps intentionally
  // exclude `selected` (see that effect's own comment).
  const selectedRef = useRef(selected);
  useEffect(() => {
    selectedRef.current = selected;
  }, [selected]);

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

      const current = selectedRef.current;
      if (!current || current.order_number !== payload.order_number) return;

      getOrder(current.id)
        .then((fresh) => {
          setSelected(fresh);
          setPendingStatusWatch((watch) => {
            if (!watch || watch.orderId !== fresh.id) return watch;
            const outcome =
              fresh.delivery_status === "delivered"
                ? "Delivery succeeded — status updated."
                : fresh.delivery_status === "failed"
                  ? "Delivery attempt finished (failed) — see latest Delivery Logs entry below."
                  : fresh.delivery_status === "partially_delivered"
                    ? "Delivery finished partially — retry the failed part, or compensate it."
                    : "Delivery status updated.";
            if (watch.action === "resend") setResendMessage(outcome);
            else setRetryMessage(outcome);
            return null;
          });
        })
        .catch(() => {});
    });

    return () => {
      getEcho().leave("admin-orders");
    };
  }, [session, refreshOrderList]);

  useReconcileOnResume(
    useCallback(() => {
      if (!session) return;
      refreshOrderList();

      const current = selectedRef.current;
      if (!current) return;
      getOrder(current.id).then(setSelected).catch(() => {});
    }, [session, refreshOrderList]),
  );

  // ADR-108 decision 6 — the Game filter's own dropdown options, loaded
  // once (games rarely change mid-session; a fresh admin session just
  // reloads the page).
  useEffect(() => {
    if (!session) return;

    listGames().then(setGames).catch(() => {});
    listReportRegions().then(setRegions).catch(() => {});
  }, [session]);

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

  // ORD-6 deep-link — Customer Analytics' Order History rows link here
  // as /admin/orders?order={id}. A plain .then()/.catch() chain, not
  // openOrder() (which resets several message states synchronously as
  // its first statements) — calling that directly in an effect body
  // would reintroduce the exact set-state-in-effect pattern this
  // codebase already had a dedicated cleanup pass for.
  const orderIdParam = searchParams.get("order");

  useEffect(() => {
    if (!session || !orderIdParam) return;

    const id = Number(orderIdParam);
    if (!Number.isFinite(id)) return;

    getOrder(id)
      .then(setSelected)
      .catch((err: unknown) => {
        setError(err instanceof ApiError ? err.message : "Could not load this order.");
      });
  }, [session, orderIdParam]);

  if (selected) {
    return (
      <>
      <div>
        <button
          onClick={() => {
            setSelected(null);
            // Drop the deep-link query param too, or navigating "back"
            // would still point at this same order on refresh/re-mount.
            if (orderIdParam) router.replace("/admin/orders");
          }}
          className="mb-4 text-sm text-ink-muted hover:text-ink"
        >
          ← Back to orders
        </button>

        <div className="mb-6">
          {/* ADR-104 PR-2b: header action-bar — every conditional action
              button below (labels/conditions/handlers all byte-for-byte
              unchanged from before this PR) now renders next to the
              title/tags instead of scattered in a row further down the
              page. Pure repositioning, grilled + approved as layout-only —
              no button added/removed/relabeled, no condition touched. */}
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <h1 className="text-page-title font-semibold text-ink">{selected.order_number}</h1>
              <p className="mt-1 flex items-center gap-3 text-sm text-ink-muted">
                <StatusText severity={paymentStatusSeverity[selected.payment_status]}>
                  payment: {selected.payment_status}
                </StatusText>
                <StatusText severity={deliveryStatusSeverity[selected.delivery_status]}>
                  delivery: {selected.delivery_status}
                </StatusText>
              </p>
            </div>

            <div className="flex flex-wrap items-center gap-3">
              {/* ADR-017: one action for "fix a failed delivery" — defaults to resending the same package (the old plain "Retry Delivery" behavior), with the option to swap packages inside the modal. A failed or needs_review delivery can be resent (ADR-026 decision 4b) — mirrors the backend guard exactly.
                  ADR-094 decision 10 (found live, 2026-09-15): a combo order (`is_combo`) can never swap package — resendOrderDelivery() always 422s for one — so it gets the plain retry action instead, never this modal. */}
              {(selected.delivery_status === "failed" || selected.delivery_status === "needs_review" || selected.delivery_status === "partially_delivered") && (
                <>
                  {/* ADR-102 decision 1: hidden once this order is already compensated (voucher issued or wallet refunded) — mirrors the backend's own hard block, so an admin never sees a button that would just 400. */}
                  {!selected.voucher && !selected.wallet_refunded && !selected.has_voucher_restored && (
                    selected.is_combo ? (
                      <div className="flex flex-wrap items-center gap-2">
                        {/* ADR-102 decision 3: a combo order still checks the futile flag regardless of failed/needs_review — the plain Retry button requires the same mandatory override reason the Resend Delivery modal collects for a non-combo order. */}
                        {selected.resend_unsafe_to_override && (
                          <Input
                            aria-label="Override reason"
                            placeholder="Reason to override and retry anyway (required)"
                            value={retryOverrideReason}
                            onChange={(e) => setRetryOverrideReason(e.target.value)}
                            className="w-72"
                          />
                        )}
                        {/* ADR-104: outlined, matching the mockup's uniform
                            neutral header-button treatment — same handler/
                            label/disabled logic, appearance only. */}
                        <Button
                          size="small"
                          variant="outlined"
                          disabled={retryingDelivery || (selected.resend_unsafe_to_override && retryOverrideReason.trim() === "")}
                          onClick={handleRetryDelivery}
                        >
                          {retryingDelivery ? "Retrying…" : "Retry Delivery…"}
                        </Button>
                      </div>
                    ) : (
                      <Button size="small" variant="outlined" onClick={() => setResendModalOpen(true)}>
                        Resend Delivery…
                      </Button>
                    )
                  )}
                  {/* ADR-073 decision 7: a wallet-owned order gets "Refund to Wallet" INSTEAD of "Issue Voucher" — never both. ADR-094 decision 30: shown for a failed or partially delivered order not yet compensated; the label carries the server-computed amount since the click is final. */}
                  {selected.compensable && selected.wallet_reseller && (
                    <Button size="small" variant="outlined" disabled={refundingToWallet || !selected.compensation_preview} onClick={handleRefundToWallet}>
                      {refundingToWallet ? "Refunding…" : `Refund ${formatRm(selected.compensation_preview?.total_sen ?? 0)} to Wallet`}
                    </Button>
                  )}
                  {/* ADR-004/ORD-7: the other resolution path. ADR-094 decision 30: `compensable` (failed or partially delivered, not yet compensated) is the one gate, computed server-side. Restore-only (ADR-024 addendum) when the cash share is RM0.00. */}
                  {selected.compensable && !selected.wallet_reseller && (
                    <Button size="small" variant="outlined" onClick={() => setVoucherModalOpen(true)}>
                      {isRestoreOnly(selected) ? "Restore Voucher…" : "Issue Voucher…"}
                    </Button>
                  )}
                  {/* ADR-026 decision 4a — the one needs_review exit that isn't a retry. ADR-102 decision 1: hidden once already compensated, same reasoning as the Retry/Resend button above. ADR-094's 2026-09-21 addendum decision 24: hidden for any combo order (`delivery_legs.length > 0`) — this action force-sets the WHOLE order Delivered with no per-leg awareness, never safe for a multi-leg entity; a combo resolves outstanding legs via Retry Delivery instead, or the partial-delivery Issue Voucher path once genuinely mixed Delivered+Failed/NeedsReview. */}
                  {selected.delivery_status === "needs_review" && !selected.is_combo && !selected.voucher && !selected.wallet_refunded && !selected.is_manual_supplier && (
                    <Button size="small" variant="outlined" onClick={() => setMarkDeliveredModalOpen(true)}>
                      Mark as Delivered…
                    </Button>
                  )}
                  {/* ADR-026 addendum (2026-09-16) — the other needs_review exit. On a combo it flips the unresolved legs to failed and lands on partially_delivered when a leg did deliver (ADR-094 decision 31). Hidden once already compensated. */}
                  {selected.delivery_status === "needs_review" && !selected.voucher && !selected.wallet_refunded && !selected.is_manual_supplier && (
                    <Button size="small" variant="outlined" severity="danger" onClick={() => setConfirmFailedModalOpen(true)}>
                      Confirm Failed…
                    </Button>
                  )}
                </>
              )}
              {/* ADR-096 — independent of the failed/needs_review block above:
                  a Pending delivery_status/payment_status is an async supplier/
                  gateway awaiting confirmation, not a failure needing retry. */}
              {session && <ManualCheckButtons order={selected} onChecked={refreshSelected} />}
              {/* ADR-125 decisions 8/42: a manual supplier's order is confirmed here or in the Manual Queue. */}
              {session && selected.is_manual_supplier && !selected.is_test && (
                <div className="mt-3">
                  <ManualOrderActions order={selected} onDone={refreshSelected} />
                </div>
              )}
            </div>
          </div>

          {/* ADR-104 PR-2b: compact summary strip — the same fields already
              shown in the cards below (Customer Details / Game·Package /
              Pricing Details, plus created_at), just surfaced at a glance
              next to the header. No new data, no new fetch, no new field. */}
          <div className="mt-4 grid grid-cols-2 gap-4 rounded-lg border border-border bg-subtle p-4 sm:grid-cols-5">
            <div>
              <p className="text-theme-xs text-ink-muted">Customer</p>
              <p className="text-theme-sm font-medium text-ink">{selected.customer_email}</p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Game · Package</p>
              <p className="text-theme-sm font-medium text-ink">
                {selected.game?.name ?? "—"}
                {selected.package?.name && <span className="text-ink-muted"> · {selected.package.name}</span>}
              </p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Amount</p>
              <p className="text-theme-sm font-medium text-ink">
                {formatRm(selected.final_amount)}
                {selected.payment_method && <span className="text-ink-muted"> · {paidThroughLabel(selected.payment_method, selected.payment_channel_label)}</span>}
              </p>
            </div>
            {/* ADR-104: same derived value OrderDetailCards' "Channel" row
                already computes (wallet_reseller presence — no new data,
                no new logic) surfaced here too for the 5-column strip. */}
            <div>
              <p className="text-theme-xs text-ink-muted">Channel</p>
              <p className="text-theme-sm font-medium text-ink">{selected.wallet_reseller ? "Reseller" : "Direct"}</p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Created</p>
              <p className="text-theme-sm font-medium text-ink">{new Date(selected.created_at).toLocaleString()}</p>
            </div>
          </div>

          {/* ADR-026: the ambiguous-outcome case — cross-reference banner, plus "Mark as Delivered" instead of "Issue Voucher" (decision 4c: voucher issuance is deliberately never available from this state). */}
          {selected.delivery_status === "needs_review" && <NeedsReviewBanner order={selected} />}
          <LateSupplierResultBanner
            order={selected}
            canReopen={session?.role === "super_admin"}
            onReopen={(legId) => {
              setReopenLegId(legId);
              setReopenModalOpen(true);
            }}
          />

          {/* ADR-026 addendum (2026-09-16), renamed by ADR-102 decision 3/5 — server-computed from the persisted error_code (ADR-098's own rc table), never a second hand-copied list here. Text only now — its Retry/Resend button moved into the header action-bar above (PR-2b). */}
          {selected.delivery_retry_unsafe_with_same_reference && (
            <p className="mt-3 text-sm text-warning-ink">
              Resending is unlikely to change this outcome — the supplier already recorded a final result for this reference. A package swap does not escape this either.
            </p>
          )}

          {(resendMessage || retryMessage) && (
            <div className="mt-3 flex flex-wrap items-center gap-3">
              {resendMessage && <span className="text-sm text-ink-muted">{resendMessage}</span>}
              {retryMessage && <span className="text-sm text-ink-muted">{retryMessage}</span>}
            </div>
          )}
          {/* ADR-102 decision 11 — three independent cards (Voucher Used to Pay / Compensation Voucher Issued / Wallet Refund), replacing the old single-line mentions. */}
          <RefundInformationCards order={selected} />
        </div>

        <OrderDetailCards order={selected} />

        {selected.joki && (
          <JokiOrderCard
            key={`joki-${selected.id}`}
            orderId={selected.id}
            joki={selected.joki}
            supplierId={selected.supplier?.id ?? null}
            supplierName={selected.supplier?.name ?? null}
            isPending={selected.delivery_status === "pending" && !selected.is_test}
            onChanged={refreshSelected}
          />
        )}

        <CustomerLoginCard key={selected.id} orderId={selected.id} login={selected.customer_login} canManage={session?.role === "super_admin"} />

        {/* ADR-094 decision 12: empty/no-op for every ordinary order — only a combo order has legs to show. */}
        <ComboLegBreakdown legs={selected.delivery_legs} attempts={selected.resend_attempts} costVsCheckout={selected.cost_vs_checkout} />

        {/* ADR-017 decision #4: chronological delivery history (initial + resends) */}
        <DeliveryLogsTable order={selected} attempts={selected.resend_attempts} />
      </div>

      {session && (
        <>
          <ResendDeliveryModal
            isOpen={resendModalOpen}
            onClose={() => setResendModalOpen(false)}
            onResent={handleResent}
            order={selected}
          />
          <IssueVoucherModal
            isOpen={voucherModalOpen}
            onClose={() => setVoucherModalOpen(false)}
            onIssued={handleVoucherIssued}
            order={selected}
          />
          <MarkDeliveredModal
            isOpen={markDeliveredModalOpen}
            onClose={() => setMarkDeliveredModalOpen(false)}
            onConfirmed={handleMarkedDelivered}
            order={selected}
          />
          <ConfirmFailedModal
            isOpen={confirmFailedModalOpen}
            onClose={() => setConfirmFailedModalOpen(false)}
            onConfirmed={handleConfirmedFailed}
            order={selected}
          />
          <ReopenLateFailureModal
            isOpen={reopenModalOpen}
            onClose={() => setReopenModalOpen(false)}
            onReopened={handleReopened}
            order={selected}
            legId={reopenLegId}
          />
        </>
      )}
    </>
    );
  }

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
        activeStatus={status}
        onSelect={(next) => {
          setStatus(next);
          setPayment("paid");
        }}
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <input
          type="text"
          placeholder="Search order #, email or game…"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          className="h-11 w-full max-w-sm rounded-lg border border-border-control px-4 py-2.5 text-sm shadow-theme-xs focus:border-cyan-ink focus:outline-hidden focus:ring-3 focus:ring-focus-ring/10"
        />
        {/* ADR-104: underline-tab style, not a filled pill — same values/
            labels/onClick as before, matching the artifact's FilterBar.
            Scrolls inside its own row: nine tabs are wider than a phone, and
            on desktop than the main column, and pushed the whole page sideways. */}
        <div className="flex max-w-full gap-1 overflow-x-auto border-b border-border">
          {STATUS_FILTERS.map((f) => (
            <button
              key={f.value}
              onClick={() => setStatus(f.value)}
              className={`shrink-0 whitespace-nowrap border-b-2 px-3 py-1.5 text-sm font-medium ${
                status === f.value
                  ? "border-cyan-ink text-cyan-ink"
                  : "border-transparent text-ink-muted hover:text-ink"
              }`}
            >
              {f.label}
            </button>
          ))}
        </div>
      </div>

      {/* ADR-092 2026-11-26 addendum: a customer who says they paid may sit under
          Payment failed or Waiting; always shown while searching paid orders. */}
      {debouncedSearch && payment === "paid" && (
        <p className="-mt-2 mb-4 text-theme-sm text-ink-muted">
          Showing paid orders only ·{" "}
          <button type="button" onClick={() => setPayment("all")} className="font-medium text-cyan-ink hover:underline">
            Show all payments
          </button>
        </p>
      )}

      {/* ADR-108 decisions 5-8 — Source/Game/date-range filters + Columns toggle, orthogonal to the status tabs above. */}
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select value={orderType} options={TYPE_FILTERS} optionLabel="label" optionValue="value" onValueChange={(e) => setOrderType(e.value as OrderTypeFilter | "all")}>
          <SelectTrigger className="min-w-[8rem]" aria-label="Order type">
            <SelectValue />
            <SelectIndicator />
          </SelectTrigger>
          <SelectPortal>
            <SelectPositioner>
              <SelectPopup>
                <SelectList>
                  {TYPE_FILTERS.map((opt, index) => (
                    <SelectOption key={opt.value} index={index}>
                      {opt.label}
                    </SelectOption>
                  ))}
                </SelectList>
              </SelectPopup>
            </SelectPositioner>
          </SelectPortal>
        </Select>

        <Select value={payment} options={PAYMENT_FILTERS} optionLabel="label" optionValue="value" onValueChange={(e) => setPayment(e.value as OrderPaymentFilter | "all")}>
          <SelectTrigger className="min-w-[11rem]" aria-label="Payment">
            <SelectValue />
            <SelectIndicator />
          </SelectTrigger>
          <SelectPortal>
            <SelectPositioner>
              <SelectPopup>
                <SelectList>
                  {PAYMENT_FILTERS.map((opt, index) => (
                    <SelectOption key={opt.value} index={index}>
                      {opt.label}
                    </SelectOption>
                  ))}
                </SelectList>
              </SelectPopup>
            </SelectPositioner>
          </SelectPortal>
        </Select>

        <Select value={source} options={SOURCE_FILTERS} optionLabel="label" optionValue="value" onValueChange={(e) => setSource(e.value as OrderSourceFilter | "all")}>
          <SelectTrigger className="min-w-[9rem]">
            <SelectValue />
            <SelectIndicator />
          </SelectTrigger>
          <SelectPortal>
            <SelectPositioner>
              <SelectPopup>
                <SelectList>
                  {SOURCE_FILTERS.map((opt, index) => (
                    <SelectOption key={opt.value} index={index}>
                      {opt.label}
                    </SelectOption>
                  ))}
                </SelectList>
              </SelectPopup>
            </SelectPositioner>
          </SelectPortal>
        </Select>

        {/* ADR-154 decision 28: the order's region; money columns stay RM. */}
        <Select
          value={region}
          options={[{ label: "All regions", value: "all" }, ...regions.map((r) => ({ label: `${r.label} (${r.currency})`, value: r.region }))]}
          optionLabel="label"
          optionValue="value"
          onValueChange={(e) => setRegion(e.value as string)}
        >
          <SelectTrigger className="min-w-[9rem]">
            <SelectValue />
            <SelectIndicator />
          </SelectTrigger>
          <SelectPortal>
            <SelectPositioner>
              <SelectPopup>
                <SelectList>
                  <SelectOption key="all" index={0}>
                    All regions
                  </SelectOption>
                  {regions.map((r, index) => (
                    <SelectOption key={r.region} index={index + 1}>
                      {`${r.label} (${r.currency})`}
                    </SelectOption>
                  ))}
                </SelectList>
              </SelectPopup>
            </SelectPositioner>
          </SelectPortal>
        </Select>

        <Select
          value={gameId === "all" ? "all" : String(gameId)}
          options={[{ label: "All games", value: "all" }, ...games.map((g) => ({ label: g.name, value: String(g.id) }))]}
          optionLabel="label"
          optionValue="value"
          onValueChange={(e) => setGameId(e.value === "all" ? "all" : Number(e.value))}
        >
          <SelectTrigger className="min-w-[10rem]">
            <SelectValue />
            <SelectIndicator />
          </SelectTrigger>
          <SelectPortal>
            <SelectPositioner>
              <SelectPopup>
                <SelectList>
                  <SelectOption key="all" index={0}>
                    All games
                  </SelectOption>
                  {games.map((g, index) => (
                    <SelectOption key={g.id} index={index + 1}>
                      {g.name}
                    </SelectOption>
                  ))}
                </SelectList>
              </SelectPopup>
            </SelectPositioner>
          </SelectPortal>
        </Select>

        <Select value={rangePreset} options={DATE_RANGE_PRESETS} optionLabel="label" optionValue="value" onValueChange={(e) => setRangePreset(e.value as DateRangePreset)}>
          <SelectTrigger className="min-w-[9rem]">
            <SelectValue />
            <SelectIndicator />
          </SelectTrigger>
          <SelectPortal>
            <SelectPositioner>
              <SelectPopup>
                <SelectList>
                  {DATE_RANGE_PRESETS.map((opt, index) => (
                    <SelectOption key={opt.value} index={index}>
                      {opt.label}
                    </SelectOption>
                  ))}
                </SelectList>
              </SelectPopup>
            </SelectPositioner>
          </SelectPortal>
        </Select>
        {rangePreset === "custom" && (
          <>
            <Input type="date" value={customFrom} onChange={(e) => setCustomFrom(e.target.value)} className="w-[9.5rem]" />
            <span className="text-theme-xs text-ink-subtle">to</span>
            <Input type="date" value={customTo} onChange={(e) => setCustomTo(e.target.value)} className="w-[9.5rem]" />
          </>
        )}

        {/* Manual anchor pattern (UserDropdown.tsx's own precedent) — Button
            isn't a forwardRef component, so a wrapping span carries the ref
            Popover's `anchor` prop needs. */}
        <span ref={setColumnsTriggerEl}>
          <Button size="small" variant="outlined" onClick={() => setColumnsMenuOpen((v) => !v)}>
            Columns
          </Button>
        </span>
        <Popover open={columnsMenuOpen} onOpenChange={(e) => setColumnsMenuOpen(e.value ?? false)} anchor={columnsTriggerEl}>
          <PopoverPortal>
            <PopoverPositioner side="bottom" align="start" sideOffset={6}>
              <PopoverPopup className="w-56 p-3">
                <p className="mb-2 text-theme-xs font-medium text-ink-muted">Show columns</p>
                <div className="flex flex-col gap-1.5">
                  {TOGGLEABLE_COLUMNS.map((col) => (
                    <label key={col.key} className="flex items-center gap-2 text-theme-sm text-ink">
                      <input
                        type="checkbox"
                        checked={!hiddenColumns.has(col.key)}
                        onChange={() => toggleColumn(col.key)}
                        className="size-3.5 rounded border-border-control"
                      />
                      {col.label}
                    </label>
                  ))}
                </div>
              </PopoverPopup>
            </PopoverPositioner>
          </PopoverPortal>
        </Popover>
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={page?.data ?? []} dataKey="id" loading={orders.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Order #</DataTableTHeadCell>
                    {!hiddenColumns.has("customer") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Customer</DataTableTHeadCell>}
                    {!hiddenColumns.has("game") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Game / Package</DataTableTHeadCell>}
                    {!hiddenColumns.has("source") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Source</DataTableTHeadCell>}
                    {!hiddenColumns.has("amount") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Final Amount</DataTableTHeadCell>}
                    {!hiddenColumns.has("payment") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Payment</DataTableTHeadCell>}
                    {!hiddenColumns.has("delivery") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Delivery</DataTableTHeadCell>}
                    {!hiddenColumns.has("date") && <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>}
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const order = item as unknown as OrderListItem;

                    return (
                      <DataTableRow key={order.id}>
                        <DataTableCell className="px-5 py-4 font-mono text-code-id font-medium text-ink">{order.order_number}</DataTableCell>
                        {!hiddenColumns.has("customer") && <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{order.customer_email}</DataTableCell>}
                        {!hiddenColumns.has("game") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                            {order.game?.name ?? "—"}
                            {order.package?.name && <span className="text-theme-xs text-ink-subtle"> · {order.package.name}</span>}
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("source") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                            {/* A wallet order's own affiliate is always the platform's primary brand (ADR-073 decision 5) — wallet_reseller is the one that actually answers "where from". ADR-108 decision 5 — "Direct" for the primary brand's own order, a real name only for a genuine partner Affiliate (both carry a non-null affiliate, only is_primary tells them apart). */}
                            {order.wallet_reseller ? (
                              <span>
                                Reseller: <span className="font-medium text-ink">{order.wallet_reseller.business_name}</span>
                              </span>
                            ) : order.affiliate && !order.affiliate.is_primary ? (
                              order.affiliate.business_name
                            ) : (
                              "Direct"
                            )}
                          </DataTableCell>
                        )}
                        {/* ADR-104: two-line cell (main value + a quiet sub-line) —
                            same fields already on OrderListItem, no data/label
                            change, just how the existing payment_method reads
                            here. */}
                        {!hiddenColumns.has("amount") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <span className="font-medium text-ink">{formatRm(order.final_amount)}</span>
                            {order.payment_method && (
                              <div className="text-theme-xs text-ink-muted">{paidThroughLabel(order.payment_method, order.payment_channel_label)}</div>
                            )}
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("payment") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <StatusText severity={paymentStatusSeverity[order.payment_status]}>{order.payment_status}</StatusText>
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("delivery") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <div className="flex flex-wrap items-center gap-1.5">
                              <StatusText severity={deliveryStatusSeverity[order.delivery_status]}>{order.delivery_status}</StatusText>
                              {/* ADR-108 decision 2 — at most one compensation Tag, priority-picked (see primaryCompensationTag()); was up to 4 stacked pills (ADR-102 decision 12 / ADR-024 addendum), decluttered here. Order Detail's RefundInformationCards still shows every fact in full. */}
                              {(() => {
                                const tag = primaryCompensationTag(order);
                                return tag && <Tag severity={tag.severity}>{tag.label}</Tag>;
                              })()}
                            </div>
                          </DataTableCell>
                        )}
                        {!hiddenColumns.has("date") && (
                          <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                            {new Date(order.created_at).toLocaleString()}
                          </DataTableCell>
                        )}
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          {/* ADR-104: label stays "View" — same button, same
                              action, same destination — only its emphasis
                              (filled vs outlined) follows the delivery
                              status, matching the artifact's own Failed-row
                              treatment. No new button, no relabel. */}
                          <Button
                            size="small"
                            variant={order.delivery_status === "failed" || order.delivery_status === "partially_delivered" ? undefined : "outlined"}
                            onClick={() => session && openOrder(order.id)}
                          >
                            View
                          </Button>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {page?.data.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">No orders found.</p>
          )}
        </div>
      </div>

      {page && page.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-sm text-ink-muted">
          <span>Page {page.current_page} of {page.last_page} ({page.total} total)</span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page.current_page <= 1} onClick={() => setPageNumber((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={page.current_page >= page.last_page} onClick={() => setPageNumber((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}
