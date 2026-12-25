import type { DeliveryStatus } from "@/lib/portal";
import type { CustomerSegmentKey, KpiChange } from "@/lib/portal-reports";

/**
 * ADR-149: the Reports page's small pieces. Bars are plain CSS (decision 9);
 * the ranked lists use the admin's shared HorizontalBarList.
 */

/** Segment rules, from CustomerAnalyticsService (ADR-049), shown under each row. */
export const SEGMENTS: { key: CustomerSegmentKey; label: string; rule: string }[] = [
  { key: "vip", label: "VIP", rule: "Spent RM5,000 or more with you" },
  { key: "frequent", label: "Frequent", rule: "20 or more orders with you" },
  { key: "dormant", label: "Dormant", rule: "No order for over 60 days" },
  { key: "new", label: "New", rule: "First order in the last 30 days" },
  { key: "one_time", label: "One-time", rule: "One order, more than 30 days ago" },
  { key: "none", label: "Regular", rule: "2 to 19 orders, active in the last 60 days" },
];

export function segmentLabel(key: CustomerSegmentKey | null): string {
  return SEGMENTS.find((s) => s.key === (key ?? "none"))?.label ?? "Regular";
}

/** Delivery outcomes folded to what an affiliate acts on. */
export function outcomeGroups(byStatus: Record<DeliveryStatus, number>): { label: string; count: number }[] {
  const n = (s: DeliveryStatus) => byStatus[s] ?? 0;
  return [
    { label: "Delivered", count: n("delivered") },
    { label: "In progress", count: n("not_started") + n("processing") + n("pending") + n("needs_review") },
    { label: "Partly delivered", count: n("partially_delivered") },
    { label: "Failed", count: n("failed") },
  ];
}

export function ChangeNote({ change, previousLabel }: { change: KpiChange | undefined; previousLabel: string | null }) {
  if (!change || !previousLabel) return null;
  if (change.direction === "new") return <p className="mt-1 text-xs text-ink-subtle">New vs {previousLabel}</p>;
  if (change.direction === "flat" || change.pct === null) return <p className="mt-1 text-xs text-ink-subtle">Same as {previousLabel}</p>;
  const up = change.direction === "up";
  return (
    <p className="mt-1 text-xs text-ink-subtle">
      <span className={`font-semibold ${up ? "text-success-ink" : "text-danger-ink"}`}>
        {up ? "▲" : "▼"} {change.pct}%
      </span>{" "}
      vs {previousLabel}
    </p>
  );
}

export function Kpi({ label, value, children }: { label: string; value: string; children?: React.ReactNode }) {
  return (
    <div className="rounded-lg border border-border bg-surface px-5 py-4 shadow-xs">
      <p className="text-[13px] font-medium text-ink-muted">{label}</p>
      <p className="mt-1.5 text-2xl font-[650] leading-8 tracking-[-0.02em] text-ink tabular-nums">{value}</p>
      {children}
    </div>
  );
}

/**
 * Vertical bars, one per bucket, with a label on hover/focus and a visible
 * first/last axis label. ponytail: one bar per day; for All time past ~120
 * days the bars thin out, bucket by week then.
 */
export function ColumnBars({ items, format, ariaLabel }: { items: { key: string; label: string; value: number }[]; format: (v: number) => string; ariaLabel: string }) {
  const max = Math.max(1, ...items.map((i) => i.value));
  if (items.length === 0) return <p className="py-8 text-center text-sm text-ink-muted">No data in this range yet.</p>;
  return (
    <div>
      <ul className="flex h-36 items-end gap-[2px]" aria-label={ariaLabel}>
        {items.map((item) => (
          <li key={item.key} className="flex h-full min-w-0 flex-1 items-end" title={`${item.label}: ${format(item.value)}`}>
            <span className="sr-only">{`${item.label}: ${format(item.value)}`}</span>
            <div className={`w-full rounded-t-sm ${item.value > 0 ? "bg-chart-1" : "bg-subtle"}`} style={{ height: `${item.value > 0 ? Math.max(3, (item.value / max) * 100) : 2}%` }} />
          </li>
        ))}
      </ul>
      <div className="mt-2 flex justify-between text-xs text-ink-subtle">
        <span>{items[0].label}</span>
        <span>{items[items.length - 1].label}</span>
      </div>
    </div>
  );
}
