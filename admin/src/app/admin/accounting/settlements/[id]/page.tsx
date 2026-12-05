"use client";

/** ADR-110 PR-B — one settlement batch's own matched/unmatched transactions, for whichever gateway paid it out. */

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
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
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  type PaymentSettlement,
  type SettledTransaction,
  type Paginated,
  type PaidButNotSettledRow,
  getPaymentSettlement,
  downloadSettlementFile,
  attachSettlementFile,
  recheckSettledTransaction,
} from "@/lib/payment-settlements";

const TH = "px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400";
const TD = "px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400";

function rm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

export default function PaymentSettlementDetailPage() {
  const router = useRouter();
  const session = useClientSession();
  const params = useParams<{ id: string }>();
  const settlementId = Number(params.id);

  const [settlement, setSettlement] = useState<PaymentSettlement | null>(null);
  const [gatewayName, setGatewayName] = useState("");
  const [transactions, setTransactions] = useState<Paginated<SettledTransaction> | null>(null);
  const [paidButNotSettled, setPaidButNotSettled] = useState<PaidButNotSettledRow[]>([]);
  const [settledButUnpaid, setSettledButUnpaid] = useState<number[]>([]);
  const [rechecking, setRechecking] = useState<number | null>(null);
  const [reload, setReload] = useState(0);
  const [page, setPage] = useState(1);
  const [error, setError] = useState<string | null>(null);
  const [fileError, setFileError] = useState<string | null>(null);
  const [attaching, setAttaching] = useState(false);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    getPaymentSettlement(settlementId, page)
      .then((res) => {
        setSettlement(res.settlement);
        setGatewayName(res.gateway_name);
        setTransactions(res.transactions);
        setPaidButNotSettled(res.paid_but_not_settled);
        setSettledButUnpaid(res.settled_but_unpaid);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load this settlement."));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [settlementId, page, reload]);

  // ADR-135 decision 13: the record's own paid seam decides; the list is re-read after.
  async function recheck(transactionId: number) {
    setRechecking(transactionId);
    try {
      const result = await recheckSettledTransaction(transactionId);
      const paidNow = result.outcome === "applied" || result.outcome === "flagged_for_review" || result.outcome === "already_paid";
      if (paidNow) notify.success(`Re-checked with ${gatewayName}`, result.message);
      else notify.stickyError(`Re-checked with ${gatewayName}`, result.message);
      setReload((n) => n + 1);
    } catch (err: unknown) {
      notify.stickyError(`Re-check with ${gatewayName} failed`, err instanceof ApiError ? err.message : "Could not re-check this payment.");
    } finally {
      setRechecking(null);
    }
  }

  async function attach(file: File) {
    setAttaching(true);
    setFileError(null);
    try {
      setSettlement(await attachSettlementFile(settlementId, file));
    } catch (err: unknown) {
      setFileError(err instanceof ApiError ? err.message : "Could not attach this file.");
    } finally {
      setAttaching(false);
    }
  }

  if (error) {
    return <p className="rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>;
  }

  if (!session || !settlement || !transactions) {
    return <p className="text-sm text-gray-500 dark:text-gray-400">Loading…</p>;
  }

  return (
    <div>
      <div className="mb-6">
        <Link href={`/admin/accounting/settlements?gateway=${settlement.gateway}`} className="text-theme-sm text-brand-500 hover:underline">
          ← Back to {gatewayName} settlements
        </Link>
        <h1 className="mt-2 text-xl font-semibold text-gray-800 dark:text-white/90">
          Settlement {settlement.date_from} → {settlement.date_to}
        </h1>
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
          From {settlement.original_filename}. Matched net {rm(settlement.matched_net_sen)}, {gatewayName}&apos;s own
          figure is net {rm(settlement.file_net_sen)}.
        </p>
        <div className="mt-3 flex flex-wrap items-center gap-3 text-theme-sm">
          {settlement.file_path ? (
            <Button size="small" variant="outlined" onClick={() => downloadSettlementFile(settlement).catch(() => setFileError("Could not download the file."))}>
              Download original file
            </Button>
          ) : (
            <>
              <span className="text-gray-500 dark:text-gray-400">
                No original file kept (uploaded before files were stored). Attach {gatewayName}&apos;s original export: it is
                accepted only if its dates and totals match this settlement.
              </span>
              <label className="cursor-pointer rounded-lg border border-gray-300 px-3 py-1.5 font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/[0.03]">
                {attaching ? "Attaching…" : "Attach original file"}
                <input
                  type="file"
                  accept=".xlsx"
                  className="sr-only"
                  disabled={attaching}
                  onChange={(e) => {
                    const file = e.target.files?.[0];
                    e.target.value = "";
                    if (file) void attach(file);
                  }}
                />
              </label>
            </>
          )}
        </div>
        {fileError && (
          <p className="mt-2 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{fileError}</p>
        )}
      </div>

      {paidButNotSettled.length > 0 && (
        <div className="mb-6 rounded-lg bg-warning-50 p-4 text-theme-sm dark:bg-warning-500/15">
          <p className="font-medium text-warning-600 dark:text-warning-400">
            {paidButNotSettled.length} paid-but-not-yet-settled — likely why Expected Net is higher than File/Bank
          </p>
          <p className="mt-1 text-warning-600 dark:text-warning-400">
            {gatewayName} pays out a few days after a payment — these were charged inside this window but hadn&apos;t
            yet appeared in a settlement when this one was recorded. Not a discrepancy: they should show up in a later
            settlement once {gatewayName} pays them out.
          </p>
          <ul className="mt-2 space-y-1">
            {paidButNotSettled.map((row) => (
              <li key={row.reference} className="flex justify-between text-warning-600 dark:text-warning-400">
                <span>{row.reference}</span>
                <span>{rm(row.amount_sen)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {settledButUnpaid.length > 0 && (
        <div className="mb-6 rounded-lg bg-error-50 p-4 text-theme-sm dark:bg-error-500/15">
          <p className="font-medium text-error-600 dark:text-error-400">
            {settledButUnpaid.length} settled by {gatewayName} but not paid here
          </p>
          <p className="mt-1 text-error-600 dark:text-error-400">
            {gatewayName} paid these out, but the order, membership or top-up here is not marked paid (usually a payment
            that arrived after it had ended, with its webhook lost). Use Re-check with {gatewayName} on each tagged row: it
            records the payment the same way the webhook would. Don&apos;t credit the balance by hand, or a late
            webhook would credit it twice.
          </p>
        </div>
      )}

      <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
        <div className="max-w-full overflow-x-auto">
          <DataTable data={transactions.data} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={TH}>Transaction ID</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Matched To</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Amount</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Fee</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Net</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Acquirer</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Settled On</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {({ item }) => {
                    const t = item as unknown as SettledTransaction;
                    const grossMismatch = t.local_gross_sen !== null && t.local_gross_sen !== t.amount_sen;
                    return (
                      <DataTableRow key={t.id}>
                        <DataTableCell className="px-5 py-4 font-mono text-theme-xs text-gray-800 dark:text-white/90">{t.transaction_id}</DataTableCell>
                        <DataTableCell className="px-5 py-4">
                          {t.matched_type === null ? (
                            <Tag severity="warn">unmatched</Tag>
                          ) : settledButUnpaid.includes(t.id) ? (
                            <div className="flex flex-wrap items-center gap-2">
                              <Tag severity="danger">
                                {t.matched_type.replace(/_/g, " ")} #{t.matched_id} — settled but not paid here
                              </Tag>
                              <Button size="small" variant="outlined" disabled={rechecking !== null} onClick={() => void recheck(t.id)}>
                                {rechecking === t.id ? "Checking…" : `Re-check with ${gatewayName}`}
                              </Button>
                            </div>
                          ) : grossMismatch ? (
                            <Tag severity="danger">
                              {t.matched_type.replace(/_/g, " ")} #{t.matched_id} — gross {rm(t.local_gross_sen ?? 0)} vs file {rm(t.amount_sen)}
                            </Tag>
                          ) : (
                            <Tag severity="success">{t.matched_type.replace(/_/g, " ")} #{t.matched_id}</Tag>
                          )}
                        </DataTableCell>
                        <DataTableCell className={TD}>{rm(t.amount_sen)}</DataTableCell>
                        <DataTableCell className={TD}>{rm(t.fee_sen)}</DataTableCell>
                        <DataTableCell className={TD}>{rm(t.net_amount_sen)}</DataTableCell>
                        <DataTableCell className={TD}>{t.acquirer}</DataTableCell>
                        <DataTableCell className={TD}>{t.settled_on}</DataTableCell>
                      </DataTableRow>
                    );
                  }}
                </DataTableTBody>
              </DataTableTable>
            </DataTableTableContainer>
          </DataTable>
          {transactions.data.length === 0 && (
            <p className="px-5 py-6 text-center text-theme-sm text-ink-subtle">No transactions recorded for this settlement.</p>
          )}
        </div>
      </div>

      {transactions.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-theme-sm text-gray-500 dark:text-gray-400">
          <span>
            Page {transactions.current_page} of {transactions.last_page} ({transactions.total} total)
          </span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
              Previous
            </Button>
            <Button
              size="small"
              variant="outlined"
              disabled={page >= transactions.last_page}
              onClick={() => setPage((p) => p + 1)}
            >
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}
