"use client";

/**
 * ADR-083 2026-10-10 addendum, decisions 9–14 — the month close. It
 * allocates the month's operating profit (plus any drift carried in from an
 * earlier closed month) across envelopes, exactly; snapshots the cash
 * accounts; and shows the "where is the money" equation. The backend
 * re-checks every rule and its 422 message is shown as-is. Since the
 * 2026-12-07 addendum (decision 11) it reads as numbered steps.
 */

import { useState } from "react";
import Link from "next/link";
import { LINK } from "@/components/accounting/kit";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Tag } from "@/components/ui/tag";
import { ApiError } from "@/lib/api-client";
import { waitingText } from "@/lib/accounting-task";
import { notify } from "@/components/ui/toast";
import { rmAccounting as formatRm } from "@/components/accounting/summaryLines";
import { closeMonth, createCashAccount, reopenMonthClose, updateCashAccount, type MonthClose, type MonthEndPack } from "@/lib/accounting-summary";
import { CashEquationTable, cashGapSen } from "@/components/accounting/CashEquationTable";
import { StatementFigures } from "@/components/accounting/StatementFigures";
import { signedRmToSen, statementProblem, statementSen, type TypedStatement } from "@/lib/statement-figures";
import { ProofGapsList } from "@/components/accounting/ProofGapsList";
import { MonthEndPackPanel } from "@/components/accounting/MonthEndPackPanel";

const sumSen = (values: Record<number, string>) =>
  Object.values(values).reduce((sum, v) => sum + (Number.isFinite(signedRmToSen(v)) ? signedRmToSen(v) : 0), 0);

interface Props {
  year: number;
  month: number;
  data: MonthClose;
  onChanged: () => Promise<void> | void;
}

export function MonthClosePanel({ year, month, data, onChanged }: Props) {
  const [allocations, setAllocations] = useState<Record<number, string>>({});
  const [statements, setStatements] = useState<Record<number, TypedStatement>>({});
  const [gapNote, setGapNote] = useState("");
  const [newAccount, setNewAccount] = useState("");
  const [reopenReason, setReopenReason] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [waiting, setWaiting] = useState<string | null>(null);

  async function run(action: () => Promise<unknown>, success?: string) {
    setBusy(true);
    try {
      await action();
      if (success) notify.success(success);
      await onChanged();
    } catch (err) {
      notify.stickyError("Action failed", err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setBusy(false);
    }
  }

  const close = data.close;
  const allocatedSen = sumSen(allocations);
  const cashSen = close ? close.cash_balances.reduce((s, b) => s + b.balance_sen, 0) : data.cash_accounts.reduce((s, a) => s + (statementSen(statements[a.id])?.closing ?? 0), 0);
  // While the bank balances are typed this is a preview; a closed month shows its stored gap.
  const gap = close ? close.gap_sen : cashGapSen(data.position, cashSen);
  const newGap = gap - data.previous_gap_sen;
  const gapOk = Math.abs(gap) <= 100 && Math.abs(newGap) <= 100;
  const gaps = data.proof_gaps.length;
  const wrongStatements = data.cash_accounts.filter((a) => { const sen = statementSen(statements[a.id]); return sen !== null && statementProblem(sen, a.last_balance_sen, a.has_statement_file) !== null; }).length;
  const allBalancesTyped = data.cash_accounts.every((a) => statementSen(statements[a.id]) !== null);

  function handleClose(e: React.FormEvent) {
    e.preventDefault();
    const lines = Object.entries(allocations)
      .filter(([, rm]) => rm.trim() !== "")
      .map(([id, rm]) => ({ budget_envelope_id: Number(id), amount_sen: signedRmToSen(rm) }));
    const cash = data.cash_accounts.flatMap((a) => {
      const sen = statementSen(statements[a.id]);
      return sen === null ? [] : [{ cash_account_id: a.id, opening_sen: sen.opening, in_sen: sen.in, out_sen: sen.out, balance_sen: sen.closing }];
    });

    if (lines.some((l) => !Number.isFinite(l.amount_sen)) || !allBalancesTyped) {
      setError("Enter every amount as RM, e.g. 120.50 (a loss allocation can be negative; money in and out cannot).");
      return;
    }
    if (data.figures_key === null) return;
    const values = { year, month, lines, cash_balances: cash, gap_note: gapNote.trim() || null, figures_key: data.figures_key };
    void run(
      () =>
        closeMonth(values, { onWait: (task) => setWaiting(waitingText(task)) })
          .catch(async (err: unknown) => {
            // Refused figures are read again; what was typed stays.
            void onChanged();
            throw err;
          })
          .finally(() => setWaiting(null)),
      "Month closed",
    );
  }

  const proofStep = (
    <Step n={1} title="Proof for every money record" sub="A receipt or a written reason for each transfer and payout, and the month's statement for each cash account." status={gaps === 0 ? done("Done") : todo(`${gaps} missing`)} open={gaps > 0}>
      {gaps === 0 ? <p className="text-theme-sm text-ink-muted">Every money record this month has its proof.</p> : <ProofGapsList gaps={data.proof_gaps} onAdded={onChanged} />}
    </Step>
  );

  return (
    <section className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-2 pt-4">
        <h2 className="text-section-title font-semibold text-ink">Month close — {data.label}</h2>
        {close ? (
          <span className="text-theme-xs text-ink-muted">
            Closed {new Date(close.closed_at).toLocaleString("en-MY", { day: "numeric", month: "short", year: "numeric" })}
            {close.closed_by ? ` by ${close.closed_by}` : ""} · closed months still take late proof
          </span>
        ) : (
          <span className="text-theme-xs text-ink-muted">Not closed yet</span>
        )}
      </div>

      {error && <p className="rounded-lg bg-danger-surface px-3 py-2 text-sm text-danger-ink">{error}</p>}
      {data.last_close_error && !busy && (
        <p className="rounded-lg bg-danger-surface px-3 py-2 text-theme-sm text-danger-ink">The last try to close this month did not go through: {data.last_close_error}</p>
      )}
      {data.prior_adjustment_sen !== 0 && (
        <p className="rounded-lg bg-info-surface px-3 py-2 text-theme-sm text-info-ink">
          Prior-month adjustment: <span className="tabular-nums">{formatRm(data.prior_adjustment_sen)}</span>. An earlier closed month&apos;s figure has moved since its close, so this close carries the difference.
        </p>
      )}
      {!close && data.prior_checked_at && (
        <p className="text-theme-xs text-ink-muted">
          Earlier closed months as checked{" "}
          {new Date(data.prior_checked_at).toLocaleString("en-MY", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit", timeZone: "Asia/Kuala_Lumpur" })}{" "}
          (nightly). Closing the month recomputes them.
        </p>
      )}
      {close && close.drift_sen !== 0 && (
        <p className="rounded-lg bg-warning-surface px-3 py-2 text-theme-sm text-warning-ink">
          This month&apos;s live figure has moved by {formatRm(close.drift_sen)} since it was closed. The next close carries it as a prior-month adjustment.
        </p>
      )}

      {proofStep}

      {close ? (
        <>
          <Step n={2} title="Bank balances at month end" sub="What each cash account held on the last day." status={done("Done")}>
            <ul className="space-y-1 text-theme-sm">
              {close.cash_balances.map((b) => (
                <li key={b.name} className="flex justify-between gap-4 text-ink-muted">
                  <span>
                    {b.name}
                    {b.opening_sen !== undefined && <span className="ml-2 text-theme-xs tabular-nums">opened {formatRm(b.opening_sen)} · in {formatRm(b.in_sen ?? 0)} · out {formatRm(b.out_sen ?? 0)}</span>}
                  </span>
                  <span className="tabular-nums text-ink">{formatRm(b.balance_sen)}</span>
                </li>
              ))}
            </ul>
          </Step>
          <Step n={3} title="Share out the profit" sub="Operating profit, plus any prior-month adjustment, into the envelopes to the sen." status={done(formatRm(data.allocate_sen))}>
            <p className="text-theme-sm text-ink-muted">
              {formatRm(data.allocate_sen)} went into the envelopes on the last day of {data.label}. The Envelope Ledger lists each envelope&apos;s share.
            </p>
          </Step>
          <Step n={4} title="Do the records agree?" sub="What the company holds against what it owes or has set aside. Near zero means they agree." status={gapOk ? done("Agrees") : todo(`${formatRm(gap)} gap`)}>
            <CashEquationTable position={data.position} assetLabels={data.asset_labels} cashAccountsSen={cashSen} />
            <NewGap newGap={newGap} previous={data.previous_gap_sen} />
            {close.gap_note && <p className="mt-3 text-theme-sm text-ink-muted">Gap note: {close.gap_note}</p>}
          </Step>
          <Step n={5} title="Pack for the accountant" sub="Summary, register, ledgers, settlements, supplier balances, director accounts, KOL statements and every proof, in one ZIP." status={packStatus(close.pack)} open={close.pack?.status !== "ready"}>
            <MonthEndPackPanel closeId={close.id} period={data.period} pack={close.pack} onChanged={onChanged} />
          </Step>
          {close.can_reopen && (
            <form
              onSubmit={(e) => { e.preventDefault(); void run(() => reopenMonthClose(close.id, reopenReason.trim()), "Month reopened"); }}
              className="flex flex-wrap items-end gap-2 rounded-lg border border-dashed border-border p-4"
            >
              <div className="min-w-64 flex-1">
                <Label htmlFor="reopen_reason">Reopen this month — reason</Label>
                <Input id="reopen_reason" value={reopenReason} onChange={(e) => setReopenReason(e.target.value)} placeholder="A refund landed after the close" required />
              </div>
              <Button type="submit" size="small" variant="outlined" severity="danger" disabled={busy}>Reopen</Button>
            </form>
          )}
        </>
      ) : data.blocked_reason ? (
        <div className="space-y-2 rounded-lg bg-subtle px-4 py-3 text-theme-sm text-ink-muted">
          <p>
            <span className="font-medium text-ink">Can&apos;t close yet.</span> {data.blocked_reason}
          </p>
          {data.payouts_to_record.length > 0 && (
            <ul className="space-y-1">
              {data.payouts_to_record.map((p) => (
                <li key={p.id} className="flex flex-wrap justify-between gap-2">
                  <span className="text-ink">{p.label}</span>
                  <Link href={`/admin/accounting/settlements?gateway=${p.gateway}`} className={LINK}>
                    {p.unrecordable_reason ?? (p.needs_bank_date ? "Confirm bank date" : "Waits for the payout to be paid")}
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </div>
      ) : (
        <form onSubmit={handleClose} className="space-y-3">
          <Step n={2} title="Bank statements for the month" sub={`Four figures from each account's ${data.label} statement (RM).`} status={!allBalancesTyped ? todo("To enter") : wrongStatements > 0 ? todo(`${wrongStatements} to check`) : done("Adds up")} open>
            <div className="space-y-4">
              {data.cash_accounts.map((acc) => (
                <StatementFigures
                  key={acc.id}
                  account={acc}
                  typed={statements[acc.id] ?? {}}
                  onType={(field, value) => setStatements((c) => ({ ...c, [acc.id]: { ...c[acc.id], [field]: value } }))}
                  onArchive={() => void run(() => updateCashAccount(acc.id, { is_active: false }))}
                  onAttached={onChanged}
                />
              ))}
              <div className="flex max-w-md items-end gap-2">
                <div className="flex-1">
                  <Label htmlFor="new_cash_account">Add a cash account</Label>
                  <Input id="new_cash_account" value={newAccount} onChange={(e) => setNewAccount(e.target.value)} placeholder="LWF Maybank" />
                </div>
                <Button
                  type="button"
                  size="small"
                  variant="outlined"
                  disabled={busy || !newAccount.trim()}
                  onClick={() => void run(async () => { await createCashAccount(newAccount.trim()); setNewAccount(""); })}
                >
                  Add
                </Button>
              </div>
            </div>
          </Step>

          <Step
            n={3}
            title="Share out the profit"
            sub={`Allocate exactly ${formatRm(data.allocate_sen)} across the envelopes.`}
            status={allocatedSen === data.allocate_sen ? done("Exact") : todo(`${formatRm(allocatedSen)} of ${formatRm(data.allocate_sen)}`)}
            open
          >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {data.envelopes.map((env) => (
                <div key={env.id}>
                  <Label htmlFor={`alloc_${env.id}`}>{env.name} (RM)</Label>
                  <Input id={`alloc_${env.id}`} value={allocations[env.id] ?? ""} onChange={(e) => setAllocations((c) => ({ ...c, [env.id]: e.target.value }))} placeholder="0.00" />
                </div>
              ))}
            </div>
          </Step>

          <Step n={4} title="Do the records agree?" sub="What the company holds against what it owes or has set aside. Near zero means they agree." status={!allBalancesTyped ? todo("After step 2") : gapOk ? done("Agrees") : todo(`${formatRm(gap)} gap`)} open>
            <CashEquationTable position={data.position} assetLabels={data.asset_labels} cashAccountsSen={cashSen} />
            {allBalancesTyped && <NewGap newGap={newGap} previous={data.previous_gap_sen} />}
            <div className="mt-4">
              <Label htmlFor="gap_note">Gap note {gapOk ? "(optional)" : "(required: the gap, or its change since the last close, is above RM1)"}</Label>
              <Textarea id="gap_note" value={gapNote} onChange={(e) => setGapNote(e.target.value)} rows={2} placeholder="e.g. RM20 transfer to Digiflazz left the bank on 30 Sep, credited 1 Oct" />
            </div>
          </Step>

          <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-surface px-4 py-3">
            <p role="status" className="text-theme-sm text-ink-muted">
              {waiting ? `${waiting} You can leave this page and come back.` : "Step 5, the pack for the accountant, is built after the close."}
            </p>
            <Button type="submit" disabled={busy}>{busy ? "Closing…" : `Close ${data.label}`}</Button>
          </div>
        </form>
      )}
    </section>
  );
}

/** The gap itself carries over; only its change since the last close is posted this month, to suspense and never to profit. */
function NewGap({ newGap, previous }: { newGap: number; previous: number }) {
  if (newGap === 0) return previous === 0 ? null : <p className="mt-3 text-theme-sm text-ink-muted">All of this gap was carried from the last close ({formatRm(previous)}). Nothing new is unexplained this month.</p>;
  return (
    <p className={`mt-3 text-theme-sm ${Math.abs(newGap) > 100 ? "text-warning-ink" : "text-ink-muted"}`}>
      The gap moved by {formatRm(newGap)} since the last close ({formatRm(previous)}). That change goes to the accountant&apos;s suspense account, not to profit, and stays there until its cause is recorded. Look for the cause first.
    </p>
  );
}

type StepStatus = { tone: "success" | "warn" | "info" | "danger"; text: string };
const done = (text: string): StepStatus => ({ tone: "success", text });
const todo = (text: string): StepStatus => ({ tone: "warn", text });

function packStatus(pack: MonthEndPack | null): StepStatus {
  if (pack === null) return todo("Not built");
  if (pack.status === "pending") return { tone: "info", text: "Building…" };
  if (pack.status === "failed") return { tone: "danger", text: "Failed" };
  return done(`Ready · v${pack.version}`);
}

/** One numbered step; native <details>, so it folds without script and stays keyboard-accessible. */
function Step({ n, title, sub, status, open = false, children }: { n: number; title: string; sub: string; status: StepStatus; open?: boolean; children: React.ReactNode }) {
  const dot = status.tone === "success" ? "bg-success-surface text-success-ink" : status.tone === "danger" ? "bg-danger-surface text-danger-ink" : status.tone === "info" ? "bg-info-surface text-info-ink" : "bg-warning-surface text-warning-ink";
  return (
    <details open={open} className="group overflow-hidden rounded-lg border border-border bg-surface shadow-xs">
      <summary className="grid cursor-pointer list-none grid-cols-[2rem_minmax(0,1fr)_auto] items-center gap-3 px-4 py-3 [&::-webkit-details-marker]:hidden">
        <span className={`grid size-7 place-items-center rounded-full text-theme-xs font-semibold ${dot}`}>{n}</span>
        <span>
          <span className="block text-theme-sm font-semibold text-ink">{title}</span>
          <span className="block text-theme-xs text-ink-muted">{sub}</span>
        </span>
        <Tag severity={status.tone}>{status.text}</Tag>
      </summary>
      <div className="border-t border-border px-4 py-4 sm:pl-[3.75rem]">{children}</div>
    </details>
  );
}
