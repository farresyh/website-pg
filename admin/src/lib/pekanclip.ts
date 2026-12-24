import { apiFetch } from "@/lib/api-client";

/** ADR-148 W10: the PekanClip panel's clippers, payout worklist and settings. */

export type ClipperRow = {
  id: number;
  display_name: string;
  email: string | null;
  country: string;
  language: string;
  status: "active" | "suspended" | "closed";
  status_reason: string | null;
  /** Y10: reaches YouTube before it opens to everyone. */
  is_test: boolean;
  joined_at: string;
  clips: number;
  balance_sen: number;
  held_for_review_sen: number;
  bank_set: boolean;
  bank_country: string | null;
};

export type Paged<T> = { data: T[]; meta: { current_page: number; last_page: number; total: number } };

export const listClippers = (page = 1) => apiFetch<Paged<ClipperRow>>(`/api/pekanclip/clippers?page=${page}`);

export const suspendClipper = (id: number, reason: string) =>
  apiFetch<{ status: string }>(`/api/pekanclip/clippers/${id}/suspend`, { method: "POST", body: { reason } });

export const closeClipper = (id: number, reason: string) =>
  apiFetch<{ status: string }>(`/api/pekanclip/clippers/${id}/close`, { method: "POST", body: { reason } });

export const reactivateClipper = (id: number) => apiFetch<{ status: string }>(`/api/pekanclip/clippers/${id}/reactivate`, { method: "POST" });

export const markTestClipper = (id: number, isTest: boolean) =>
  apiFetch<{ is_test: boolean }>(`/api/pekanclip/clippers/${id}/test`, { method: "POST", body: { is_test: isTest } });

export type ClipperPayoutSkip = "no_bank" | "open_ticket" | "suspended";

/** Decision 38, W12: who got no ticket this month and why. */
export type ClipperPayoutRun = {
  period: string;
  skipped: { clipper_id: number; name: string; balance: number; held_for_review: number; amount: number; skip: ClipperPayoutSkip }[];
  below_min: { count: number; balance: number; held_for_review: number };
  stale_tickets: { id: number; clipper_id: number; name: string | null; amount: number; payout_period: string }[];
};

export const getClipperPayoutRun = () => apiFetch<ClipperPayoutRun>("/api/pekanclip/payout-run");

export type PekanClipSettings = {
  clipper_signups_open: boolean;
  clip_youtube_open: boolean;
  clip_review_first_n: number;
  clip_review_sample_percent: number;
  clip_review_earnings_sen: number;
  clip_spike_hold_sen: number;
  /** Basis points: 300 = 3.00% likes per view. */
  clip_spike_like_pass_bp: number;
  clip_payout_min_my_sen: number;
  clip_payout_min_foreign_sen: number;
  clip_tt_fee_sen: number;
  clip_payout_envelope_id: number | null;
  envelopes: { id: number; name: string }[];
};

export const getPekanClipSettings = () => apiFetch<PekanClipSettings>("/api/pekanclip/settings");

export const savePekanClipSettings = (body: Partial<Omit<PekanClipSettings, "envelopes">>) =>
  apiFetch<PekanClipSettings>("/api/pekanclip/settings", { method: "PATCH", body });
