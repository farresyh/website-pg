"use client";

import { useState } from "react";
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
} from "@/components/ui/dialog";
import { Times as CloseIcon } from "@primeicons/react/times";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Button } from "@/components/ui/button";
import { ApiError } from "@/lib/api-client";
import { reopenOrderAfterLateFailure, type OrderDetail } from "@/lib/orders";

interface ReopenLateFailureModalProps {
  isOpen: boolean;
  onClose: () => void;
  onReopened: (order: OrderDetail) => void;
  order: OrderDetail;
  /** A combo leg to reopen; absent for a single order. */
  legId?: number;
}

/**
 * ADR-102 2026-12-01 addendum (PRD §16 item 211): the one exit from
 * Delivered, after the supplier failed the order late on the reference that
 * delivered it. Super admin only; the note is required.
 */
function ReopenFields({ onClose, onReopened, order, legId }: Omit<ReopenLateFailureModalProps, "isOpen">) {
  const [note, setNote] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const isWalletOrder = order.wallet_reseller != null;

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      onReopened(await reopenOrderAfterLateFailure(order.id, { note: note.trim(), ...(legId !== undefined && { leg_id: legId }) }));
      onClose();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not reopen this order.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <>
      <div className="mb-5 space-y-2 text-sm text-ink-muted">
        <p>
          Use this only after the customer confirms the credit never arrived.{" "}
          {legId === undefined ? (
            <>
              The order moves from <span className="font-medium">Delivered</span> to{" "}
              <span className="font-medium">Failed</span>
            </>
          ) : (
            <>
              This leg moves to <span className="font-medium">Failed</span> and the order to{" "}
              <span className="font-medium">Partially Delivered</span> (or Failed if no leg is left delivered)
            </>
          )}
          , and in the same step:
        </p>
        <ul className="list-disc space-y-1 pl-5">
          <li>the order profit credited on delivery is reversed (platform and affiliate);</li>
          <li>the supplier&apos;s refund of this charge is recorded in the supplier ledger (do not also add a manual adjustment);</li>
          <li>a voucher, promo code or Night Market card used on the order is held for it again.</li>
        </ul>
        <p>
          {isWalletOrder
            ? "This is a reseller wallet order: the wallet is refunded automatically within a minute, so it cannot be resent."
            : legId === undefined
              ? "Then resend it (a new supplier reference) or issue a voucher."
              : "Then retry the leg (a new supplier reference) or compensate its share."}
        </p>
      </div>

      {error && (
        <p className="mb-4 rounded-lg bg-error-50 px-3 py-2 text-sm text-error-600 dark:bg-error-500/15 dark:text-error-400">
          {error}
        </p>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        <div>
          <Label htmlFor="reopen_late_failure_note">Reason (Required)</Label>
          <Input
            id="reopen_late_failure_note"
            placeholder="e.g. Supplier sent Gagal after Sukses and refunded; customer confirmed nothing arrived."
            value={note}
            onChange={(e) => setNote(e.target.value)}
            maxLength={255}
            required
          />
        </div>

        <div className="flex items-center justify-end gap-3 pt-2">
          <Button type="button" variant="outlined" onClick={onClose} disabled={submitting}>
            Cancel
          </Button>
          <Button type="submit" severity="danger" disabled={submitting || !note.trim()}>
            {submitting ? "Reopening…" : "Reopen Order"}
          </Button>
        </div>
      </form>
    </>
  );
}

export default function ReopenLateFailureModal({ isOpen, onClose, onReopened, order, legId }: ReopenLateFailureModalProps) {
  return (
    <Dialog open={isOpen} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-lg">
            <DialogHeader>
              <DialogTitle>{legId === undefined ? "Reopen After Late Supplier Failure" : "Reopen Combo Leg After Late Failure"}</DialogTitle>
              <DialogHeaderActions>
                <DialogClose aria-label="Close">
                  <CloseIcon className="h-5 w-5" />
                </DialogClose>
              </DialogHeaderActions>
            </DialogHeader>
            <DialogContent>
              {isOpen && <ReopenFields onClose={onClose} onReopened={onReopened} order={order} legId={legId} />}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
