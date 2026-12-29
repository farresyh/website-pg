"use client";

/**
 * ADR-083 2026-12-07 addendum — the Accounting Overview, the section's
 * landing page, written for a director who isn't an accountant: how the
 * month did, the last six months, what needs attention, where the money is
 * and the envelopes. Read-only. Every figure is the backend's; the page
 * only draws them (decision 10).
 */

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { KpiCard, Pending, ReportCard } from "@/components/reports/ReportKit";
import { TrendChart } from "@/components/reports/TrendChart";
import { formatRmTick, formatRmValue } from "@/components/reports/format";
import type { PercentChange } from "@/lib/reports";
import { type AccountingOverview, getAccountingOverview } from "@/lib/accounting-summary";
import { waitingText } from "@/lib/accounting-task";
import { MonthPicker, useMonthParam } from "@/components/accounting/MonthPicker";
import { rmAccounting } from "@/components/accounting/summaryLines";
import { AttentionList, attentionItems } from "@/components/accounting/OverviewAttention";
import { MoneyPosition } from "@/components/accounting/MoneyPosition";

/** Decision 6: only between two closed months; a display ratio, not money. */
function changeOf(current: number | null, previous: number | null | undefined): PercentChange | undefined {
  if (current === null || previous === null || previous === undefined) return undefined;
  if (previous === 0) return { pct: null, direction: current === 0 ? "flat" : "new" };
  const pct = ((current - previous) / Math.abs(previous)) * 100;
  return { pct: Math.abs(pct), direction: Math.abs(pct) < 0.05 ? "flat" : pct > 0 ? "up" : "down" };
}

const PAGES = [
  { href: "/admin/accounting/summary", title: "Monthly Summary", text: "Profit and loss, the lines for Bukku, and the month close." },
  { href: "/admin/accounting/envelopes", title: "Envelope Ledger", text: "What the money is set aside for, and what is owed to directors." },
  { href: "/admin/accounting/suppliers", title: "Supplier Funding", text: "Deposits sent to suppliers and their balances." },
  { href: "/admin/accounting/settlements", title: "Payment Settlements", text: "CHIP and HitPay payouts matched to orders." },
  { href: "/admin/accounting/transactions", title: "Transaction Register", text: "Sales, supplier, wallet and payout money, for the accountant." },
  { href: "/admin/accounting/chart-of-accounts", title: "Chart of accounts", text: "The accountant's codes and names, and the financial year end." },
];

export default function AccountingOverviewPage() {
  const router = useRouter();
  const session = useClientSession();
  const [{ year, month }, setPeriod] = useMonthParam();
  const [data, setData] = useState<AccountingOverview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [waiting, setWaiting] = useState<string | null>(null);

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    const reading = new AbortController();
    getAccountingOverview(year, month, { signal: reading.signal, onWait: (task) => setWaiting(waitingText(task)) })
      .then(
        (d) => {
          setData(d);
          setError(null);
        },
        (err: unknown) => {
          if (!reading.signal.aborted) setError(err instanceof ApiError ? err.message : "Could not load the overview.");
        },
      )
      .finally(() => {
        if (!reading.signal.aborted) setWaiting(null);
      });
    return () => reading.abort();
  }, [year, month, router]);

  if (!session) {
    return <p className="text-sm text-ink-muted">Loading…</p>;
  }

  const summaryHref = `/admin/accounting/summary?year=${year}&month=${month}`;
  const scope = data && !data.is_closed && data.days_elapsed !== null ? `So far · day ${data.days_elapsed} of ${data.days_in_month}` : data && !data.is_closed ? "Not closed yet" : undefined;
  const margin = data && data.revenue_sen && data.operating_profit_sen !== null ? `${((data.operating_profit_sen / data.revenue_sen) * 100).toFixed(1)}% of revenue` : undefined;
  const previousLabel = data?.previous?.label;

  return (
    <div>
      <div className="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-page-title font-semibold tracking-tight text-ink">Accounting</h1>
          <p className="mt-1 text-theme-sm text-ink-muted">How the company did this month, where the money is, and what still needs doing.</p>
        </div>
        <MonthPicker year={year} month={month} onChange={setPeriod} />
      </div>

      {waiting && (
        <p role="status" className="mb-5 rounded-lg bg-info-surface px-4 py-3 text-theme-sm text-info-ink">
          {waiting}{data ? " Until then this page shows the earlier figures." : ""}
        </p>
      )}

      {data === null ? (
        waiting && !error ? null : <Pending error={error} />
      ) : (
        <div className="space-y-5">
          {error && <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}

          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <KpiCard lead label="Revenue" value={rmAccounting(data.revenue_sen ?? 0)} sub={scope ?? "Orders delivered + membership"} change={changeOf(data.revenue_sen, data.previous?.revenue_sen)} previousLabel={previousLabel} />
            <KpiCard lead label="Operating profit" value={rmAccounting(data.operating_profit_sen ?? 0)} sub={`${margin ? `${margin} · what` : "What"} the close shares out. After envelope spending: ${rmAccounting(data.net_sen)}`} change={changeOf(data.operating_profit_sen, data.previous?.operating_profit_sen)} previousLabel={previousLabel} />
            <KpiCard
              label="Money the company holds"
              value={data.position ? rmAccounting(data.position.holds_sen) : "—"}
              sub={data.position ? `Bank, supplier deposits, payouts on the way · as of ${data.position.label}` : "Shown once a month is closed"}
            />
            <KpiCard
              label="Do the records agree?"
              value={data.position ? (Math.abs(data.position.gap_sen) <= 100 ? "Yes" : rmAccounting(data.position.gap_sen)) : "—"}
              sub={data.position ? `${Math.abs(data.position.gap_sen) <= 100 ? "" : "Gap: "}holds minus owes, as of ${data.position.label}. Near zero means they agree.` : "Shown once a month is closed"}
            />
          </div>

          <div className="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
            <ReportCard title="Revenue and operating profit" subtitle="Six months. A closed month shows what its close shared out; a month not closed shows no bar, except the one on screen.">
              <TrendChart
                bucket="month"
                dates={data.trend.map((t) => `${t.period}-01`)}
                emptyText="No closed month in these six months yet."
                panels={[
                  { title: "Revenue (RM)", kind: "bar", series: [{ label: "Revenue", values: data.trend.map((t) => (t.revenue_sen === null ? null : t.revenue_sen / 100)), color: "chart-1" }], formatValue: formatRmValue, formatTick: formatRmTick, height: 150 },
                  { title: "Operating profit (RM)", kind: "bar", series: [{ label: "Operating profit", values: data.trend.map((t) => (t.operating_profit_sen === null ? null : t.operating_profit_sen / 100)), color: "chart-2" }], formatValue: formatRmValue, formatTick: formatRmTick, height: 150 },
                ]}
              />
            </ReportCard>

            <ReportCard title="Needs attention" subtitle={data.label}>
              <AttentionList items={attentionItems(data, summaryHref)} />
            </ReportCard>
          </div>

          <div className="grid grid-cols-1 gap-5 xl:grid-cols-2">
            <ReportCard
              title="Where the money is"
              subtitle={data.position ? `As of the close of ${data.position.label}. Bank balances exist only once a month is closed.` : undefined}
              actions={data.position && <Link href={`/admin/accounting/summary?year=${data.position.period.slice(0, 4)}&month=${Number(data.position.period.slice(5))}`} className="text-theme-xs font-medium text-cyan-ink hover:underline">That month&apos;s close →</Link>}
            >
              {data.position ? <MoneyPosition position={data.position} /> : <p className="text-sm text-ink-muted">No month has been closed yet.</p>}
            </ReportCard>

            <ReportCard
              title="Envelopes"
              subtitle={`Balances today; change during ${data.label}.`}
              actions={<Link href="/admin/accounting/envelopes" className="text-theme-xs font-medium text-cyan-ink hover:underline">Envelope Ledger →</Link>}
            >
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {data.envelopes.map((e) => (
                  <div key={e.id} className="rounded-lg bg-subtle px-4 py-3">
                    <p className="text-theme-xs text-ink-muted">{e.name}</p>
                    <p className={`mt-1 text-lg font-semibold tabular-nums ${e.balance_sen < 0 ? "text-danger-ink" : "text-ink"}`}>{rmAccounting(e.balance_sen)}</p>
                    <p className={`text-theme-xs tabular-nums ${e.month_change_sen > 0 ? "text-success-ink" : e.month_change_sen < 0 ? "text-danger-ink" : "text-ink-muted"}`}>
                      {e.month_change_sen === 0 ? "No change" : `${e.month_change_sen > 0 ? "+" : "−"}${rmAccounting(Math.abs(e.month_change_sen))} in ${data.label}`}
                    </p>
                  </div>
                ))}
              </div>
              <p className="mt-4 text-theme-sm text-ink-muted">
                Owed to directors:{" "}
                {data.loan_balances.map((b, i) => (
                  <span key={b.counterparty}>
                    {i > 0 && " · "}
                    {b.label} <span className="font-medium tabular-nums text-ink">{rmAccounting(b.balance_sen)}</span>
                  </span>
                ))}
              </p>
            </ReportCard>
          </div>

          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
            {PAGES.map((p) => (
              <Link
                key={p.href}
                href={p.href === "/admin/accounting/summary" ? summaryHref : p.href}
                className="rounded-lg border border-border bg-surface p-4 shadow-xs transition-shadow hover:border-border-strong hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring"
              >
                <p className="text-theme-sm font-semibold text-ink">{p.title}</p>
                <p className="mt-1 text-theme-xs text-ink-muted">{p.text}</p>
              </Link>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
