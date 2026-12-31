import type { Metadata, ResolvingMetadata } from "next";
import { canonicalMetadata } from "@/lib/seo";
import { notFound } from "next/navigation";
import { Suspense } from "react";
import SiteFooter from "@/components/layout/SiteFooter";
import MembershipClient from "@/components/order/MembershipClient";
import { MembershipFormSkeleton } from "@/components/skeletons/ContentPageSkeletons";
import { getBranding } from "@/lib/branding";
import { getMembershipOffer } from "@/lib/membership";
import { CLOSED_PAGE_META, pageMeta } from "@/lib/page-meta";

export async function generateMetadata(_props: unknown, parent: ResolvingMetadata): Promise<Metadata> {
  const branding = await getBranding();
  if (!branding.capabilities.membership) return CLOSED_PAGE_META;
  return {
    ...(await canonicalMetadata("/membership", parent)),
    ...pageMeta("membership", branding.storeName, branding.region.code),
  };
}

// ADR-071 PR1: no `force-dynamic`. The per-member state (verified
// session, dashboard data) lives entirely in the `"use client"`
// MembershipClient below — the page itself is a static shell.

export default async function MembershipPage() {
  // ADR-080 decision 3: on a brand where Membership is not on (the brand's
  // own toggle, the global kill switch, or no plan to sell), the whole
  // `/membership` surface is closed: `branding.capabilities.membership`
  // (ADR-140 2026-11-22 addendum 2). The backend `/api/membership/me` stays
  // reachable for an existing member's own read-only view — this only
  // removes the storefront page.
  const [branding, offer] = await Promise.all([getBranding(), getMembershipOffer()]);
  if (!branding.capabilities.membership) notFound();

  return (
    <>
      <main className="pb-nav lg:pb-0">
        <Suspense fallback={<MembershipFormSkeleton />}>
          <MembershipClient paymentsEnabled={branding.paymentsEnabled} offer={offer} />
        </Suspense>
      </main>
      <SiteFooter />
    </>
  );
}
