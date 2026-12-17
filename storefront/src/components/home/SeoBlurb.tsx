import RegionLink from "@/components/RegionLink";
import { getBranding } from "@/lib/branding";
import { REGIONS } from "@/lib/region";

/**
 * On-page SEO copy (ADR-071 PR0 fixed its dead "Read More" link). The brand's
 * own name (ADR-060). ADR-140 2026-12-17 addendum (2), decision 6: the text is
 * the region's home meta description, which the admin sets per region, so no
 * claim lives in code (the old copy promised "the fastest", which nothing proves).
 */
export default async function SeoBlurb({ description }: { description: string }) {
  const branding = await getBranding();
  const country = REGIONS[branding.region.code].label;

  return (
    <section className="mx-auto max-w-[1200px] px-4 py-9 lg:py-12">
      <div className="rounded-lg border-2 border-ink bg-surface-container-low p-6 neo">
        <h2 className="mb-3 font-display text-headline-md tracking-tight">
          Top Up Games in {country} at {branding.storeName}
        </h2>
        <p className="max-w-[900px] text-[13px] leading-relaxed text-on-surface-variant">
          {description}{" "}
          <RegionLink href="/about-us" className="font-bold text-primary-on-surface underline underline-offset-2">
            Read More ›
          </RegionLink>
        </p>
      </div>
    </section>
  );
}
