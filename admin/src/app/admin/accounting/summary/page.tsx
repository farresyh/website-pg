"use client";

/**
 * ADR-083 decision 8, fills ADR-110 PR-B — the Monthly Accounting Summary,
 * one period at a time: the journal lines Farres copies into the external
 * accounting SaaS (Bukku). Since the 2026-10-10 addendum it also carries
 * the month's operating profit and the month close (decisions 9–14); since
 * the 2026-12-07 addendum its lines are drawn in the backend's sections.
 */

import { useEffect, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { KpiCard, Pending } from "@/components/reports/ReportKit";
import { type MonthClose, getMonthClose } from "@/lib/accounting-summary";
import { waitingText } from "@/lib/accounting-task";
import { MonthClosePanel } from "@/components/accounting/MonthClosePanel";
import { MonthPicker, useMonthParam } from "@/components/accounting/MonthPicker";
import { SummarySections } from "@/components/accounting/SummarySections";
import { rmAccounting } from "@/components/accounting/summaryLines";

export default function MonthlyAccountingSummaryPage() {
  const router = useRouter();
  const session = useClientSession();
  const [{ year, month }, setPeriod] = useMonthParam();
  const [data, setData] = useState<MonthClose | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [waiting, setWaiting] = useState<string | null>(null);
  const reading = useRef<AbortController | null>(null);
  const shown = useRef({ year, month });

  function load(y: number, m: number) {
    // One request: the close preview carries the journal lines (ADR-083 2026-11-25 Monthly Summary speed addendum).
    // A later read replaces an earlier one still waiting (another month, or a proof just added).
    reading.current?.abort();
    const { signal } = (reading.current = new AbortController());
    return getMonthClose(y, m, { signal, onWait: (task) => setWaiting(waitingText(task)) })
      .then((c) => {
        setError(null);
        setData(c);
      })
      .catch((err: unknown) => {
        if (!signal.aborted) setError(err instanceof ApiError ? err.message : "Could not load the summary.");
      })
      .finally(() => {
        if (!signal.aborted) setWaiting(null);
      });
  }

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    shown.current = { year, month };
    load(year, month);
    return () => reading.current?.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [year, month]);

  if (!session) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  const lines = data?.lines;
  const margin = lines && data.revenue_sen > 0 ? `${((lines.operating_profit_sen / data.revenue_sen) * 100).toFixed(1)}% of revenue` : undefined;

  return (
    <div>
      <div className="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
          <Link href={`/admin/accounting?year=${year}&month=${month}`} className="text-theme-sm font-medium text-cyan-ink hover:underline">
            ← Accounting
          </Link>
          <h1 className="mt-1 text-page-title font-semibold tracking-tight text-ink">Monthly Summary</h1>
          <p className="mt-1 text-theme-sm text-ink-muted">
            {data ? `${data.label} · ${data.close ? "Closed" : "Not closed yet"}. ` : ""}Profit and loss, the lines for Bukku, then the month close.
          </p>
        </div>
        <MonthPicker year={year} month={month} onChange={setPeriod} />
      </div>

      {waiting && (
        <p role="status" className="mb-5 rounded-lg bg-info-surface px-4 py-3 text-theme-sm text-info-ink">
          {waiting} You can leave this page and come back.{data ? " Until then this page shows the earlier figures." : ""}
        </p>
      )}

      {data === null || lines === undefined ? (
        waiting && !error ? null : <Pending error={error} />
      ) : (
        <div className="space-y-5">
          {error && <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}
          {data.warnings.map((w) => (
            <p key={w} className="rounded-lg bg-warning-surface px-4 py-3 text-theme-sm text-warning-ink">
              {w}
            </p>
          ))}

          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <KpiCard lead label="Revenue" value={rmAccounting(data.revenue_sen)} sub={`Orders ${rmAccounting(lines.sales_revenue_sen)} · Membership ${rmAccounting(lines.membership_revenue_sen)}`} />
            <KpiCard lead label="Operating profit" value={rmAccounting(lines.operating_profit_sen)} sub={margin ? `${margin} · what the close shares out` : "What the close shares out"} />
            <KpiCard
              label="After envelope spending"
              value={rmAccounting(data.net_sen)}
              sub={`Operating profit less ${rmAccounting(data.expenses_after_profit_sen)} of envelope expenses, marketing vouchers, KOL and PekanClip fees. The accountant's profit before tax, before any change in the gap.`}
            />
          </div>

          <SummarySections data={data} />

          <MonthClosePanel key={data.period} year={year} month={month} data={data} onChanged={async () => {
              // A close can end after the page moved to another month.
              if (shown.current.year === year && shown.current.month === month) await load(year, month);
            }} />
        </div>
      )}
    </div>
  );
}
