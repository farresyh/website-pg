/**
 * ADR-086 filter-unification follow-up (2026-09-11) — the Reports
 * page's single date-range filter, replacing the old separate
 * Year/Month picker. Every preset resolves to a KL calendar-date
 * {from, to} pair ('YYYY-MM-DD', both inclusive) sent as-is to every
 * `/api/reports/*` endpoint, the trend chart included — see
 * ReportService::dateRangeFromDates()'s own doc comment on the backend
 * side for how it's turned into a UTC instant range.
 */
export type DateRangePreset = "all" | "today" | "this_month" | "last_month" | "7d" | "14d" | "30d" | "90d" | "custom";

export const DATE_RANGE_PRESETS: { value: DateRangePreset; label: string }[] = [
  { value: "all", label: "All time" },
  { value: "today", label: "Today" },
  { value: "this_month", label: "This month" },
  { value: "last_month", label: "Last month" },
  { value: "7d", label: "Last 7 days" },
  { value: "14d", label: "Last 14 days" },
  { value: "30d", label: "Last 30 days" },
  { value: "90d", label: "Last 90 days" },
  { value: "custom", label: "Custom range" },
];

/** The business's own timezone — matches the backend's `MalaysiaTime::TIMEZONE`. */
export const KL_TIMEZONE = "Asia/Kuala_Lumpur";

/**
 * `<input type="datetime-local">` <-> UTC ISO, the input always read as
 * Malaysia time (fixed UTC+8, no DST) whatever the browser's timezone.
 */
export function klInputToIso(value: string): string | null {
  return value ? new Date(`${value}:00+08:00`).toISOString() : null;
}
export function isoToKlInput(iso: string | null): string {
  return iso ? new Date(Date.parse(iso) + 8 * 3_600_000).toISOString().slice(0, 16) : "";
}

/**
 * Today's calendar date in KL_TIMEZONE ('YYYY-MM-DD'). Uses `Intl` (the
 * `en-CA` locale formats as YYYY-MM-DD) rather than a date library.
 */
export function todayInKL(): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone: KL_TIMEZONE }).format(new Date());
}

/**
 * Pure calendar-date arithmetic on a 'YYYY-MM-DD' string — deliberately
 * never round-trips through a real timezone (parsed/formatted as UTC
 * throughout) so DST/offset never enters into it; the string IS the KL
 * calendar date already, from `todayInKL()`.
 */
function addDaysToDateString(date: string, days: number): string {
  const d = new Date(`${date}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/** The same day `months` later, clamped to that month's last day (31 Jan + 1 → 28/29 Feb). Same UTC-only arithmetic as above. */
export function addMonthsToDateString(date: string, months: number): string {
  const [y, m, d] = date.split("-").map(Number);
  const lastDay = new Date(Date.UTC(y, m - 1 + months + 1, 0)).getUTCDate();
  return new Date(Date.UTC(y, m - 1 + months, Math.min(d, lastDay))).toISOString().slice(0, 10);
}

/**
 * Resolves a preset (+ custom `from`/`to` when preset is "custom") into
 * the {from, to} pair every Reports fetch sends. Both undefined means
 * "All time" — `ReportController::trendRangeFromRequest()` is the one
 * place that substitutes a bounded fallback for the trend chart alone;
 * every other endpoint stays genuinely unbounded.
 */
export function resolveDateRange(preset: DateRangePreset, customFrom?: string, customTo?: string): { from?: string; to?: string } {
  const today = todayInKL();

  switch (preset) {
    case "all":
      return {};
    case "today":
      return { from: today, to: today };
    case "this_month":
      return { from: `${today.slice(0, 7)}-01`, to: today };
    case "last_month": {
      // ADR-149: the whole calendar month before this one.
      const lastDay = addDaysToDateString(`${today.slice(0, 7)}-01`, -1);
      return { from: `${lastDay.slice(0, 7)}-01`, to: lastDay };
    }
    case "7d":
      return { from: addDaysToDateString(today, -6), to: today };
    case "14d":
      return { from: addDaysToDateString(today, -13), to: today };
    case "30d":
      return { from: addDaysToDateString(today, -29), to: today };
    case "90d":
      return { from: addDaysToDateString(today, -89), to: today };
    case "custom":
      return { from: customFrom || undefined, to: customTo || undefined };
  }
}

/**
 * ADR-104 R12 — which previous period a preset compares with. "This
 * month" is month-to-date vs the same days of last month; "Last month"
 * uses the same rule, which gives the whole month before it (ADR-149);
 * every other bounded range vs the same-length range just before it. "All time"
 * has no previous period (null), so Compare is disabled for it.
 */
export function compareModeFor(preset: DateRangePreset): "previous" | "month_to_date" | null {
  if (preset === "all") return null;
  return preset === "this_month" || preset === "last_month" ? "month_to_date" : "previous";
}
