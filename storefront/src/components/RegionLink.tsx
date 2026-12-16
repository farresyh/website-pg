"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useMemo, type ComponentProps } from "react";
import { useSiteConfig } from "@/context/SiteConfigContext";
import type { Branding } from "@/lib/branding";
import { regionHref, splitRegionPath, type RegionCode } from "@/lib/region";

/**
 * ADR-154 2026-12-16 PR 7 addendum, point 12, and the PR 7b addendum, points 6–8:
 * the storefront's one link seam. Lint blocks `next/link`, `useRouter` and
 * `usePathname` everywhere else, so no internal link leaves its region.
 *
 * The region is the page's own (`branding.region`, which the server rendered),
 * never `usePathname()`: after the proxy's rewrite the server sees `/membership`
 * and the browser `/sg/membership`.
 */
export function useRegion(): Branding["region"] {
  return useSiteConfig().branding.region;
}

type LinkProps = ComponentProps<typeof Link>;

/**
 * `next/link` in the page's region, or in `region` when a link belongs to a
 * record's region (the order status page has no prefix, point 4).
 */
export default function RegionLink({ href, region, ...props }: LinkProps & { region?: RegionCode }) {
  const own = useRegion().code;
  const target = region ?? own;
  const prefixed =
    typeof href === "string" ? regionHref(href, target) : { ...href, pathname: href.pathname ? regionHref(href.pathname, target) : href.pathname };

  return <Link href={prefixed} {...props} />;
}

/** `useRouter()` whose push, replace and prefetch stay in the page's region. */
export function useRegionRouter() {
  const router = useRouter();
  const { code } = useRegion();

  return useMemo(
    () => ({
      ...router,
      push: (href: string, options?: Parameters<typeof router.push>[1]) => router.push(regionHref(href, code), options),
      replace: (href: string, options?: Parameters<typeof router.replace>[1]) => router.replace(regionHref(href, code), options),
      prefetch: (href: string) => router.prefetch(regionHref(href, code)),
    }),
    [router, code],
  );
}

/** The path without its region prefix, as the server rendered it: active tabs compare against this. */
export function useRegionPathname(): string {
  return splitRegionPath(usePathname()).rest;
}

/** An internal path in the page's region, for a full load (`window.location.assign`) or a value. */
export function useRegionHref(): (href: string) => string {
  const { code } = useRegion();
  return (href: string) => regionHref(href, code);
}
