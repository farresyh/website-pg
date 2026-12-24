import type { CampaignCard, PublicCampaign } from "@/lib/clip/api";

const API_BASE_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://backend.test";

/**
 * ADR-148 P1, P2: the public campaign pages' data, read on the server so the first HTML (search
 * engines, link previews) carries it, and cached for a minute because every render comes from
 * Vercel's few IPs (the clipStatus() finding). `undefined`: the API could not answer.
 */
async function read<T>(path: string): Promise<T | null | undefined> {
  try {
    const response = await fetch(`${API_BASE_URL}/api/clipper${path}`, { headers: { Accept: "application/json" }, next: { revalidate: 60 } });
    return response.ok ? ((await response.json()) as T) : response.status === 404 ? null : undefined;
  } catch {
    return undefined;
  }
}

export const publicCampaigns = async () => (await read<{ campaigns: CampaignCard[] }>("/browse-campaigns"))?.campaigns;

/** `null`: closed, ended or never existed. */
export async function publicCampaign(id: number): Promise<PublicCampaign | null | undefined> {
  const found = await read<{ campaign: PublicCampaign }>(`/browse-campaigns/${id}`);
  return found ? found.campaign : found;
}
