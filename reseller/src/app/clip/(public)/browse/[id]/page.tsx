import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PublicCampaignPage } from "@/components/clip/BrowseCampaigns";
import { dictionary, fill } from "@/lib/clip/i18n";
import { rmShort } from "@/lib/clip/money";
import { clipPageMetadata } from "@/lib/clip/seo";
import { publicCampaign } from "@/lib/clip/server-campaigns";
import { serverLocale } from "@/lib/clip/server-locale";
import { clipStatus } from "@/lib/clip/server-status";

type Props = { params: Promise<{ id: string }> };

/** ADR-148 P2: `/campaigns/<id>` for a visitor who is not signed in; `proxy.ts` rewrites it here (digits only). */
export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const id = Number((await params).id);
  const [locale, status, campaign] = await Promise.all([serverLocale(), clipStatus(), publicCampaign(id)]);
  if (!campaign) return {};
  const brief = campaign.brief.replace(/\s+/g, " ").trim();

  return clipPageMetadata({
    locale,
    page: `/campaigns/${id}`,
    status,
    title: `${campaign.title} | PekanClip`,
    description: fill(dictionary(locale).site.browse.share, { rate: rmShort(campaign.rate_per_1k_sen), brief: brief.length > 120 ? `${brief.slice(0, 117)}…` : brief }),
    cover: campaign.cover_image_url,
  });
}

export default async function ClipPublicCampaignPage({ params }: Props) {
  const id = Number((await params).id);
  const [status, campaign] = await Promise.all([clipStatus(), publicCampaign(id)]);
  if (campaign === null) notFound();

  return <PublicCampaignPage campaign={campaign} status={status} />;
}
