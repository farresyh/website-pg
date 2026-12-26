import { apiFetch } from "@/lib/api-client";

/**
 * ADR-136 PR 3b: the CS Assistant's settings and its Shadow drafts. Mirrors
 * `Admin\CsShadowController`. Shadow keeps its drafts to itself; Live sends them.
 */

export type Mode = "off" | "shadow" | "live";

export interface AssistantSettings {
  mode: Mode;
  /** In Live, these go to staff instead of being answered. */
  categories_off: string[];
  answer_model: string;
  judge_model: string;
  reassure_minutes: number;
  handover_minutes: number;
  manual_handover_minutes: number;
  burst_wait_seconds: number;
  takeover_hours: number;
  /** Malaysia time, "HH:MM"; closing may be after midnight. */
  staff_opens_at: string;
  staff_closes_at: string;
  handover_remind_minutes: number;
  handover_give_up_hours: number;
  handover_text_open: string;
  handover_text_closed: string;
  picture_text: string;
  daily_cost_cap_sen: number;
  live_min_drafts: number;
  live_min_accuracy_pct: number;
  live_handover_window_days: number;
  cost_cap_tripped_at?: string | null;
  updated_at?: string | null;
}

export interface SettingsResponse {
  data: AssistantSettings;
  models: string[];
  missing_keys: string[];
  spent_today_sen: number;
}

export const GRADES = [
  { value: "same", label: "Same meaning" },
  { value: "partly", label: "Partly right" },
  { value: "different", label: "Different" },
  { value: "correct_handover", label: "Correct handover" },
  { value: "should_have_handed_over", label: "Should have handed over" },
  { value: "should_have_answered", label: "Should have answered (knowledge had it)" },
  { value: "knowledge_gap", label: "Knowledge gap (not counted)" },
  { value: "unclear", label: "Unclear" },
] as const;
export type Grade = (typeof GRADES)[number]["value"];
export const gradeLabel = (g: string | null) => GRADES.find((x) => x.value === g)?.label ?? "—";

export interface Draft {
  id: number;
  question: string;
  order_numbers: string[] | null;
  asked_at: string;
  model: string;
  action: "reply" | "handover";
  reply: string | null;
  handover_reason: string | null;
  category: string | null;
  violations: string[] | null;
  error: string | null;
  staff_answer: string | null;
  grade: Grade | null;
  grade_note: string | null;
  judged_at: string | null;
  admin_grade: Grade | null;
  final_grade: Grade | null;
  brand: string | null;
}

export interface AccuracyRow {
  category: string;
  graded: number;
  right: number;
  accuracy_pct: number | null;
  should_have_handed_over: number;
  /** Inside the settings' window: only these block Live (ADR-136 2026-11-23 addendum). */
  should_have_handed_over_recent: number;
  /** Inside the same window as missed handovers (ADR-136 2026-11-30 addendum, 6). */
  guard_hits: number;
  /** Handed over with no approved entry covering it: not counted in the % (2026-11-30 addendum, 5). */
  knowledge_gaps: number;
  ready: boolean;
}

const BASE = "/api/cs-knowledge";

export const getSettings = () => apiFetch<SettingsResponse>(`${BASE}/assistant-settings`);
export const saveSettings = (s: AssistantSettings) => apiFetch<SettingsResponse>(`${BASE}/assistant-settings`, { method: "PUT", body: s });
export const listDrafts = (page: number, category: string, grade: string) => {
  const q = new URLSearchParams({ page: String(page) });
  if (category) q.set("category", category);
  if (grade) q.set("grade", grade);
  return apiFetch<{ data: Draft[]; meta: { current_page: number; last_page: number; total: number } }>(`${BASE}/shadow-drafts?${q}`);
};
export const gradeDraft = (id: number, grade: Grade | null) =>
  apiFetch<{ id: number; admin_grade: Grade | null; final_grade: Grade | null }>(`${BASE}/shadow-drafts/${id}/grade`, { method: "PATCH", body: { grade } });
export const getAccuracy = () => apiFetch<{ data: AccuracyRow[] }>(`${BASE}/shadow-accuracy`);
