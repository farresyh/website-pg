"use client";

/**
 * ADR-136 decisions 7, 11, 22, 25, 27 and 33 (PR 3b): the assistant's settings.
 * Off stops everything; Shadow drafts answers and never sends them; Live sends them.
 */

import { useEffect, useState } from "react";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Input } from "@/components/ui/input";
import { SimpleSelect } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Button } from "@/components/ui/button";
import { notify } from "@/components/ui/toast";
import { ApiError } from "@/lib/api-client";
import { getSettings, saveSettings, type AssistantSettings, type SettingsResponse } from "@/lib/cs-shadow";
import { CATEGORIES } from "@/lib/cs-knowledge";
import { formatRm } from "@/lib/money";

type NumberKey =
  | "reassure_minutes"
  | "handover_minutes"
  | "manual_handover_minutes"
  | "burst_wait_seconds"
  | "takeover_hours"
  | "handover_remind_minutes"
  | "handover_give_up_hours"
  | "daily_cost_cap_sen"
  | "live_min_drafts"
  | "live_min_accuracy_pct"
  | "live_handover_window_days";

const NUMBERS: { key: NumberKey; label: string; hint: string }[] = [
  { key: "reassure_minutes", label: "Reassure until (minutes after paid)", hint: "Below this, a paid order that has not arrived is simply reassured." },
  { key: "handover_minutes", label: "Hand over after (minutes after paid)", hint: "Past this, a paid order that has not arrived goes to staff." },
  { key: "manual_handover_minutes", label: "Manual games: hand over after (minutes)", hint: "Manual and joki games take longer, so they get their own limit." },
  { key: "burst_wait_seconds", label: "Wait for the customer to finish (seconds)", hint: "One answer for the whole burst of messages." },
  {
    key: "takeover_hours",
    label: "Staff takeover (hours)",
    hint: "After staff reply in a chat, the assistant stays out of it this long. Drafts asked then are not counted for Live.",
  },
  { key: "handover_remind_minutes", label: "Remind staff after (minutes)", hint: "Once per handover. Time outside staff hours does not count." },
  { key: "handover_give_up_hours", label: "Give the chat back after (hours)", hint: "If staff never reply, the assistant may answer the customer's next message." },
  { key: "daily_cost_cap_sen", label: "Daily cost cap (sen)", hint: "Reaching it switches the assistant Off for the rest of the day." },
  { key: "live_min_drafts", label: "Ready for Live: at least this many graded drafts", hint: "Per category." },
  { key: "live_min_accuracy_pct", label: "Ready for Live: at least this % right", hint: "Same meaning, partly right or correct handover." },
  {
    key: "live_handover_window_days",
    label: "Ready for Live: no missed handover in the last (days)",
    hint: "A \"should have handed over\" older than this no longer blocks; it still counts against the %.",
  },
];

export default function AssistantSettingsPanel() {
  const [res, setRes] = useState<SettingsResponse | null>(null);
  const [form, setForm] = useState<AssistantSettings | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    getSettings().then(
      (r) => {
        setRes(r);
        setForm(r.data);
      },
      (err: unknown) => setError(err instanceof ApiError ? err.message : "Could not load the settings."),
    );
  }, []);

  async function save() {
    if (!form) return;
    setBusy(true);
    try {
      const r = await saveSettings(form);
      setRes(r);
      setForm(r.data);
      notify.success("Settings saved");
    } catch (err) {
      notify.error(err instanceof ApiError ? err.message : "Could not save.");
    } finally {
      setBusy(false);
    }
  }

  if (error) return <p className="rounded-lg bg-danger-surface px-4 py-3 text-sm text-danger-ink">{error}</p>;
  if (!res || !form) return <p className="p-6 text-center text-sm text-ink-muted">Loading…</p>;

  const models = res.models.map((m) => ({ value: m, label: m }));

  return (
    <div className="max-w-3xl space-y-6">
      {res.data.cost_cap_tripped_at && res.data.mode === "off" && (
        <p className="rounded-lg bg-warning-surface px-4 py-3 text-sm text-warning-ink">
          The daily cost cap switched the assistant Off at {new Date(res.data.cost_cap_tripped_at).toLocaleString()}. Switch it back on to resume.
        </p>
      )}
      {res.missing_keys.length > 0 && (
        <p className="rounded-lg bg-warning-surface px-4 py-3 text-sm text-warning-ink">
          Not set on the server: {res.missing_keys.join(", ")}. Nothing is drafted or graded until it is.
        </p>
      )}

      <div className="rounded-lg border border-border bg-surface p-5">
        <div className="grid gap-4 sm:grid-cols-3">
          <div>
            <Label htmlFor="cs-mode">Mode</Label>
            <SimpleSelect
              id="cs-mode"
              value={form.mode}
              onChange={(v) => setForm({ ...form, mode: v as AssistantSettings["mode"] })}
              options={[
                { value: "off", label: "Off" },
                { value: "shadow", label: "Shadow (drafts only)" },
                { value: "live", label: "Live (answers customers)" },
              ]}
            />
          </div>
          <div>
            <Label htmlFor="cs-answer">Answers with</Label>
            <SimpleSelect id="cs-answer" value={form.answer_model} onChange={(v) => setForm({ ...form, answer_model: v })} options={models} />
          </div>
          <div>
            <Label htmlFor="cs-judge">Grades and writes suggestions with</Label>
            <SimpleSelect id="cs-judge" value={form.judge_model} onChange={(v) => setForm({ ...form, judge_model: v })} options={models} />
          </div>
        </div>
        <p className="mt-3 text-theme-xs text-ink-muted">
          In Shadow the assistant writes an answer to every customer message on the support number and sends nothing. Each night its
          drafts are graded against what staff replied. In Live it sends the answer, or hands the chat to the CS Staff group; it needs that
          group linked (Handovers tab). Spent today: {formatRm(res.spent_today_sen)} of{" "}
          {formatRm(res.data.daily_cost_cap_sen)}.
        </p>
      </div>

      <fieldset className="rounded-lg border border-border bg-surface p-5">
        <legend className="sr-only">Topics the assistant answers in Live</legend>
        <p className="text-sm font-medium text-ink">Topics it answers in Live</p>
        <p className="mt-1 mb-4 text-theme-xs text-ink-subtle">A topic switched off goes to staff instead.</p>
        <div className="grid gap-3 sm:grid-cols-3">
          {CATEGORIES.map((c) => (
            <div key={c.value} className="flex items-center gap-3 text-sm text-ink">
              <Switch
                ariaLabel={c.label}
                checked={!form.categories_off.includes(c.value)}
                onChange={(on) =>
                  setForm({ ...form, categories_off: on ? form.categories_off.filter((x) => x !== c.value) : [...form.categories_off, c.value] })
                }
              />
              {c.label}
            </div>
          ))}
        </div>
      </fieldset>

      <div className="grid gap-4 rounded-lg border border-border bg-surface p-5 sm:grid-cols-2">
        {NUMBERS.map(({ key, label, hint }) => (
          <div key={key}>
            <Label htmlFor={`cs-${key}`}>{label}</Label>
            <Input
              id={`cs-${key}`}
              type="number"
              min={1}
              value={String(form[key])}
              onChange={(e) => setForm({ ...form, [key]: Number(e.target.value) })}
            />
            <p className="mt-1 text-theme-xs text-ink-subtle">{hint}</p>
          </div>
        ))}
      </div>

      <div className="grid gap-4 rounded-lg border border-border bg-surface p-5 sm:grid-cols-2">
        <div>
          <Label htmlFor="cs-opens">Staff online from (Malaysia time)</Label>
          <Input id="cs-opens" type="time" value={form.staff_opens_at} onChange={(e) => setForm({ ...form, staff_opens_at: e.target.value })} />
        </div>
        <div>
          <Label htmlFor="cs-closes">Staff online until</Label>
          <Input id="cs-closes" type="time" value={form.staff_closes_at} onChange={(e) => setForm({ ...form, staff_closes_at: e.target.value })} />
          <p className="mt-1 text-theme-xs text-ink-subtle">Earlier than the opening time means the next morning.</p>
        </div>
        <div>
          <Label htmlFor="cs-text-open">Customer is told, staff online</Label>
          <Textarea id="cs-text-open" rows={3} maxLength={500} value={form.handover_text_open} onChange={(e) => setForm({ ...form, handover_text_open: e.target.value })} />
        </div>
        <div>
          <Label htmlFor="cs-text-closed">Customer is told, staff offline</Label>
          <Textarea id="cs-text-closed" rows={3} maxLength={500} value={form.handover_text_closed} onChange={(e) => setForm({ ...form, handover_text_closed: e.target.value })} />
          <p className="mt-1 text-theme-xs text-ink-subtle">{"{opens}"} becomes the opening time, for example &quot;11 pagi&quot;.</p>
        </div>
        <div className="sm:col-span-2">
          <Label htmlFor="cs-text-picture">Customer sends a picture with no words</Label>
          <Textarea id="cs-text-picture" rows={3} maxLength={500} value={form.picture_text} onChange={(e) => setForm({ ...form, picture_text: e.target.value })} />
          <p className="mt-1 text-theme-xs text-ink-subtle">Asked once. A second picture goes to staff.</p>
        </div>
      </div>

      <div className="flex justify-end">
        <Button onClick={save} disabled={busy}>
          {busy ? "Saving…" : "Save settings"}
        </Button>
      </div>
    </div>
  );
}
