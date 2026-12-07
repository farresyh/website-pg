"use client";

/** ADR-110 PR-B — one settlement batch's own matched/unmatched transactions, for whichever gateway paid it out. */

import { useEffect, useState } from "react";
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
import { KpiCard, Pending } from "@/components/reports/ReportKit";
import { ErrorNote, PageHeader, Pager, TD, TD_NUM, TH, TH_NUM, TableCard } from "@/components/accounting/kit";
import { rmAccounting } from "@/components/accounting/summaryLines";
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

function rm(sen: number): string {
  return rmAccounting(sen);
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
    return <ErrorNote>{error}</ErrorNote>;
  }

  if (!session || !settlement || !transactions) {
    return <Pending error={null} />;
  }

  const STATUS = { pending: "Pending", matched: "Matched", variance: "Has a difference" } as const;

  return (
    <div className="space-y-5">
      <PageHeader
        title={`Settlement ${settlement.date_from} → ${settlement.date_to}`}
        back={{ href: `/admin/accounting/settlements?gateway=${settlement.gateway}`, label: `${gatewayName} settlements` }}
        actions={
          settlement.file_path ? (
            <Button size="small" variant="outlined" onClick={() => downloadSettlementFile(settlement).catch(() => setFileError("Could not download the file."))}>
              Download original file
            </Button>
          ) : undefined
        }
      >
        From {settlement.original_filename}.
      </PageHeader>

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <KpiCard label="Our records (net)" value={rm(settlement.matched_net_sen)} sub="The payments here it matched" />
        <KpiCard label={`${gatewayName}'s file (net)`} value={rm(settlement.file_net_sen)} sub="What the gateway says it paid out" />
        <KpiCard label="Status" value={STATUS[settlement.status]} sub={settlement.status === "variance" ? "The rows tagged in red below differ" : "Worked out on upload, never edited"} />
      </div>

      {!settlement.file_path && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-surface p-4 text-theme-sm shadow-xs">
          <span className="text-ink-muted">
            No original file kept (uploaded before files were stored). Attach {gatewayName}&apos;s original export: it is
            accepted only if its dates and totals match this settlement.
          </span>
          <label className="cursor-pointer rounded-md border border-border-strong px-3 py-1.5 font-medium text-ink hover:bg-subtle">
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
        </div>
      )}
      {fileError && <ErrorNote>{fileError}</ErrorNote>}

      {paidButNotSettled.length > 0 && (
        <div className="rounded-lg bg-warning-surface p-4 text-theme-sm text-warning-ink">
          <p className="font-medium">{paidButNotSettled.length} paid here, not settled yet: likely why our figure is higher</p>
          <p className="mt-1">
            {gatewayName} pays out a few days after a payment. These were charged inside this window but hadn&apos;t yet
            appeared in a settlement when this one was recorded. Not a discrepancy: they should show up in a later
            settlement once {gatewayName} pays them out.
          </p>
          <ul className="mt-2 space-y-1">
            {paidButNotSettled.map((row) => (
              <li key={row.reference} className="flex justify-between gap-4">
                <span>{row.reference}</span>
                <span className="tabular-nums">{rm(row.amount_sen)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      {settledButUnpaid.length > 0 && (
        <div className="rounded-lg bg-danger-surface p-4 text-theme-sm text-danger-ink">
          <p className="font-medium">
            {settledButUnpaid.length} settled by {gatewayName} but not paid here
          </p>
          <p className="mt-1">
            {gatewayName} paid these out, but the order, membership or top-up here is not marked paid (usually a payment
            that arrived after it had ended, with its webhook lost). Use Re-check with {gatewayName} on each tagged row: it
            records the payment the same way the webhook would. Don&apos;t credit the balance by hand, or a late webhook
            would credit it twice.
          </p>
        </div>
      )}

      <div>
        <TableCard>
          <DataTable data={transactions.data} dataKey="id">
            <DataTableTableContainer>
              <DataTableTable>
                <DataTableTHead className="border-b border-border">
                  <DataTableTHeadRow>
                    <DataTableTHeadCell className={TH}>Transaction ID</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Matched to</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Amount</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Fee</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH_NUM}>Net</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Acquirer</DataTableTHeadCell>
                    <DataTableTHeadCell className={TH}>Settled on</DataTableTHeadCell>
                  </DataTableTHeadRow>
                </DataTableTHead>
                <DataTableTBody className="divide-y divide-border">
                  {({ item }) => {
                    const t = item as unknown as SettledTransaction;
                    const grossMismatch = t.local_gross_sen !== null && t.local_gross_sen !== t.amount_sen;
                    return (
                      <DataTableRow key={t.id}>
                        <DataTableCell className="px-5 py-3.5 font-mono text-theme-xs text-ink">{t.transaction_id}</DataTableCell>
                        <DataTableCell className={TD}>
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
                        <DataTableCell className={TD_NUM}>{rm(t.amount_sen)}</DataTableCell>
                        <DataTableCell className={TD_NUM}>{rm(t.fee_sen)}</DataTableCell>
                        <DataTableCell className={TD_NUM}>{rm(t.net_amount_sen)}</DataTableCell>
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
            <p className="px-5 py-6 text-center text-theme-sm text-ink-muted">No transactions recorded for this settlement.</p>
          )}
        </TableCard>
        <Pager page={page} lastPage={transactions.last_page} total={transactions.total} onPage={setPage} />
      </div>
    </div>
  );
}
