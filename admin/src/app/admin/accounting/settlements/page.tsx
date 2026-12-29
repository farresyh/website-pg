"use client";

/**
 * ADR-110 PR-B, fills ADR-083 decision 7 — "CHIP Settlements". Upload
 * CHIP's own dashboard `.xlsx` export; the backend matches every
 * transaction against orders/membership subscriptions/reseller wallet
 * top-ups and never re-counts an already-reconciled one (this ADR's
 * own addendum — a re-uploaded or date-overlapping file is safe).
 *
 * 2026-09-28 addendum: a "View by: Upload Window | Date Range" toggle —
 * the per-window table below always existed, but there was no way to
 * see matched transactions across an arbitrary date range spanning
 * multiple upload windows. Date-range mode queries
 * `chip_settled_transactions` directly (already dedup-safe per ADR-110,
 * so a cross-window read carries no double-count risk) and links each
 * row back to its own upload window.
 */

import { Suspense, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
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
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { Tabs, TabsIndicator, TabsList, TabsTab } from "@/components/ui/tabs";
import { KpiCard, Pending, SegmentedControl } from "@/components/reports/ReportKit";
import { ErrorNote, LINK, PageHeader, Pager, TD, TD_NUM, TD_STRONG, TH, TH_NUM, TableCard } from "@/components/accounting/kit";
import { rmAccounting } from "@/components/accounting/summaryLines";
import { GatewayPayoutsPanel } from "@/components/accounting/GatewayPayoutsPanel";
import {
  type PaymentSettlement,
  type Paginated,
  type SettlementIngestResult,
  type SettledTransactionWithWindow,
  type SettlementGateway,
  listPaymentSettlements,
  uploadPaymentSettlement,
  updatePaymentSettlement,
  getSettlementTransactionsByDateRange,
  foreignCharge,
} from "@/lib/payment-settlements";
import { formatCharge } from "@/lib/money";

function rm(sen: number | null): string {
  return sen === null ? "—" : rmAccounting(sen);
}

const STATUS: Record<PaymentSettlement["status"], { label: string; severity: "secondary" | "success" | "danger" }> = {
  pending: { label: "Pending", severity: "secondary" },
  matched: { label: "Matched", severity: "success" },
  variance: { label: "Difference", severity: "danger" },
  accepted: { label: "Accepted", severity: "secondary" },
};

function PaymentSettlements() {
  const router = useRouter();
  const session = useClientSession();
  // ADR-022 2026-12-05 review, decision 1: a tab per gateway; the detail page's back link names it.
  const searchParams = useSearchParams();
  const [gateway, setGateway] = useState(() => searchParams.get("gateway") ?? "chip");
  const [gateways, setGateways] = useState<SettlementGateway[]>([]);
  const current = gateways.find((g) => g.key === gateway);

  const [viewMode, setViewMode] = useState<"window" | "date">("window");
  // ADR-083 2026-12-07 addendum: All, or only the settlements whose figures differ.
  const [onlyDifferences, setOnlyDifferences] = useState(false);

  const [settlements, setSettlements] = useState<Awaited<ReturnType<typeof listPaymentSettlements>> | null>(null);
  const [page, setPage] = useState(1);
  const [error, setError] = useState<string | null>(null);
  const [uploading, setUploading] = useState(false);
  const [lastResult, setLastResult] = useState<SettlementIngestResult | null>(null);
  const [bankFigures, setBankFigures] = useState<Record<number, string>>({});
  const [editingBankFigure, setEditingBankFigure] = useState<number | null>(null);
  const [savingId, setSavingId] = useState<number | null>(null);

  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [dateRangePage, setDateRangePage] = useState(1);
  const [dateRangeData, setDateRangeData] = useState<Paginated<SettledTransactionWithWindow> | null>(null);
  const [dateRangeError, setDateRangeError] = useState<string | null>(null);

  const refresh = useCallback((p: number) => {
    listPaymentSettlements(gateway, p, onlyDifferences ? "variance" : undefined)
      .then((res) => {
        setSettlements(res);
        setGateways(res.gateways);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load settlements."));
  }, [gateway, onlyDifferences]);

  const refreshDateRange = useCallback((p: number) => {
    setDateRangeError(null);
    getSettlementTransactionsByDateRange({ gateway, from: dateFrom || undefined, to: dateTo || undefined, page: p })
      .then(setDateRangeData)
      .catch((err: unknown) => setDateRangeError(err instanceof ApiError ? err.message : "Could not load transactions for this range."));
  }, [gateway, dateFrom, dateTo]);

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    refresh(page);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, gateway, onlyDifferences]);

  function handleGatewayChange(key: string) {
    setGateway(key);
    setPage(1);
    setLastResult(null);
    setDateRangeData(null);
    setDateRangePage(1);
    setViewMode("window");
    setOnlyDifferences(false);
    router.replace(`/admin/accounting/settlements?gateway=${key}`);
  }

  /** Fetched on-demand (toggle click / Filter click), never as an effect — nothing external to synchronize with, just a user action. */
  function handleViewModeChange(mode: "window" | "date") {
    setViewMode(mode);
    if (mode === "date" && session && !dateRangeData) {
      refreshDateRange(dateRangePage);
    }
  }

  function handleDateRangeFilter() {
    if (!session) return;
    setDateRangePage(1);
    refreshDateRange(1);
  }

  function handleDateRangePageChange(p: number) {
    if (!session) return;
    setDateRangePage(p);
    refreshDateRange(p);
  }

  async function handleUpload(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0];
    e.target.value = "";
    if (!file || !session) return;

    setUploading(true);
    setLastResult(null);
    try {
      const result = await uploadPaymentSettlement(file);
      setLastResult(result);
      notify.success("Settlement uploaded");
      refresh(page);
    } catch (err) {
      notify.stickyError("Upload failed", err instanceof ApiError ? err.message : "Upload failed — is this a real CHIP settlement .xlsx?");
    } finally {
      setUploading(false);
    }
  }

  /**
   * ADR-110 PR-B addendum — a purely optional founder annotation, never
   * derived from `matched_net_sen`/`file_net_sen` and never touches
   * `status` (fully computed, read-only). Always editable, including
   * after it's already been saved once — a real gap found live in the
   * original build (the input only ever rendered while the value was
   * still null).
   */
  async function handleSaveBankFigure(settlement: PaymentSettlement) {
    if (!session) return;
    const raw = bankFigures[settlement.id];
    if (!raw) return;
    const sen = Math.round(parseFloat(raw) * 100);
    if (Number.isNaN(sen)) return;

    setSavingId(settlement.id);
    try {
      await updatePaymentSettlement(settlement.id, { actual_bank_amount_sen: sen });
      notify.success("Bank figure saved");
      setEditingBankFigure(null);
      refresh(page);
    } catch (err) {
      notify.stickyError("Could not save the bank figure", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSavingId(null);
    }
  }

  if (!session || !settlements) {
    return <Pending error={error} />;
  }

  const counts = settlements.status_counts;
  const settlementCount = counts.pending + counts.matched + counts.variance + counts.accepted;

  return (
    <div className="space-y-5">
      <PageHeader title="Payment Settlements" back={{ href: "/admin/accounting", label: "Accounting" }}>
        What each payment gateway paid out, matched payment by payment against the orders, memberships and top-ups here.
        A payment is never counted twice, and a settlement with nothing new is refused.
      </PageHeader>

      <Tabs value={gateway} onValueChange={(e) => handleGatewayChange(String(e.value))}>
        <TabsList>
          {gateways.map((g) => (
            <TabsTab key={g.key} value={g.key}>
              {g.name}
            </TabsTab>
          ))}
          <TabsIndicator />
        </TabsList>
      </Tabs>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <KpiCard label="Settlements" value={String(settlementCount)} sub={counts.pending > 0 ? `${counts.pending} pending` : `From ${current?.name ?? "this gateway"}`} />
        <KpiCard label="Matched" value={String(counts.matched)} sub="Paid out exactly what our records say" />
        <KpiCard
          label="With a difference"
          value={String(counts.variance)}
          sub={counts.variance > 0 ? "Open one to see which payments differ, then accept it with a note" : counts.accepted > 0 ? `None open, ${counts.accepted} accepted` : "None"}
          onClick={counts.variance > 0 ? () => { setOnlyDifferences(true); setViewMode("window"); setPage(1); } : undefined}
        />
        <KpiCard label="Covers up to" value={settlements.latest_to ?? "—"} sub="The latest day any settlement covers" />
      </div>

      {current?.settlement_source === "sync" && (
        <GatewayPayoutsPanel key={current.key} gateway={current.key} name={current.name} onRecorded={() => refresh(page)} />
      )}

      {current?.settlement_source === "upload" && (
        <div className="rounded-lg border border-border bg-surface p-4 shadow-xs">
          <Label htmlFor="settlement_file">Upload {current.name}&apos;s settlement (.xlsx)</Label>
          <p className="mb-3 text-theme-xs text-ink-muted">
            The export from {current.name}&apos;s own dashboard. The original file is kept with the settlement. A file whose
            dates overlap an earlier upload is safe.
          </p>
          <input
            id="settlement_file"
            type="file"
            accept=".xlsx"
            disabled={uploading}
            onChange={handleUpload}
            className="block w-full text-theme-sm text-ink-muted file:mr-3 file:rounded-md file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-theme-xs file:font-medium file:text-ink"
          />
          {uploading && <p className="mt-2 text-theme-xs text-ink-muted">Uploading and reconciling…</p>}
        </div>
      )}

      {error && <ErrorNote>{error}</ErrorNote>}

      {lastResult && (
        <div className="space-y-2 rounded-lg border border-border bg-surface p-4 text-theme-sm text-ink shadow-xs">
          <p>
            <strong>{lastResult.newly_matched_count}</strong> newly matched,{" "}
            <strong>{lastResult.newly_unmatched_count}</strong> settled but unmatched,{" "}
            <strong>{lastResult.already_reconciled_skipped_count}</strong> already reconciled (skipped).
          </p>
          {lastResult.unmatched_transaction_ids.length > 0 && (
            <p className="text-warning-ink">Unmatched Transaction IDs: {lastResult.unmatched_transaction_ids.join(", ")}</p>
          )}
          {lastResult.paid_but_not_settled.length > 0 && (
            <p className="text-warning-ink">
              Paid but not yet settled in any file: {lastResult.paid_but_not_settled.map((r) => r.reference).join(", ")}
              {lastResult.paid_but_not_settled_total > lastResult.paid_but_not_settled.length &&
                ` and ${lastResult.paid_but_not_settled_total - lastResult.paid_but_not_settled.length} more, on the settlement's page`}
            </p>
          )}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <SegmentedControl
          label="View by"
          value={viewMode}
          onChange={handleViewModeChange}
          options={[
            { value: "window", label: "By upload" },
            { value: "date", label: "By date settled" },
          ]}
        />
        {viewMode === "window" && (
          <SegmentedControl
            label="Which settlements"
            value={onlyDifferences ? "variance" : "all"}
            onChange={(v) => { setOnlyDifferences(v === "variance"); setPage(1); }}
            options={[
              { value: "all", label: "All" },
              { value: "variance", label: `With a difference (${counts.variance})` },
            ]}
          />
        )}
      </div>

      {viewMode === "window" ? (
        <div>
          <TableCard>
            <DataTable data={settlements.data} dataKey="id">
              <DataTableTableContainer>
                <DataTableTable>
                  <DataTableTHead className="border-b border-border">
                    <DataTableTHeadRow>
                      <DataTableTHeadCell className={TH}>Dates covered</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH_NUM}>Our records (net)</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH_NUM}>Their file (net)</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Bank figure (optional)</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}>Status</DataTableTHeadCell>
                      <DataTableTHeadCell className={TH}></DataTableTHeadCell>
                    </DataTableTHeadRow>
                  </DataTableTHead>
                  <DataTableTBody className="divide-y divide-border">
                    {({ item }) => {
                      const s = item as unknown as PaymentSettlement;
                      const isEditing = editingBankFigure === s.id;
                      return (
                        <DataTableRow key={s.id}>
                          <DataTableCell className={TD_STRONG}>
                            {s.date_from} → {s.date_to}
                          </DataTableCell>
                          <DataTableCell className={TD_NUM}>{rm(s.matched_net_sen)}</DataTableCell>
                          <DataTableCell className={TD_NUM}>{rm(s.file_net_sen)}</DataTableCell>
                          <DataTableCell className={TD}>
                            {isEditing ? (
                              <div className="flex items-center gap-2">
                                <Input
                                  type="number"
                                  step="0.01"
                                  placeholder="0.00"
                                  aria-label="Bank figure (RM)"
                                  className="w-28"
                                  value={bankFigures[s.id] ?? (s.actual_bank_amount_sen !== null ? (s.actual_bank_amount_sen / 100).toFixed(2) : "")}
                                  onChange={(e) => setBankFigures((v) => ({ ...v, [s.id]: e.target.value }))}
                                />
                                <Button size="small" disabled={savingId === s.id} onClick={() => handleSaveBankFigure(s)}>
                                  Save
                                </Button>
                                <Button size="small" variant="outlined" onClick={() => setEditingBankFigure(null)}>
                                  Cancel
                                </Button>
                              </div>
                            ) : (
                              <div className="flex items-center gap-2">
                                <span className="tabular-nums text-ink">{rm(s.actual_bank_amount_sen)}</span>
                                <Button size="small" variant="text" onClick={() => setEditingBankFigure(s.id)}>
                                  {s.actual_bank_amount_sen !== null ? "Edit" : "Add"}
                                </Button>
                              </div>
                            )}
                          </DataTableCell>
                          <DataTableCell className={TD}>
                            <Tag severity={STATUS[s.status].severity}>{STATUS[s.status].label}</Tag>
                          </DataTableCell>
                          <DataTableCell className={TD}>
                            <Link href={`/admin/accounting/settlements/${s.id}`} className={LINK}>
                              View payments
                            </Link>
                          </DataTableCell>
                        </DataTableRow>
                      );
                    }}
                  </DataTableTBody>
                </DataTableTable>
              </DataTableTableContainer>
            </DataTable>
            {settlements.data.length === 0 && (
              <p className="px-5 py-6 text-center text-theme-sm text-ink-muted">
                {onlyDifferences ? "No settlement with a difference." : "No settlements yet."}
              </p>
            )}
          </TableCard>
          <Pager page={page} lastPage={settlements.last_page} total={settlements.total} onPage={setPage} />
        </div>
      ) : (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs">
            <div>
              <Label htmlFor="settled_from">From</Label>
              <Input id="settled_from" type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
            </div>
            <div>
              <Label htmlFor="settled_to">To</Label>
              <Input id="settled_to" type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
            </div>
            <Button size="small" onClick={handleDateRangeFilter}>
              Filter
            </Button>
          </div>

          {dateRangeError && <ErrorNote>{dateRangeError}</ErrorNote>}

          {!dateRangeData ? (
            <Pending error={null} />
          ) : (
            <div>
              <TableCard>
                <table className="w-full text-left text-theme-sm">
                  <thead className="border-b border-border">
                    <tr>
                      <th className={TH}>Transaction ID</th>
                      <th className={TH}>Matched to</th>
                      <th className={TH_NUM}>Amount</th>
                      <th className={TH_NUM}>Fee</th>
                      <th className={TH_NUM}>Net</th>
                      <th className={TH}>Acquirer</th>
                      <th className={TH}>Settled on</th>
                      <th className={TH}>Settlement</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border">
                    {dateRangeData.data.map((t) => {
                      const grossMismatch = t.gross_mismatch;
                      return (
                        <tr key={t.id}>
                          <td className="px-5 py-3.5 font-mono text-theme-xs text-ink">{t.transaction_id}</td>
                          <td className={TD}>
                            {t.matched_type === null ? (
                              <Tag severity="warn">unmatched</Tag>
                            ) : grossMismatch ? (
                              <Tag severity="danger">
                                {t.matched_type.replace(/_/g, " ")} #{t.matched_id} — ours {formatCharge(t.local_charge_minor ?? 0, t.local_charge_currency ?? "MYR")} vs gateway {formatCharge(t.charge_amount_minor ?? t.amount_sen, t.charge_currency)}
                              </Tag>
                            ) : (
                              <Tag severity="success">{t.matched_type.replace(/_/g, " ")} #{t.matched_id}</Tag>
                            )}
                          </td>
                          <td className={TD_NUM}>{foreignCharge(t) && <span className="mr-1 text-ink-muted">{foreignCharge(t)}</span>}{rm(t.amount_sen)}</td>
                          <td className={TD_NUM}>
                            {rm(t.fee_sen)}
                            {t.reported_fee_sen !== null && t.reported_fee_sen !== t.fee_sen && (
                              <span className="ml-2"><Tag severity="warn">{rm(t.reported_fee_sen)} at payment</Tag></span>
                            )}
                          </td>
                          <td className={TD_NUM}>{rm(t.net_amount_sen)}</td>
                          <td className={TD}>{t.acquirer}</td>
                          <td className={TD}>{t.settled_on}</td>
                          <td className={TD}>
                            <Link href={`/admin/accounting/settlements/${t.payment_settlement.id}`} className={LINK}>
                              {t.payment_settlement.date_from} → {t.payment_settlement.date_to}
                            </Link>
                          </td>
                        </tr>
                      );
                    })}
                    {dateRangeData.data.length === 0 && (
                      <tr>
                        <td colSpan={8} className="px-5 py-6 text-center text-theme-sm text-ink-muted">No matched transactions in this range.</td>
                      </tr>
                    )}
                  </tbody>
                </table>
              </TableCard>
              <Pager page={dateRangePage} lastPage={dateRangeData.last_page} total={dateRangeData.total} onPage={handleDateRangePageChange} />
            </div>
          )}
        </div>
      )}
    </div>
  );
}

export default function PaymentSettlementsPage() {
  return (
    <Suspense fallback={<Pending error={null} />}>
      <PaymentSettlements />
    </Suspense>
  );
}
