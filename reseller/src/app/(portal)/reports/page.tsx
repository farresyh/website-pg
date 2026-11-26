"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { getReport, type ReportResponse } from "@/lib/portal";
import { DATE_RANGE_PRESETS, type DateRangePreset, compareModeFor, resolveDateRange } from "@/lib/date-range";
import { formatDate, formatRm, humanize } from "@/lib/format";
import { CardHead, ErrorNote, Facts, PageHeader, Panel, Skeleton } from "@/components/composites";
import { OptionSelect } from "@/components/ui/option-select";
import { HorizontalBarList } from "@/components/reports/HorizontalBarList";
import { ChangeNote, ColumnBars, Kpi, SEGMENTS, outcomeGroups, segmentLabel } from "@/components/reports/ReportParts";

/** Custom ranges stay admin-only; the portal keeps the presets. */
const PRESETS = DATE_RANGE_PRESETS.filter((p) => p.value !== "custom");

function shortDate(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString("en-MY", { day: "numeric", month: "short", timeZone: "UTC" });
}

/**
 * ADR-149: how the affiliate's storefront sells and who buys from it. Every
 * figure comes from the backend's one Reports read; nothing is computed here.
 */
export default function ReportsPage() {
  const [preset, setPreset] = useState<DateRangePreset>("this_month");
  const [data, setData] = useState<ReportResponse | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;
    let cancelled = false;
    getReport(session.token, resolveDateRange(preset), compareModeFor(preset))
      .then((result) => {
        if (cancelled) return;
        setData(result);
        setError(null);
      })
      .catch((err: unknown) => !cancelled && setError(err instanceof ApiError ? err.message : "Could not load reports."));
    return () => {
      cancelled = true;
    };
  }, [preset]);

  function choose(value: string) {
    setData(null);
    setPreset(value as DateRangePreset);
  }

  const s = data?.summary;
  const changes = s?.compare?.changes;
  const previousLabel = s?.compare ? (preset === "last_month" ? "the month before" : preset === "this_month" ? "same days last month" : "the period before") : null;
  const showEarnings = s?.earnings !== null && s?.earnings !== undefined;

  return (
    <div>
      <PageHeader
        title="Reports"
        subtitle="How your storefront sells and who buys from it."
        action={<OptionSelect value={preset} options={PRESETS} onChange={choose} ariaLabel="Date range" className="min-w-44" />}
      />
      {error && <ErrorNote message={error} />}

      {!data ? (
        <div className="grid gap-4">
          <Skeleton className="h-28" />
          <Skeleton className="h-64" />
          <Skeleton className="h-64" />
        </div>
      ) : (
        <div className="grid gap-4">
          <section aria-label="Summary" className={`grid gap-4 sm:grid-cols-2 ${showEarnings ? "xl:grid-cols-5" : "xl:grid-cols-4"}`}>
            <Kpi label="Sales" value={formatRm(s!.sales)}>
              <ChangeNote change={changes?.sales} previousLabel={previousLabel} />
            </Kpi>
            <Kpi label="Orders" value={String(s!.orders)}>
              <ChangeNote change={changes?.orders} previousLabel={previousLabel} />
            </Kpi>
            <Kpi label="Average order" value={formatRm(s!.avg_order_value)}>
              <ChangeNote change={changes?.avg_order_value} previousLabel={previousLabel} />
            </Kpi>
            {showEarnings && (
              <Kpi label="Your earnings" value={formatRm(s!.earnings!)}>
                <ChangeNote change={changes?.earnings} previousLabel={previousLabel} />
              </Kpi>
            )}
            <Kpi label="Customers" value={String(s!.customers)}>
              <ChangeNote change={changes?.customers} previousLabel={previousLabel} />
              <p className="mt-1 text-xs text-ink-subtle">{s!.repeat_customer_pct}% have bought more than once</p>
            </Kpi>
          </section>
          <p className="-mt-2 text-xs text-ink-subtle">
            Sales are what customers paid, payment fee included, by the day they paid.
            {showEarnings && " Earnings count when an order is delivered, so an order paid late on the last day of a month can earn in the next."}
          </p>

          <div className="grid gap-4 xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
            <Panel>
              <CardHead title="Daily sales" description="One bar per day." />
              <div className="px-5 pb-5">
                <ColumnBars ariaLabel="Daily sales" format={formatRm} items={data.trend.map((d) => ({ key: d.date, label: shortDate(d.date), value: d.sales }))} />
                <Facts
                  columns={2}
                  items={[
                    { label: "Best day", value: data.highlights.best_day ? formatRm(data.highlights.best_day.sales) : "—", sub: data.highlights.best_day ? `${shortDate(data.highlights.best_day.date)} · ${data.highlights.best_day.orders} orders` : undefined },
                    {
                      label: "Biggest order",
                      value: data.highlights.biggest_order ? formatRm(data.highlights.biggest_order.amount) : "—",
                      sub: data.highlights.biggest_order ? [data.highlights.biggest_order.game_name, data.highlights.biggest_order.package_name].filter(Boolean).join(" · ") : undefined,
                    },
                  ]}
                />
              </div>
            </Panel>
            <Panel>
              <CardHead title="Busy hours" description="Orders by hour of the day, Malaysia time." />
              <div className="px-5 pb-5">
                <ColumnBars ariaLabel="Orders by hour" format={(v) => `${v} orders`} items={data.busy_hours.map((h) => ({ key: String(h.hour), label: `${String(h.hour).padStart(2, "0")}:00`, value: h.orders }))} />
              </div>
            </Panel>
          </div>

          <div className="grid gap-4 xl:grid-cols-2">
            <Panel>
              <CardHead title="Best-selling games" description="Top 10 by sales." />
              <div className="px-5 pb-5">
                <HorizontalBarList
                  ranked
                  formatValue={formatRm}
                  items={data.games.map((g) => ({ label: g.game_name, value: g.sales, sublabel: `${g.pct_of_sales}% of sales`, meta: [`${g.orders} orders`, g.earnings !== null ? `earned ${formatRm(g.earnings)}` : null].filter(Boolean).join(" · ") }))}
                />
              </div>
            </Panel>
            <Panel>
              <CardHead title="Best-selling products" description="Top 10 by sales." />
              <div className="px-5 pb-5">
                <HorizontalBarList
                  ranked
                  formatValue={formatRm}
                  items={data.products.map((p) => ({ key: `${p.game_name}:${p.product_name}`, label: p.product_name, value: p.sales, sublabel: p.game_name, meta: [`${p.orders} orders`, p.earnings !== null ? `earned ${formatRm(p.earnings)}` : null].filter(Boolean).join(" · ") }))}
                />
              </div>
            </Panel>
          </div>

          <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
            <Panel>
              <CardHead title="Your customers" description="Counted on orders at your store only." />
              <div className="px-5 pb-5">
                <Facts
                  columns={2}
                  items={[
                    { label: "New in this range", value: data.customers.new_customers, sub: "First order with you" },
                    { label: "Returning", value: data.customers.returning_customers, sub: "Had ordered before" },
                  ]}
                />
                <div className="mt-5">
                  <HorizontalBarList formatValue={(v) => `${v}`} items={SEGMENTS.map((seg) => ({ label: seg.label, value: data.customers.segments[seg.key], sublabel: seg.rule }))} />
                </div>
              </div>
            </Panel>
            <Panel>
              <CardHead title="Top customers" description="Top 10 by spend in this range. Open one to see their orders." />
              <ul className="divide-y divide-border">
                {data.customers.top.length === 0 && <li className="px-5 py-8 text-center text-sm text-ink-muted">No customers in this range yet.</li>}
                {data.customers.top.map((c) => (
                  <li key={c.customer_email}>
                    <Link href={`/orders?search=${encodeURIComponent(c.customer_email)}`} className="flex items-center justify-between gap-3 px-5 py-3 hover:bg-subtle focus-visible:outline-2 focus-visible:outline-focus-ring">
                      <span className="min-w-0">
                        <span className="block truncate text-sm font-medium text-ink">{c.customer_email}</span>
                        <span className="block truncate text-xs text-ink-subtle">
                          {[c.customer_name, segmentLabel(c.segment), `last order ${formatDate(c.last_order_at)}`].filter(Boolean).join(" · ")}
                        </span>
                      </span>
                      <span className="shrink-0 text-right">
                        <span className="block text-sm font-semibold tabular-nums text-ink">{formatRm(c.total_spent)}</span>
                        <span className="block text-xs text-ink-subtle">{c.orders_count} orders</span>
                      </span>
                    </Link>
                  </li>
                ))}
              </ul>
            </Panel>
          </div>

          <div className="grid gap-4 xl:grid-cols-2">
            <Panel>
              <CardHead title="How customers pay" />
              <div className="px-5 pb-5">
                <HorizontalBarList formatValue={formatRm} items={data.payment_methods.map((m) => ({ label: humanize(m.payment_method), value: m.sales, sublabel: `${m.pct_of_sales}% of sales`, meta: `${m.orders} orders` }))} />
              </div>
            </Panel>
            <Panel>
              <CardHead title="Order outcome" description="Paid orders in this range, by delivery." />
              <div className="px-5 pb-5">
                <p className="text-2xl font-[650] tabular-nums text-ink">{data.outcome.success_rate_pct}%</p>
                <p className="text-xs text-ink-subtle">delivered, of {data.outcome.total} paid orders</p>
                <Facts items={outcomeGroups(data.outcome.by_status).map((g) => ({ label: g.label, value: g.count }))} />
              </div>
            </Panel>
          </div>
        </div>
      )}
    </div>
  );
}
