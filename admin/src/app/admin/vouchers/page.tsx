"use client";

/**
 * VCH-1..6. Path A (standalone, from this page) and Path B (auto-
 * computed refund for a failed order, triggered from /admin/orders'
 * "Issue Voucher…" button) both land here for viewing. ADR-024
 * decision #9: the detail view (usage history, restore/commit trail)
 * follows the same "selected state on this page, no dynamic route"
 * pattern OrderDetailCards already established for /admin/orders —
 * this codebase has no [id]/page.tsx routes anywhere yet.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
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
import { Plus as PlusIcon } from "@primeicons/react/plus";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type Voucher,
  type VoucherIndexResponse,
  type VoucherRedemption,
  type VoucherShowResponse,
  listVouchers,
  getVoucher,
  createVoucher,
  mergeVouchers,
  downloadCashRefundProof,
} from "@/lib/vouchers";
import { listAffiliates } from "@/lib/affiliates";
import CreateVoucherModal, { type VoucherBrandOption } from "@/components/vouchers/CreateVoucherModal";
import MergeVouchersModal from "@/components/vouchers/MergeVouchersModal";
import VoucherRevokeModal from "@/components/vouchers/VoucherRevokeModal";
import VoucherCashRefundModal from "@/components/vouchers/VoucherCashRefundModal";
import MarketingVoucherSettingsCard from "@/components/vouchers/MarketingVoucherSettingsCard";

const STAT_CARDS: { key: keyof VoucherIndexResponse["stats"]; label: string }[] = [
  { key: "active", label: "Active" },
  { key: "total_issued", label: "Total Issued" },
  { key: "total_used", label: "Total Used" },
  { key: "expired", label: "Expired" },
];

function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString("en-MY", { dateStyle: "medium", timeStyle: "short" });
}

const statusSeverity: Record<Voucher["status"], "success" | "secondary" | "warn" | "danger" | "contrast"> = {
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

export default function VouchersPage() {
  const router = useRouter();
  // Read in an effect, not render body — see UserDropdown.tsx for why.
  const session = useClientSession();

  const [brands, setBrands] = useState<VoucherBrandOption[]>([]);
  const [isModalOpen, setIsModalOpen] = useState(false);
  // ADR-004 2026-11-12 addendum: revoke (gift credit only) and the cash refund are Super Admin actions.
  const isSuperAdmin = session?.role === "super_admin";
  const [revoking, setRevoking] = useState<Voucher | null>(null);
  const [isRefundOpen, setIsRefundOpen] = useState(false);

  // ADR-036 — only active, unexpired vouchers are ever selectable
  // (enforced by the checkbox itself, below, via `display_status`); the
  // server is still the real guard on same-customer/active/expiry.
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [isMergeModalOpen, setIsMergeModalOpen] = useState(false);

  const [selected, setSelected] = useState<VoucherShowResponse | null>(null);
  const [detailError, setDetailError] = useState<string | null>(null);

  const list = useListQuery(session ? "vouchers" : null, listVouchers);
  const data = list.data;
  const error = listErrorMessage(list.error, "Could not load vouchers.");
  const refresh = list.reload;

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }

    // ADR-060 PR-4d: brand list for the Create-Voucher picker. Only
    // active, non-deleted brands are scopable targets; ADR-153: our own brands only.
    listAffiliates()
      .then((res) => {
        setBrands(
          res.affiliates
            .filter((a) => a.status === "active" && a.deleted_at === null && a.is_owned)
            .map((a) => ({ id: a.id, business_name: a.business_name, is_primary: a.is_primary })),
        );
      })
      .catch(() => {
        /* the modal falls back to an empty picker; create will 422 until brands load */
      });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function handleCreate(values: Parameters<typeof createVoucher>[0]) {
    if (!session) return;
    await createVoucher(values);
    notify.success("Voucher created");
    setIsModalOpen(false);
    refresh();
  }

  function toggleSelected(voucherId: number) {
    setSelectedIds((prev) =>
      prev.includes(voucherId) ? prev.filter((id) => id !== voucherId) : [...prev, voucherId],
    );
  }

  async function handleMerge(values: Parameters<typeof mergeVouchers>[0]) {
    if (!session) return;
    await mergeVouchers(values);
    notify.success("Vouchers merged");
    setIsMergeModalOpen(false);
    setSelectedIds([]);
    refresh();
  }

  async function handleRevoked() {
    const revokedId = revoking?.id;
    setRevoking(null);
    if (selected && selected.voucher.id === revokedId) await openDetail(revokedId);
    refresh();
  }

  async function handleRefunded() {
    setIsRefundOpen(false);
    if (selected) await openDetail(selected.voucher.id);
  }

  /** Revoke is offered only for gift credit; a failed order's refund is the customer's own money. */
  function canRevoke(v: Voucher): boolean {
    return isSuperAdmin && v.status === "active" && v.source === "gift";
  }

  async function openDetail(voucherId: number) {
    if (!session) return;
    setDetailError(null);
    try {
      setSelected(await getVoucher(voucherId));
    } catch (err) {
      setDetailError(err instanceof ApiError ? err.message : "Could not load voucher details.");
    }
  }

  async function closeDetail() {
    setSelected(null);
    if (session) refresh();
  }

  const revokeModal = <VoucherRevokeModal voucher={revoking} onClose={() => setRevoking(null)} onRevoked={handleRevoked} />;

  if (selected) {
    const { voucher, stats } = selected;
    const canRefund = isSuperAdmin && voucher.source === "customer_cash" && voucher.display_status === "active" && voucher.remaining > 0;

    return (
      <div>
        <button
          type="button"
          onClick={closeDetail}
          className="mb-4 text-sm text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-white"
        >
          ← Back to vouchers
        </button>

        <div className="mb-6 flex items-start justify-between">
          <div>
            <h1 className="text-xl font-semibold text-gray-800 dark:text-white/90">{voucher.code}</h1>
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">Voucher Details</p>
          </div>
          <div className="flex items-center gap-2">
            {canRefund && (
              <Button size="small" severity="danger" onClick={() => setIsRefundOpen(true)}>
                Refund in cash
              </Button>
            )}
            {canRevoke(voucher) && (
              <Button size="small" severity="danger" onClick={() => setRevoking(voucher)}>
                Revoke
              </Button>
            )}
          </div>
        </div>

        {detailError && (
          <p className="mb-4 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">
            {detailError}
          </p>
        )}

        <div className="mb-6 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
          <h2 className="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">Voucher Information</h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Status</p>
              <Tag severity={statusSeverity[voucher.display_status]}>{voucher.display_status}</Tag>
            </div>
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Brand</p>
              <p className="text-theme-sm text-gray-800 dark:text-white/90">{voucher.affiliate?.business_name ?? "—"}</p>
            </div>
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Customer Email</p>
              <p className="text-theme-sm text-gray-800 dark:text-white/90">{voucher.customer_email}</p>
            </div>
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Customer Phone</p>
              <p className="text-theme-sm text-gray-800 dark:text-white/90">{voucher.customer_phone ?? "—"}</p>
            </div>
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Created</p>
              <p className="text-theme-sm text-gray-800 dark:text-white/90">{formatDate(voucher.created_at)}</p>
            </div>
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Expires</p>
              <p className="text-theme-sm text-gray-800 dark:text-white/90">
                {voucher.expires_at ? formatDate(voucher.expires_at) : "Never"}
              </p>
            </div>
            <div>
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">Source Order</p>
              <p className="text-theme-sm text-gray-800 dark:text-white/90">
                {voucher.source_order?.order_number ?? "—"}
              </p>
            </div>
          </div>
          <div className="mt-4">
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">Reason</p>
            <p className="mt-1 rounded-lg bg-gray-50 px-3 py-2 text-theme-sm text-gray-800 dark:bg-white/[0.03] dark:text-white/90">
              {voucher.reason}
            </p>
          </div>
        </div>

        {voucher.cash_refund && (
          <div className="mb-6 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
            <h2 className="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">Refunded by bank transfer</h2>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
              <div>
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">Amount</p>
                <p className="text-theme-sm font-medium text-gray-800 dark:text-white/90">{formatRm(voucher.cash_refund.amount_sen)}</p>
              </div>
              <div>
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">Sent on</p>
                <p className="text-theme-sm text-gray-800 dark:text-white/90">{voucher.cash_refund.transferred_on}</p>
              </div>
              <div>
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">Bank reference</p>
                <p className="text-theme-sm text-gray-800 dark:text-white/90">{voucher.cash_refund.bank_reference}</p>
              </div>
              <div>
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">To</p>
                <p className="text-theme-sm text-gray-800 dark:text-white/90">
                  {voucher.cash_refund.bank_account_holder} · {voucher.cash_refund.bank_name} {voucher.cash_refund.bank_account_no}
                </p>
              </div>
              <div>
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">Recorded by</p>
                <p className="text-theme-sm text-gray-800 dark:text-white/90">
                  {voucher.cash_refund.creator?.name ?? "—"} · {formatDate(voucher.cash_refund.created_at)}
                </p>
              </div>
              <div>
                <p className="text-theme-xs text-gray-500 dark:text-gray-400">Proof</p>
                <button
                  type="button"
                  className="text-theme-sm text-brand-500 hover:text-brand-600 dark:text-brand-400"
                  onClick={() => downloadCashRefundProof(voucher).catch((err: unknown) => notify.stickyError("Could not download the proof", err instanceof ApiError ? err.message : undefined))}
                >
                  Download
                </button>
              </div>
            </div>
            <p className="mt-4 rounded-lg bg-gray-50 px-3 py-2 text-theme-sm text-gray-800 dark:bg-white/[0.03] dark:text-white/90">{voucher.cash_refund.reason}</p>
          </div>
        )}

        {voucher.revoked_at && (
          <p className="mb-6 rounded-2xl border border-gray-200 bg-white p-4 text-theme-sm text-gray-700 dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-300">
            Revoked {formatDate(voucher.revoked_at)}
            {voucher.revoked_by ? ` by ${voucher.revoked_by.name}` : ""}
            {voucher.revoked_reason ? `: ${voucher.revoked_reason}` : " (no reason recorded)"}
          </p>
        )}

        {(voucher.merges_as_target.length > 0 || voucher.merge_as_source) && (
          <div className="mb-6 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-white/[0.03]">
            <h2 className="mb-4 text-base font-semibold text-gray-800 dark:text-white/90">Merge History</h2>
            {voucher.merge_as_source && (
              <p className="mb-3 text-theme-sm text-gray-700 dark:text-gray-300">
                Merged into <span className="font-medium">{voucher.merge_as_source.target_voucher?.code ?? "—"}</span>
              </p>
            )}
            {voucher.merges_as_target.length > 0 && (
              <div>
                <p className="mb-2 text-theme-xs text-gray-500 dark:text-gray-400">Consolidated from:</p>
                <ul className="space-y-2">
                  {voucher.merges_as_target.map((m) => (
                    <li key={m.id} className="text-theme-sm text-gray-700 dark:text-gray-300">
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
          <div className="mb-6 space-y-2 rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03]">
            {voucher.customer_notifications.map((n) => (
              <p key={n.id} className="flex flex-wrap items-center gap-2 text-theme-sm text-gray-700 dark:text-gray-300">
                <span className="font-medium">Customer WhatsApp</span>
                <Tag severity={n.status === "sent" ? "success" : n.status === "failed" ? "danger" : n.status === "skipped" ? "warn" : "info"}>
                  {n.status}
                </Tag>
                <span className="text-gray-500 dark:text-gray-400">{n.phone ?? "no phone"}</span>
                <span className="text-theme-xs text-ink-subtle">
                  {n.status === "sent" && n.sent_at ? formatDate(n.sent_at) : (n.error ?? "Waiting to send")}
                </span>
              </p>
            ))}
          </div>
        )}

        <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-6">
          {DETAIL_STAT_CARDS.map(({ key, label, isRm }) => (
            <div key={key} className="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03]">
              <p className="text-theme-xs text-gray-500 dark:text-gray-400">{label}</p>
              <p className="mt-1 text-lg font-semibold text-gray-800 dark:text-white/90">
                {isRm ? formatRm(stats[key]) : key === "success_rate" ? `${stats[key]}%` : stats[key]}
              </p>
            </div>
          ))}
        </div>

        <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
          <div className="border-b border-gray-100 px-5 py-3 dark:border-gray-800">
            <h2 className="text-base font-semibold text-gray-800 dark:text-white/90">Usage History</h2>
          </div>
          <div className="max-w-full overflow-x-auto">
            <DataTable data={voucher.redemptions} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Order</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Amount</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Status</DataTableTHeadCell>
                      <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Date</DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                    {({ item }) => {
                      const r = item as unknown as VoucherRedemption;

                      return (
                        <DataTableRow key={r.id}>
                          <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-gray-800 dark:text-white/90">
                            {r.order?.order_number ?? `order #${r.order_id}`}
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400">
                            -{formatRm(r.amount)}
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm">
                            <Tag severity={redemptionStatusSeverity[r.status]}>{r.status}</Tag>
                          </DataTableCell>
                          <DataTableCell className="px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400">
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
              <p className="p-6 text-center text-sm text-gray-500 dark:text-gray-400">Not used yet.</p>
            )}
          </div>
        </div>

        {revokeModal}
        <VoucherCashRefundModal
          isOpen={isRefundOpen}
          onClose={() => setIsRefundOpen(false)}
          voucher={voucher}
          sourceOrders={selected.refund_source_orders}
          onRefunded={handleRefunded}
        />
      </div>
    );
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-gray-800 dark:text-white/90">Vouchers</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Create and manage customer store-credit vouchers.
          </p>
        </div>
        <div className="flex items-center gap-3">
          {selectedIds.length >= 2 && (
            <Button size="small" variant="outlined" onClick={() => setIsMergeModalOpen(true)}>
              Merge Selected ({selectedIds.length})
            </Button>
          )}
          <Button size="small" onClick={() => setIsModalOpen(true)}>
            <PlusIcon />
            Create Voucher
          </Button>
        </div>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">
          {error}
        </p>
      )}

      {isSuperAdmin && data?.marketing && (
        <div className="mb-6">
          <MarketingVoucherSettingsCard key={JSON.stringify(data.marketing)} settings={data.marketing} onSaved={refresh} />
        </div>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {STAT_CARDS.map(({ key, label }) => (
          <div key={key} className="rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-white/[0.03]">
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">{label}</p>
            <p className="mt-1 text-lg font-semibold text-gray-800 dark:text-white/90">
              {data?.stats[key]?.count ?? 0}
            </p>
            <p className="text-theme-xs text-gray-500 dark:text-gray-400">
              {formatRm(data?.stats[key]?.total ?? 0)}
            </p>
          </div>
        ))}
      </div>

      <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={data?.vouchers ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">{null}</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Code</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Brand</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Customer</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Amount</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Remaining</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {({ item }) => {
                    const v = item as unknown as Voucher;

                    return (
                      <DataTableRow key={v.id}>
                        <DataTableCell className="px-5 py-4">
                          {v.display_status === "active" && (
                            <input
                              type="checkbox"
                              checked={selectedIds.includes(v.id)}
                              onChange={() => toggleSelected(v.id)}
                              aria-label={`Select ${v.code} for merge`}
                            />
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-gray-800 dark:text-white/90">
                          <button
                            type="button"
                            className="hover:text-brand-500 dark:hover:text-brand-400"
                            onClick={() => openDetail(v.id)}
                          >
                            {v.code}
                          </button>
                          {v.order_id && (
                            <span className="ml-2 text-theme-xs text-ink-subtle">order #{v.order_id}</span>
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400">{v.affiliate?.business_name ?? "—"}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400">{v.customer_email}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400">{formatRm(v.amount)}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400">{formatRm(v.remaining)}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={statusSeverity[v.display_status]}>{v.display_status}</Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex items-center gap-3">
                            <button
                              type="button"
                              className="text-brand-500 hover:text-brand-600 dark:text-brand-400"
                              onClick={() => openDetail(v.id)}
                            >
                              View
                            </button>
                            {canRevoke(v) && (
                              <Button size="small" severity="danger" onClick={() => setRevoking(v)}>
                                Revoke
                              </Button>
                            )}
                          </div>
                        </DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>

          {data?.vouchers.length === 0 && (
            <p className="p-6 text-center text-sm text-gray-500 dark:text-gray-400">No vouchers yet.</p>
          )}
        </div>
      </div>

      {revokeModal}
      <CreateVoucherModal isOpen={isModalOpen} onClose={() => setIsModalOpen(false)} onSubmit={handleCreate} brands={brands} marketing={data?.marketing ?? null} />
      <MergeVouchersModal
        isOpen={isMergeModalOpen}
        vouchers={data?.vouchers.filter((v) => selectedIds.includes(v.id)) ?? []}
        onClose={() => setIsMergeModalOpen(false)}
        onSubmit={handleMerge}
      />
    </div>
  );
}
