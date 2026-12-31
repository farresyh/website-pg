/**
 * ADR-148 SEO/GEO addendum G2: the public pages carry their language in the URL (Malay at the
 * root, `/id/…`, `/en/…`); every other PekanClip page takes it from the `pekanclip_lang` cookie.
 * One module for `proxy.ts`, the pages' metadata and the language switch. No dictionary import,
 * so the proxy stays small.
 */
export const CLIP_LOCALES = ["ms", "id", "en"] as const;
export type ClipLocale = (typeof CLIP_LOCALES)[number];

export const DEFAULT_LOCALE: ClipLocale = "ms";
export const LOCALE_LABELS_EN: Record<ClipLocale, string> = { ms: "Malay", id: "Indonesian", en: "English" };
export const LOCALE_COOKIE = "pekanclip_lang";
/** Set by `proxy.ts` on every PekanClip request: the page's language, read by the layouts. */
export const LOCALE_HEADER = "x-pekanclip-locale";

export function isClipLocale(value: unknown): value is ClipLocale {
  return typeof value === "string" && (CLIP_LOCALES as readonly string[]).includes(value);
}

/** The pages search engines may index after the launch (G4). */
export const PUBLIC_PAGES = ["/", "/campaigns", "/terms", "/privacy"] as const;
/** P1, P2: `/campaigns` and `/campaigns/<id>` are public too, on the URL a signed-in clipper uses. */
export type PublicPage = (typeof PUBLIC_PAGES)[number] | `/campaigns/${number}`;

const CAMPAIGN = /^\/campaigns(\/\d+)?$/;
/** The campaign list or one campaign: the public page, or the panel's for a signed-in clipper. */
export const isCampaignPage = (page: string) => CAMPAIGN.test(page);

const PREFIX: Record<ClipLocale, string> = { ms: "", id: "/id", en: "/en" };

/** The PekanClip host (the app also serves the portal and onboarding hosts). */
export function isClippersHost(host: string | null): boolean {
  return (host ?? "").toLowerCase().startsWith("clippers.");
}

/** The site's own address, for canonical and share URLs. Fixed by TikTok's consent (G1). */
export const CLIPPERS_ORIGIN = "https://clippers.pekangame.com";

export function localizedPath(locale: ClipLocale, page: PublicPage): string {
  const prefix = PREFIX[locale];
  return page === "/" ? prefix || "/" : `${prefix}${page}`;
}

/** Where a public page's file lives: `/clip/browse…` for the campaign pages, since `/clip/campaigns` is the panel's (P1). */
export function internalPath(page: PublicPage): string {
  return page === "/" ? "/clip" : `/clip${page.replace(/^\/campaigns/, "/browse")}`;
}

/**
 * The public page behind `usePathname()`, or null: the address in the browser, `internalPath()`'s
 * while the server renders a rewritten request.
 */
export function publicPageAt(pathname: string): PublicPage | null {
  const inside = /^\/clip(\/.*)?$/.exec(pathname);
  const path = inside ? (inside[1] ?? "/").replace(/^\/browse(?=\/|$)/, "/campaigns") : pathname;
  return parseLocalizedPath(path.length > 1 ? path.replace(/\/+$/, "") : path)?.page ?? null;
}

/** A public page's language and page from its path (no trailing slash), or null for any other path. */
export function parseLocalizedPath(path: string): { locale: ClipLocale; page: PublicPage } | null {
  const prefixed = /^\/(id|en)(\/.+)?$/.exec(path);
  const page = prefixed ? (prefixed[2] ?? "/") : path;
  if (!(PUBLIC_PAGES as readonly string[]).includes(page) && !isCampaignPage(page)) return null;
  return { locale: prefixed ? (prefixed[1] as ClipLocale) : "ms", page: page as PublicPage };
}
