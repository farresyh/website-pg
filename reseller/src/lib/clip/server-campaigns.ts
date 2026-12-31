import type { CampaignCard, PublicCampaign } from "./api.ts";

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";
const KEEP_SECONDS = 60;

/**
 * ADR-148 P1, P2 and the 2026-12-31 addendum (E1, E2): the public campaign pages' data, read on the
 * server so the first HTML (search engines, link previews) carries it, and kept for a minute because
 * every render comes from Vercel's few IPs (the clipStatus() finding).
 *
 * The clock minute is part of the address, so a new minute is a new cache entry. `revalidate` alone
 * is not enough: Next stores only a 200, so a campaign's 404 never replaced the page it had cached
 * while open, and the campaign stayed "open" and indexed for good.
 *
 * `null`: the API says there is no such campaign. It throws when the API gives no answer, so a page
 * is an error (which a search engine retries), never "gone" or an empty list.
 */
async function read<T>(path: string): Promise<T | null> {
  const minute = Math.floor(Date.now() / (KEEP_SECONDS * 1000));
  const response = await fetch(`${API_BASE_URL}/api/clipper${path}?minute=${minute}`, { headers: { Accept: "application/json" }, next: { revalidate: KEEP_SECONDS } });
  if (response.status === 404) return null;
  if (!response.ok) throw new Error(`PekanClip ${path} answered ${response.status}`);
  return (await response.json()) as T;
}

/** Every campaign in the marketplace, "Budget full" included. */
export async function publicCampaigns(): Promise<CampaignCard[]> {
  return (await read<{ campaigns: CampaignCard[] }>("/browse-campaigns"))?.campaigns ?? [];
}

/** The landing's few; null when the API gives no answer, so the landing itself stays up and the browser asks. */
export async function landingCampaigns(): Promise<CampaignCard[] | null> {
  return read<{ campaigns: CampaignCard[] }>("/open-campaigns").then((r) => r?.campaigns ?? [], () => null);
}

/** `null`: closed, ended or never existed. */
export async function publicCampaign(id: number): Promise<PublicCampaign | null> {
  return (await read<{ campaign: PublicCampaign }>(`/browse-campaigns/${id}`))?.campaign ?? null;
}
