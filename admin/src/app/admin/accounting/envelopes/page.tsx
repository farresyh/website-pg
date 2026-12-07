"use client";

/**
 * ADR-083 Envelope Ledger (2026-09-28 addendum), reshaped by the
 * 2026-10-10 addendum: each action is one posting with lines into or out
 * of envelopes, and the company's loan balance per director is computed
 * from those postings. An envelope is an allocation — what money is for —
 * never where it sits: supplier top-ups and CHIP payouts are recorded in
 * their own modules, never here. Not a double-entry engine.
 */

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Tag } from "@/components/ui/tag";
import { getClientSession } from "@/lib/session";
import { useClientSession } from "@/hooks/useClientSession";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import {
  createBudgetEnvelope,
  downloadEnvelopeExport,
  getBudgetEnvelopeEntries,
  getBudgetEnvelopes,
  updateBudgetEnvelope,
  type BudgetEnvelope,
  type BudgetEnvelopeEntry,
  type BudgetEnvelopeIndex,
} from "@/lib/budget-envelopes";
import { rmAccounting as formatRm } from "@/components/accounting/summaryLines";
import { PostingForm } from "@/components/accounting/envelopes/PostingForm";
import { EntriesTable } from "@/components/accounting/envelopes/EntriesTable";
import { ErrorNote, PageHeader } from "@/components/accounting/kit";
import { Pending } from "@/components/reports/ReportKit";
import Link from "next/link";

export default function EnvelopeLedgerPage() {
  const router = useRouter();
  const session = useClientSession();

  const [index, setIndex] = useState<BudgetEnvelopeIndex | null>(null);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [entries, setEntries] = useState<BudgetEnvelopeEntry[]>([]);
  const [error, setError] = useState<string | null>(null);

  const [newEnvelopeName, setNewEnvelopeName] = useState("");
  const [showNewEnvelope, setShowNewEnvelope] = useState(false);
  const [showArchived, setShowArchived] = useState(false);
  const [renaming, setRenaming] = useState(false);
  const [renameValue, setRenameValue] = useState("");
  const [panel, setPanel] = useState<"record" | null>(null);

  function loadIndex() {
    return getBudgetEnvelopes()
      .then((data) => {
        setIndex(data);
        setSelectedId((current) => current ?? data.envelopes.find((e) => e.is_active)?.id ?? data.envelopes[0]?.id ?? null);
      })
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load envelopes."));
  }

  function loadEntries(envelopeId: number) {
    return getBudgetEnvelopeEntries(envelopeId)
      .then((data) => setEntries(data.entries))
      .catch((err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load entries."));
  }

  async function reload() {
    if (!session) return;
    setError(null);
    await Promise.all([loadIndex(), selectedId ? loadEntries(selectedId) : Promise.resolve()]);
  }

  useEffect(() => {
    const s = getClientSession();
    if (!s) {
      router.replace("/login");
      return;
    }
    loadIndex();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    if (session && selectedId) loadEntries(selectedId);
  }, [session, selectedId]);

  const envelopes = index?.envelopes ?? [];
  const selectedEnvelope = envelopes.find((e) => e.id === selectedId) ?? null;

  async function run(action: () => Promise<unknown>, fallback: string, success?: string) {
    if (!session) return;
    try {
      await action();
      if (success) notify.success(success);
      await reload();
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : fallback);
    }
  }

  async function handleCreateEnvelope(e: React.FormEvent) {
    e.preventDefault();
    if (!session || !newEnvelopeName.trim()) return;
    await run(async () => {
      await createBudgetEnvelope(newEnvelopeName.trim());
      setNewEnvelopeName("");
      setShowNewEnvelope(false);
    }, "Could not create envelope.", "Envelope created");
  }

  async function handleRename(e: React.FormEvent) {
    e.preventDefault();
    if (!session || !selectedEnvelope || !renameValue.trim()) return;
    await run(async () => {
      await updateBudgetEnvelope(selectedEnvelope.id, { name: renameValue.trim() });
      setRenaming(false);
    }, "Could not rename this envelope.", "Envelope renamed");
  }

  /** Never a hard delete. Archiving needs a zero balance; the backend explains if not. */
  function handleToggleArchive(envelope: BudgetEnvelope) {
    if (!session) return;
    return run(() => updateBudgetEnvelope(envelope.id, { is_active: !envelope.is_active }), "Could not update this envelope.", envelope.is_active ? "Envelope archived" : "Envelope restored");
  }

  async function handleExport() {
    if (!session) return;
    try {
      await downloadEnvelopeExport();
      notify.success("Envelope export downloaded");
    } catch {
      notify.error("Export failed");
    }
  }

  if (!session || !index) {
    return <Pending error={error} />;
  }

  const owedTotal = index.loan_balances.reduce((sum, b) => sum + b.balance_sen, 0);

  return (
    <div>
      <PageHeader
        title="Envelope Ledger"
        back={{ href: "/admin/accounting", label: "Accounting" }}
        actions={
          <Button size="small" variant="outlined" onClick={() => void handleExport()}>
            Export CSV
          </Button>
        }
      >
        What the company&apos;s money is set aside for. Supplier top-ups and payment gateway payouts move money between
        places, not between envelopes, so they are never recorded here. Profit comes in once a month, from the{" "}
        <Link href="/admin/accounting/summary" className="font-medium text-cyan-ink hover:underline">
          month close
        </Link>
        .
      </PageHeader>

      {error && <ErrorNote className="mb-4">{error}</ErrorNote>}

      <div className="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {envelopes.filter((e) => e.is_active).map((envelope) => (
          <button
            key={envelope.id}
            type="button"
            onClick={() => setSelectedId(envelope.id)}
            className={`rounded-lg border p-4 text-left shadow-xs transition ${
              selectedId === envelope.id
                ? "border-cyan-ink bg-info-surface"
                : "border-border bg-surface hover:border-border-strong"
            }`}
          >
            <p className="text-theme-xs text-ink-muted">{envelope.name}</p>
            <p className={`mt-1 text-xl font-semibold tabular-nums ${envelope.balance_sen < 0 ? "text-danger-ink" : "text-ink"}`}>
              {formatRm(envelope.balance_sen)}
            </p>
            {envelope.balance_sen < 0 && <p className="mt-1 text-theme-xs text-danger-ink">Over budget — transfer money in.</p>}
          </button>
        ))}
      </div>

      <div className="mb-6 rounded-lg border border-border bg-surface p-4 shadow-xs">
        <p className="text-theme-xs font-medium text-ink-muted">
          Owed to directors (loans, and expenses they paid themselves) — <span className="tabular-nums text-ink">{formatRm(owedTotal)}</span>
        </p>
        <div className="mt-2 flex flex-wrap gap-x-8 gap-y-1 text-theme-sm">
          {index.loan_balances.map((b) => (
            <span key={b.counterparty} className="text-ink">
              {b.label}: <span className="font-medium tabular-nums">{formatRm(b.balance_sen)}</span>
            </span>
          ))}
        </div>
      </div>

      <div className="mb-6 flex items-center gap-4">
        {!showNewEnvelope ? (
          <button type="button" onClick={() => setShowNewEnvelope(true)} className="text-theme-sm text-cyan-ink hover:underline">
            + New envelope
          </button>
        ) : (
          <form onSubmit={handleCreateEnvelope} className="flex items-end gap-2">
            <div>
              <Label htmlFor="new_envelope_name">Envelope name</Label>
              <Input id="new_envelope_name" value={newEnvelopeName} onChange={(e) => setNewEnvelopeName(e.target.value)} placeholder="Staff Bonus" />
            </div>
            <Button type="submit" size="small">Create</Button>
            <Button type="button" size="small" variant="outlined" onClick={() => setShowNewEnvelope(false)}>Cancel</Button>
          </form>
        )}
        {envelopes.some((e) => !e.is_active) && (
          <button type="button" onClick={() => setShowArchived((v) => !v)} className="text-theme-sm text-ink-muted hover:underline">
            {showArchived ? "Hide" : "Show"} archived ({envelopes.filter((e) => !e.is_active).length})
          </button>
        )}
      </div>

      {showArchived && (
        <div className="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {envelopes.filter((e) => !e.is_active).map((envelope) => (
            <div key={envelope.id} className="flex items-center justify-between rounded-lg border border-dashed border-border p-3 text-theme-sm">
              <button type="button" onClick={() => setSelectedId(envelope.id)} className="text-left text-ink-muted hover:underline">
                {envelope.name} — {formatRm(envelope.balance_sen)}
              </button>
              <Button type="button" size="small" variant="outlined" onClick={() => handleToggleArchive(envelope)}>Reactivate</Button>
            </div>
          ))}
        </div>
      )}

      {selectedEnvelope && (
        <>
          <div className="mb-4 flex items-center justify-between">
            {!renaming ? (
              <span className="flex items-center gap-2">
                <h2 className="text-base font-semibold text-ink">{selectedEnvelope.name}</h2>
                {!selectedEnvelope.is_active && <Tag severity="secondary">Archived</Tag>}
                <button
                  type="button"
                  onClick={() => { setRenaming(true); setRenameValue(selectedEnvelope.name); }}
                  className="text-theme-xs text-ink-muted hover:underline"
                >
                  Rename
                </button>
                <button type="button" onClick={() => handleToggleArchive(selectedEnvelope)} className="text-theme-xs text-ink-muted hover:underline">
                  {selectedEnvelope.is_active ? "Archive" : "Reactivate"}
                </button>
              </span>
            ) : (
              <form onSubmit={handleRename} className="flex items-center gap-2">
                <Input value={renameValue} onChange={(e) => setRenameValue(e.target.value)} className="h-9 w-48" />
                <Button type="submit" size="small">Save</Button>
                <Button type="button" size="small" variant="outlined" onClick={() => setRenaming(false)}>Cancel</Button>
              </form>
            )}
            <div className="flex gap-2">
              <Button size="small" onClick={() => setPanel((p) => (p === "record" ? null : "record"))}>
                {panel === "record" ? "Cancel" : "Record"}
              </Button>
            </div>
          </div>

          {panel === "record" && (
            <PostingForm
              key={selectedEnvelope.id}
              index={index}
              defaultEnvelopeId={selectedEnvelope.is_active ? selectedEnvelope.id : null}
              onRecorded={async () => { setPanel(null); await reload(); }}
            />
          )}

          <EntriesTable entries={entries} onChanged={reload} onError={setError} />
        </>
      )}
    </div>
  );
}
