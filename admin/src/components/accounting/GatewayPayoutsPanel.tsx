"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import {
  Dialog,
  DialogPortal,
  DialogBackdrop,
  DialogPositioner,
  DialogPopup,
  DialogHeader,
  DialogTitle,
  DialogContent,
} from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Tag } from "@/components/ui/tag";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { ErrorNote, LINK, TD, TD_NUM, TH, TH_NUM, TableCard } from "@/components/accounting/kit";
import { rmAccounting } from "@/components/accounting/summaryLines";
import { type GatewayPayout, confirmPayoutBankDate, listGatewayPayouts, syncGatewayPayouts } from "@/lib/payment-settlements";

const when = (iso: string) => new Date(iso).toLocaleString("en-MY", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit", timeZone: "Asia/Kuala_Lumpur" });

/**
 * ADR-022 2026-12-10 addendum, decisions 3, 5, 11 and 12: a synced
 * gateway's payouts as it last reported them. A paid payout is recorded
 * by the sync on its arrival date; one in the month-end window waits for
 * the founder to confirm the date it is on the bank statement.
 */
export function GatewayPayoutsPanel({ gateway, name, onRecorded }: { gateway: string; name: string; onRecorded: () => void }) {
  const [data, setData] = useState<Awaited<ReturnType<typeof listGatewayPayouts>> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [syncing, setSyncing] = useState(false);
  const [confirming, setConfirming] = useState<GatewayPayout | null>(null);

  const load = useCallback(() => {
    listGatewayPayouts(gateway)
      .then(setData)
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the payouts."));
  }, [gateway]);

  useEffect(load, [load]);

  async function syncNow() {
    setSyncing(true);
    try {
      await syncGatewayPayouts(gateway);
      notify.success(`${name} payouts synced`);
      load();
      onRecorded();
    } catch (err) {
      notify.stickyError("Sync failed", err instanceof ApiError ? err.message : `Could not read ${name}'s payouts.`);
    } finally {
      setSyncing(false);
    }
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs">
        <p className="text-theme-sm text-ink-muted">
          {name}&apos;s payouts are read from its API every day at 6pm. A paid payout is recorded on its arrival date. One
          that arrives in the last days of a month waits for you to confirm the date it is on the bank statement.
          {data && <span className="block text-theme-xs">{data.last_synced_at ? `Last synced ${when(data.last_synced_at)}.` : "Not synced yet."}</span>}
        </p>
        <Button size="small" variant="outlined" disabled={syncing} onClick={() => void syncNow()}>
          {syncing ? "Syncing…" : "Sync now"}
        </Button>
      </div>

      {error && <ErrorNote>{error}</ErrorNote>}

      {data && data.payouts.length > 0 && (
        <TableCard>
          <table className="w-full text-left text-theme-sm">
            <thead className="border-b border-border">
              <tr>
                <th className={TH}>Created</th>
                <th className={TH_NUM}>Amount</th>
                <th className={TH}>Arrival date</th>
                <th className={TH}>At {name}</th>
                <th className={TH}>Here</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {data.payouts.map((p) => (
                <tr key={p.id}>
                  <td className={TD}>{p.created_at ? when(p.created_at) : "—"}</td>
                  <td className={TD_NUM}>
                    {p.amount_sen === null ? "—" : rmAccounting(p.amount_sen)}
                    {p.currency !== "MYR" && <span className="ml-1 text-theme-xs text-ink-muted">{p.currency}</span>}
                  </td>
                  <td className={TD}>{p.arrival_date ?? "—"}</td>
                  <td className={TD}>
                    <Tag severity={p.status === "paid" ? "success" : "secondary"}>{p.status === "paid" ? "Paid" : p.status === "request_pending" ? "Pending" : p.status.replace(/_/g, " ")}</Tag>
                  </td>
                  <td className={TD}>
                    <PayoutState payout={p} onConfirm={() => setConfirming(p)} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </TableCard>
      )}

      <ConfirmBankDateDialog
        payout={confirming}
        name={name}
        onClose={() => setConfirming(null)}
        onDone={() => {
          setConfirming(null);
          load();
          onRecorded();
        }}
      />
    </div>
  );
}

function PayoutState({ payout: p, onConfirm }: { payout: GatewayPayout; onConfirm: () => void }) {
  if (p.payment_settlement_id !== null) {
    return (
      <Link href={`/admin/accounting/settlements/${p.payment_settlement_id}`} className={LINK}>
        Recorded
      </Link>
    );
  }
  if (p.unrecordable_reason) {
    return <span className="text-danger-ink">{p.unrecordable_reason}</span>;
  }
  if (p.needs_bank_date) {
    return (
      <Button size="small" onClick={onConfirm}>
        Confirm bank date
      </Button>
    );
  }
  return <span className="text-ink-muted">Recorded once paid</span>;
}

function ConfirmBankDateDialog({ payout, name, onClose, onDone }: { payout: GatewayPayout | null; name: string; onClose: () => void; onDone: () => void }) {
  const [date, setDate] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Opening a payout starts from its arrival date; the founder changes it to the statement's.
  const [shownFor, setShownFor] = useState<number | null>(null);
  if (payout && payout.id !== shownFor) {
    setShownFor(payout.id);
    setDate(payout.arrival_date ?? "");
    setError(null);
  }

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (!payout) return;
    setBusy(true);
    setError(null);
    try {
      await confirmPayoutBankDate(payout.id, date);
      notify.success("Payout recorded");
      onDone();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not record the payout.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Dialog open={payout !== null} onOpenChange={(e) => { if (!e.value) onClose(); }}>
      <DialogPortal>
        <DialogBackdrop />
        <DialogPositioner>
          <DialogPopup className="w-full max-w-md">
            <DialogHeader>
              <DialogTitle>Confirm the bank date</DialogTitle>
            </DialogHeader>
            <DialogContent>
              {payout && (
                <form onSubmit={submit} className="space-y-4 text-theme-sm">
                  <p>
                    {name} payout of <strong className="tabular-nums">{payout.amount_sen === null ? "—" : rmAccounting(payout.amount_sen)}</strong>, arrival
                    date {payout.arrival_date ?? "unknown"}. Find it on the bank statement and enter the date printed there,
                    not the day you saw it. It is recorded on that date and can&apos;t be changed after.
                  </p>
                  <div>
                    <Label htmlFor="bank_date">Date on the bank statement</Label>
                    <Input id="bank_date" type="date" value={date} onChange={(e) => setDate(e.target.value)} required />
                  </div>
                  {error && <ErrorNote>{error}</ErrorNote>}
                  <div className="flex justify-end gap-2">
                    <Button type="button" variant="outlined" onClick={onClose}>
                      Cancel
                    </Button>
                    <Button type="submit" disabled={busy || !date}>
                      {busy ? "Recording…" : "Record payout"}
                    </Button>
                  </div>
                </form>
              )}
            </DialogContent>
          </DialogPopup>
        </DialogPositioner>
      </DialogPortal>
    </Dialog>
  );
}
