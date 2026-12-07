import type { AccountingOverview } from "@/lib/accounting-summary";
import { rmAccounting } from "./summaryLines";

type Position = NonNullable<AccountingOverview["position"]>;
type Row = Position["holds"][number];

const HOLD_SHADES = ["bg-chart-1", "bg-chart-1/60", "bg-chart-1/30"];
const OWE_SHADES = ["bg-chart-2", "bg-chart-2/60", "bg-chart-2/30"];

/**
 * ADR-083 2026-12-07 addendum, decision 7: the latest close's stored
 * equation as two bars on one scale, what the company holds over what it
 * owes or has set aside. The two biggest parts get their own shade; the
 * rest share the third. Every amount is listed below its bar, so nothing
 * rests on colour alone.
 */
export function MoneyPosition({ position }: { position: Position }) {
  const scale = Math.max(position.holds_sen, position.owes_sen, 1);
  const gapOk = Math.abs(position.gap_sen) <= 100;

  return (
    <div className="space-y-5">
      <Bar title="Holds" total={position.holds_sen} rows={position.holds} shades={HOLD_SHADES} scale={scale} />
      <Bar title="Owes or has set aside" total={position.owes_sen} rows={position.owes} shades={OWE_SHADES} scale={scale} />
      <div className={`flex flex-wrap justify-between gap-2 rounded-lg px-3 py-2 text-theme-sm font-medium ${gapOk ? "bg-success-surface text-success-ink" : "bg-warning-surface text-warning-ink"}`}>
        <span>Gap (holds − owes){gapOk ? ": the records agree" : ""}</span>
        <span className="tabular-nums">{rmAccounting(position.gap_sen)}</span>
      </div>
      {position.gap_note && <p className="text-theme-xs text-ink-muted">Note at the close: {position.gap_note}</p>}
    </div>
  );
}

function Bar({ title, total, rows, shades, scale }: { title: string; total: number; rows: Row[]; shades: string[]; scale: number }) {
  const positive = rows.filter((r) => r.amount_sen > 0).sort((a, b) => b.amount_sen - a.amount_sen);
  const segments = [...positive.slice(0, 2), ...(positive.length > 2 ? [{ key: "rest", label: "", amount_sen: positive.slice(2).reduce((s, r) => s + r.amount_sen, 0) }] : [])];
  const shadeOf = (key: string) => shades[Math.min(2, positive.findIndex((r) => r.key === key))] ?? shades[2];

  return (
    <div>
      <p className="mb-1.5 flex justify-between gap-3 text-theme-sm text-ink-muted">
        <span>{title}</span>
        <span className="font-semibold tabular-nums text-ink">{rmAccounting(total)}</span>
      </p>
      <div className="flex h-6 overflow-hidden rounded-md bg-subtle" style={{ width: `${Math.max(4, (Math.max(total, 0) / scale) * 100)}%` }} aria-hidden="true">
        {segments.map((s, i) => (
          <div key={s.key} className={shades[i]} style={{ width: `${(s.amount_sen / Math.max(total, 1)) * 100}%` }} />
        ))}
      </div>
      <ul className="mt-2 space-y-1 text-theme-xs">
        {rows.filter((r) => r.amount_sen !== 0).map((r) => (
          <li key={r.key} className="flex items-center justify-between gap-3 text-ink-muted">
            <span className="flex min-w-0 items-center gap-1.5">
              <span className={`inline-block size-2 shrink-0 rounded-[2px] ${r.amount_sen > 0 ? shadeOf(r.key) : "bg-border-strong"}`} aria-hidden="true" />
              <span className="truncate" title={r.label}>{r.label}</span>
            </span>
            <span className="whitespace-nowrap tabular-nums text-ink">{rmAccounting(r.amount_sen)}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}
