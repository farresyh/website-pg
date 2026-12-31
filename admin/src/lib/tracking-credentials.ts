import { apiFetch } from "@/lib/api-client";

/** ADR-151 decision 14: one owned brand's server-side tracking state. Secrets never come back, only `set` + `last4`. */
export interface TrackingSecretState {
  set: boolean;
  last4: string | null;
}

export type TrackingSecretKey = "ga4_api_secret" | "meta_capi_token" | "tiktok_events_token";

export interface TrackingBrand {
  affiliate_id: number;
  brand_name: string;
  pixel_ids: { ga4: boolean; meta: boolean; tiktok: boolean };
  /** Not a secret (decision 15): shown in full. */
  clarity_project_id: string | null;
  secrets: Record<TrackingSecretKey, TrackingSecretState>;
  /** Hashed email and phone with the Meta and TikTok purchase (ADR-151 2026-12-31 addendum). */
  send_hashed_contact: boolean;
  last_24h: { sent: number; failed: number };
  updated_at: string | null;
}

export const TRACKING_SECRET_FIELDS: { key: TrackingSecretKey; label: string; pixel: keyof TrackingBrand["pixel_ids"]; where: string }[] = [
  { key: "ga4_api_secret", label: "GA4 Measurement Protocol API secret", pixel: "ga4", where: "GA4 → Admin → Data streams → the web stream → Measurement Protocol API secrets" },
  { key: "meta_capi_token", label: "Meta Conversions API access token", pixel: "meta", where: "Events Manager → the pixel → Settings → Conversions API → Generate access token" },
  { key: "tiktok_events_token", label: "TikTok Events API access token", pixel: "tiktok", where: "Events Manager → the pixel → Settings → Events API → Generate access token" },
];

export function listTrackingBrands() {
  return apiFetch<TrackingBrand[]>("/api/middleware/tracking");
}

/** A key left out keeps its stored value; a key sent as "" clears it. */
export type TrackingUpdate = Partial<Record<TrackingSecretKey | "clarity_project_id", string>> & { send_hashed_contact?: boolean };

export function updateTrackingSecrets(affiliateId: number, secrets: TrackingUpdate) {
  return apiFetch<TrackingBrand>(`/api/middleware/tracking/${affiliateId}`, { method: "PUT", body: secrets });
}
