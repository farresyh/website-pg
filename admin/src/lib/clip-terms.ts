import { apiDownload, apiFetch, apiUpload } from "@/lib/api-client";

/** ADR-148 PR 3: a campaign's clip terms (decision 24) and the KOL's written OK (decision 27). */
export type ClipPlatform = "tiktok" | "youtube";

export type ClipTermsInput = {
  title: string;
  kol_name: string;
  cover_image_url: string | null;
  brief: string;
  must_include: string | null;
  source_links: string[];
  /** ADR-148 G5: one to three, every one required in the caption. */
  hashtags: string[];
  platforms: ClipPlatform[];
  budget_sen: number;
  rate_per_1k_sen: number;
  /** 0 = no limit (ADR-148 2026-12-24 addendum). */
  min_views: number;
  max_per_clip_sen: number;
  is_open: boolean;
};

export type ClipKolOk = { id: number; original_name: string; ok_on: string; uploaded_by: string | null; uploaded_at: string | null };

export type ClipTermsPayload = {
  terms: (ClipTermsInput & { used_sen: number; updated_at: string | null }) | null;
  accepting_clips: boolean;
  campaign_ended: boolean;
  kol_oks: ClipKolOk[];
  defaults: { budget_sen: number; rate_per_1k_sen: number; min_views: number; max_per_clip_sen: number; hashtags: string[]; platforms: ClipPlatform[] };
  rate_range_sen: [number, number];
};

export const PLATFORM_LABEL: Record<ClipPlatform, string> = { tiktok: "TikTok", youtube: "YouTube Shorts" };

const base = (campaignId: number) => `/api/campaigns/${campaignId}/clip-terms`;

export const getClipTerms = (campaignId: number) => apiFetch<ClipTermsPayload>(base(campaignId));

export const saveClipTerms = (campaignId: number, body: ClipTermsInput) =>
  apiFetch<ClipTermsPayload>(base(campaignId), { method: "PUT", body });

export function uploadKolOk(campaignId: number, file: File, okOn: string) {
  const form = new FormData();
  form.append("file", file);
  form.append("ok_on", okOn);
  return apiUpload<{ id: number }>(`${base(campaignId)}/kol-oks`, form);
}

export const downloadKolOk = (campaignId: number, ok: ClipKolOk) =>
  apiDownload(`${base(campaignId)}/kol-oks/${ok.id}`, ok.original_name);
