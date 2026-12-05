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
} from "@/lib/payment-settlements";

const TH = "px-5 py-3 text-start text-theme-xs font-medium text-gray-500 dark:text-gray-400";
const TD = "px-5 py-4 text-theme-sm text-gray-500 dark:text-gray-400";

function rm(sen: number | null): string {
  return sen === null ? "—" : `RM ${(sen / 100).toFixed(2)}`;
}

const statusSeverity: Record<PaymentSettlement["status"], "secondary" | "success" | "danger"> = {
  pending: "secondary",
  matched: "success",
  variance: "danger",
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

  const [settlements, setSettlements] = useState<Paginated<PaymentSettlement> | null>(null);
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
    listPaymentSettlements(gateway, p)
      .then((res) => {
        setSettlements(res);
        setGateways(res.gateways);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load settlements."));
  }, [gateway]);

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
  }, [page, gateway]);

  function handleGatewayChange(key: string) {
    setGateway(key);
    setPage(1);
    setLastResult(null);
    setDateRangeData(null);
    setDateRangePage(1);
    setViewMode("window");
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

  if (error && !settlements) {
    return <p className="rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>;
  }

  if (!session || !settlements) {
    return <p className="text-sm text-gray-500 dark:text-gray-400">Loading…</p>;
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-gray-800 dark:text-white/90">Payment Settlements</h1>
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
          What each payment gateway paid out, matched payment by payment against the orders, memberships and top-ups
          here. A payment is never counted twice, and a settlement with nothing new is refused.
        </p>
      </div>

      <div className="mb-4 flex flex-wrap gap-1 border-b border-gray-200 dark:border-gray-800">
        {gateways.map((g) => (
          <button
            key={g.key}
            type="button"
            onClick={() => handleGatewayChange(g.key)}
            className={`border-b-2 px-3 py-1.5 text-sm font-medium ${g.key === gateway ? "border-cyan-600 text-cyan-ink" : "border-transparent text-ink-muted hover:text-ink"}`}
          >
            {g.name}
          </button>
        ))}
      </div>

      {current?.settlement_source === "sync" && (
        <p className="mb-6 rounded-lg border border-gray-200 p-4 text-theme-sm text-gray-600 dark:border-gray-800 dark:text-gray-400">
          {current.name}&apos;s payouts are read from its API, so there is no file to upload. They appear here once the
          payout sync is switched on.
        </p>
      )}

      {current?.settlement_source === "upload" && (
      <div className="mb-6 rounded-lg border border-gray-200 p-4 dark:border-gray-800">
        <p className="mb-3 text-theme-sm text-gray-500 dark:text-gray-400">
          Upload {current.name}&apos;s own dashboard settlement export (.xlsx). The original file is kept with the
          settlement. A file whose date range overlaps an earlier upload is safe.
        </p>
        <Label htmlFor="settlement_file">Upload settlement .xlsx</Label>
        <input
          id="settlement_file"
          type="file"
          accept=".xlsx"
          disabled={uploading}
          onChange={handleUpload}
          className="block w-full text-theme-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-theme-xs dark:text-gray-400 dark:file:bg-gray-800"
        />
        {uploading && <p className="mt-2 text-theme-xs text-ink-subtle">Uploading and reconciling…</p>}
      </div>
      )}

      {error && (
        <p className="mb-4 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>
      )}

      {lastResult && (
        <div className="mb-6 space-y-2 rounded-lg border border-gray-200 p-4 text-theme-sm dark:border-gray-800">
          <p>
            <strong>{lastResult.newly_matched_count}</strong> newly matched,{" "}
            <strong>{lastResult.newly_unmatched_count}</strong> settled but unmatched,{" "}
            <strong>{lastResult.already_reconciled_skipped_count}</strong> already reconciled (skipped).
          </p>
          {lastResult.unmatched_transaction_ids.length > 0 && (
            <p className="text-warning-600 dark:text-warning-400">
              Unmatched Transaction IDs: {lastResult.unmatched_transaction_ids.join(", ")}
            </p>
          )}
          {lastResult.paid_but_not_settled.length > 0 && (
            <p className="text-warning-600 dark:text-warning-400">
              Paid but not yet settled in any file: {lastResult.paid_but_not_settled.map((r) => r.reference).join(", ")}
            </p>
          )}
        </div>
      )}

      <div className="mb-4 flex gap-2">
        {(["window", "date"] as const).map((mode) => (
          <button
            key={mode}
            type="button"
            onClick={() => handleViewModeChange(mode)}
            className={`rounded-lg px-3 py-1.5 text-theme-xs ${viewMode === mode ? "bg-brand-500 text-white" : "bg-gray-100 text-gray-600 dark:bg-white/5 dark:text-gray-400"}`}
          >
            {mode === "window" ? "View by: Upload Window" : "View by: Date Range"}
          </button>
        ))}
      </div>

      {viewMode === "window" ? (
        <>
          <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
            <div className="max-w-full overflow-x-auto">
              <DataTable data={settlements.data} dataKey="id">
                <DataTableTableContainer>
                  <DataTableTable>
                    <DataTableTHead className="border-b border-gray-100 dark:border-gray-800">
                      <DataTableTHeadRow>
                        <DataTableTHeadCell className={TH}>Window</DataTableTHeadCell>
                        <DataTableTHeadCell className={TH}>Matched Net</DataTableTHeadCell>
                        <DataTableTHeadCell className={TH}>File Net</DataTableTHeadCell>
                        <DataTableTHeadCell className={TH}>Bank Figure (optional)</DataTableTHeadCell>
                        <DataTableTHeadCell className={TH}>Status</DataTableTHeadCell>
                        <DataTableTHeadCell className={TH}></DataTableTHeadCell>
                      </DataTableTHeadRow>
                    </DataTableTHead>
                    <DataTableTBody className="divide-y divide-gray-100 dark:divide-gray-800">
                      {({ item }) => {
                        const s = item as unknown as PaymentSettlement;
                        const isEditing = editingBankFigure === s.id;
                        return (
                          <DataTableRow key={s.id}>
                            <DataTableCell className="px-5 py-4 text-theme-sm font-medium text-gray-800 dark:text-white/90">
                              {s.date_from} → {s.date_to}
                            </DataTableCell>
                            <DataTableCell className={TD}>{rm(s.matched_net_sen)}</DataTableCell>
                            <DataTableCell className={TD}>{rm(s.file_net_sen)}</DataTableCell>
                            <DataTableCell className="px-5 py-4">
                              {isEditing ? (
                                <div className="flex items-center gap-2">
                                  <Input
                                    type="number"
                                    step="0.01"
                                    placeholder="0.00"
                                    className="w-24"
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
                                  <span>{s.actual_bank_amount_sen !== null ? rm(s.actual_bank_amount_sen) : "—"}</span>
                                  <Button size="small" variant="outlined" onClick={() => setEditingBankFigure(s.id)}>
                                    {s.actual_bank_amount_sen !== null ? "Edit" : "Add"}
                                  </Button>
                                </div>
                              )}
                            </DataTableCell>
                            <DataTableCell className="px-5 py-4">
                              <Tag severity={statusSeverity[s.status]}>{s.status}</Tag>
                            </DataTableCell>
                            <DataTableCell className={TD}>
                              <Link href={`/admin/accounting/settlements/${s.id}`} className="text-brand-500 hover:underline">
                                View transactions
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
                <p className="px-5 py-6 text-center text-theme-sm text-ink-subtle">No settlements uploaded yet.</p>
              )}
            </div>
          </div>

          {settlements.last_page > 1 && (
            <div className="mt-4 flex items-center justify-between text-theme-sm text-gray-500 dark:text-gray-400">
              <span>
                Page {settlements.current_page} of {settlements.last_page} ({settlements.total} total)
              </span>
              <div className="flex gap-2">
                <Button size="small" variant="outlined" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
                  Previous
                </Button>
                <Button
                  size="small"
                  variant="outlined"
                  disabled={page >= settlements.last_page}
                  onClick={() => setPage((p) => p + 1)}
                >
                  Next
                </Button>
              </div>
            </div>
          )}
        </>
      ) : (
        <>
          <div className="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-gray-200 p-4 dark:border-gray-800">
            <div>
              <Label htmlFor="settled_from">From</Label>
              <Input id="settled_from" type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
            </div>
            <div>
              <Label htmlFor="settled_to">To</Label>
              <Input id="settled_to" type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
            </div>
            <Button size="small" onClick={handleDateRangeFilter}>Filter</Button>
          </div>

          {dateRangeError && (
            <p className="mb-4 rounded-lg bg-error-50 px-4 py-3 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{dateRangeError}</p>
          )}

          {!dateRangeData ? (
            <p className="text-sm text-gray-500 dark:text-gray-400">Loading…</p>
          ) : (
            <>
              <div className="overflow-hidden rounded-2xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-white/[0.03]">
                <div className="max-w-full overflow-x-auto">
                  <table className="w-full text-left text-theme-sm">
                    <thead className="bg-gray-50 dark:bg-gray-900">
                      <tr>
                        <th className={TH}>Transaction ID</th>
                        <th className={TH}>Matched To</th>
                        <th className={TH}>Amount</th>
                        <th className={TH}>Fee</th>
                        <th className={TH}>Net</th>
                        <th className={TH}>Acquirer</th>
                        <th className={TH}>Settled On</th>
                        <th className={TH}>Window</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                      {dateRangeData.data.map((t) => {
                        const grossMismatch = t.local_gross_sen !== null && t.local_gross_sen !== t.amount_sen;
                        return (
                          <tr key={t.id}>
                            <td className="px-5 py-4 font-mono text-theme-xs text-gray-800 dark:text-white/90">{t.transaction_id}</td>
                            <td className="px-5 py-4">
                              {t.matched_type === null ? (
                                <Tag severity="warn">unmatched</Tag>
                              ) : grossMismatch ? (
                                <Tag severity="danger">
                                  {t.matched_type.replace(/_/g, " ")} #{t.matched_id} — gross {rm(t.local_gross_sen ?? 0)} vs file {rm(t.amount_sen)}
                                </Tag>
                              ) : (
                                <Tag severity="success">{t.matched_type.replace(/_/g, " ")} #{t.matched_id}</Tag>
                              )}
                            </td>
                            <td className={TD}>{rm(t.amount_sen)}</td>
                            <td className={TD}>
                              {rm(t.fee_sen)}
                              {t.reported_fee_sen !== null && t.reported_fee_sen !== t.fee_sen && (
                                <span className="ml-2"><Tag severity="warn">{rm(t.reported_fee_sen)} at payment</Tag></span>
                              )}
                            </td>
                            <td className={TD}>{rm(t.net_amount_sen)}</td>
                            <td className={TD}>{t.acquirer}</td>
                            <td className={TD}>{t.settled_on}</td>
                            <td className={TD}>
                              <Link href={`/admin/accounting/settlements/${t.payment_settlement.id}`} className="text-brand-500 hover:underline">
                                {t.payment_settlement.date_from} → {t.payment_settlement.date_to}
                              </Link>
                            </td>
                          </tr>
                        );
                      })}
                      {dateRangeData.data.length === 0 && (
                        <tr>
                          <td colSpan={8} className="px-5 py-6 text-center text-theme-sm text-ink-subtle">No matched transactions in this range.</td>
                        </tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </div>

              {dateRangeData.last_page > 1 && (
                <div className="mt-4 flex items-center justify-between text-theme-sm text-gray-500 dark:text-gray-400">
                  <span>
                    Page {dateRangeData.current_page} of {dateRangeData.last_page} ({dateRangeData.total} total)
                  </span>
                  <div className="flex gap-2">
                    <Button size="small" variant="outlined" disabled={dateRangePage <= 1} onClick={() => handleDateRangePageChange(dateRangePage - 1)}>
                      Previous
                    </Button>
                    <Button
                      size="small"
                      variant="outlined"
                      disabled={dateRangePage >= dateRangeData.last_page}
                      onClick={() => handleDateRangePageChange(dateRangePage + 1)}
                    >
                      Next
                    </Button>
                  </div>
                </div>
              )}
            </>
          )}
        </>
      )}
    </div>
  );
}

export default function PaymentSettlementsPage() {
  return (
    <Suspense fallback={<p className="text-sm text-gray-500 dark:text-gray-400">Loading…</p>}>
      <PaymentSettlements />
    </Suspense>
  );
}
