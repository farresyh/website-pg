"use client";

/**
 * ADR-118 V12/V14/V15/V17 (PR 4): one campaign. Its scorecard (range and
 * all time), the fee schedule with the prepaid / owed balance, and its
 * promo codes. Payments are recorded on the Envelope Ledger (Accounting),
 * tagged with this campaign; this page only reads them.
 */

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft } from "@primeicons/react/arrow-left";
import { Copy } from "@primeicons/react/copy";
import { Plus } from "@primeicons/react/plus";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { KpiCard, Pending, ReportCard, ReportTable, type ReportColumn } from "@/components/reports/ReportKit";
import { CodeForm, EndCampaignForm, EndMonthForm, FeeForm } from "@/components/campaigns/CampaignForms";
import { FormDialog } from "@/components/campaigns/form-kit";
import { useRange } from "@/components/campaigns/RangeFilter";
import ClipTermsCard from "@/components/campaigns/ClipTermsCard";
import { getClientSession } from "@/lib/session";
import { ApiError } from "@/lib/api-client";
import { waitingText } from "@/lib/accounting-task";
import {
  addFee,
  createCode,
  getCampaign,
  monthLabel,
  rm,
  setFeeEndMonth,
  downloadStatement,
  termsLabel,
  updateCampaign,
  updateCode,
  verdictLabel,
  type CampaignCustomer,
  type CampaignDetail,
  type CampaignFee,
  type CampaignStatement,
  type CodeScore,
  type PromoCodeRow,
  type Scorecard,
} from "@/lib/campaigns";

/** V28: why the share is lower than its percentage. */
const limitNote = (l: CampaignStatement["limited_by"]) => (l === "cap" ? " (capped)" : l === "profit" ? " (limited by profit)" : "");

type Editing = { kind: "end" } | { kind: "fee" } | { kind: "feeEnd"; fee: CampaignFee } | { kind: "code"; code: PromoCodeRow | null } | null;

const dateLabel = (iso: string) => new Date(iso).toLocaleDateString("en-MY", { timeZone: "Asia/Kuala_Lumpur", day: "numeric", month: "short", year: "numeric" });

const pct = (part: number, whole: number) => (whole > 0 ? `${Math.round((part / whole) * 100)}%` : "—");

function ScoreGrid({ s }: { s: Scorecard }) {
  const profit = s.redeemed.profit_sen + s.attributed_only.profit_sen;
  return (
    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <KpiCard lead label="Qualified new customers" value={s.qualified_new_customers.toLocaleString()} sub={`${s.new_customers} new · ${s.clicks} clicks`} />
      <KpiCard lead label="CAC" value={rm(s.cac_sen)} sub={`(${rm(s.fees_accrued_sen)} fees + ${rm(s.voucher_cost_sen)} vouchers) ÷ qualified`} />
      <KpiCard label="Profit" value={rm(profit)} sub={`Redeemed ${rm(s.redeemed.profit_sen)} · later ${rm(s.attributed_only.profit_sen)}`} />
      <KpiCard label="Net (profit − fees)" value={rm(s.net_sen)} sub={`Discount given ${rm(s.discount_sen)}`} />
      <KpiCard label="Sales" value={rm(s.redeemed.sales_sen + s.attributed_only.sales_sen)} sub={`${s.redeemed.orders} redeemed · ${s.attributed_only.orders} later orders`} />
      <KpiCard label="Median first order" value={rm(s.median_first_order_sen)} />
      <KpiCard label="Came back" value={pct(s.returned_customers, s.new_customers)} sub={`${s.new_customers - s.returned_customers} never returned`} />
      <KpiCard label="Repeat within 30 days" value={pct(s.repeat_30d_customers, s.new_customers)} />
    </div>
  );
}

export default function CampaignDetailPage() {
  const router = useRouter();
  const id = Number(useParams<{ id: string }>().id);
  const { range, filter, isAllTime } = useRange();
  const [campaign, setCampaign] = useState<CampaignDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [editing, setEditing] = useState<Editing>(null);

  /** A very long statement is made in the background. */
  const [waiting, setWaiting] = useState<string | null>(null);

  const load = useCallback(() => {
    getCampaign(id, range).then(
      (c) => {
        setCampaign(c);
        setError(null);
      },
      (err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load this campaign."),
    );
  }, [id, range.from, range.to]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (!getClientSession()) {
      router.replace("/login");
      return;
    }
    load();
  }, [load, router]);

  async function act(fn: () => Promise<unknown>, done: string) {
    try {
      await fn();
      notify.success(done);
      load();
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Something went wrong.");
    }
  }

  if (!campaign) return <Pending error={error} className="p-6" />;

  const verdict = verdictLabel(campaign.verdict);
  const scores = new Map(campaign.range.codes.map((c) => [c.promo_code_id, c]));
  const lastFee = campaign.fees[campaign.fees.length - 1];

  const feeColumns: ReportColumn<CampaignFee>[] = [
    { key: "fee", header: "Terms", render: (f) => termsLabel(f) },
    { key: "from", header: "From", render: (f) => monthLabel(f.from_month) },
    { key: "to", header: "To", render: (f) => (f.to_month ? monthLabel(f.to_month) : "Open") },
    {
      key: "end",
      header: "",
      align: "right",
      render: (f) =>
        f.id === lastFee?.id ? (
          <Button size="small" variant="text" onClick={() => setEditing({ kind: "feeEnd", fee: f })}>
            Set last month
          </Button>
        ) : null,
    },
  ];

  const statementColumns: ReportColumn<CampaignStatement>[] = [
    {
      key: "month",
      header: "Month",
      render: (s) => (
        <span className="inline-flex items-center gap-2">
          {monthLabel(s.month)}
          {s.voided && <Tag severity="secondary">Replaced</Tag>}
        </span>
      ),
    },
    { key: "orders", header: "Orders", align: "right", render: (s) => s.orders },
    { key: "sales", header: "Sales", align: "right", render: (s) => rm(s.sales_sen) },
    { key: "share", header: "Share", align: "right", render: (s) => <span>{rm(s.share_sen)}{limitNote(s.limited_by)}</span> },
    { key: "payable", header: "Amount", align: "right", render: (s) => rm(s.payable_sen) },
    {
      key: "pdf",
      header: "",
      align: "right",
      render: (s) => (
        <Button size="small" variant="text" onClick={() => void act(() => downloadStatement(s, campaign.name, { onWait: (task) => setWaiting(waitingText(task)) }).finally(() => setWaiting(null)), "Statement downloaded")}>
          PDF
        </Button>
      ),
    },
  ];

  const customerColumns: ReportColumn<CampaignCustomer>[] = [
    {
      key: "customer",
      header: "Customer",
      render: (c) => (
        <>
          <span className="text-ink">{c.email}</span>
          {c.phone && <span className="block text-theme-xs text-ink-muted">{c.phone}</span>}
        </>
      ),
    },
    { key: "code", header: "Code", render: (c) => c.code },
    {
      key: "first",
      header: "First order",
      render: (c) => (
        <>
          {c.first_order_number}
          <span className="block text-theme-xs text-ink-muted">{dateLabel(c.first_paid_at)}</span>
        </>
      ),
    },
    { key: "later", header: "Later orders", align: "right", render: (c) => c.later_orders.toLocaleString() },
    { key: "sales", header: "Sales", align: "right", render: (c) => rm(c.first_order_sales_sen + c.later_sales_sen) },
    { key: "last", header: "Last order", align: "right", render: (c) => dateLabel(c.last_paid_at) },
  ];

  const codeColumns: ReportColumn<PromoCodeRow>[] = [
    {
      key: "code",
      header: "Code",
      render: (c) => (
        <div>
          <span className="font-mono font-medium text-ink">{c.code}</span>
          <p className="text-theme-xs text-ink-muted">
            {c.discount_percent}% off{c.max_discount_sen ? `, max ${rm(c.max_discount_sen)}` : ""}
          </p>
        </div>
      ),
    },
    {
      key: "status",
      header: "Status",
      render: (c) => (
        <div className="flex flex-wrap gap-1">
          <Tag severity={c.is_redeemable_now ? "success" : "secondary"}>{c.is_redeemable_now ? "Live" : c.is_active ? "Not in window" : "Paused"}</Tag>
          {c.over_cap && <Tag severity="warn">Over budget</Tag>}
        </div>
      ),
    },
    { key: "budget", header: "Budget used", align: "right", render: (c) => `${rm(c.used_sen)} / ${rm(c.budget_sen)}` },
    { key: "clicks", header: "Clicks", align: "right", render: (c) => (scores.get(c.id) as CodeScore | undefined)?.clicks ?? 0 },
    { key: "new", header: "New customers", align: "right", render: (c) => scores.get(c.id)?.new_customers ?? 0 },
    { key: "sales", header: "Sales", align: "right", render: (c) => rm(scores.get(c.id)?.sales_sen ?? 0) },
    {
      key: "actions",
      header: "",
      align: "right",
      render: (c) => (
        <div className="flex justify-end gap-1">
          <Button
            size="small"
            variant="text"
            onClick={() => {
              void navigator.clipboard.writeText(c.tracker_url).then(() => notify.success("Tracker link copied", c.tracker_url));
            }}
          >
            <Copy width={12} height={12} />
            Link
          </Button>
          <Button size="small" variant="text" onClick={() => setEditing({ kind: "code", code: c })}>
            Edit
          </Button>
        </div>
      ),
    },
  ];

  return (
    <div>
      <Link href="/admin/campaigns" className="mb-3 inline-flex items-center gap-1.5 text-theme-sm text-ink-muted hover:text-ink">
        <ArrowLeft width={12} height={12} /> Campaigns
      </Link>
      <div className="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-page-title font-semibold tracking-tight text-ink">{campaign.name}</h1>
            {campaign.ended_at && <Tag severity="secondary">Ended</Tag>}
            {verdict && <Tag severity={verdict.tone}>{verdict.text}</Tag>}
          </div>
          <p className="mt-1 text-theme-sm text-ink-muted">
            Since {monthLabel(campaign.started_month)} · {termsLabel(campaign.terms)}
          </p>
        </div>
        <Button
          variant="outlined"
          severity={campaign.ended_at ? "secondary" : "danger"}
          onClick={() => {
            if (campaign.ended_at) void act(() => updateCampaign(campaign.id, { ended: false }), "Campaign reopened");
            else setEditing({ kind: "end" });
          }}
        >
          {campaign.ended_at ? "Reopen campaign" : "End campaign"}
        </Button>
      </div>

      <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
        {filter}
        <p className="text-theme-xs text-ink-muted">Paid orders · profit from the ledger · Malaysia time (GMT+8)</p>
      </div>

      <div className="space-y-5">
        <ReportCard title={isAllTime ? "All time" : "In this range"} subtitle="Qualified: a first order of at least the settings minimum, or a repeat purchase.">
          <ScoreGrid s={campaign.range} />
        </ReportCard>
        {!isAllTime && (
          <ReportCard title="All time">
            <ScoreGrid s={campaign.cumulative} />
          </ReportCard>
        )}

        <ReportCard
          title="Promo codes"
          subtitle="Share the tracker link with the KOL. It prefills the code for 7 days; the customer still applies it."
          actions={
            <Button size="small" onClick={() => setEditing({ kind: "code", code: null })} disabled={campaign.ended_at !== null}>
              <Plus width={12} height={12} /> New code
            </Button>
          }
          flush
        >
          <ReportTable columns={codeColumns} rows={campaign.codes} rowKey={(c) => c.id} empty="No codes yet." />
        </ReportCard>

        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[2fr_1fr]">
          <ReportCard
            title="Fee schedule"
            subtitle="The agreement. A renegotiation adds a row; nothing in a closed month can change."
            actions={
              <Button size="small" variant="outlined" onClick={() => setEditing({ kind: "fee" })}>
                <Plus width={12} height={12} /> New fee
              </Button>
            }
            flush
          >
            <ReportTable columns={feeColumns} rows={campaign.fees} rowKey={(f) => f.id} />
          </ReportCard>
          <ReportCard title={`Balance, end of ${monthLabel(campaign.balance.month)}`}>
            <p className={`text-[22px] font-semibold tabular-nums ${campaign.balance.balance_sen < 0 ? "text-danger-ink" : "text-ink"}`}>
              {rm(Math.abs(campaign.balance.balance_sen))}
              <span className="ml-2 text-theme-sm font-medium text-ink-muted">
                {campaign.balance.balance_sen > 0 ? "prepaid" : campaign.balance.balance_sen < 0 ? "owed to the KOL" : "settled"}
              </span>
            </p>
            <dl className="mt-3 space-y-1 text-theme-sm">
              <div className="flex justify-between"><dt className="text-ink-muted">Fees accrued</dt><dd className="tabular-nums">{rm(campaign.balance.accrued_sen)}</dd></div>
              <div className="flex justify-between"><dt className="text-ink-muted">Paid</dt><dd className="tabular-nums">{rm(campaign.balance.paid_sen)}</dd></div>
            </dl>
            {(campaign.terms?.revenue_share_bp ?? 0) > 0 && (
              <p className="mt-3 text-theme-xs text-ink-muted">
                {monthLabel(campaign.balance.month)} so far: {rm(campaign.balance.this_month.share_sen)} share on {rm(campaign.balance.this_month.sales_sen)} sales
                {limitNote(campaign.balance.this_month.limited_by)}. An estimate until the month is closed.
              </p>
            )}
            <p className="mt-3 text-theme-xs text-ink-muted">
              Record each payment in <Link href="/admin/accounting" className="underline">Accounting</Link> → Envelope Ledger as an Advertising expense tagged with this campaign.
            </p>
          </ReportCard>
        </div>

        <ReportCard
          title="Statements"
          subtitle="Frozen when a month is closed in Monthly Summary. Send the PDF to the KOL: it lists every order's sales, never cost or profit."
          flush
        >
          {waiting && <p role="status" className="px-4 py-3 text-theme-sm text-info-ink">{waiting}</p>}
          <ReportTable columns={statementColumns} rows={campaign.statements} rowKey={(s) => s.id} empty="No closed month yet." />
        </ReportCard>

        {/* Re-mounts when the campaign is ended or un-ended, so "taking clips" reads the live end (B5). */}
        <ClipTermsCard key={campaign.ended_at ?? "running"} campaignId={campaign.id} campaignName={campaign.name} />
        {/* ADR-148 W10: the clips themselves are worked in the PekanClip panel. */}
        <p className="text-sm text-ink-muted">
          This campaign&apos;s clips, reviews and payouts are in the{" "}
          <Link href={`/pekanclip/clips?campaign_id=${campaign.id}`} className="text-cyan-ink hover:underline">PekanClip panel →</Link>
        </p>

        <ReportCard title="Customers" subtitle="All time, from their first KOL order. Sales match the scorecard." flush>
          <ReportTable columns={customerColumns} rows={campaign.customers} rowKey={(c) => c.first_order_number} />
        </ReportCard>
      </div>

      <FormDialog open={editing?.kind === "end"} title="End this campaign?" onClose={() => setEditing(null)}>
        <EndCampaignForm
          month={lastFee?.to_month ? null : campaign.balance.month}
          onClose={() => setEditing(null)}
          onSubmit={async (lastFeeMonth) => {
            await updateCampaign(campaign.id, { ended: true, last_fee_month: lastFeeMonth });
            notify.success("Campaign ended");
            load();
          }}
        />
      </FormDialog>
      <FormDialog open={editing?.kind === "fee"} title="New fee row" onClose={() => setEditing(null)}>
        <FeeForm
          withName={false}
          submitLabel="Add fee"
          onClose={() => setEditing(null)}
          onSubmit={async (v) => {
            await addFee(campaign.id, { monthly_fee_sen: v.monthly_fee_sen, revenue_share_bp: v.revenue_share_bp, revenue_share_cap_sen: v.revenue_share_cap_sen, from_month: v.from_month, to_month: v.to_month });
            notify.success("Fee added");
            load();
          }}
        />
      </FormDialog>
      <FormDialog open={editing?.kind === "feeEnd"} title="Set the last month" onClose={() => setEditing(null)}>
        {editing?.kind === "feeEnd" && (
          <EndMonthForm
            current={editing.fee.to_month}
            onClose={() => setEditing(null)}
            onSubmit={async (to) => {
              await setFeeEndMonth(editing.fee.id, to);
              notify.success("Fee updated");
              load();
            }}
          />
        )}
      </FormDialog>
      <FormDialog
        open={editing?.kind === "code"}
        title={editing?.kind === "code" && editing.code ? `Edit ${editing.code.code}` : "New promo code"}
        onClose={() => setEditing(null)}
      >
        {editing?.kind === "code" && (
          <CodeForm
            existing={editing.code}
            onClose={() => setEditing(null)}
            onSubmit={async (v) => {
              if (editing.code) await updateCode(editing.code.id, v);
              else await createCode(campaign.id, v);
              notify.success(editing.code ? "Code saved" : "Code created");
              load();
            }}
          />
        )}
      </FormDialog>
    </div>
  );
}
