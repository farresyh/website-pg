"use client";

/**
 * ADR-083 2026-11-25 addendum, decision 7: record a payout already sent by
 * bank transfer, with its proof. The amount is the approved ticket's; the
 * transfer goes out first. ADR-148 S16: a clipper paid to a bank outside
 * Malaysia bears the TT fee, so the dialog asks what the bank actually
 * charged and shows what to send (gross − fee); the books record the gross.
 */

import React, { useState } from "react";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogHeaderActions,
  DialogClose,
  DialogTitle,
  DialogContent,
  DialogFooter,
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { completeWithdrawal, type Withdrawal } from "@/lib/withdrawals";

interface Props {
  withdrawal: Withdrawal | null;
  onClose: () => void;
  onCompleted: () => void;
}

function formatRm(sen: number): string {
  return `RM ${(sen / 100).toFixed(2)}`;
}

/** Malaysia's calendar day, as the backend reads it. */
function malaysiaToday(): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Kuala_Lumpur" }).format(new Date());
}

function messagesOf(err: unknown): string[] {
  if (!(err instanceof ApiError)) return ["Something went wrong."];
  const errors = err.payload?.errors as Record<string, string[]> | undefined;
  const all = errors ? Object.values(errors).flat() : [];
  return all.length > 0 ? all : [err.message];
}

function Content({ withdrawal, onCompleted }: { withdrawal: Withdrawal; onCompleted: () => void }) {
  const today = malaysiaToday();
  const [transferredOn, setTransferredOn] = useState(today);
  const [reference, setReference] = useState("");
  const [proof, setProof] = useState<File | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const foreign = withdrawal.owner_type === "clipper" && withdrawal.bank_country !== null && withdrawal.bank_country !== "MY";
  const [fee, setFee] = useState((withdrawal.transfer_fee_sen / 100).toFixed(2));
  const feeSen = Math.round(Number(fee) * 100);
  const feeValid = !foreign || (Number.isFinite(feeSen) && fee.trim() !== "" && feeSen >= 0 && feeSen < withdrawal.amount);
  const sendSen = foreign && feeValid ? withdrawal.amount - feeSen : withdrawal.amount;

  const ready = proof !== null && transferredOn !== "" && reference.trim().length >= 3 && feeValid;

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    if (!proof) return;
    setError(null);
    setSubmitting(true);
    try {
      await completeWithdrawal(withdrawal.id, { transferred_on: transferredOn, bank_reference: reference.trim(), proof, ...(foreign ? { transfer_fee_sen: feeSen } : {}) });
      notify.success("Payout recorded", `${withdrawal.owner.name ?? `Withdrawal #${withdrawal.id}`} · ${formatRm(sendSen)} paid by bank transfer`);
      onCompleted();
    } catch (err) {
      const messages = messagesOf(err);
      setError(messages.join(" "));
      notify.stickyError("Could not record the payout", messages[0]);
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-4">
      <div className="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-800 dark:bg-white/[0.02]">
        <p className="text-theme-xs text-gray-500 dark:text-gray-400">Amount to send</p>
        <p className="text-2xl font-semibold text-gray-800 dark:text-white/90">{formatRm(sendSen)}</p>
        {foreign && (
          <p className="text-theme-xs text-gray-500 dark:text-gray-400">
            {formatRm(withdrawal.amount)} earned − {formatRm(feeValid ? feeSen : 0)} TT fee borne by the clipper
          </p>
        )}
        <p className="mt-1 text-theme-sm text-gray-600 dark:text-gray-300">
          {withdrawal.bank_name} — {withdrawal.bank_account_no}
          <br />
          {withdrawal.bank_account_holder}
          {withdrawal.swift_bic && <><br />SWIFT {withdrawal.swift_bic} · {withdrawal.bank_country}</>}
          {withdrawal.payee_legal_name && <><br />Legal name: {withdrawal.payee_legal_name}</>}
        </p>
      </div>

      <p className="text-sm text-gray-600 dark:text-gray-300">
        Send {formatRm(sendSen)} to this account by bank transfer FIRST, then record it here with the bank&apos;s proof. This cannot be undone.
      </p>

      {error && (
        <p className="rounded-lg bg-error-50 px-3 py-2 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">{error}</p>
      )}

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div>
          <Label htmlFor="payout_date">Date the transfer was sent</Label>
          <Input id="payout_date" type="date" value={transferredOn} min={`${today.slice(0, 7)}-01`} max={today} onChange={(e) => setTransferredOn(e.target.value)} required />
        </div>
        <div>
          <Label htmlFor="payout_ref">Bank reference</Label>
          <Input id="payout_ref" value={reference} onChange={(e) => setReference(e.target.value)} placeholder="Transfer reference" maxLength={100} required />
        </div>
        {foreign && (
          <div className="sm:col-span-2">
            <Label htmlFor="payout_fee">TT fee the bank charged (RM)</Label>
            <Input id="payout_fee" inputMode="decimal" value={fee} onChange={(e) => setFee(e.target.value)} error={!feeValid} required />
          </div>
        )}
        <div className="sm:col-span-2">
          <Label htmlFor="payout_proof">Proof of transfer</Label>
          <input
            id="payout_proof"
            type="file"
            accept=".jpg,.jpeg,.png,.pdf"
            required
            onChange={(e) => setProof(e.target.files?.[0] ?? null)}
            className="block w-full text-theme-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-theme-xs dark:text-gray-400 dark:file:bg-gray-800"
          />
        </div>
      </div>

      <DialogFooter>
        <Button type="submit" disabled={!ready || submitting}>
          {submitting ? "Recording…" : `Record ${formatRm(sendSen)} payout`}
        </Button>
      </DialogFooter>
    </form>
  );
}

export default function CompleteWithdrawalModal({ withdrawal, onClose, onCompleted }: Props) {
  return (
    <Dialog open={withdrawal !== null} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-lg">
            <DialogHeader>
              <DialogTitle>Record payout{withdrawal?.owner.name ? ` to ${withdrawal.owner.name}` : ""}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {withdrawal !== null && <Content key={withdrawal.id} withdrawal={withdrawal} onCompleted={onCompleted} />}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
