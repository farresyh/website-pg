import Link from "next/link";
import type { AccountingOverview } from "@/lib/accounting-summary";

/**
 * ADR-083 2026-12-07 addendum, decision 3: the Overview's "Needs attention"
 * list. Every item restates a check the backend already made (the sweep's
 * warning, proof gaps, the close's blocked reason, the pack, settlement
 * status); none is a new rule.
 */
export interface AttentionItem {
  tone: "danger" | "warn" | "info" | "success";
  title: string;
  detail: string;
  href?: string;
}

export function attentionItems(data: AccountingOverview, summaryHref: string): AttentionItem[] {
  const items: AttentionItem[] = data.warnings.map((w) => ({ tone: "danger", title: "Look at this before closing", detail: w, href: summaryHref }));

  if (data.proof_gap_count > 0) {
    items.push({ tone: "warn", title: `${data.proof_gap_count} money record${data.proof_gap_count === 1 ? "" : "s"} without proof`, detail: "Each needs a receipt or a written reason before the month can close.", href: summaryHref });
  }

  if (data.close) {
    const closedOn = new Date(data.close.closed_at).toLocaleDateString("en-MY", { day: "numeric", month: "short", year: "numeric" });
    items.push({ tone: "success", title: `${data.label} is closed`, detail: `${closedOn}${data.close.closed_by ? ` by ${data.close.closed_by}` : ""}.`, href: summaryHref });
    const pack = data.close.pack;
    if (pack === null) items.push({ tone: "warn", title: "Accountant pack not built", detail: "Build it from the month close.", href: summaryHref });
    else if (pack.status === "failed") items.push({ tone: "danger", title: "Accountant pack failed", detail: pack.error ?? "Rebuild it from the month close.", href: summaryHref });
    else if (pack.status === "pending") items.push({ tone: "info", title: "Accountant pack building", detail: "Refresh in a minute.", href: summaryHref });
  } else if (data.blocked_reason) {
    items.push({ tone: "info", title: `${data.label} can't close yet`, detail: data.blocked_reason, href: summaryHref });
  } else {
    items.push({ tone: "warn", title: `${data.label} is ready to close`, detail: "Enter the bank balances and share out the profit.", href: summaryHref });
  }

  for (const s of Object.values(data.settlements)) {
    const name = s.name;
    const upTo = s.latest_to ? `Uploaded up to ${new Date(`${s.latest_to}T00:00:00`).toLocaleDateString("en-MY", { day: "numeric", month: "short" })}.` : "";
    if (s.variance > 0) {
      items.push({ tone: "warn", title: `${s.variance} ${name} settlement${s.variance === 1 ? "" : "s"} with a difference`, detail: `What ${name} paid out doesn't match our orders. ${upTo}`, href: "/admin/accounting/settlements" });
    } else if (s.matched > 0) {
      items.push({ tone: "success", title: `${name} settlements all matched`, detail: `${s.matched} payout${s.matched === 1 ? "" : "s"}, none with a difference. ${upTo}`, href: "/admin/accounting/settlements" });
    }
    if (s.unrecorded_payouts > 0) {
      items.push({ tone: "info", title: `${s.unrecorded_payouts} ${name} payout${s.unrecorded_payouts === 1 ? "" : "s"} not recorded yet`, detail: "A payout close to a month end waits for its bank date. The month can't close without it.", href: "/admin/accounting/settlements" });
    }
  }

  return items;
}

const TONE: Record<AttentionItem["tone"], string> = {
  danger: "bg-danger-surface text-danger-ink",
  warn: "bg-warning-surface text-warning-ink",
  info: "bg-info-surface text-info-ink",
  success: "bg-success-surface text-success-ink",
};

export function AttentionList({ items }: { items: AttentionItem[] }) {
  return (
    <ul className="space-y-2">
      {items.map((item) => {
        const body = (
          <>
            <span className="min-w-0">
              <span className="block text-theme-sm font-semibold">{item.title}</span>
              <span className="block text-theme-xs">{item.detail}</span>
            </span>
            {item.href && <span aria-hidden="true">→</span>}
          </>
        );
        const cls = `flex items-start justify-between gap-3 rounded-lg px-3 py-2.5 ${TONE[item.tone]}`;
        return (
          <li key={item.title}>
            {item.href ? (
              <Link href={item.href} className={`${cls} hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus-ring`}>
                {body}
              </Link>
            ) : (
              <div className={cls}>{body}</div>
            )}
          </li>
        );
      })}
    </ul>
  );
}
