import { apiFetch } from "@/lib/api-client";
import type { Category } from "@/lib/cs-knowledge";

/** ADR-136 2026-12-26 addendum, PR 3: what the assistant answered. Mirrors `Admin\CsAnswersController`. */

export type Outcome = "sent" | "sending" | "not_sent" | "handed_over" | "nothing";
export type Show = "" | "answered" | "handed_over" | "wrong";

export interface Answer {
  id: number;
  question: string;
  order_numbers: string[] | null;
  asked_at: string;
  action: "reply" | "handover";
  reply: string | null;
  handover_reason: string | null;
  category: Category | null;
  entry_ids: number[] | null;
  violations: string[] | null;
  error: string | null;
  marked_wrong_at: string | null;
  brand: string | null;
  outcome: Outcome;
}

/** The last 30 days, one row per topic. */
export interface TopicCount {
  category: Category;
  answered: number;
  handed_over: number;
  wrong: number;
}

export interface AnswersResponse {
  data: Answer[];
  meta: { current_page: number; last_page: number; total: number };
  topics: TopicCount[];
}

const URL = "/api/cs-knowledge/answers";

export function listAnswers(category: string, show: Show, page: number) {
  const q = new URLSearchParams({ page: String(page), ...(category && { category }), ...(show && { show }) });
  return apiFetch<AnswersResponse>(`${URL}?${q}`);
}

export const markWrong = (id: number, wrong: boolean) =>
  apiFetch<{ id: number; marked_wrong_at: string | null }>(`${URL}/${id}/wrong`, { method: "PATCH", body: { wrong } });
