import type { Metadata, ResolvingMetadata } from "next";
import { notFound } from "next/navigation";
import SiteFooter from "@/components/layout/SiteFooter";
import NightMarketClient from "@/components/night-market/NightMarketClient";
import { getBranding } from "@/lib/branding";
import { CLOSED_PAGE_META } from "@/lib/page-meta";
import { canonicalMetadata } from "@/lib/seo";

export async function generateMetadata(_props: unknown, parent: ResolvingMetadata): Promise<Metadata> {
  const branding = await getBranding();
  if (!branding.capabilities.nightMarket) return CLOSED_PAGE_META;
  return {
    ...(await canonicalMetadata("/night-market", parent, null, ["MY"])),
    title: `Night Market - ${branding.storeName}`,
    // Personal cards behind an email check: nothing for a search engine.
    robots: { index: false, follow: true },
  };
}

/**
 * ADR-141 (item 187 PR 4a): a static shell. Every card is per verified
 * email, so all of it lives in the client component, fetched with the
 * token (decision 28), never through Next's data cache. Closed on a brand
 * without Night Market (`branding.capabilities.nightMarket`, the backend's
 * own gate).
 */
export default async function NightMarketPage() {
  const branding = await getBranding();
  if (!branding.capabilities.nightMarket) notFound();

  return (
    <>
      <main className="pb-nav lg:pb-0">
        <NightMarketClient />
      </main>
      <SiteFooter />
    </>
  );
}
