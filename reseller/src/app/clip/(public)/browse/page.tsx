import type { Metadata } from "next";
import { BrowseCampaigns } from "@/components/clip/BrowseCampaigns";
import { dictionary } from "@/lib/clip/i18n";
import { clipPageMetadata } from "@/lib/clip/seo";
import { publicCampaigns } from "@/lib/clip/server-campaigns";
import { serverLocale } from "@/lib/clip/server-locale";
import { clipStatus } from "@/lib/clip/server-status";

/** ADR-148 P1: `/campaigns` (and `/id`, `/en`) for a visitor who is not signed in; `proxy.ts` rewrites it here. */
export async function generateMetadata(): Promise<Metadata> {
  const [locale, status] = await Promise.all([serverLocale(), clipStatus()]);
  const s = dictionary(locale).site.browse;

  return clipPageMetadata({ locale, page: "/campaigns", status, title: `${s.title} | PekanClip`, description: s.description });
}

export default async function ClipBrowsePage() {
  return <BrowseCampaigns campaigns={await publicCampaigns()} />;
}
