import { Tag } from "@/components/ui/tag";
import { formatRm } from "@/lib/money";
import type { ResellerRow, ResellerTopups, TopupSummary } from "@/lib/resellers";
import { daysLeftLabel, isRunningLow, lastTopupLabel } from "@/lib/reseller-topups";

/** ADR-073 2026-12-28 addendum: the top-up figures on /admin/resellers. The backend counts; this only words them. */
export function ResellerTopupCards({ summary, resellers }: { summary: TopupSummary; resellers: ResellerRow[] }) {
  const low = resellers.filter(isRunningLow);
  const days = summary.window_days;
  const cards = [
    { label: `Top-ups, last ${days} days`, value: formatRm(summary.total_sen), note: "Paid top-ups and manual credits. Internal accounts not counted" },
    { label: "Number of top-ups", value: String(summary.count), note: `From ${summary.resellers} ${summary.resellers === 1 ? "reseller" : "resellers"}` },
    { label: "Largest share", value: summary.largest ? `${summary.largest.share_percent}%` : "—", note: summary.largest?.name ?? "No top-ups yet" },
    { label: "Running low", value: String(low.length), note: low.length ? low.map((r) => r.business_name).join(", ") : "No balance about to run out" },
  ];

  return (
    <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      {cards.map(({ label, value, note }) => (
        <div key={label} className="rounded-lg border border-border bg-surface p-5">
          <p className="text-theme-sm text-ink-muted">{label}</p>
          <p className="mt-2 text-2xl font-semibold text-ink">{value}</p>
          <p className="mt-1 text-theme-xs text-ink-muted">{note}</p>
        </div>
      ))}
    </div>
  );
}

export function BalanceCell({ reseller }: { reseller: ResellerRow }) {
  const label = daysLeftLabel(reseller);
  return (
    <>
      {formatRm(reseller.wallet_balance_sen)}
      {label && (isRunningLow(reseller) ? <Tag severity="warn" className="mt-1 flex w-fit">{label}</Tag> : <p className="text-theme-xs text-ink-subtle">{label}</p>)}
    </>
  );
}

export function TopupsCell({ topups }: { topups: ResellerTopups | undefined }) {
  if (!topups || topups.last_at === null) return <span className="text-ink-subtle">None yet</span>;
  return (
    <>
      {topups.window_count > 0 ? `${formatRm(topups.window_sen)} (${topups.window_count}×)` : "None in 30 days"}
      <p className="text-theme-xs text-ink-subtle">Last: {lastTopupLabel(topups)}</p>
      {topups.not_paid_count > 0 && <p className="text-theme-xs text-ink-subtle">{topups.not_paid_count} not completed</p>}
    </>
  );
}
