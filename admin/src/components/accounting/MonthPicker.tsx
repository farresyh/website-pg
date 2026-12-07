"use client";

/**
 * One month at a time, for the Accounting Overview and the Monthly Summary.
 * The month lives in the URL (?year=&month=) so the Overview's links open
 * the Summary on the same month.
 */

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { OptionSelect } from "@/components/ui/option-select";

/** ADR-083 2026-10-10 addendum, decision 9: closes (and so these pages' useful months) start September 2026. */
const FIRST_YEAR = 2026;

const MONTH_OPTIONS = Array.from({ length: 12 }, (_, i) => ({
  label: new Date(2000, i, 1).toLocaleString("en-US", { month: "long" }),
  value: String(i + 1),
}));

/** The month in the URL, else this month. Read once, on the client (the pages render only after the session loads). */
export function useMonthParam(): [{ year: number; month: number }, (year: number, month: number) => void] {
  const [value, setValue] = useState(() => {
    const now = new Date();
    const fallback = { year: now.getFullYear(), month: now.getMonth() + 1 };
    if (typeof window === "undefined") return fallback;
    const params = new URLSearchParams(window.location.search);
    const year = Number(params.get("year"));
    const month = Number(params.get("month"));
    return year >= FIRST_YEAR && month >= 1 && month <= 12 ? { year, month } : fallback;
  });

  function set(year: number, month: number) {
    setValue({ year, month });
    const url = new URL(window.location.href);
    url.searchParams.set("year", String(year));
    url.searchParams.set("month", String(month));
    window.history.replaceState(null, "", url);
  }

  return [value, set];
}

export function MonthPicker({ year, month, onChange }: { year: number; month: number; onChange: (year: number, month: number) => void }) {
  const now = new Date();
  const thisYear = now.getFullYear();
  const yearOptions = Array.from({ length: Math.max(thisYear, year) - FIRST_YEAR + 1 }, (_, i) => ({ label: String(FIRST_YEAR + i), value: String(FIRST_YEAR + i) }));
  const atFirst = year === FIRST_YEAR && month === 1;
  const atCurrent = year === thisYear && month === now.getMonth() + 1;

  function step(by: number) {
    const d = new Date(year, month - 1 + by, 1);
    onChange(d.getFullYear(), d.getMonth() + 1);
  }

  return (
    <div className="flex items-center gap-2" role="group" aria-label="Month">
      <Button variant="outlined" iconOnly onClick={() => step(-1)} disabled={atFirst} aria-label="Previous month" className="size-10 shrink-0">
        <svg width="14" height="14" viewBox="0 0 12 12" fill="none" aria-hidden="true">
          <path d="M7.5 2.5L4 6L7.5 9.5" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      </Button>
      <OptionSelect id="period_month" ariaLabel="Month" value={String(month)} options={MONTH_OPTIONS} onChange={(v) => onChange(year, Number(v))} className="min-w-[9rem]" />
      <OptionSelect id="period_year" ariaLabel="Year" value={String(year)} options={yearOptions} onChange={(v) => onChange(Number(v), month)} className="min-w-[6rem]" />
      <Button variant="outlined" iconOnly onClick={() => step(1)} disabled={atCurrent} aria-label="Next month" className="size-10 shrink-0">
        <svg width="14" height="14" viewBox="0 0 12 12" fill="none" aria-hidden="true">
          <path d="M4.5 2.5L8 6L4.5 9.5" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      </Button>
    </div>
  );
}
