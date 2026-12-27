"use client";

import { useEffect, useState } from "react";
import { Badge, CardHead, ErrorNote, Facts, Panel } from "@/components/composites";
import { ApiError } from "@/lib/api-client";
import { dateAndTime, formatRm, signedRm, type StatusBadge } from "@/lib/format";
import { getEventPromos, type EventPromoRow, type EventPromosResponse } from "@/lib/portal";
import { getClientSession } from "@/lib/session";

const STATUS: Record<EventPromoRow["status"], StatusBadge> = {
  live: { tone: "success", label: "Running" },
  scheduled: { tone: "info", label: "Starts soon" },
  used_up: { tone: "warning", label: "Budget used up" },
  ended: { tone: "neutral", label: "Ended" },
};

/**
 * ADR-158 decision 15: the event promos this affiliate's balance pays for,
 * and how much of the balance is free of them. Nothing shows for an
 * affiliate that never had one.
 */
export default function EventPromosPanel() {
  const [data, setData] = useState<EventPromosResponse | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    const session = getClientSession();
    if (!session) return;
    let cancelled = false;
    getEventPromos(session.token)
      .then((result) => !cancelled && setData(result))
      .catch((err: unknown) => !cancelled && setError(err instanceof ApiError ? err.message : "Could not load your event promos."));
    return () => {
      cancelled = true;
    };
  }, []);

  if (error) return <ErrorNote message={error} />;
  if (!data || data.promos.length === 0) return null;

  return (
    <Panel className="mb-4">
      <CardHead title="Your event promos" description="You agreed these with PekanGame. Each discount comes off your commission on that order." />
      <div className="px-5 pb-5">
        <Facts
          columns={2}
          items={[
            { label: "Available", value: formatRm(data.available_sen), sub: "Your balance, less payouts, promos and tier fee" },
            { label: "Held for promos", value: formatRm(data.held_sen), sub: "Free again when a promo ends, if not used" },
          ]}
        />
      </div>
      <ul className="divide-y divide-border border-t border-border">
        {data.promos.map((p) => (
          <li key={p.id} className="px-5 py-4">
            <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
              <b className="text-sm font-semibold text-ink">{p.name}</b>
              <Badge tone={STATUS[p.status].tone}>{STATUS[p.status].label}</Badge>
              <span className="w-full text-xs text-ink-subtle">
                <span className="font-mono">{p.code}</span>, {p.discount_percent}% off, {dateAndTime(p.starts_at).date} to {dateAndTime(p.ends_at).date}
              </span>
            </div>
            <dl className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
              {(
                [
                  ["Budget used", `${formatRm(p.used_sen)} of ${formatRm(p.budget_sen)}`],
                  ["Orders", p.orders.toLocaleString()],
                  ["Sales", formatRm(p.sales_sen)],
                  ["Your commission after the discount", signedRm(p.earned_sen)],
                ] as const
              ).map(([label, value]) => (
                <div key={label} className="min-w-0">
                  <dt className="text-xs text-ink-subtle">{label}</dt>
                  <dd className="mt-0.5 text-[13px] font-semibold text-ink">{value}</dd>
                </div>
              ))}
            </dl>
          </li>
        ))}
      </ul>
    </Panel>
  );
}
