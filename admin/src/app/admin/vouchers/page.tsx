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
  type VoucherShowResponse,
  listVouchers,
  getVoucher,
  createVoucher,
  mergeVouchers,
} from "@/lib/vouchers";
import { listAffiliates } from "@/lib/affiliates";
import { ChargeNote } from "@/components/ui/charge-note";
import CreateVoucherModal, { type VoucherBrandOption } from "@/components/vouchers/CreateVoucherModal";
import MergeVouchersModal from "@/components/vouchers/MergeVouchersModal";
import VoucherRevokeModal from "@/components/vouchers/VoucherRevokeModal";
import VoucherCashRefundModal from "@/components/vouchers/VoucherCashRefundModal";
import VoucherDetailView, { statusSeverity } from "@/components/vouchers/VoucherDetailView";
import MarketingVoucherSettingsCard from "@/components/vouchers/MarketingVoucherSettingsCard";
import { formatRm } from "@/lib/money";

const STAT_CARDS: { key: keyof VoucherIndexResponse["stats"]; label: string }[] = [
  { key: "active", label: "Active" },
  { key: "total_issued", label: "Total Issued" },
  { key: "total_used", label: "Total Used" },
  { key: "expired", label: "Expired" },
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
    // active, non-deleted brands are scopable targets; an affiliate's own is a Super Admin's (ADR-158).
    listAffiliates()
      .then((res) => {
        setBrands(
          res.affiliates
            .filter((a) => a.status === "active" && a.deleted_at === null && (a.is_owned || s.role === "super_admin"))
            .map((a) => ({ id: a.id, business_name: a.business_name, is_primary: a.is_primary, is_owned: a.is_owned })),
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
    setDetailError(null);
    if (session) refresh();
  }

  const revokeModal = <VoucherRevokeModal voucher={revoking} onClose={() => setRevoking(null)} onRevoked={handleRevoked} />;

  if (selected) {
    const { voucher } = selected;

    return (
      <>
        <VoucherDetailView
          detail={selected}
          error={detailError}
          canRefund={isSuperAdmin && voucher.can_cash_refund}
          canRevoke={canRevoke(voucher)}
          onBack={closeDetail}
          onRefund={() => setIsRefundOpen(true)}
          onRevoke={() => setRevoking(voucher)}
        />

        {revokeModal}
        <VoucherCashRefundModal
          isOpen={isRefundOpen}
          onClose={() => setIsRefundOpen(false)}
          voucher={voucher}
          sourceOrders={selected.refund_source_orders}
          onRefunded={handleRefunded}
        />
      </>
    );
  }

  return (
    <div>
      <div className="mb-6 flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Vouchers</h1>
          <p className="mt-1 text-sm text-ink-muted">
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

      {(detailError ?? error) && (
        <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">
          {detailError ?? error}
        </p>
      )}

      {isSuperAdmin && data?.marketing && (
        <div className="mb-6">
          <MarketingVoucherSettingsCard key={JSON.stringify(data.marketing)} settings={data.marketing} onSaved={refresh} />
        </div>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {STAT_CARDS.map(({ key, label }) => (
          <div key={key} className="rounded-lg border border-border bg-surface shadow-xs p-4">
            <p className="text-theme-xs text-ink-muted">{label}</p>
            <p className="mt-1 text-lg font-semibold text-ink">
              {data?.stats[key]?.count ?? 0}
            </p>
            <p className="text-theme-xs text-ink-muted">
              {formatRm(data?.stats[key]?.total ?? 0)}
            </p>
          </div>
        ))}
      </div>

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={data?.vouchers ?? []} dataKey="id" loading={list.loading}>
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">{null}</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Code</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Brand</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Customer</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Amount</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Remaining</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Status</DataTableTHeadCell>
                    <DataTableTHeadCell className="px-5 py-3 text-start text-theme-xs font-medium text-ink-muted">Actions</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const v = item as unknown as Voucher;

                    return (
                      <DataTableRow key={v.id}>
                        <DataTableCell className="px-5 py-4">
                          {v.display_status === "active" && v.charged_affiliate_id === null && (
                            <input
                              type="checkbox"
                              className="accent-cyan-600"
                              checked={selectedIds.includes(v.id)}
                              onChange={() => toggleSelected(v.id)}
                              aria-label={`Select ${v.code} for merge`}
                            />
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-ink">
                          <button
                            type="button"
                            className="hover:text-cyan-ink"
                            onClick={() => openDetail(v.id)}
                          >
                            {v.code}
                          </button>
                          {v.order_id && (
                            <span className="ml-2 text-theme-xs text-ink-subtle">order #{v.order_id}</span>
                          )}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {v.affiliate?.business_name ?? "—"}
                          {v.charged_affiliate_id !== null && <p className="text-theme-xs text-ink-subtle">Paid by the affiliate</p>}
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">{v.customer_email}</DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {formatRm(v.amount)}
                          <ChargeNote label="Customer's" value={v.charge?.amount} />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm text-ink-muted">
                          {formatRm(v.remaining)}
                          <ChargeNote label="Customer's" value={v.charge?.remaining} />
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <Tag severity={statusSeverity[v.display_status]}>{v.display_status}</Tag>
                        </DataTableCell>
                        <DataTableCell className="px-5 py-4 text-theme-sm">
                          <div className="flex items-center gap-3">
                            <button
                              type="button"
                              className="text-cyan-ink hover:text-cyan-ink"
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
            <p className="p-6 text-center text-sm text-ink-muted">No vouchers yet.</p>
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
