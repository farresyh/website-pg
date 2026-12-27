"use client";

/** One voucher: its facts, cash refund, merges, messages and usage. Split out of `app/admin/vouchers/page.tsx` (ADR-157), which owns the data and the dialogs. */

import {
  DataTable,
  DataTableTableContainer,
  DataTableTable,
  DataTableTHead,
  DataTableTHeadRow,
  DataTableTHeadCell,
  DataTableTBody,
  DataTableRow,
  DataTableCell,
} from "@/components/ui/datatable";
import { Tag } from "@/components/ui/tag";
import { Button } from "@/components/ui/button";
import { ChargeNote } from "@/components/ui/charge-note";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { formatRm } from "@/lib/money";
import { type Voucher, type VoucherRedemption, type VoucherShowResponse, downloadCashRefundProof } from "@/lib/vouchers";

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString("en-MY", { dateStyle: "medium", timeStyle: "short" });
}

export const statusSeverity: Record<Voucher["status"], "success" | "secondary" | "warn" | "danger" | "contrast"> = {
  active: "success",
  exhausted: "secondary",
  expired: "warn",
  revoked: "danger",
  // ADR-036 — a merge's voided source, distinct from "exhausted"
  // (spent through redemption) or "revoked" (an admin pulled it).
  merged: "contrast",
  // ADR-004 2026-11-12 addendum — the balance was paid out by bank transfer.
  refunded: "secondary",
};

const redemptionStatusSeverity: Record<VoucherRedemption["status"], "warn" | "success" | "secondary"> = {
  reserved: "warn",
  committed: "success",
  restored: "secondary",
};

const DETAIL_STAT_CARDS: { key: keyof VoucherShowResponse["stats"]; label: string; isRm: boolean }[] = [
  { key: "original", label: "Original", isRm: true },
  { key: "remaining", label: "Remaining", isRm: true },
  { key: "total_used", label: "Total Used", isRm: true },
  { key: "restored", label: "Restored", isRm: true },
  { key: "success_rate", label: "Success Rate", isRm: false },
  { key: "pending", label: "Pending", isRm: false },
];

interface Props {
  detail: VoucherShowResponse;
  error: string | null;
  canRefund: boolean;
  canRevoke: boolean;
  onBack: () => void;
  onRefund: () => void;
  onRevoke: () => void;
}

export default function VoucherDetailView({ detail, error, canRefund, canRevoke, onBack, onRefund, onRevoke }: Props) {
  const { voucher, stats } = detail;

  return (
    <div>
      <button
        type="button"
        onClick={onBack}
        className="mb-4 text-sm text-ink-muted hover:text-ink"
      >
        ← Back to vouchers
      </button>

      <div className="mb-6 flex items-start justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">{voucher.code}</h1>
          <p className="mt-1 text-sm text-ink-muted">Voucher Details</p>
        </div>
        <div className="flex items-center gap-2">
          {canRefund && (
            <Button size="small" severity="danger" onClick={onRefund}>
              Refund in cash
            </Button>
          )}
          {canRevoke && (
            <Button size="small" severity="danger" onClick={onRevoke}>
              Revoke
            </Button>
          )}
        </div>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {error}
        </p>
      )}

      <div className="mb-6 rounded-lg border border-border bg-surface shadow-xs p-5">
        <h2 className="mb-4 text-base font-semibold text-ink">Voucher Information</h2>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div>
            <p className="text-theme-xs text-ink-muted">Status</p>
            <Tag severity={statusSeverity[voucher.display_status]}>{voucher.display_status}</Tag>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Brand</p>
            <p className="text-theme-sm text-ink">{voucher.affiliate?.business_name ?? "—"}</p>
          </div>
          {voucher.charged_affiliate_id !== null && (
            <div>
              <p className="text-theme-xs text-ink-muted">Paid by</p>
              <p className="text-theme-sm text-ink">The affiliate&apos;s balance</p>
            </div>
          )}
          <div>
            <p className="text-theme-xs text-ink-muted">Customer Email</p>
            <p className="text-theme-sm text-ink">{voucher.customer_email}</p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Customer Phone</p>
            <p className="text-theme-sm text-ink">{voucher.customer_phone ?? "—"}</p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Created</p>
            <p className="text-theme-sm text-ink">{formatDate(voucher.created_at)}</p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Expires</p>
            <p className="text-theme-sm text-ink">
              {voucher.expires_at ? formatDate(voucher.expires_at) : "Never"}
            </p>
          </div>
          <div>
            <p className="text-theme-xs text-ink-muted">Source Order</p>
            <p className="text-theme-sm text-ink">
              {voucher.source_order?.order_number ?? "—"}
            </p>
          </div>
        </div>
        <div className="mt-4">
          <p className="text-theme-xs text-ink-muted">Reason</p>
          <p className="mt-1 rounded-lg bg-subtle px-3 py-2 text-theme-sm text-ink">
            {voucher.reason}
          </p>
        </div>
        {voucher.agreement_note && (
          <div className="mt-4">
            <p className="text-theme-xs text-ink-muted">How the affiliate agreed</p>
            <p className="mt-1 rounded-lg bg-subtle px-3 py-2 text-theme-sm text-ink">{voucher.agreement_note}</p>
          </div>
        )}
      </div>

      {voucher.cash_refund && (
        <div className="mb-6 rounded-lg border border-border bg-surface shadow-xs p-5">
          <h2 className="mb-4 text-base font-semibold text-ink">Refunded by bank transfer</h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div>
              <p className="text-theme-xs text-ink-muted">Amount</p>
              <p className="text-theme-sm font-medium text-ink">{formatRm(voucher.cash_refund.amount_sen)}</p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Sent on</p>
              <p className="text-theme-sm text-ink">{voucher.cash_refund.transferred_on}</p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Bank reference</p>
              <p className="text-theme-sm text-ink">{voucher.cash_refund.bank_reference}</p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">To</p>
              <p className="text-theme-sm text-ink">
                {voucher.cash_refund.bank_account_holder} · {voucher.cash_refund.bank_name} {voucher.cash_refund.bank_account_no}
              </p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Recorded by</p>
              <p className="text-theme-sm text-ink">
                {voucher.cash_refund.creator?.name ?? "—"} · {formatDate(voucher.cash_refund.created_at)}
              </p>
            </div>
            <div>
              <p className="text-theme-xs text-ink-muted">Proof</p>
              <button
                type="button"
                className="text-theme-sm text-cyan-ink hover:text-cyan-ink"
                onClick={() => downloadCashRefundProof(voucher).catch((err: unknown) => notify.stickyError("Could not download the proof", err instanceof ApiError ? err.message : undefined))}
              >
                Download
              </button>
            </div>
          </div>
          <p className="mt-4 rounded-lg bg-subtle px-3 py-2 text-theme-sm text-ink">{voucher.cash_refund.reason}</p>
        </div>
      )}

      {voucher.revoked_at && (
        <p className="mb-6 rounded-lg border border-border bg-surface shadow-xs p-4 text-theme-sm text-ink">
          Revoked {formatDate(voucher.revoked_at)}
          {voucher.revoked_by ? ` by ${voucher.revoked_by.name}` : ""}
          {voucher.revoked_reason ? `: ${voucher.revoked_reason}` : " (no reason recorded)"}
        </p>
      )}

      {(voucher.merges_as_target.length > 0 || voucher.merge_as_source) && (
        <div className="mb-6 rounded-lg border border-border bg-surface shadow-xs p-5">
          <h2 className="mb-4 text-base font-semibold text-ink">Merge History</h2>
          {voucher.merge_as_source && (
            <p className="mb-3 text-theme-sm text-ink">
              Merged into <span className="font-medium">{voucher.merge_as_source.target_voucher?.code ?? "—"}</span>
            </p>
          )}
          {voucher.merges_as_target.length > 0 && (
            <div>
              <p className="mb-2 text-theme-xs text-ink-muted">Consolidated from:</p>
              <ul className="space-y-2">
                {voucher.merges_as_target.map((m) => (
                  <li key={m.id} className="text-theme-sm text-ink">
                    <span className="font-medium">{m.source_voucher?.code ?? `voucher #${m.source_voucher_id}`}</span>
                    {" — "}
                    {m.reason} <span className="text-theme-xs text-ink-subtle">({formatDate(m.created_at)})</span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}

      {/* ADR-116 decision 9 — failed/skipped means the customer never got the code: send it by hand. */}
      {voucher.customer_notifications.length > 0 && (
        <div className="mb-6 space-y-2 rounded-lg border border-border bg-surface shadow-xs p-4">
          {voucher.customer_notifications.map((n) => (
            <p key={n.id} className="flex flex-wrap items-center gap-2 text-theme-sm text-ink">
              <span className="font-medium">Customer WhatsApp</span>
              <Tag severity={n.status === "sent" ? "success" : n.status === "failed" ? "danger" : n.status === "skipped" ? "warn" : "info"}>
                {n.status}
              </Tag>
              <span className="text-ink-muted">{n.phone ?? "no phone"}</span>
              <span className="text-theme-xs text-ink-subtle">
                {n.status === "sent" && n.sent_at ? formatDate(n.sent_at) : (n.error ?? "Waiting to send")}
              </span>
            </p>
          ))}
        </div>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-6">
        {DETAIL_STAT_CARDS.map(({ key, label, isRm }) => (
          <div key={key} className="rounded-lg border border-border bg-surface shadow-xs p-4">
            <p className="text-theme-xs text-ink-muted">{label}</p>
            <p className="mt-1 text-lg font-semibold text-ink">
              {isRm ? formatRm(stats[key]) : key === "success_rate" ? `${stats[key]}%` : stats[key]}
            </p>
            {/* Item 229: the RM is the voucher's book; the customer spends it in the voucher's own currency. */}
            <ChargeNote label="Customer's" value={key === "original" ? voucher.charge?.amount : key === "remaining" ? voucher.charge?.remaining : null} />
          </div>
        ))}
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="border-b border-border px-5 py-3">
          <h2 className="text-base font-semibold text-ink">Usage History</h2>
        </div>
        <div className="max-w-full overflow-x-auto">
          <DataTable data={voucher.redemptions} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Order</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Amount</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Date</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const r = item as unknown as VoucherRedemption;

                    return (
                      <DataTableRow key={r.id}>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                          {r.order?.order_number ?? `order #${r.order_id}`}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          -{formatRm(r.amount)}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={redemptionStatusSeverity[r.status]}>{r.status}</Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {formatDate(r.created_at)}
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {voucher.redemptions.length === 0 && (
            <p className="p-6 text-center text-sm text-ink-muted">Not used yet.</p>
          )}
        </div>
      </div>
    </div>
  );
}
