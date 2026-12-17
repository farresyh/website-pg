import { Suspense } from "react";
import { toMajor } from "@/lib/money";
import { notFound } from "next/navigation";
import RegionLink from "@/components/RegionLink";
import type { Metadata, ResolvingMetadata } from "next";
import SiteFooter from "@/components/layout/SiteFooter";
import MemberAwareOrderForm from "@/components/order/MemberAwareOrderForm";
import OrderFormSkeleton from "@/components/skeletons/OrderFormSkeleton";
import ProductHeaderCard from "@/components/order/ProductHeaderCard";
import GameFactLine from "@/components/order/GameFactLine";
import GameReviewsSection from "@/components/order/GameReviewsSection";
import GameAbout from "@/components/order/GameAbout";
import RelatedGames from "@/components/order/RelatedGames";
import { getGame, getGamePackages, listGames } from "@/lib/catalog";
import { indexableGames } from "@/lib/indexable-games";
import { relatedGames } from "@/lib/related-games";
import { listPaymentChannels } from "@/lib/payment-methods";
import { listPlans } from "@/lib/membership";
import { getGameReviews } from "@/lib/review";
import { getBranding } from "@/lib/branding";
import { REGIONS, regionHref } from "@/lib/region";
import { canonicalMetadata, getSeoSettings, jsonLdHtml } from "@/lib/seo";
import { faqPageJsonLd } from "@/lib/faq-json-ld";
import { resolveGameMeta } from "@/lib/seo-meta";

interface OrderPageProps {
  params: Promise<{ slug: string }>;
}

/**
 * ADR-029 decision 1/2/3/18 + ADR-120 decision 4: per-game override
 * (Game.seo_*) wins, then the template, then the storefront default,
 * then a generic line — every one token-rendered against this brand
 * (`resolveGameMeta`). `no_index` (decision 18) sets robots: noindex.
 */
export async function generateMetadata({ params }: OrderPageProps, parent: ResolvingMetadata): Promise<Metadata> {
  const { slug } = await params;
  const [game, settings, branding] = await Promise.all([getGame(slug), getSeoSettings(), getBranding()]);
  if (!game) return { title: `Top Up - ${branding.storeName}` };

  const { title, description } = resolveGameMeta(game, settings, branding.storeName, branding.region.code);

  return {
    ...(await canonicalMetadata(`/order/${game.slug}`, parent, game.seoOgImage, game.regions)),
    title,
    description,
    robots: game.noIndex ? { index: false, follow: false } : undefined,
  };
}

export default async function OrderPage({ params }: OrderPageProps) {
  const { slug } = await params;
  // ADR-071 PR1 decision 4: one parallel wave, not the old four serial
  // awaits (getGame+seo, then packages, then channels, then plans) —
  // none of these depend on another's result. All five reads are
  // cached (`catalogCache`); `getGamePackages` here is the anonymous
  // SSR variant (OrderForm re-fetches personalized once a membership
  // token is known). ADR-055 decision 7: plans server-side, not a
  // client round trip — `[]` when the membership kill switch is off.
  const [game, settings, branding, packages, paymentChannels, membershipPlans, gameReviews, catalog] = await Promise.all([
    getGame(slug),
    getSeoSettings(),
    getBranding(),
    getGamePackages(slug),
    listPaymentChannels(),
    listPlans(),
    getGameReviews(slug),
    listGames(),
  ]);
  if (!game) notFound();

  const origin = branding.canonicalOrigin;
  // ADR-154 PR 7b addendum, point 10: the page in the region it is shown in.
  const pageUrl = origin + regionHref(`/order/${game.slug}`, branding.region.code);
  const { description } = resolveGameMeta(game, settings, branding.storeName, branding.region.code);

  // ADR-120 decision 9: `offers` from the anonymous `packages` above —
  // the guest Standard price per brand, the same number every card shows
  // and checkout charges a guest (never a member/personalised price).
  // ADR-154 PR 7b addendum, point 17: in the page's own currency.
  const prices = packages.map((pkg) => toMajor(pkg.price));
  const offers =
    prices.length > 0
      ? {
          "@type": "AggregateOffer",
          priceCurrency: packages[0].price.currency,
          lowPrice: Math.min(...prices).toFixed(2),
          highPrice: Math.max(...prices).toFixed(2),
          offerCount: prices.length,
          availability: "https://schema.org/InStock",
          url: pageUrl,
          // ADR-140 2026-12-17 addendum (2), decision 5: where this price applies, and who sells it.
          eligibleRegion: { "@type": "Country", name: REGIONS[branding.region.code].label.replace(/^the /, "") },
          seller: { "@type": "Organization", name: branding.storeName, url: origin },
        }
      : null;
  // ADR-120 decision 10: only with real, approved, brand-scoped reviews —
  // the same data GameReviewsSection shows on this page.
  const aggregateRating =
    gameReviews.review_count > 0
      ? {
          "@type": "AggregateRating",
          ratingValue: Number(gameReviews.average_rating.toFixed(1)),
          reviewCount: gameReviews.review_count,
          bestRating: 5,
          worstRating: 1,
        }
      : null;

  // ADR-029 addendum decision 12: Product + Breadcrumb JSON-LD, each toggled per reseller_seo_settings.
  const productJsonLd = settings.schema_product_enabled
    ? {
        "@context": "https://schema.org",
        "@type": "Product",
        name: game.name,
        image: game.seoOgImage || game.imageUrl || undefined,
        // ADR-140 decision 9: the game's own summary when it has one, else the meta description.
        description: game.content?.summary?.trim() || description,
        ...(game.schemaBrand ? { brand: { "@type": "Brand", name: game.schemaBrand } } : {}),
        ...(game.schemaCategory ? { category: game.schemaCategory } : {}),
        ...(offers ? { offers } : {}),
        ...(aggregateRating ? { aggregateRating } : {}),
      }
    : null;

  // ADR-140 decision 9: the same items GameAbout renders (primary brand, published only).
  const faqJsonLd = game.content ? faqPageJsonLd(game.content.faq) : null;

  const breadcrumbJsonLd = settings.schema_breadcrumb_enabled
    ? {
        "@context": "https://schema.org",
        "@type": "BreadcrumbList",
        itemListElement: [
          // ADR-140 2026-12-17 addendum (2), decision 5: the region's home, then the
          // game. No category step: there is no category page to point at.
          { "@type": "ListItem", position: 1, name: "Home", item: origin + REGIONS[branding.region.code].prefix },
          { "@type": "ListItem", position: 2, name: game.name, item: pageUrl },
        ],
      }
    : null;

  return (
    <>
      {productJsonLd && (
        <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdHtml(productJsonLd) }} />
      )}
      {faqJsonLd && <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdHtml(faqJsonLd) }} />}
      {breadcrumbJsonLd && (
        <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: jsonLdHtml(breadcrumbJsonLd) }} />
      )}
      <main className="pb-nav lg:pb-0">
        <div className="mx-auto max-w-[1200px] px-4 pt-5">
          <nav className="mb-4 flex items-center gap-2 font-display text-[11px] font-bold uppercase tracking-wide text-on-surface-variant">
            <RegionLink href="/" className="hover:text-primary-on-surface">
              Home
            </RegionLink>
            <span className="text-on-surface-variant/60">›</span>
            <span>{game.category}</span>
            <span className="text-on-surface-variant/60">›</span>
            <span className="text-primary-on-surface">{game.name}</span>
          </nav>
        </div>

        <div className="mx-auto max-w-[1200px] px-4 pb-10">
          <ProductHeaderCard game={game} />
          <GameFactLine game={game} packages={packages} paymentChannels={paymentChannels} />
          {/* ADR-071 PR2b — the membership-cookie read lives inside this
            * Suspense child (MemberAwareOrderForm), so it never blocks
            * the route's own `loading.tsx`. A guest resolves instantly;
            * a signed-in member sees this skeleton for the ~300–500ms it
            * takes to resolve their personalized pricing server-side. */}
          <Suspense fallback={<OrderFormSkeleton />}>
            <MemberAwareOrderForm
              game={game}
              packages={packages}
              paymentChannels={paymentChannels}
              membershipPlans={membershipPlans}
              paymentsEnabled={branding.paymentsEnabled}
            />
          </Suspense>
        </div>

        <GameReviewsSection gameName={game.name} data={gameReviews} />
        {game.content && <GameAbout gameName={game.name} content={game.content} />}
        <RelatedGames gameName={game.name} {...relatedGames(game, indexableGames(catalog))} />
      </main>
      <SiteFooter />
    </>
  );
}
