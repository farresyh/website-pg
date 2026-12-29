"use client";

/**
 * ADR-083 decision 9 — Transaction Register: read-only, "nothing is
 * ever lost" view across paid orders, supplier funding transfers,
 * supplier REFUND entries, Path-B vouchers, and (2026-09-28 addendum)
 * supplier-transfer corrections, plus a CSV export. Under
 * `/admin/accounting` alongside the Funding Ledger screen (PR-1) — same
 * bookkeeping-not-supplier-integration placement.
 *
 * 2026-09-28 addendum: real backend pagination (was every matching row,
 * unbounded) + a `type` filter + a voided-row tag (figures stay the
 * real originally-recorded ones, never zeroed — the reversal is its own
 * `supplier_adjustment` row).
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
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { rmAccounting } from "@/components/accounting/summaryLines";
import { ErrorNote, PageHeader, Pager, TD, TD_NUM, TD_STRONG, TH, TH_NUM } from "@/components/accounting/kit";
import { Pending } from "@/components/reports/ReportKit";
import { OptionSelect } from "@/components/ui/option-select";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { todayInKL } from "@/lib/date-range";
import {
  getTransactionRegister,
  exportTransactionRegister,
  type TransactionRegisterRow,
  type TransactionRegisterFilters,
} from "@/lib/transaction-register";
import { waitingText } from "@/lib/accounting-task";
import type { Paginated } from "@/lib/payment-settlements";

const typeSeverity: Record<TransactionRegisterRow["type"], "info" | "success" | "warn" | "secondary"> = {
  order: "info",
  order_recognised: "info",
  order_profit_correction: "warn",
  supplier_transfer: "success",
  supplier_refund: "warn",
  voucher_issued: "secondary",
  voucher_cash_refund: "warn",
  supplier_adjustment: "secondary",
  membership_payment: "info",
  reseller_wallet_topup: "success",
  reseller_wallet_refund: "warn",
  reseller_wallet_manual_credit: "success",
  reseller_wallet_closure: "warn",
  reseller_rebate: "secondary",
  reseller_rebate_forfeit: "secondary",
  affiliate_voucher_issued: "secondary",
  affiliate_voucher_returned: "secondary",
  withdrawal_payout: "warn",
};

const typeLabel: Record<TransactionRegisterRow["type"], string> = {
  order: "Order",
  order_recognised: "Order recognised",
  order_profit_correction: "Order profit correction",
  supplier_transfer: "Supplier transfer",
  supplier_refund: "Supplier refund",
  voucher_issued: "Voucher issued",
  voucher_cash_refund: "Voucher refunded in cash",
  supplier_adjustment: "Supplier adjustment",
  membership_payment: "Membership payment",
  reseller_wallet_topup: "Reseller wallet top-up",
  reseller_wallet_refund: "Reseller wallet refund",
  reseller_wallet_manual_credit: "Reseller balance credited by hand",
  reseller_wallet_closure: "Reseller account closed (refund)",
  reseller_rebate: "Reseller rebate claimed",
  reseller_rebate_forfeit: "Reseller rebate forfeited",
  affiliate_voucher_issued: "Affiliate-paid voucher issued",
  affiliate_voucher_returned: "Affiliate-paid voucher returned",
  withdrawal_payout: "Withdrawal payout",
};

function formatRm(sen: number | null): string {
  return sen === null ? "—" : rmAccounting(sen);
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString("en-MY", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
}

export default function TransactionRegisterPage() {
  const router = useRouter();
  const session = useClientSession();
  const [page, setPage] = useState<Paginated<TransactionRegisterRow> | null>(null);
  const [pageNo, setPageNo] = useState(1);
  const [error, setError] = useState<string | null>(null);
  // One month first: every page is built from all the rows in the range. Clear From to read it all.
  const [filters, setFilters] = useState<TransactionRegisterFilters>(() => ({ from: `${todayInKL().slice(0, 7)}-01` }));
  const [exporting, setExporting] = useState(false);
  const [waiting, setWaiting] = useState<string | null>(null);

  function refresh(f: TransactionRegisterFilters, p: number) {
    return getTransactionRegister({ ...f, page: p })
      .then(setPage)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the transaction register."));
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    refresh(filters, 1);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function handleFilter() {
    if (!session) return;
    setPageNo(1);
    refresh(filters, 1);
  }

  function handlePageChange(p: number) {
    if (!session) return;
    setPageNo(p);
    refresh(filters, p);
  }

  async function handleExport() {
    if (!session) return;
    setExporting(true);
    setError(null);
    try {
      await exportTransactionRegister(filters, { onWait: (task) => setWaiting(waitingText(task)) });
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Export failed.");
    } finally {
      setExporting(false);
      setWaiting(null);
    }
  }

  if (error && !page) {
    return <ErrorNote>{error}</ErrorNote>;
  }

  if (!session || !page) {
    return <Pending error={null} />;
  }

  return (
    <div>
      <PageHeader
        title="Transaction Register"
        back={{ href: "/admin/accounting", label: "Accounting" }}
        actions={
          <Button variant="outlined" size="small" disabled={exporting} onClick={handleExport}>
            {exporting ? "Exporting…" : "Export CSV"}
          </Button>
        }
      >
        Sales, supplier top-ups and refunds, membership, wallet and payout money, corrections and compensation vouchers.
        Expenses, director loans and share capital are in the Envelope Ledger; the accountant needs both.
      </PageHeader>
      {waiting && <p role="status" className="mb-4 rounded-lg bg-info-surface px-4 py-3 text-theme-sm text-info-ink">{waiting} Keep this page open for the download.</p>}

      <div className="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs">
        <div>
          <Label htmlFor="txn_from">From</Label>
          <Input id="txn_from" type="date" value={filters.from ?? ""} onChange={(e) => setFilters((f) => ({ ...f, from: e.target.value || undefined }))} />
        </div>
        <div>
          <Label htmlFor="txn_to">To</Label>
          <Input id="txn_to" type="date" value={filters.to ?? ""} onChange={(e) => setFilters((f) => ({ ...f, to: e.target.value || undefined }))} />
        </div>
        <div>
          <Label htmlFor="txn_type">Type</Label>
          <OptionSelect
            id="txn_type"
            className="min-w-[14rem]"
            placeholder="All"
            value={filters.type ?? ""}
            onChange={(v) => setFilters((f) => ({ ...f, type: (v || undefined) as TransactionRegisterRow["type"] | undefined }))}
            options={[{ value: "", label: "All" }, ...(Object.keys(typeLabel) as TransactionRegisterRow["type"][]).map((t) => ({ value: t, label: typeLabel[t] }))]}
          />
        </div>
        <Button size="small" onClick={handleFilter}>Filter</Button>
      </div>

      {error && (
        <ErrorNote className="mb-4">{error}</ErrorNote>
      )}

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={page.data} dataKey="reference">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={TH}>Date</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Type</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Reference</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Description</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Gross</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Fee</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM} title="The cost the order's profit used: the supplier's price at what our deposit cost (ADR-134). Rows marked (market) are older orders costed at the market mid-rate; the Monthly Summary's bridge ties them to COGS.">Cost</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Net</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Foreign amount</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const r = item as unknown as TransactionRegisterRow;
                    const isVoided = r.status === "voided";
                    return (
                      <DataTableRow key={r.reference + r.date}>
                        <DataTableCell className={`${TD} whitespace-nowrap`}>{formatDate(r.date)}</DataTableCell>
                        <DataTableCell className={`${TD} whitespace-nowrap`}>
                          <Tag severity={typeSeverity[r.type]}>{typeLabel[r.type]}</Tag>
                        </DataTableCell>
                        <DataTableCell className={`${TD_STRONG} whitespace-nowrap`}>{r.reference}</DataTableCell>
                        <DataTableCell className={TD}>
                          {r.description}
                          {r.funding_source === "reseller_wallet" && (
                            <Tag severity="secondary" className="ml-2">Wallet-funded</Tag>
                          )}
                        </DataTableCell>
                        <DataTableCell className={`${TD_NUM} ${isVoided ? "line-through" : ""}`}>{formatRm(r.gross_sen)}</DataTableCell>
                        <DataTableCell className={`${TD_NUM} ${isVoided ? "line-through" : ""}`}>{formatRm(r.fee_sen)}</DataTableCell>
                        <DataTableCell className={TD_NUM}>{formatRm(r.cost_sen)}{r.cost_rate === "market" && <span className="ml-1 text-theme-xs text-ink-muted">(market)</span>}</DataTableCell>
                        <DataTableCell className={TD_NUM}>
                          <span className={isVoided ? "text-ink-muted line-through" : ""}>
                            {formatRm(r.net_sen)}
                          </span>
                          {isVoided && <Tag severity="danger" className="ml-2">Voided</Tag>}
                        </DataTableCell>
                        <DataTableCell className={TD}>{r.amount_foreign ? `${r.currency} ${r.amount_foreign}` : "—"}</DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {page.data.length === 0 && (
            <p className="px-5 py-6 text-center text-theme-sm text-ink-muted">No transactions in this range.</p>
          )}
        </div>
      </div>

      <Pager page={pageNo} lastPage={page.last_page} total={page.total} onPage={handlePageChange} />
    </div>
  );
}
