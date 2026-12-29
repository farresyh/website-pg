"use client";

/**
 * ADR-083 2026-09-28 addendum — Funding History: the full, paginated,
 * filterable transfer history for one supplier, moved out of
 * `SupplierTransferModal`'s old unpaginated scroll box. The modal now
 * only records new transfers + shows the balance summary; this page is
 * where the real history (and its Adjust/Void/Edit Details corrections)
 * gets read.
 */

import React, { useEffect, useState } from "react";
import { useParams, useRouter } from "next/navigation";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { OptionSelect } from "@/components/ui/option-select";
import { KpiCard, Pending, SegmentedControl } from "@/components/reports/ReportKit";
import { rmAccounting } from "@/components/accounting/summaryLines";
import { ErrorNote, PageHeader, Pager } from "@/components/accounting/kit";
import { Tag } from "@/components/ui/tag";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { listSuppliers, type Supplier } from "@/lib/suppliers";
import { todayInKL } from "@/lib/date-range";
import {
  getSupplierTransfers,
  adjustSupplierTransfer,
  voidSupplierTransfer,
  correctSupplierTransfer,
  downloadSupplierTransferReceipt,
  spreadConfirmation,
  type SupplierFundingLedger,
  type SupplierTransfer,
  type CorrectSupplierTransferValues,
  SOURCE_CHANNELS,
  type SourceChannel,
} from "@/lib/supplier-transfers";
import { formatSupplierAmount } from "@/lib/money";

function formatRm(sen: number): string {
  return rmAccounting(sen);
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString("en-MY", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
}

function netForeign(transfer: SupplierTransfer): number {
  return Number(transfer.amount_foreign_received) - Number(transfer.supplier_fee ?? 0);
}

const sourceChannelLabel: Record<string, string> = {
  wise: "Wise",
  airwallex: "Airwallex",
  bank: "Bank transfer",
};

export default function SupplierFundingHistoryPage() {
  const router = useRouter();
  const session = useClientSession();
  const params = useParams<{ id: string }>();
  const supplierId = Number(params.id);

  const [supplier, setSupplier] = useState<Supplier | null>(null);
  const [ledger, setLedger] = useState<SupplierFundingLedger | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [status, setStatus] = useState<"" | "active" | "voided">("");
  const [page, setPage] = useState(1);
  const [downloading, setDownloading] = useState<number | null>(null);

  const [correctingId, setCorrectingId] = useState<number | null>(null);
  const [correctionMode, setCorrectionMode] = useState<"adjust" | "void" | "edit">("adjust");
  const [correctionAmount, setCorrectionAmount] = useState("");
  const [correctionReason, setCorrectionReason] = useState("");
  const [editTransferredOn, setEditTransferredOn] = useState("");
  const [editSourceChannel, setEditSourceChannel] = useState<"wise" | "airwallex" | "bank">("wise");
  const [editPaidBy, setEditPaidBy] = useState("");
  const [editReferenceNo, setEditReferenceNo] = useState("");
  const [editAmountMyr, setEditAmountMyr] = useState("");
  const [editFeeMyr, setEditFeeMyr] = useState("");
  const [editReceipt, setEditReceipt] = useState<File | null>(null);
  const [correcting, setCorrecting] = useState(false);
  const [correctionError, setCorrectionError] = useState<string | null>(null);
  // ADR-134 decision 16: set once the backend has warned that the corrected rate is far from the market; the next Save confirms it.
  const [spreadConfirmed, setSpreadConfirmed] = useState(false);

  function refresh(p: number) {
    return getSupplierTransfers(supplierId, {
      from: from || undefined,
      to: to || undefined,
      status: status || undefined,
      page: p,
    })
      .then(setLedger)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the funding ledger."));
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    listSuppliers()
      .then((suppliers) => setSupplier(suppliers.find((x) => x.id === supplierId) ?? null))
      .catch(() => {});
    refresh(1);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function handleFilter() {
    if (!session) return;
    setPage(1);
    refresh(1);
  }

  function handlePageChange(p: number) {
    if (!session) return;
    setPage(p);
    refresh(p);
  }

  function openCorrection(transfer: SupplierTransfer) {
    setCorrectingId((current) => (current === transfer.id ? null : transfer.id));
    setSpreadConfirmed(false);
    setCorrectionMode("adjust");
    setCorrectionAmount("");
    setCorrectionReason("");
    setCorrectionError(null);
    setEditTransferredOn(transfer.transferred_on);
    setEditSourceChannel(transfer.source_channel);
    setEditPaidBy(transfer.paid_by ?? "");
    setEditReferenceNo(transfer.reference_no ?? "");
    setEditAmountMyr((transfer.amount_myr_sent / 100).toFixed(2));
    setEditFeeMyr((transfer.fee_myr / 100).toFixed(2));
    setEditReceipt(null);
  }

  async function handleCorrectionSubmit(e: React.FormEvent, transfer: SupplierTransfer) {
    e.preventDefault();
    if (!session) return;
    setCorrectionError(null);

    if (!correctionReason.trim()) {
      setCorrectionError("Enter a reason — required for every correction.");
      return;
    }

    setCorrecting(true);
    try {
      if (correctionMode === "void") {
        await voidSupplierTransfer(transfer.id, correctionReason.trim());
      } else if (correctionMode === "adjust") {
        if (!correctionAmount || Number(correctionAmount) === 0) {
          setCorrectionError("Enter a non-zero adjustment amount.");
          setCorrecting(false);
          return;
        }
        await adjustSupplierTransfer(transfer.id, correctionAmount, correctionReason.trim());
      } else {
        const values: CorrectSupplierTransferValues = { reason: correctionReason.trim(), confirm_spread: spreadConfirmed };
        let hasChange = false;

        if (editTransferredOn && editTransferredOn !== transfer.transferred_on) {
          values.transferred_on = editTransferredOn;
          hasChange = true;
        }
        if (editSourceChannel !== transfer.source_channel) {
          values.source_channel = editSourceChannel;
          hasChange = true;
        }
        if (editPaidBy !== (transfer.paid_by ?? "")) {
          values.paid_by = editPaidBy;
          hasChange = true;
        }
        if (editReferenceNo !== (transfer.reference_no ?? "")) {
          values.reference_no = editReferenceNo;
          hasChange = true;
        }
        const newAmountSen = Math.round(parseFloat(editAmountMyr) * 100);
        if (Number.isFinite(newAmountSen) && newAmountSen !== transfer.amount_myr_sent) {
          values.amount_myr_sent = newAmountSen;
          hasChange = true;
        }
        const newFeeSen = Math.round(parseFloat(editFeeMyr || "0") * 100);
        if (Number.isFinite(newFeeSen) && newFeeSen !== transfer.fee_myr) {
          values.fee_myr = newFeeSen;
          hasChange = true;
        }
        if (editReceipt) {
          values.receipt = editReceipt;
          hasChange = true;
        }

        if (!hasChange) {
          setCorrectionError("Change at least one field.");
          setCorrecting(false);
          return;
        }

        await correctSupplierTransfer(transfer.id, values);
      }
      notify.success("Transfer corrected");
      setCorrectingId(null);
      await refresh(page);
    } catch (err) {
      const spread = spreadConfirmation(err);
      if (spread) {
        setCorrectionError(`${spread} Press Save again to confirm.`);
        setSpreadConfirmed(true);
      } else {
        notify.stickyError("Correction failed", err instanceof ApiError ? err.message : "Something went wrong.");
      }
    } finally {
      setCorrecting(false);
    }
  }

  async function handleDownload(transfer: SupplierTransfer) {
    if (!session) return;
    setDownloading(transfer.id);
    try {
      await downloadSupplierTransferReceipt(transfer.id, `supplier-transfer-${transfer.id}-receipt`);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Download failed.");
    } finally {
      setDownloading(null);
    }
  }

  if (error && !ledger) {
    return <ErrorNote>{error}</ErrorNote>;
  }

  if (!session || !ledger) {
    return <Pending error={null} />;
  }

  return (
    <div>
      <PageHeader title={`${supplier?.name ?? "Supplier"}: funding history`} back={{ href: "/admin/accounting/suppliers", label: "Supplier Funding" }} />
      <div className="mb-5 grid grid-cols-1 gap-3 sm:grid-cols-3">
        <KpiCard label={`Funding ledger balance (${ledger.currency})`} value={formatSupplierAmount(ledger.ledger_balance, ledger.currency)} sub="Our deposits less what orders used" />
      </div>

      <div className="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs">
        <div>
          <Label htmlFor="fh_from">From</Label>
          <Input id="fh_from" type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="fh_to">To</Label>
          <Input id="fh_to" type="date" value={to} onChange={(e) => setTo(e.target.value)} />
        </div>
        <div>
          <Label htmlFor="fh_status">Status</Label>
          <OptionSelect
            id="fh_status"
            className="min-w-[9rem]"
            placeholder="All"
            value={status}
            onChange={(v) => setStatus(v as "" | "active" | "voided")}
            options={[{ value: "", label: "All" }, { value: "active", label: "Active" }, { value: "voided", label: "Voided" }]}
          />
        </div>
        <Button size="small" onClick={handleFilter}>Filter</Button>
      </div>

      {error && (
        <ErrorNote className="mb-4">{error}</ErrorNote>
      )}

      <div className="overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
        <div className="max-w-full overflow-x-auto">
          <table className="w-full text-left text-theme-sm">
            <thead className="bg-subtle">
              <tr>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Date</th>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Via</th>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Sent (RM)</th>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Received (net)</th>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Rate</th>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Reference / Receipt</th>
                <th className="px-4 py-2 text-theme-xs font-medium text-ink-muted">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {ledger.transfers.data.map((transfer) => {
                const isVoided = transfer.voided_at !== null;
                const hasFee = transfer.supplier_fee !== null && Number(transfer.supplier_fee) > 0;

                return (
                  <React.Fragment key={transfer.id}>
                    <tr className={isVoided ? "opacity-60" : undefined}>
                      <td className="px-4 py-2 text-ink-muted">
                        {transfer.transferred_on}
                        <span className="block text-theme-xs text-ink-muted">recorded {formatDate(transfer.created_at)}</span>
                      </td>
                      <td className="px-4 py-2 text-ink">
                        {sourceChannelLabel[transfer.source_channel] ?? transfer.source_channel}
                        {transfer.paid_by && (
                          <span className="block text-theme-xs text-ink-muted">
                            {ledger.paid_from_options.find((p) => p.value === transfer.paid_by)?.label ?? transfer.paid_by}
                          </span>
                        )}
                      </td>
                      <td className={`px-4 py-2 text-ink ${isVoided ? "line-through" : ""}`}>{formatRm(transfer.amount_myr_sent)}</td>
                      <td className="px-4 py-2">
                        <span className={`font-medium ${isVoided ? "text-ink-muted line-through" : "text-success-ink"}`}>
                          {formatSupplierAmount(String(netForeign(transfer)), transfer.currency)}
                        </span>
                        {hasFee && !isVoided && (
                          <div className="text-theme-xs text-ink-muted">
                            gross {formatSupplierAmount(transfer.amount_foreign_received, transfer.currency)} − fee {formatSupplierAmount(transfer.supplier_fee ?? "0", transfer.currency)}
                          </div>
                        )}
                        {isVoided && <Tag severity="danger">Voided</Tag>}
                      </td>
                      <td className="px-4 py-2 text-ink-muted">{transfer.effective_rate ?? "—"}</td>
                      <td className="px-4 py-2 text-ink-muted">
                        {transfer.reference_no ?? "—"}
                        {transfer.receipt_path && (
                          <Button
                            type="button"
                            size="small"
                            variant="outlined"
                            className="ml-2"
                            disabled={downloading === transfer.id}
                            onClick={() => handleDownload(transfer)}
                          >
                            {downloading === transfer.id ? "…" : "Receipt"}
                          </Button>
                        )}
                      </td>
                      <td className="px-4 py-2">
                        {!isVoided && (
                          <Button type="button" size="small" variant="outlined" onClick={() => openCorrection(transfer)}>
                            {correctingId === transfer.id ? "Cancel" : "Correct…"}
                          </Button>
                        )}
                      </td>
                    </tr>

                    {transfer.duplicate_reason && (
                      <tr>
                        <td colSpan={7} className="px-4 pb-2 text-theme-xs text-ink-muted">
                          Second payment: {transfer.duplicate_reason}
                        </td>
                      </tr>
                    )}

                    {isVoided && transfer.void_reason && (
                      <tr>
                        <td colSpan={7} className="px-4 pb-2 text-theme-xs text-danger-ink">
                          Voided: {transfer.void_reason}
                        </td>
                      </tr>
                    )}

                    {transfer.adjustments.map((adjustment) => (
                      <tr key={`adj-${adjustment.id}`} className="bg-subtle">
                        <td colSpan={3} className="px-4 py-1.5 pl-8 text-theme-xs text-ink-muted">
                          ↳ {formatDate(adjustment.created_at)}
                        </td>
                        <td colSpan={4} className="px-4 py-1.5 text-theme-xs">
                          <span className={Number(adjustment.amount) < 0 ? "text-danger-ink" : "text-success-ink"}>
                            {Number(adjustment.amount) > 0 ? "+" : ""}
                            {formatSupplierAmount(adjustment.amount, adjustment.currency)}
                          </span>
                          <span className="ml-2 text-ink-muted">{adjustment.reason}</span>
                        </td>
                      </tr>
                    ))}

                    {transfer.corrections.map((correction) => (
                      <tr key={`corr-${correction.id}`} className="bg-subtle">
                        <td colSpan={3} className="px-4 py-1.5 pl-8 text-theme-xs text-ink-muted">
                          ↳ {formatDate(correction.created_at)}
                        </td>
                        <td colSpan={4} className="px-4 py-1.5 text-theme-xs">
                          <span className="text-warning-ink">
                            Edited: {Object.entries(correction.changes).map(([field, [oldV, newV]]) => `${field} ${String(oldV)}→${String(newV)}`).join(", ")}
                          </span>
                          <span className="ml-2 text-ink-muted">{correction.reason}</span>
                        </td>
                      </tr>
                    ))}

                    {correctingId === transfer.id && (
                      <tr>
                        <td colSpan={7} className="bg-subtle px-4 py-3">
                          <form onSubmit={(e) => handleCorrectionSubmit(e, transfer)} className="space-y-2">
                            <SegmentedControl
                              label="Kind of correction"
                              value={correctionMode}
                              onChange={setCorrectionMode}
                              options={[
                                { value: "adjust", label: "Adjust" },
                                { value: "edit", label: "Edit Details" },
                                { value: "void", label: "Void Entirely" },
                              ]}
                            />

                            {correctionError && (
                              <p className="rounded-lg bg-danger-surface px-3 py-2 text-theme-xs text-danger-ink">{correctionError}</p>
                            )}

                            {correctionMode === "adjust" && (
                              <div>
                                <Label htmlFor={`adjust_amount_${transfer.id}`}>Adjustment ({transfer.currency}, signed)</Label>
                                <Input
                                  id={`adjust_amount_${transfer.id}`}
                                  value={correctionAmount}
                                  onChange={(e) => setCorrectionAmount(e.target.value)}
                                  placeholder="-15000"
                                />
                              </div>
                            )}

                            {correctionMode === "void" && (
                              <p className="text-theme-xs text-ink-muted">
                                Reverses this transfer&apos;s full net credit ({formatSupplierAmount(String(netForeign(transfer)), transfer.currency)}) plus any prior adjustments — the money never reached {supplier?.name ?? "the supplier"} at all.
                              </p>
                            )}

                            {correctionMode === "edit" && (
                              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <p className="text-theme-xs text-ink-muted sm:col-span-2">
                                  Corrects only how this transfer was recorded (date/RM sent/fee/channel/reference/receipt) — never the {transfer.currency} amount credited to the ledger. Only the fields you change are sent.
                                </p>
                                <div>
                                  <Label htmlFor={`edit_date_${transfer.id}`}>Transfer date</Label>
                                  <Input id={`edit_date_${transfer.id}`} type="date" value={editTransferredOn} onChange={(e) => setEditTransferredOn(e.target.value)} max={todayInKL()} />
                                </div>
                                <div>
                                  <Label htmlFor={`edit_channel_${transfer.id}`}>Sent via</Label>
                                  <OptionSelect id={`edit_channel_${transfer.id}`} className="w-full" value={editSourceChannel} onChange={(v) => setEditSourceChannel(v as SourceChannel)} options={SOURCE_CHANNELS} />
                                </div>
                                <div>
                                  <Label htmlFor={`edit_paid_by_${transfer.id}`}>Paid by</Label>
                                  <OptionSelect id={`edit_paid_by_${transfer.id}`} className="w-full" value={editPaidBy} onChange={setEditPaidBy} placeholder="Not specified" options={[{ value: "", label: "Not specified" }, ...ledger.paid_from_options]} />
                                </div>
                                <div>
                                  <Label htmlFor={`edit_ref_${transfer.id}`}>Reference no.</Label>
                                  <Input id={`edit_ref_${transfer.id}`} value={editReferenceNo} onChange={(e) => setEditReferenceNo(e.target.value)} />
                                </div>
                                <div>
                                  <Label htmlFor={`edit_amount_${transfer.id}`}>Amount sent (RM)</Label>
                                  <Input id={`edit_amount_${transfer.id}`} value={editAmountMyr} onChange={(e) => setEditAmountMyr(e.target.value)} />
                                </div>
                                <div>
                                  <Label htmlFor={`edit_fee_${transfer.id}`}>Transfer fee (RM)</Label>
                                  <Input id={`edit_fee_${transfer.id}`} value={editFeeMyr} onChange={(e) => setEditFeeMyr(e.target.value)} />
                                </div>
                                <div className="sm:col-span-2">
                                  <Label htmlFor={`edit_receipt_${transfer.id}`}>Replace receipt (optional)</Label>
                                  <input
                                    id={`edit_receipt_${transfer.id}`}
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.pdf"
                                    onChange={(e) => setEditReceipt(e.target.files?.[0] ?? null)}
                                    className="block w-full text-theme-sm text-ink-muted file:mr-3 file:rounded-md file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-theme-xs file:font-medium file:text-ink"
                                  />
                                </div>
                              </div>
                            )}

                            <div>
                              <Label htmlFor={`correction_reason_${transfer.id}`}>Reason (required)</Label>
                              <Input
                                id={`correction_reason_${transfer.id}`}
                                value={correctionReason}
                                onChange={(e) => setCorrectionReason(e.target.value)}
                                placeholder={correctionMode === "void" ? "Wrong account number — confirmed with Wise support" : correctionMode === "edit" ? "Fat-fingered the RM sent amount at entry time" : "Digiflazz deposit fee missed at entry time"}
                              />
                            </div>

                            <div className="flex justify-end gap-2">
                              <Button type="button" size="small" variant="outlined" onClick={() => setCorrectingId(null)} disabled={correcting}>
                                Cancel
                              </Button>
                              <Button type="submit" size="small" severity={correctionMode === "void" ? "danger" : undefined} disabled={correcting}>
                                {correcting ? "Saving…" : correctionMode === "void" ? "Void Entirely" : correctionMode === "edit" ? "Save Details" : "Save Adjustment"}
                              </Button>
                            </div>
                          </form>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })}
              {ledger.transfers.data.length === 0 && (
                <tr>
                  <td colSpan={7} className="px-4 py-6 text-center text-ink-muted">No transfers recorded yet.</td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      <Pager page={page} lastPage={ledger.transfers.last_page} total={ledger.transfers.total} onPage={handlePageChange} />
    </div>
  );
}
