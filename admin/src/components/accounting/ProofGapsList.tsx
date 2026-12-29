"use client";

/**
 * ADR-083 2026-11-25 addendum, decisions 5 and 6: the month's records that
 * moved real money with no proof. Each takes a proof file or a written
 * reason; the month can't close until the list is empty. Shown on a closed
 * month too, where late proof is still accepted.
 */

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Tag } from "@/components/ui/tag";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { rmAccounting } from "@/components/accounting/summaryLines";
import { addAccountingEvidence, type ProofGap } from "@/lib/accounting-summary";

const MIN_NOTE = 10;

function messageOf(err: unknown): string {
  if (!(err instanceof ApiError)) return "Something went wrong.";
  const errors = err.payload?.errors as Record<string, string[]> | undefined;
  return (errors ? Object.values(errors).flat()[0] : undefined) ?? err.message;
}

function GapRow({ gap, onAdded }: { gap: ProofGap; onAdded: () => Promise<void> | void }) {
  const [open, setOpen] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const id = `${gap.subject_type}_${gap.subject_id}`;
  const isStatement = gap.subject_type === "bank_statement";
  const ready = file !== null || note.trim().length >= MIN_NOTE;

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      await addAccountingEvidence(gap.subject_type, gap.subject_id, file ? { file } : { note: note.trim() });
      notify.success("Proof added", isStatement ? gap.description : `${gap.subject_label} · ${rmAccounting(gap.amount_sen)}`);
      await onAdded();
    } catch (err) {
      notify.stickyError("Could not add the proof", messageOf(err));
    } finally {
      setBusy(false);
    }
  }

  return (
    <li className="py-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="min-w-0">
          <p className="text-theme-sm text-ink">
            <span className="tabular-nums">{gap.date}</span> · {gap.subject_label}
            {!isStatement && <> · <span className="font-medium tabular-nums">{rmAccounting(gap.amount_sen)}</span></>}
            {gap.problem === "file_missing" && <Tag severity="danger" className="ml-2">File missing</Tag>}
          </p>
          <p className="truncate text-theme-xs text-ink-muted">{gap.description}</p>
        </div>
        {!open && (
          <Button size="small" variant="outlined" onClick={() => setOpen(true)}>
            Add proof
          </Button>
        )}
      </div>
      {open && (
        <form onSubmit={submit} className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <Label htmlFor={`${id}_file`}>{isStatement ? "Statement for the month" : "Receipt or bank proof"}</Label>
            <input
              id={`${id}_file`}
              type="file"
              accept=".jpg,.jpeg,.png,.pdf"
              onChange={(e) => setFile(e.target.files?.[0] ?? null)}
              className="block w-full text-theme-sm text-ink-muted file:mr-3 file:rounded-lg file:border-0 file:bg-subtle file:px-3 file:py-2 file:text-theme-xs file:text-ink"
            />
          </div>
          <div>
            <Label htmlFor={`${id}_note`}>Or: why there is none</Label>
            <Textarea id={`${id}_note`} value={note} onChange={(e) => setNote(e.target.value)} rows={2} maxLength={1000} disabled={file !== null} placeholder={isStatement ? "e.g. No movement and no balance this month; the bank issued no statement." : "e.g. Paid by card; the vendor issues no receipt. See the bank statement."} />
          </div>
          <div className="flex gap-2 sm:col-span-2">
            <Button type="submit" size="small" disabled={!ready || busy}>{busy ? "Saving…" : "Save proof"}</Button>
            <Button type="button" size="small" variant="text" onClick={() => setOpen(false)} disabled={busy}>Cancel</Button>
          </div>
        </form>
      )}
    </li>
  );
}

/** The first few, then the rest on request: a month can have dozens. */
const FIRST = 5;

export function ProofGapsList({ gaps, onAdded }: { gaps: ProofGap[]; onAdded: () => Promise<void> | void }) {
  const [all, setAll] = useState(false);
  if (gaps.length === 0) return null;
  const shown = all ? gaps : gaps.slice(0, FIRST);

  return (
    <div>
      <p className="text-theme-xs text-ink-muted">
        Attach the receipt, bank proof or statement, or write why there is none. The accountant gets each one in the month-end pack.
      </p>
      <ul className="mt-1 divide-y divide-border">
        {shown.map((g) => (
          <GapRow key={`${g.subject_type}:${g.subject_id}`} gap={g} onAdded={onAdded} />
        ))}
      </ul>
      {gaps.length > FIRST && (
        <button type="button" onClick={() => setAll((v) => !v)} className="mt-2 text-theme-sm font-medium text-cyan-ink hover:underline">
          {all ? "Show the first five" : `Show all ${gaps.length}`}
        </button>
      )}
    </div>
  );
}
