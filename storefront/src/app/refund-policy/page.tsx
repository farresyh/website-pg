import type { Metadata, ResolvingMetadata } from "next";
import { canonicalMetadata } from "@/lib/seo";
import { legalPageRobots, pageMeta } from "@/lib/page-meta";
import SiteFooter from "@/components/layout/SiteFooter";
import LegalPageContent from "@/components/legal/LegalPageContent";
import { getBranding, getLegalContent } from "@/lib/branding";

export async function generateMetadata(_props: unknown, parent: ResolvingMetadata): Promise<Metadata> {
  const branding = await getBranding();
  return {
    ...(await canonicalMetadata("/refund-policy", parent)),
    ...pageMeta("refund-policy", branding.storeName, branding.region.code),
    ...legalPageRobots(branding.isPrimary),
  };
}

// ADR-071 PR1: admin-editable content, cached in Next's Data Cache
// (`catalogCache`) with a `safeRead` fallback — no longer `force-dynamic`.

export default async function RefundPolicyPage() {
  const content = await getLegalContent("refund-policy");

  return (
    <>
      <main className="pb-nav lg:pb-0">
        <LegalPageContent title="Refund Policy" content={content} />
      </main>
      <SiteFooter />
    </>
  );
}
