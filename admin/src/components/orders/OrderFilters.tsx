"use client";

/**
 * The Orders list's search, status tabs, filters and column picker, with the
 * state behind them. Split out of `app/admin/orders/page.tsx` (ADR-157).
 */

import { useEffect, useMemo, useState } from "react";
import { useSearchParams } from "next/navigation";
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
import { useDebouncedValue } from "@/hooks/useDebouncedValue";
import type { SessionPayload } from "@/lib/auth";
import type { OrderPaymentFilter, OrderSourceFilter, OrderStatusFilter, OrderTypeFilter } from "@/lib/orders";
import { type Game, listGames } from "@/lib/games";
import { type ReportRegion, listReportRegions } from "@/lib/reports";
import { DATE_RANGE_PRESETS, type DateRangePreset, resolveDateRange } from "@/lib/date-range";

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
export type ToggleableColumnKey = (typeof TOGGLEABLE_COLUMNS)[number]["key"];
const COLUMNS_STORAGE_KEY = "pekangame-admin-orders-columns";

function loadHiddenColumns(): Set<ToggleableColumnKey> {
  try {
    const raw = localStorage.getItem(COLUMNS_STORAGE_KEY);
    return raw ? new Set(JSON.parse(raw)) : new Set();
  } catch {
    return new Set();
  }
}

export function useOrderFilters(session: SessionPayload | null) {
  const searchParams = useSearchParams();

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

  // ADR-108 decision 6 — the Game filter's own dropdown options, loaded
  // once (games rarely change mid-session; a fresh admin session just
  // reloads the page).
  useEffect(() => {
    if (!session) return;

    listGames().then(setGames).catch(() => {});
    listReportRegions().then(setRegions).catch(() => {});
  }, [session]);

  return {
    orderFilters,
    setPageNumber,
    status,
    setStatus,
    payment,
    setPayment,
    search,
    setSearch,
    debouncedSearch,
    source,
    setSource,
    orderType,
    setOrderType,
    gameId,
    setGameId,
    region,
    setRegion,
    regions,
    games,
    rangePreset,
    setRangePreset,
    customFrom,
    setCustomFrom,
    customTo,
    setCustomTo,
    hiddenColumns,
    toggleColumn,
  };
}

export default function OrderFilters({ filters }: { filters: ReturnType<typeof useOrderFilters> }) {
  const {
    status,
    setStatus,
    payment,
    setPayment,
    search,
    setSearch,
    debouncedSearch,
    source,
    setSource,
    orderType,
    setOrderType,
    gameId,
    setGameId,
    region,
    setRegion,
    regions,
    games,
    rangePreset,
    setRangePreset,
    customFrom,
    setCustomFrom,
    customTo,
    setCustomTo,
    hiddenColumns,
    toggleColumn,
  } = filters;
  const [columnsMenuOpen, setColumnsMenuOpen] = useState(false);
  const [columnsTriggerEl, setColumnsTriggerEl] = useState<HTMLElement | null>(null);

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <input
          type="text"
          aria-label="Search orders"
          placeholder="Search order #, email, phone, player ID or game…"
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
    </>
  );
}
