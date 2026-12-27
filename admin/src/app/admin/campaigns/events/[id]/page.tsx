"use client";

/** ADR-158: one event promo. Its figures, its terms, and the latest orders that used the code. */

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft } from "@primeicons/react/arrow-left";
import { Copy } from "@primeicons/react/copy";
import ConfirmModal from "@/components/common/ConfirmModal";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { EventPromoForm } from "@/components/campaigns/EventPromoForm";
import { FormDialog } from "@/components/campaigns/form-kit";
import { KpiCard, Pending, ReportCard, ReportTable, type ReportColumn } from "@/components/reports/ReportKit";
import { ApiError } from "@/lib/api-client";
import { rm } from "@/lib/campaigns";
import { endEventPromo, getEventPromo, STATUS_TAG, updateEventPromo, windowLabel, type EventPromoDetail, type EventPromoRedemption } from "@/lib/event-promos";
import { getClientSession } from "@/lib/session";

const words = (s: string) => s.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());

const ORDER_COLUMNS: ReportColumn<EventPromoRedemption>[] = [
  {
    key: "order",
    header: "Order",
    render: (r) => (
      <Link href={`/admin/orders?order=${r.order_id}`} className="font-medium text-ink hover:underline">
        {r.order_number}
      </Link>
    ),
  },
  { key: "date", header: "Date", render: (r) => (r.created_at ? new Date(r.created_at).toLocaleString("en-MY", { timeZone: "Asia/Kuala_Lumpur", dateStyle: "medium", timeStyle: "short" }) : "—") },
  { key: "status", header: "Payment / delivery", render: (r) => `${words(r.payment_status)} / ${words(r.delivery_status)}` },
  { key: "price", header: "Price after discount", align: "right", render: (r) => rm(r.selling_price_sen) },
  { key: "discount", header: "Discount", align: "right", render: (r) => (r.kept_sen === 0 ? <span className="text-ink-muted">Given back</span> : rm(r.kept_sen)) },
];

export default function EventPromoPage() {
  const router = useRouter();
  const id = Number(useParams<{ id: string }>().id);
  const [promo, setPromo] = useState<EventPromoDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [dialog, setDialog] = useState<"edit" | "end" | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    getEventPromo(id).then(
      (p) => {
        setPromo(p);
        setError(null);
      },
      (err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load this promo."),
    );
  }, [id]);

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    load();
  }, [load, router]);

  async function end() {
    setBusy(true);
    try {
      await endEventPromo(id);
      notify.success("Promo ended");
      setDialog(null);
      load();
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setBusy(false);
    }
  }

  if (!promo) return <Pending error={error} className="p-6" />;

  const terms: [string, string][] = [
    ["Shop", promo.brand.name],
    ["Paid by", promo.paid_by_affiliate ? "The affiliate, from its balance" : "Us, from our profit"],
    ["Discount", `${promo.discount_percent}%${promo.max_discount_sen ? `, at most ${rm(promo.max_discount_sen)} per order` : ""}`],
    ["Minimum order", promo.min_order_sen ? rm(promo.min_order_sen) : "None"],
    ["Dates", windowLabel(promo)],
    ...(promo.agreement_note ? [["How the affiliate agreed", promo.agreement_note] as [string, string]] : []),
  ];

  return (
    <div>
      <Link href="/admin/campaigns/events" className="mb-3 inline-flex items-center gap-1.5 text-theme-sm text-ink-muted hover:text-ink">
        <ArrowLeft width={12} height={12} /> Event promos
      </Link>
      <div className="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-page-title font-semibold tracking-tight text-ink">{promo.name}</h1>
            <Tag severity={STATUS_TAG[promo.status].severity}>{STATUS_TAG[promo.status].label}</Tag>
          </div>
          <p className="mt-1 font-mono text-theme-sm text-ink-muted">{promo.code}</p>
        </div>
        {promo.status !== "ended" && (
          <div className="flex gap-2">
            <Button variant="outlined" onClick={() => setDialog("edit")}>
              Edit
            </Button>
            <Button variant="outlined" severity="danger" onClick={() => setDialog("end")}>
              End promo
            </Button>
          </div>
        )}
      </div>

      <div className="space-y-5">
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <KpiCard lead label="Budget used" value={rm(promo.used_sen)} sub={`of ${rm(promo.budget_sen)}${promo.pending_sen > 0 ? ` · ${rm(promo.pending_sen)} not delivered yet` : ""}`} />
          <KpiCard lead label="Orders" value={promo.orders.toLocaleString()} sub={`${rm(promo.sales_sen)} sales`} />
          <KpiCard label="Our profit" value={rm(promo.platform_profit_sen)} sub="Ledger profit on delivered orders" />
          {promo.paid_by_affiliate && <KpiCard label="Affiliate's commission" value={rm(promo.affiliate_profit_sen)} sub={`After the discount · ${rm(promo.held_sen)} still held`} />}
        </div>

        <ReportCard
          title="Terms"
          actions={
            promo.share_url && (
              <Button size="small" variant="outlined" onClick={() => void navigator.clipboard.writeText(promo.share_url ?? "").then(() => notify.success("Promo link copied", promo.share_url ?? ""))}>
                <Copy width={12} height={12} /> Copy promo link
              </Button>
            )
          }
        >
          <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-theme-sm sm:grid-cols-2">
            {terms.map(([label, value]) => (
              <div key={label}>
                <dt className="text-ink-muted">{label}</dt>
                <dd className="whitespace-pre-line text-ink">{value}</dd>
              </div>
            ))}
          </dl>
          {promo.share_url === null && <p className="mt-3 text-theme-xs text-warning-ink">This shop has no live domain yet, so there is no link to share.</p>}
        </ReportCard>

        <ReportCard title="Orders that used the code" subtitle={promo.redemptions.length === promo.redemptions_shown ? `The latest ${promo.redemptions_shown}.` : undefined} flush>
          <ReportTable columns={ORDER_COLUMNS} rows={promo.redemptions} rowKey={(r) => r.id} empty="Nobody has used this code yet." />
        </ReportCard>
      </div>

      <FormDialog open={dialog === "edit"} title="Edit event promo" onClose={() => setDialog(null)}>
        <EventPromoForm
          existing={promo}
          percentLocked={promo.has_redemptions}
          onClose={() => setDialog(null)}
          onSubmit={async (v) => {
            await updateEventPromo(promo.id, v);
            notify.success("Promo saved");
            load();
          }}
        />
      </FormDialog>
      <ConfirmModal open={dialog === "end"} onClose={() => setDialog(null)} title="End this promo now?" confirmLabel="End promo" onConfirm={() => void end()} danger disabled={busy}>
        <p className="text-theme-sm text-ink-muted">
          The code stops working at once and can&apos;t be used again. An order already waiting for payment keeps its discount.
          {promo.paid_by_affiliate ? " The rest of the held money is free again." : ""}
        </p>
      </ConfirmModal>
    </div>
  );
}
