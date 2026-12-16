"use client";

import { useEffect, useState } from "react";
import { GlobeHemisphereEast, X } from "@phosphor-icons/react/dist/ssr";
import { useSiteConfig } from "@/context/SiteConfigContext";
import { REGIONS, regionHref, splitRegionPath, suggestRegion, type RegionCode } from "@/lib/region";

const DISMISSED = "pg_region_popup_dismissed";

/**
 * ADR-154 PR 7 addendum, point 17, and PR 7b addendum, point 8: after mount,
 * suggest the visitor's own store when their IP country is another region
 * this brand sells in. Never redirects; the link is a full load (a region
 * change never navigates softly). A dismissal is remembered; the IP is not.
 * Under the header like PromoSavedNote, so it never covers anything.
 */
export default function RegionSuggest() {
  const { region, regions } = useSiteConfig().branding;
  const [target, setTarget] = useState<RegionCode | null>(null);

  useEffect(() => {
    // The order status page has no prefix: it shows the order's own region.
    if (regions.length < 2 || localStorage.getItem(DISMISSED) || window.location.pathname.startsWith("/order/status")) return;
    let cancelled = false;
    fetch("/api/region-hint", { cache: "no-store" })
      .then((r) => (r.ok ? r.json() : null))
      .then((hint: { country?: string | null } | null) => {
        if (!cancelled) setTarget(suggestRegion(hint?.country ?? null, region.code, regions));
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [region.code, regions]);

  if (target === null) return null;

  const dismiss = () => {
    localStorage.setItem(DISMISSED, "1");
    setTarget(null);
  };
  const { rest } = splitRegionPath(window.location.pathname);
  const label = REGIONS[target].label;

  return (
    <div className="border-b-2 border-ink bg-secondary-container text-on-secondary-container">
      <div className="mx-auto flex max-w-[1200px] items-center gap-2 px-4 py-1 text-[13px] leading-snug">
        <GlobeHemisphereEast size={16} weight="bold" className="shrink-0" />
        <p className="flex-1">
          Looks like you&apos;re in {label}.{" "}
          <a href={regionHref(rest, target) + window.location.search} onClick={dismiss} className="font-semibold underline underline-offset-2">
            Go to the {label.replace(/^the /, "")} store
          </a>
        </p>
        <button type="button" aria-label="Close" onClick={dismiss} className="flex size-11 shrink-0 items-center justify-center">
          <X size={16} weight="bold" />
        </button>
      </div>
    </div>
  );
}
