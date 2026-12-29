"use client";

/**
 * ADR-083 2026-12-29 second addendum, decisions 2 and 3: one cash account's
 * bank statement at the month close. Four figures from the statement, whose
 * own sum catches a mistyped one, and the statement's file unless the account
 * held nothing and moved nothing. The backend refuses what is flagged here.
 */

import { useState } from "react";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { rmAccounting as formatRm } from "@/components/accounting/summaryLines";
import { addAccountingEvidence, type CloseCashAccount } from "@/lib/accounting-summary";
import { STATEMENT_FIELDS, statementProblem, statementSen, type StatementField, type TypedStatement } from "@/lib/statement-figures";

const FIELD_LABELS: Record<StatementField, string> = { opening: "Opening balance", in: "Money in", out: "Money out", closing: "Closing balance" };

interface Props {
  account: CloseCashAccount;
  typed: TypedStatement;
  onType: (field: StatementField, value: string) => void;
  onArchive: () => void;
  onAttached: () => Promise<void> | void;
}

export function StatementFigures({ account, typed, onType, onArchive, onAttached }: Props) {
  const [busy, setBusy] = useState(false);
  const sen = statementSen(typed);
  const problem = sen && statementProblem(sen, account.last_balance_sen, account.has_statement_file);
  const messageId = `statement_${account.id}_message`;

  async function attach(file: File) {
    setBusy(true);
    try {
      await addAccountingEvidence("bank_statement", account.statement_id, { file });
      notify.success("Statement attached", account.name);
      await onAttached();
    } catch (err) {
      notify.stickyError("Could not attach the statement", err instanceof ApiError ? err.message : "Something went wrong.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <fieldset className="rounded-lg border border-border p-4">
      <legend className="px-1 text-theme-sm font-semibold text-ink">{account.name}</legend>
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <p className="text-theme-xs text-ink-muted">
          {account.last_balance_sen === null ? "Not in the last close, so there is no earlier balance to compare." : <>The last close ended at <span className="tabular-nums">{formatRm(account.last_balance_sen)}</span>.</>}
          {account.has_statement_file ? " Statement attached." : " No statement file attached."}
        </p>
        <button type="button" onClick={onArchive} aria-label={`Archive ${account.name}`} className="text-theme-xs text-ink-muted hover:underline">Archive</button>
      </div>
      <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        {STATEMENT_FIELDS.map((field) => (
          <div key={field}>
            <Label htmlFor={`cash_${account.id}_${field}`}>{FIELD_LABELS[field]}</Label>
            <Input id={`cash_${account.id}_${field}`} inputMode="decimal" value={typed[field] ?? ""} onChange={(e) => onType(field, e.target.value)} placeholder="0.00" aria-describedby={messageId} required />
          </div>
        ))}
      </div>
      <p id={messageId} role="status" className={`mt-2 text-theme-xs ${problem ? "text-warning-ink" : "text-ink-muted"}`}>
        {sen === null && "Type the four figures exactly as the statement shows them (RM)."}
        {sen && problem === null && "The four figures add up."}
        {sen && problem === "opening" && `The opening is not the last close's ${formatRm(account.last_balance_sen ?? 0)}. If the statement is right, last month closed on a wrong balance.`}
        {sen && problem === "sum" && `Opening + in − out is ${formatRm(sen.opening + sen.in - sen.out)}, not ${formatRm(sen.closing)}. Check the figures against the statement.`}
        {problem === "file" && "Attach the statement: a written reason is enough only for an account with no money and no movement."}
      </p>
      {problem === "file" && (
        <div className="mt-2">
          <Label htmlFor={`statement_${account.id}_file`}>{busy ? "Attaching…" : "Statement for the month"}</Label>
          <input
            id={`statement_${account.id}_file`}
            type="file"
            accept=".jpg,.jpeg,.png,.pdf"
            disabled={busy}
            onChange={(e) => { const file = e.target.files?.[0]; if (file) void attach(file); }}
            className="block w-full text-theme-sm text-ink-muted file:mr-3 file:rounded-lg file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-theme-xs file:text-ink"
          />
        </div>
      )}
    </fieldset>
  );
}
