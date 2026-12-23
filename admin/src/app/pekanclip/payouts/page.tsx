"use client";

/**
 * ADR-148 decision 38, S14–S16, W4, W5, W10: PekanClip payout tickets, opened on the 1st for
 * each clipper and transferred by the 7th. Approve re-plans a ticket (it shrinks or is rejected
 * when clips were reversed or sent to review since it opened). Recording the payout writes its
 * Advertising expense to the PekanClip envelope by itself; nothing is entered in the Envelope
 * Ledger by hand.
 */

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { CardTable, TD, TD_STRONG } from "@/components/tables/CardTable";
import { ApiError } from "@/lib/api-client";
import { rm } from "@/lib/campaigns";
import { useClientSession } from "@/hooks/useClientSession";
import { getClipperPayoutRun, type ClipperPayoutRun, type ClipperPayoutSkip } from "@/lib/pekanclip";
import {
  approveWithdrawal,
  downloadWithdrawalProof,
  listWithdrawals,
  rejectWithdrawal,
  updateTransferFee,
  type Withdrawal,
  type WithdrawalIndexResponse,
} from "@/lib/withdrawals";
import CompleteWithdrawalModal from "@/components/withdrawals/CompleteWithdrawalModal";

const SKIP_LABEL: Record<ClipperPayoutSkip, string> = {
  no_bank: "Needs bank details",
  open_ticket: "Earlier ticket still Pending",
  suspended: "Suspended: decide before paying",
};

const STATUS_SEVERITY: Record<Withdrawal["status"], "warn" | "info" | "success" | "danger"> = {
  pending: "warn",
  approved: "info",
  completed: "success",
  rejected: "danger",
};

export default function PekanClipPayoutsPage() {
  const session = useClientSession();
  const [data, setData] = useState<WithdrawalIndexResponse | null>(null);
  const [run, setRun] = useState<ClipperPayoutRun | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [completing, setCompleting] = useState<Withdrawal | null>(null);

  const load = useCallback(() => {
    Promise.all([listWithdrawals("clipper"), getClipperPayoutRun()])
      .then(([w, r]) => {
        setData(w);
        setRun(r);
        setError(null);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the payouts."));
  }, []);

  useEffect(() => {
    if (session) load();
  }, [session, load]);

  async function act(w: Withdrawal, action: () => Promise<Withdrawal>, done: string) {
    setBusy(w.id);
    try {
      const result = await action();
      // S14: approve may reject a ticket that fell below the minimum; say so rather than "approved".
      if (result.status === "rejected" && done === "Approved") notify.stickyError("Rejected at approval", result.admin_note ?? "");
      else notify.success(done);
    } catch (err) {
      notify.stickyError("Not done", err instanceof ApiError ? err.message : "Try again.");
    } finally {
      setBusy(null);
      load();
    }
  }

  function editFee(w: Withdrawal) {
    const value = window.prompt("TT fee for this payout (RM)", (w.transfer_fee_sen / 100).toFixed(2));
    if (value === null) return;
    void act(w, () => updateTransferFee(w.id, Math.round(Number(value) * 100)), "TT fee updated");
  }

  return (
    <div>
      <div className="mb-6">
        <h1 className="text-xl font-semibold text-ink">Payouts</h1>
        <p className="mt-1 text-sm text-ink-muted">
          Tickets open on the 1st for every clipper over the minimum (set in PekanClip settings, one for a Malaysian bank and one abroad, where the clipper bears
          the TT fee). Clear the review queue before the 1st: credits of clips still in review wait for next month.
        </p>
      </div>

      {error && <p className="mb-4 rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}

      {run && (run.skipped.length > 0 || run.stale_tickets.length > 0 || run.below_min.count > 0) && (
        <div className="mb-6 rounded-lg border border-border bg-surface p-4 text-sm">
          <p className="mb-2 font-medium text-ink">This month ({run.period})</p>
          <ul className="flex flex-col gap-1 text-ink-muted">
            {run.stale_tickets.map((t) => (
              <li key={`t${t.id}`}>
                <Tag severity="danger">Stale</Tag> {t.name ?? `Clipper #${t.clipper_id}`}: ticket #{t.id} ({rm(t.amount)}, {t.payout_period}) is still Pending past the 7th.
              </li>
            ))}
            {run.skipped.map((c) => (
              <li key={`c${c.clipper_id}`}>
                <Tag severity="warn">No ticket</Tag> {c.name}: {SKIP_LABEL[c.skip]} (balance {rm(c.balance)}
                {c.held_for_review > 0 ? `, ${rm(c.held_for_review)} held for review` : ""}).
              </li>
            ))}
            {run.below_min.count > 0 && (
              <li>
                <Tag severity="secondary">Below minimum</Tag> {run.below_min.count} clipper{run.below_min.count === 1 ? "" : "s"} with {rm(run.below_min.balance)} in all
                {run.below_min.held_for_review > 0 ? ` (${rm(run.below_min.held_for_review)} held for review)` : ""} wait for a later month.
              </li>
            )}
          </ul>
        </div>
      )}

      <div className="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {(["pending", "approved", "completed", "rejected"] as const).map((key) => (
          <div key={key} className="rounded-lg border border-border bg-surface p-4">
            <p className="text-theme-xs capitalize text-ink-muted">{key}</p>
            <p className="mt-1 text-lg font-semibold text-ink">{data?.stats[key]?.count ?? 0}</p>
            <p className="text-theme-xs text-ink-muted">{rm(data?.stats[key]?.total ?? 0)}</p>
          </div>
        ))}
      </div>

      <CardTable
        title={<h2 className="text-base font-semibold text-ink">Tickets</h2>}
        headers={["Clipper", "Earned", "TT fee", "To send", "Bank", "Status", ""]}
        rows={data?.withdrawals ?? []}
        empty={data === null ? "Loading…" : "No payout tickets yet."}
        cells={(w) => [
          [TD_STRONG, <span key="n">{w.owner.name ?? `Clipper #${w.owner.id}`}<span className="block text-theme-xs font-normal text-ink-subtle">{w.payout_period}</span></span>],
          [TD, rm(w.amount)],
          [TD, w.transfer_fee_sen > 0 ? rm(w.transfer_fee_sen) : "—"],
          [TD_STRONG, rm(w.sent_sen)],
          [TD, <span key="b" className="block">
            {w.bank_name} — {w.bank_account_no}
            <span className="block">{w.bank_account_holder}</span>
            {w.swift_bic && <span className="block text-theme-xs text-ink-subtle">SWIFT {w.swift_bic} · {w.bank_country}</span>}
            {w.payee_legal_name && <span className="block text-theme-xs text-ink-subtle">Legal name: {w.payee_legal_name}</span>}
            <span className="mt-1 flex flex-wrap gap-1">
              {w.first_payout && <Tag severity="info">First payout</Tag>}
              {w.name_mismatch && <Tag severity="danger">Holder name ≠ legal name</Tag>}
              {w.bank_details_changed_since_last_approval && <Tag severity="danger">Bank changed since last payout</Tag>}
            </span>
          </span>],
          [TD, <span key="s">
            <Tag severity={STATUS_SEVERITY[w.status]}>{w.status}</Tag>
            {w.status === "rejected" && w.admin_note && <span className="block text-theme-xs text-ink-subtle">{w.admin_note}</span>}
            {w.status === "completed" && w.transferred_on && <span className="block text-theme-xs text-ink-subtle">Paid {w.transferred_on}, ref {w.bank_reference}</span>}
          </span>],
          [TD, <span key="a" className="flex flex-wrap items-center gap-2">
            {w.status === "pending" && (
              <>
                <Button size="small" disabled={busy === w.id} onClick={() => void act(w, () => approveWithdrawal(w.id), "Approved")}>Approve</Button>
                <Button size="small" severity="danger" disabled={busy === w.id} onClick={() => void act(w, () => rejectWithdrawal(w.id), "Rejected")}>Reject</Button>
                {w.transfer_fee_sen > 0 && <Button size="small" variant="text" disabled={busy === w.id} onClick={() => editFee(w)}>Edit TT fee</Button>}
              </>
            )}
            {w.status === "approved" && <Button size="small" variant="outlined" onClick={() => setCompleting(w)}>Record payout</Button>}
            {w.status === "completed" && w.proof_path && (
              <Button size="small" variant="text" onClick={() => downloadWithdrawalProof(w).catch(() => notify.stickyError("Could not download the proof", "Try again."))}>Proof</Button>
            )}
          </span>],
        ]}
      />

      <CompleteWithdrawalModal
        withdrawal={completing}
        onClose={() => setCompleting(null)}
        onCompleted={() => {
          setCompleting(null);
          load();
        }}
      />
    </div>
  );
}
