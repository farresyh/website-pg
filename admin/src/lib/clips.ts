import { apiFetch, apiUpload } from "@/lib/api-client";
import type { ClipPlatform } from "@/lib/clip-terms";

/** ADR-148 PR 4: the clip review queue (decisions 11, 12, 30). */
export type ClipReviewReason = "first_clips" | "sample";

export type ClipQueueItem = {
  clip_id: number;
  review_id: number;
  reasons: ClipReviewReason[];
  opened_at: string | null;
  clipper: { id: number; display_name: string; country: string };
  campaign: { id: number; title: string | null; hashtag: string | null };
  platform: ClipPlatform;
  account: string | null;
  video_url: string | null;
  posted_at: string;
  submitted_at: string;
  declared_at: string;
  earlier_reviews: number;
};

export type ClipQueuePage = { data: ClipQueueItem[]; meta: { current_page: number; last_page: number; total: number } };

export const REASON_LABEL: Record<ClipReviewReason, string> = {
  first_clips: "First clips",
  sample: "Random sample",
};

export const listClipQueue = (page = 1) => apiFetch<ClipQueuePage>(`/api/clips/review-queue?page=${page}`);

export type ClipDecision = { decision: "approve" | "reject"; reject_reason: string; disclosure_label_seen: boolean; screenshot: File | null };

export function decideClip(clipId: number, d: ClipDecision) {
  const form = new FormData();
  form.append("decision", d.decision);
  form.append("disclosure_label_seen", d.disclosure_label_seen ? "1" : "0");
  if (d.decision === "reject") form.append("reject_reason", d.reject_reason);
  if (d.screenshot) form.append("screenshot", d.screenshot);
  return apiUpload<{ review_id: number; decision: string }>(`/api/clips/${clipId}/review`, form);
}
