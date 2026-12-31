import type { Metadata, ResolvingMetadata } from "next";
import SiteFooter from "@/components/layout/SiteFooter";
import HeroSection from "@/components/home/HeroSection";
import PopularPicksSection from "@/components/home/PopularPicksSection";
import NewArrivalsSection from "@/components/home/NewArrivalsSection";
import WhyChooseUsSection from "@/components/home/WhyChooseUsSection";
import PaymentMethodsSection from "@/components/home/PaymentMethodsSection";
import TestimonialsSection from "@/components/home/TestimonialsSection";
import FaqSection from "@/components/home/FaqSection";
import PekanClipSection from "@/components/home/PekanClipSection";
import SeoBlurb from "@/components/home/SeoBlurb";
import { listGames } from "@/lib/catalog";
import { listHeroSlides } from "@/lib/hero-slides";
import { listPaymentChannels } from "@/lib/payment-methods";
import { listApprovedReviews } from "@/lib/review";
import { listRecentPurchases } from "@/lib/recent-purchases";
import { canonicalMetadata, getSeoSettings, jsonLdHtml } from "@/lib/seo";
import { homeHeading, resolveSiteMeta } from "@/lib/seo-meta";
import { faqPageJsonLd } from "@/lib/faq-json-ld";
import { listFaqs } from "@/lib/faq";
import { getBranding } from "@/lib/branding";
import type { HighlightFacts } from "@/lib/home-highlights";

// ADR-071 PR1: `force-dynamic` removed — catalog/hero reads are cached
// in Next's Data Cache (`catalogCache`), so this page is served from
// the edge and revalidated (60s interim TTL, tag-purged on an admin
// catalog save by the PR2 webhook). Prices displayed here can lag by
// that window; the payable total is always recomputed at checkout
// (ORD-9), so a stale display is never a mischarge.

/** ADR-120 decision 3: title/description inherit the layout's site meta. */
export async function generateMetadata(_props: unknown, parent: ResolvingMetadata): Promise<Metadata> {
  return canonicalMetadata("/", parent);
}

export default async function HomePage() {
  const [games, slides, paymentChannels, reviews, faqs, branding, recentPurchases, settings] = await Promise.all([
    listGames(),
    listHeroSlides(),
    listPaymentChannels(),
    listApprovedReviews(),
    listFaqs(),
    getBranding(),
    listRecentPurchases(),
    getSeoSettings(),
  ]);

  // ADR-140 2026-12-17 addendum (2), decision 6: the region's home SEO text
  // (admin, per region) is the visible h1 and the closing blurb, so the page
  // says what its title and description say and nothing is hard-coded here.
  const siteMeta = resolveSiteMeta(settings, branding.storeName, branding.region.code);

  // ADR-120 decision 13: the same items FaqSection renders, so the
  // structured data always matches visible text.
  const faqJsonLd = faqPageJsonLd(faqs);

  // ADR-140 2026-11-22 addendum (2): the home page promises only what this brand offers.
  const facts: HighlightFacts = {
    capabilities: branding.capabilities,
    deliveryEstimate: branding.deliveryEstimate,
    supportHours: branding.supportHours,
    gameCount: games.length,
  };

  return (
    <>
      {faqJsonLd && <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdHtml(faqJsonLd) }} />}
      <main className="pb-nav lg:pb-0">
        <HeroSection heading={homeHeading(siteMeta.title, branding.storeName)} games={games} slides={slides} facts={facts} recentPurchases={recentPurchases} />
        <PopularPicksSection games={games} />
        <NewArrivalsSection games={games} />
        <WhyChooseUsSection storeName={branding.storeName} facts={facts} />
        <PaymentMethodsSection channels={paymentChannels} />
        <TestimonialsSection reviews={reviews} />
        {branding.capabilities.pekanclip && branding.region.code === "MY" && <PekanClipSection />}
        <FaqSection items={faqs} />
        <SeoBlurb description={siteMeta.description} />
      </main>
      <SiteFooter />
    </>
  );
}
