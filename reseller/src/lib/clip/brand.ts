import { CLIPPERS_ORIGIN } from "./locale-path.ts";

/**
 * ADR-148 2026-12-31 addendum (E4): who PekanClip is, for search and AI engines. The one source for
 * the page metadata, the structured data and `llms.txt`.
 *
 * `spacedName`: what people type, and what Google corrects the name to; the storefront does the same
 * for PekanGame (`spacedBrandName`). No `sameAs`: PekanClip has no profile of its own. PekanGame's
 * are on its own Organization node, which `operatorId` points to.
 */
export const CLIP_BRAND = {
  name: "PekanClip",
  spacedName: "Pekan Clip",
  url: `${CLIPPERS_ORIGIN}/`,
  logo: `${CLIPPERS_ORIGIN}/images/clip/icon-512x512.png`,
  operator: {
    name: "PekanGame",
    url: "https://pekangame.com",
    /** The storefront's own node (`organizationJsonLd` in storefront/src/lib/organization-json-ld.ts). */
    id: "https://pekangame.com/#organization",
    legalName: "LWF Group Sdn. Bhd.",
  },
} as const;
