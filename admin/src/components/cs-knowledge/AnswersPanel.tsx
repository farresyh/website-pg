"use client";

/**
 * ADR-136 2026-12-26 addendum, PR 3: what the assistant answered and what the
 * customer got. Marking an answer wrong is how a topic is judged now: fix the
 * entry behind it, or switch the topic off in Settings.
 */

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { SimpleSelect } from "@/components/ui/select";
import { notify } from "@/components/ui/toast";
import { StatusText } from "@/components/orders/StatusText";
import { listErrorMessage, useListQuery } from "@/hooks/useListQuery";
import { ApiError } from "@/lib/api-client";
import { listAnswers, markWrong, type Answer, type Outcome, type Show } from "@/lib/cs-answers";
import { reasonLabel } from "@/lib/cs-handovers";
import { CATEGORIES, categoryLabel } from "@/lib/cs-knowledge";

const OUTCOMES: Record<Outcome, { label: string; severity: "success" | "info" | "danger" | "warn" | "secondary" }> = {
  sent: { label: "Sent", severity: "success" },
  sending: { label: "Sending", severity: "info" },
  not_sent: { label: "Not sent", severity: "danger" },
  handed_over: { label: "Handed to staff", severity: "warn" },
  nothing: { label: "Draft only", severity: "secondary" },
};

export default function AnswersPanel() {
  const [category, setCategory] = useState("");
  const [show, setShow] = useState<Show>("");
  const [page, setPage] = useState(1);
  const [busyId, setBusyId] = useState<number | null>(null);
  const list = useListQuery(JSON.stringify({ category, show, page }), () => listAnswers(category, show, page));
  const error = listErrorMessage(list.error, "Could not load the answers.");
  const meta = list.data?.meta;

  async function mark(a: Answer) {
    setBusyId(a.id);
    try {
      await markWrong(a.id, a.marked_wrong_at === null);
      list.reload();
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Could not save the mark.");
    } finally {
      setBusyId(null);
    }
  }

  return (
    <div className="space-y-6">
      <div className="overflow-x-auto rounded-lg border border-border bg-surface">
        <table className="w-full text-sm">
          <caption className="px-5 pt-4 text-start text-sm font-medium text-ink">Last 30 days</caption>
          <thead>
            <tr className="border-b border-border text-theme-xs text-ink-muted">
              {["Topic", "Answered", "Handed to staff", "Marked wrong"].map((h) => (
                <th key={h} scope="col" className="px-5 py-3 text-start font-medium">
                  {h}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-border">
            {(list.data?.topics ?? []).map((t) => (
              <tr key={t.category}>
                <td className="px-5 py-3 text-ink">{categoryLabel(t.category)}</td>
                <td className="px-5 py-3 text-ink-muted">{t.answered}</td>
                <td className="px-5 py-3 text-ink-muted">{t.handed_over}</td>
                <td className={`px-5 py-3 ${t.wrong > 0 ? "text-danger-ink" : "text-ink-muted"}`}>{t.wrong}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <div className="w-full sm:w-56">
          <SimpleSelect
            value={category}
            onChange={(v) => {
              setCategory(v);
              setPage(1);
            }}
            options={[{ value: "", label: "Every topic" }, ...CATEGORIES.map((c) => ({ value: c.value, label: c.label }))]}
          />
        </div>
        <div className="w-full sm:w-56">
          <SimpleSelect
            value={show}
            onChange={(v) => {
              setShow(v as Show);
              setPage(1);
            }}
            options={[
              { value: "", label: "Every answer" },
              { value: "answered", label: "Answered" },
              { value: "handed_over", label: "Handed to staff" },
              { value: "wrong", label: "Marked wrong" },
            ]}
          />
        </div>
        <Button size="small" variant="outlined" onClick={list.reload}>
          Refresh
        </Button>
      </div>

      {error && <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>}

      <div className="space-y-3">
        {(list.data?.data ?? []).map((a) => (
          <div key={a.id} className="rounded-lg border border-border bg-surface p-4">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-theme-xs text-ink-muted">
              <span>
                {new Date(a.asked_at).toLocaleString()} · {a.brand ?? "Unknown brand"} · {a.category ? categoryLabel(a.category) : "No topic"}
                {a.order_numbers?.length ? ` · ${a.order_numbers.join(", ")}` : ""}
              </span>
              <StatusText severity={OUTCOMES[a.outcome].severity}>{OUTCOMES[a.outcome].label}</StatusText>
            </div>
            <div className="grid gap-3 md:grid-cols-2">
              <div>
                <p className="mb-1 text-theme-xs font-medium text-ink-muted">Customer</p>
                <p className="text-theme-sm whitespace-pre-line text-ink">{a.question}</p>
              </div>
              <div>
                <p className="mb-1 text-theme-xs font-medium text-ink-muted">Assistant</p>
                {a.action === "handover" && a.handover_reason && <p className="mb-1 text-theme-xs text-warning-ink">{reasonLabel(a.handover_reason)}</p>}
                <p className="text-theme-sm whitespace-pre-line text-ink">{a.reply ?? "—"}</p>
                {a.violations?.length ? <p className="mt-1 text-theme-xs text-danger-ink">Blocked: {a.violations.join(", ")}</p> : null}
                {a.error && <p className="mt-1 text-theme-xs text-danger-ink">{a.error}</p>}
              </div>
            </div>
            <div className="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3">
              <p className="text-theme-xs text-ink-muted">
                {a.entry_ids?.length ? `Used knowledge ${a.entry_ids.map((id) => `#${id}`).join(", ")}` : "Used no knowledge entry"}
              </p>
              <Button size="small" variant="outlined" severity={a.marked_wrong_at ? undefined : "danger"} disabled={busyId === a.id} onClick={() => mark(a)}>
                {a.marked_wrong_at ? "Undo wrong" : "Mark wrong"}
              </Button>
            </div>
          </div>
        ))}
        {list.data && list.data.data.length === 0 && (
          <p className="rounded-lg border border-border bg-surface p-6 text-center text-sm text-ink-muted">
            Nothing here. Answers appear as customers write in, unless the assistant is Off in Settings.
          </p>
        )}
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-ink-muted">
          <span>
            Page {meta.current_page} of {meta.last_page} ({meta.total} total)
          </span>
          <div className="flex gap-2">
            <Button size="small" variant="outlined" disabled={meta.current_page <= 1} onClick={() => setPage((p) => p - 1)}>
              Previous
            </Button>
            <Button size="small" variant="outlined" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((p) => p + 1)}>
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}
