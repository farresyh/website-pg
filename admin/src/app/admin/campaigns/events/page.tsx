"use client";

/**
 * ADR-158: event promos (11.11, Christmas, payday). One code, a budget and
 * dates, once per customer. Super admin only (the API enforces it).
 */

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Plus } from "@primeicons/react/plus";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import CampaignsHeader from "@/components/campaigns/CampaignsHeader";
import { EventPromoForm } from "@/components/campaigns/EventPromoForm";
import { FormDialog } from "@/components/campaigns/form-kit";
import { KpiCard, Pending, ReportCard, ReportTable, SegmentedControl, type ReportColumn } from "@/components/reports/ReportKit";
import { ApiError } from "@/lib/api-client";
import { rm } from "@/lib/campaigns";
import { createEventPromo, listEventPromos, STATUS_TAG, windowLabel, type EventPromo, type PromoBrand } from "@/lib/event-promos";
import { getClientSession } from "@/lib/session";

const COLUMNS: ReportColumn<EventPromo>[] = [
  {
    key: "name",
    header: "Promo",
    render: (p) => (
      <div className="min-w-0">
        <Link href={`/admin/campaigns/events/${p.id}`} className="font-medium text-ink hover:underline">
          {p.name}
        </Link>
        <p className="text-theme-xs text-ink-muted">
          <span className="font-mono">{p.code}</span> · {p.discount_percent}% off · {p.brand.name}
        </p>
      </div>
    ),
  },
  { key: "status", header: "Status", render: (p) => <Tag severity={STATUS_TAG[p.status].severity}>{STATUS_TAG[p.status].label}</Tag> },
  { key: "window", header: "Dates", render: (p) => <span className="text-theme-xs text-ink-muted">{windowLabel(p)}</span> },
  { key: "budget", header: "Budget used", align: "right", render: (p) => `${rm(p.used_sen)} / ${rm(p.budget_sen)}` },
  { key: "held", header: "Held", align: "right", render: (p) => (p.paid_by_affiliate ? rm(p.held_sen) : "—") },
  { key: "orders", header: "Orders", align: "right", render: (p) => p.orders.toLocaleString() },
  { key: "sales", header: "Sales", align: "right", render: (p) => rm(p.sales_sen) },
  { key: "ours", header: "Our profit", align: "right", render: (p) => rm(p.platform_profit_sen) },
  { key: "theirs", header: "Affiliate's", align: "right", render: (p) => (p.paid_by_affiliate ? rm(p.affiliate_profit_sen) : "—") },
];

export default function EventPromosPage() {
  const router = useRouter();
  const [promos, setPromos] = useState<EventPromo[] | null>(null);
  const [brands, setBrands] = useState<PromoBrand[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);
  const [view, setView] = useState<"open" | "ended">("open");

  const load = useCallback(() => {
    listEventPromos().then(
      (r) => {
        setPromos(r.promos);
        setBrands(r.brands);
        setError(null);
      },
      (err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load event promos."),
    );
  }, []);

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    load();
  }, [load, router]);

  const ended = (promos ?? []).filter((p) => p.status === "ended");
  const open = (promos ?? []).filter((p) => p.status !== "ended");
  const total = (pick: (p: EventPromo) => number) => (promos ?? []).reduce((sum, p) => sum + pick(p), 0);

  return (
    <div>
      <CampaignsHeader
        tab="events"
        subtitle="Short promos for every customer, once each: 11.11, Christmas, payday."
        action={
          <Button onClick={() => setCreating(true)} disabled={brands.length === 0}>
            <Plus width={14} height={14} />
            New event promo
          </Button>
        }
      />

      {promos === null ? (
        <Pending error={error} />
      ) : (
        <div className="space-y-5">
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <KpiCard lead label="Running now" value={String(open.filter((p) => p.status === "live").length)} sub={`${open.filter((p) => p.status === "scheduled").length} scheduled`} />
            <KpiCard lead label="Our profit from promo orders" value={rm(total((p) => p.platform_profit_sen))} sub="Ledger profit, all time" />
            <KpiCard label="Orders with a promo" value={total((p) => p.orders).toLocaleString()} sub={`${rm(total((p) => p.sales_sen))} sales, all time`} />
            <KpiCard label="Held from affiliates" value={rm(total((p) => p.held_sen))} sub="Kept out of their payouts for now" />
          </div>

          <ReportCard
            title="Event promos"
            subtitle="All time. Used includes orders not delivered yet."
            actions={
              <SegmentedControl
                label="Promo status"
                value={view}
                onChange={setView}
                options={[
                  { value: "open", label: `Open (${open.length})` },
                  { value: "ended", label: `Ended (${ended.length})` },
                ]}
              />
            }
            flush
          >
            <ReportTable columns={COLUMNS} rows={view === "open" ? open : ended} rowKey={(p) => p.id} empty={view === "open" ? "No promo is open. Make one for the next event." : "No promo has ended."} />
          </ReportCard>
        </div>
      )}

      <FormDialog open={creating} title="New event promo" onClose={() => setCreating(false)}>
        <EventPromoForm
          brands={brands}
          onClose={() => setCreating(false)}
          onSubmit={async (v) => {
            const { id } = await createEventPromo(v);
            notify.success("Event promo created", "Copy its link and share it.");
            router.push(`/admin/campaigns/events/${id}`);
          }}
        />
      </FormDialog>
    </div>
  );
}
