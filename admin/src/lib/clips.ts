import { apiFetch, apiUpload } from "@/lib/api-client";
import type { ClipPlatform } from "@/lib/clip-terms";

/** ADR-148 PR 4: the clip review queue (decisions 11, 12, 30). */
export type ClipReviewReason = "first_clips" | "sample" | "earnings" | "spike" | "drop" | "missing" | "disclosure" | "spot_check";

export type ClipQueueItem = {
  clip_id: number;
  review_id: number;
  reasons: ClipReviewReason[];
  opened_at: string | null;
  /** Y26: when a reviewer asked the clipper to turn the disclosure label on. */
  label_asked_at: string | null;
  clipper: { id: number; display_name: string; country: string };
  campaign: { id: number; title: string | null; hashtags: string[] };
  platform: ClipPlatform;
  account: string | null;
  video_url: string | null;
  posted_at: string;
  submitted_at: string;
  declared_at: string;
  earlier_reviews: number;
  status: ClipStatusView;
  counted_views: number | null;
  /** C6: the last check's counts, review staff only (TikTok's grant). Likes/comments null on YouTube. */
  latest_check: { checked_at: string; views: number | null; likes: number | null; comments: number | null } | null;
};

/** Likes per view at the last check, "3.1%"; null when the platform gave no like count. */
export function likeRate(check: ClipQueueItem["latest_check"]): string | null {
  if (!check || check.likes === null || !check.views) return null;
  return `${((check.likes / check.views) * 100).toFixed(1)}%`;
}

export type ClipQueuePage = { data: ClipQueueItem[]; meta: { current_page: number; last_page: number; total: number } };

export const REASON_LABEL: Record<ClipReviewReason, string> = {
  first_clips: "First clips",
  sample: "Random sample",
  earnings: "Past the earnings check",
  spike: "Spike, held",
  drop: "Views dropped >10%",
  missing: "Gone or hashtag missing",
  disclosure: "Paid promotion box off",
  spot_check: "Spot check",
};

export const listClipQueue = (page = 1) => apiFetch<ClipQueuePage>(`/api/clips/review-queue?page=${page}`);

/** Fired after a change to the queue made here, so the menu's count follows at once. */
export const CLIP_QUEUE_CHANGED = "clip-queue-changed";
function queueChanged<T>(result: T): T {
  window.dispatchEvent(new Event(CLIP_QUEUE_CHANGED));
  return result;
}

export type ClipDecision = { decision: "approve" | "reject"; reject_reason: string; disclosure_label_seen: boolean; screenshot: File | null };

export function decideClip(clipId: number, d: ClipDecision) {
  const form = new FormData();
  form.append("decision", d.decision);
  form.append("disclosure_label_seen", d.disclosure_label_seen ? "1" : "0");
  if (d.decision === "reject") form.append("reject_reason", d.reject_reason);
  if (d.screenshot) form.append("screenshot", d.screenshot);
  return apiUpload<{ review_id: number; decision: string }>(`/api/clips/${clipId}/review`, form).then(queueChanged);
}

export const askClipLabel = (clipId: number) => apiFetch<{ asked: boolean }>(`/api/clips/${clipId}/ask-label`, { method: "POST" });

/** ADR-148 decision 44: a campaign's clips with views and money (PR 5). */
export type ClipStatusView = "counting" | "in_review" | "held" | "final" | "unavailable" | "rejected";

export type CampaignClip = {
  id: number;
  campaign: { id: number; title: string | null };
  clipper: { id: number; display_name: string; country: string };
  platform: ClipPlatform;
  account: string | null;
  video_url: string | null;
  rate_per_1k_sen: number;
  min_views: number;
  max_per_clip_sen: number;
  /** Null once an unpaid clip's account was disconnected (C7). */
  counted_views: number | null;
  earned_sen: number;
  submitted_at: string;
  last_checked_at: string | null;
  status: ClipStatusView;
  counting_day: number | null;
  status_reason: string | null;
};

/** ADR-148 W10: every clip, or one campaign's or one clipper's, in the PekanClip panel. */
export const listClips = (filter: { campaign_id?: number; clipper_id?: number }, page = 1) => {
  const q = new URLSearchParams({ page: String(page) });
  if (filter.campaign_id) q.set("campaign_id", String(filter.campaign_id));
  if (filter.clipper_id) q.set("clipper_id", String(filter.clipper_id));
  return apiFetch<{ data: CampaignClip[]; meta: ClipQueuePage["meta"] }>(`/api/pekanclip/clips?${q}`);
};

export const restoreClip = (clipId: number) => apiFetch<{ restored: boolean }>(`/api/pekanclip/clips/${clipId}/restore`, { method: "POST" });

export const sendClipToReview = (clipId: number) => apiFetch<{ queued: boolean }>(`/api/pekanclip/clips/${clipId}/send-to-review`, { method: "POST" }).then(queueChanged);
