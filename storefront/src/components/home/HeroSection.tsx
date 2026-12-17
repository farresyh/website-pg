import { CheckCircle } from "@phosphor-icons/react/dist/ssr";
import HeroSlider from "@/components/home/HeroSlider";
import QuickCounterCard from "@/components/home/QuickCounterCard";
import RecentPurchasesTicker from "@/components/home/RecentPurchasesTicker";
import type { Game } from "@/lib/catalog";
import type { HeroSlide } from "@/lib/hero-slides";
import type { RecentPurchase } from "@/lib/recent-purchases";
import { heroTrustItems, type HighlightFacts } from "@/lib/home-highlights";

export default function HeroSection({
  heading,
  games,
  slides,
  facts,
  recentPurchases,
}: {
  /** ADR-140 2026-12-17 addendum (2), decision 6: the page's one h1. */
  heading: string;
  games: Game[];
  slides: HeroSlide[];
  facts: HighlightFacts;
  recentPurchases: RecentPurchase[];
}) {
  return (
    <section className="mx-auto max-w-[1200px] px-4 py-8 lg:py-10">
      {/* ADR-140 2026-12-18 addendum: read by search engines and screen readers, not shown. */}
      <h1 className="sr-only">{heading}</h1>
      <div className="grid gap-5 lg:grid-cols-[2fr_1fr] lg:items-stretch">
        <HeroSlider slides={slides} />
        <QuickCounterCard games={games} />
      </div>

      <RecentPurchasesTicker items={recentPurchases} />

      <div className="mt-6 flex flex-wrap gap-x-6 gap-y-2 text-[13px] font-semibold text-on-surface-variant">
        {heroTrustItems(facts).map((item) => (
          <span key={item} className="flex items-center gap-1.5">
            <CheckCircle size={16} weight="fill" className="text-secondary" />
            {item}
          </span>
        ))}
      </div>
    </section>
  );
}
