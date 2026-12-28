"use client";

/**
 * ADR-083 decision 2 (PR-1): "Record Supplier Transfer" entry point +
 * the funding ledger's own current balance for one supplier.
 *
 * 2026-09-28 addendum: narrowed to record-form + balance summary only —
 * the full paginated/filterable transfer history (with its inline
 * Adjust/Void/Edit Details corrections) moved to its own page,
 * `/admin/accounting/suppliers/{id}/transfers` (linked below), since
 * the old unpaginated scroll-box history here didn't scale.
 */

import React, { useEffect, useState } from "react";
import Link from "next/link";
import Modal from "@/components/common/Modal";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { OptionSelect } from "@/components/ui/option-select";
import { Button } from "@/components/ui/button";
import { ApiError, fieldError } from "@/lib/api-client";
import { DuplicateReason } from "@/components/accounting/DuplicateReason";
import { notify } from "@/components/ui/toast";
import { formatReadingTime, getSupplierTransfers, recordSupplierTransfer, spreadConfirmation, type SupplierFundingLedger, SOURCE_CHANNELS, type SourceChannel } from "@/lib/supplier-transfers";
import type { Supplier } from "@/lib/suppliers";
import { todayInKL } from "@/lib/date-range";
import { formatSupplierAmount } from "@/lib/money";

interface Props {
  isOpen: boolean;
  onClose: () => void;
  /** Only what the form reads, so Admin → Joki's penjoki list can open it too (ADR-126 decision 12). */
  supplier: Pick<Supplier, "id" | "name" | "currency" | "funding_mode" | "is_api_backed" | "balance">;
}

function Content({ supplier }: Omit<Props, "isOpen" | "onClose">) {
  const [ledger, setLedger] = useState<SupplierFundingLedger | null>(null);
  const [error, setError] = useState<string | null>(null);
  // ADR-134 decision 16: the backend's "this rate is far from the market" message, until the admin confirms or edits.
  const [spreadWarning, setSpreadWarning] = useState<string | null>(null);
  const [transferredOn, setTransferredOn] = useState(todayInKL());
  const [sourceChannel, setSourceChannel] = useState<"wise" | "airwallex" | "bank">("wise");
  const [paidBy, setPaidBy] = useState("");
  const [amountMyr, setAmountMyr] = useState("");
  const [feeMyr, setFeeMyr] = useState("");
  const [amountForeign, setAmountForeign] = useState("");
  const [supplierFee, setSupplierFee] = useState("");
  const [referenceNo, setReferenceNo] = useState("");
  const [receipt, setReceipt] = useState<File | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [formKey, setFormKey] = useState(() => crypto.randomUUID());
  const [duplicate, setDuplicate] = useState<string | null>(null);
  const [duplicateReason, setDuplicateReason] = useState("");
  // A confirmed rate stays confirmed only while the figures behind it are unchanged.
  const rateKey = [transferredOn, amountMyr, feeMyr, amountForeign, supplierFee].join("|");
  const [confirmedRate, setConfirmedRate] = useState<string | null>(null);

  function refresh() {
    return getSupplierTransfers(supplier.id)
      .then(setLedger)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the funding ledger."));
  }

  useEffect(() => {
    refresh();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [supplier.id]);

  async function handleSubmit(e: React.SyntheticEvent, confirmSpread = false) {
    e.preventDefault();
    setError(null);
    setSpreadWarning(null);
    if (confirmSpread) setConfirmedRate(rateKey);

    const amountSen = Math.round(parseFloat(amountMyr) * 100);
    const feeSen = feeMyr ? Math.round(parseFloat(feeMyr) * 100) : 0;
    if (!Number.isFinite(amountSen) || amountSen < 1) {
      setError("Enter a valid amount sent (RM).");
      return;
    }
    if (!amountForeign || Number(amountForeign) <= 0) {
      setError(`Enter a valid amount received (${supplier.currency}).`);
      return;
    }

    setSubmitting(true);
    try {
      await recordSupplierTransfer(supplier.id, {
        transferred_on: transferredOn,
        source_channel: sourceChannel,
        paid_by: paidBy || undefined,
        amount_myr_sent: amountSen,
        fee_myr: feeSen,
        currency: supplier.currency,
        amount_foreign_received: amountForeign,
        supplier_fee: supplierFee || null,
        reference_no: referenceNo || null,
        receipt,
        confirm_spread: confirmSpread || confirmedRate === rateKey,
        idempotency_key: formKey,
        duplicate_reason: duplicate ? duplicateReason.trim() || undefined : undefined,
      });
      setAmountMyr("");
      setFeeMyr("");
      setAmountForeign("");
      setSupplierFee("");
      setReferenceNo("");
      setPaidBy("");
      setReceipt(null);
      setDuplicate(null);
      setDuplicateReason("");
      setConfirmedRate(null);
      setFormKey(crypto.randomUUID());
      notify.success("Transfer recorded");
      await refresh();
    } catch (err) {
      const spread = spreadConfirmation(err);
      const alike = fieldError(err, "duplicate_reason");
      // The saved record is named; what is typed now is a new payment.
      if (fieldError(err, "idempotency_key")) setFormKey(crypto.randomUUID());
      if (spread) setSpreadWarning(spread);
      else if (alike) setDuplicate(alike);
      else notify.stickyError("Transfer failed", err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setSubmitting(false);
    }
  }

  if (!ledger) {
    return <p className="text-sm text-ink-muted">{error ?? "Loading…"}</p>;
  }

  return (
    <div className="space-y-6">
      <div className="rounded-lg border border-border bg-subtle p-4">
        <div className="flex items-start justify-between gap-3">
          <div>
            <p className="text-theme-xs text-ink-muted">Funding ledger balance ({ledger.currency})</p>
            <p className="text-2xl font-semibold tabular-nums text-ink">{formatSupplierAmount(ledger.ledger_balance, ledger.currency)}</p>
            {/* ADR-125: a manual supplier has no API; its ledger is the balance. */}
            {/* ADR-083 2026-12-04 addendum, decision 10: the supplier's own figure only as a dated reading, beside our ledger at that moment. */}
            {supplier.is_api_backed && (
              <p className="mt-1 text-theme-xs text-ink-muted">
                {ledger.last_reading?.reported_balance != null ? (
                  <>
                    Supplier said {formatSupplierAmount(ledger.last_reading.reported_balance, ledger.currency)} at {formatReadingTime(ledger.last_reading.taken_at)}, when our ledger was{" "}
                    {formatSupplierAmount(ledger.last_reading.ledger_balance, ledger.currency)}.{" "}
                    <Link href={`/admin/accounting/suppliers/${supplier.id}/readings`} className="text-cyan-ink hover:underline">Readings →</Link>
                  </>
                ) : (
                  "No balance reading yet."
                )}
              </p>
            )}
          </div>
          <Link
            href={`/admin/accounting/suppliers/${supplier.id}/transfers`}
            className="whitespace-nowrap text-theme-sm text-cyan-ink hover:underline"
          >
            View full history →
          </Link>
        </div>
      </div>

      {error && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>
      )}

      <form onSubmit={handleSubmit} className="space-y-3 rounded-lg border border-border bg-surface p-4 shadow-xs">
        <p className="text-theme-xs font-medium text-ink-muted">
          {/* ADR-125 decision 18: wording only — either way it is a capital movement, not P&L. */}
          {!supplier.is_api_backed && supplier.funding_mode === "pay_after"
            ? "Record a payment to this supplier for orders it has delivered — the actual amounts off the transfer receipt, not an estimate."
            : "Record a top-up into this supplier's account — the actual amounts off the transfer receipt, not an estimate."}
        </p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <Label htmlFor="transfer_date">Transfer date</Label>
            <Input id="transfer_date" type="date" value={transferredOn} onChange={(e) => setTransferredOn(e.target.value)} max={todayInKL()} required />
            <p className="mt-1 text-theme-xs text-ink-muted">The day the money left the bank, from the receipt — not today if you&apos;re recording it late.</p>
          </div>
          <div>
            <Label htmlFor="transfer_channel">Sent via</Label>
            <OptionSelect id="transfer_channel" className="w-full" value={sourceChannel} onChange={(v) => setSourceChannel(v as SourceChannel)} options={SOURCE_CHANNELS} />
          </div>
          <div>
            <Label htmlFor="transfer_reference">Reference no. (optional)</Label>
            <Input id="transfer_reference" value={referenceNo} onChange={(e) => setReferenceNo(e.target.value)} placeholder="WISE-REF-123" />
          </div>
          <div>
            <Label htmlFor="transfer_paid_by">Paid by (optional)</Label>
            <OptionSelect id="transfer_paid_by" className="w-full" value={paidBy} onChange={setPaidBy} placeholder="Not specified" options={[{ value: "", label: "Not specified" }, ...ledger.paid_from_options]} />
          </div>
          <div>
            <Label htmlFor="transfer_amount_myr">Amount sent (RM)</Label>
            <Input id="transfer_amount_myr" value={amountMyr} onChange={(e) => setAmountMyr(e.target.value)} placeholder="1000.00" required />
          </div>
          <div>
            <Label htmlFor="transfer_fee_myr">Transfer fee (RM, optional)</Label>
            <Input id="transfer_fee_myr" value={feeMyr} onChange={(e) => setFeeMyr(e.target.value)} placeholder="2.50" />
          </div>
          <div>
            <Label htmlFor="transfer_amount_foreign">Amount received ({supplier.currency})</Label>
            <Input
              id="transfer_amount_foreign"
              value={amountForeign}
              onChange={(e) => setAmountForeign(e.target.value)}
              placeholder={supplier.currency === "IDR" ? "3700000" : "1000.00"}
              required
            />
            <p className="mt-1 text-theme-xs text-ink-muted">Gross — the literal &quot;total to supplier&quot; figure on the receipt, before the supplier&apos;s own fee below.</p>
          </div>
          <div>
            <Label htmlFor="transfer_supplier_fee">Supplier&apos;s own fee ({supplier.currency}, optional)</Label>
            <Input
              id="transfer_supplier_fee"
              value={supplierFee}
              onChange={(e) => setSupplierFee(e.target.value)}
              placeholder={supplier.currency === "IDR" ? "15000" : "0.00"}
            />
            <p className="mt-1 text-theme-xs text-ink-muted">e.g. Digiflazz&apos;s own deposit-side cut — the ledger credits net (received − this fee), not the gross figure above.</p>
          </div>
          <div>
            <Label htmlFor="transfer_receipt">Receipt (optional)</Label>
            <input
              id="transfer_receipt"
              type="file"
              accept=".jpg,.jpeg,.png,.pdf"
              onChange={(e) => setReceipt(e.target.files?.[0] ?? null)}
              className="block w-full text-theme-sm text-ink-muted file:mr-3 file:rounded-md file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-theme-xs file:font-medium file:text-ink"
            />
          </div>
        </div>
        {spreadWarning && (
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-warning-surface px-3 py-2 text-theme-sm text-warning-ink" role="alert">
            <span>{spreadWarning}</span>
            <Button type="button" size="small" disabled={submitting} onClick={(e: React.MouseEvent) => handleSubmit(e, true)}>
              Confirm and save
            </Button>
          </div>
        )}
        {duplicate && <DuplicateReason id="transfer_duplicate_reason" message={duplicate} value={duplicateReason} onChange={setDuplicateReason} />}
        <div className="flex justify-end">
          <Button type="submit" size="small" disabled={submitting}>
            {submitting ? "Recording…" : "Record Transfer"}
          </Button>
        </div>
      </form>
    </div>
  );
}

export default function SupplierTransferModal({ isOpen, onClose, supplier }: Props) {
  return (
    <Modal open={isOpen} onClose={onClose} title={<>{supplier.name} — Funding Ledger</>} size="3xl">
      {isOpen && <Content key={supplier.id} supplier={supplier} />}
    </Modal>
  );
}
