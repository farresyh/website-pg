/**
 * ADR-140 decisions 1–2: the one place a static page's title and description
 * live. Dependency-free on purpose (pure strings, no fetch), like seo-meta.ts.
 *
 * Why it exists: these pages used to hardcode a title each and had no
 * description, so four of them (home, about-us, refund-policy, track-order)
 * all fell back to one sentence in Search Console. Now every page has its own.
 *
 * The words follow how Malaysians search (Google Trends, ADR-140 Context):
 * gaming terms stay English ("top up", "diamond"), the rest is plain Malay.
 * A legal page's body is admin-edited, so its meta says what the page is, never
 * what its policy says. No page states a delivery time or a payment method:
 * the data decides those, and they change.
 *
 * `{store_name}` is the brand's own name, so an affiliate's copy of a page
 * carries its name. `price-list` and `check-id` keep their
 * English wording: the first is for resellers, and the last already earns impressions for
 * English queries ("genshin id checker").
 *
 * ADR-154 PR 7b-3 addendum: Singapore and the Philippines read an English set
 * (`EN_PAGE_META`) with `{country}`; Malaysia's stays as it is. The page bodies
 * are already English, so only these titles and descriptions change.
 */
import { REGIONS, type RegionCode } from "./region.ts";

export type PageMetaKey =
  | "home"
  | "about-us"
  | "terms"
  | "privacy"
  | "refund-policy"
  | "track-order"
  | "price-list"
  | "partnership"
  | "check-id"
  | "membership";

export interface PageMeta {
  title: string;
  description: string;
}

const MY_PAGE_META: Record<PageMetaKey, PageMeta> = {
  home: {
    title: "{store_name} - Top Up Game Murah di Malaysia",
    description:
      "Top up diamond, UC dan kredit game di {store_name}. Pilih game, masukkan ID dan bayar terus. Tanpa daftar akaun.",
  },
  "about-us": {
    title: "Tentang {store_name} - Kedai Top Up Game",
    description:
      "Kenali {store_name}, kedai top up game dalam talian untuk gamer Malaysia: siapa kami dan apa yang kami tawarkan.",
  },
  terms: {
    title: "Terma & Syarat - {store_name}",
    description:
      "Baca terma dan syarat menggunakan {store_name} sebelum anda top up: pembelian, pembayaran dan tanggungjawab pelanggan.",
  },
  privacy: {
    title: "Dasar Privasi - {store_name}",
    description:
      "Bagaimana {store_name} mengumpul, menggunakan dan melindungi maklumat anda apabila anda top up game di sini.",
  },
  "refund-policy": {
    title: "Dasar Bayaran Balik - {store_name}",
    description:
      "Top up anda gagal atau tidak masuk? Baca dasar bayaran balik {store_name} untuk tahu apa yang berlaku seterusnya.",
  },
  "track-order": {
    title: "Semak Status Order Top Up - {store_name}",
    description:
      "Semak status order top up anda di {store_name} dengan nombor order anda, tanpa perlu log masuk atau daftar akaun.",
  },
  "price-list": {
    title: "Reseller Price List - {store_name}",
    description:
      "Real-time wholesale top-up pricing for {store_name} reseller tiers. See the rates before you sign up.",
  },
  partnership: {
    title: "Jadi Reseller Top Up Game Malaysia - {store_name}",
    description:
      "Daftar sebagai reseller top up game {store_name}. Beli pada harga reseller, jual pada harga anda sendiri. Lihat tier, dokumen dan cara mula.",
  },
  "check-id": {
    title: "Game ID Checker: Find Your Nickname & Region - {store_name}",
    description:
      "Check a game ID for free on {store_name}. See the account's nickname and the right store to top up before you pay.",
  },
  membership: {
    title: "Membership Top Up Game - {store_name}",
    description:
      "Sertai membership {store_name} dan top up game pada harga ahli. Lihat pelan dan yurannya, atau semak kuota dan order anda.",
  },
};

const EN_PAGE_META: Record<PageMetaKey, PageMeta> = {
  ...MY_PAGE_META,
  // Malaysia's page only (ADR-133); kept English so this set never reads Malay.
  partnership: {
    title: "Become a Game Top Up Reseller - {store_name}",
    description:
      "Buy game top ups at reseller prices and resell them at your own margin. See the tiers, what to prepare and how to join {store_name}.",
  },
  home: {
    title: "{store_name} - Game Top Up in {country}",
    description: "Top up diamonds, UC and game credits at {store_name}. Pick a game, enter your ID and pay. No account needed.",
  },
  "about-us": {
    title: "About {store_name} - Game Top Up Store",
    description: "Meet {store_name}, an online game top-up store for gamers in {country}: who we are and what we offer.",
  },
  terms: {
    title: "Terms & Conditions - {store_name}",
    description: "Read the terms of using {store_name} before you top up: purchases, payments and what we expect of customers.",
  },
  privacy: {
    title: "Privacy Policy - {store_name}",
    description: "How {store_name} collects, uses and protects your information when you top up a game here.",
  },
  "refund-policy": {
    title: "Refund Policy - {store_name}",
    description: "Top-up failed or didn't arrive? Read the {store_name} refund policy to see what happens next.",
  },
  "track-order": {
    title: "Track Your Top Up Order - {store_name}",
    description: "Check your top-up order's status at {store_name} with your order number. No login or account needed.",
  },
  membership: {
    title: "Game Top Up Membership - {store_name}",
    description: "Join the {store_name} membership and top up games at member prices. See the plans and fees, or check your quota and orders.",
  },
};

/**
 * A game page's last fallback, under the admin's template. The
 * admin's Regions page shows the English pair as its placeholder.
 */
const GAME_META: Record<"MY" | "EN", PageMeta> = {
  MY: { title: "Top Up {game_name} - {store_name}", description: "Top up {game_name} at {store_name}. Fast, secure, guest checkout." },
  EN: {
    title: "{game_name} Top Up, Pay in {currency} | {store_name}",
    description: "Top up {game_name} at {store_name}. Enter your ID, pick a package and pay in {currency}. No account needed.",
  },
};

export const PAGE_META_KEYS = Object.keys(MY_PAGE_META) as PageMetaKey[];

/** The tokens every SEO text field renders: the brand's name, and the page's country and currency (ADR-154 PR 7b-3; currency: ADR-140 2027-01-01 addendum). */
export function metaTokens(storeName: string, region: RegionCode, gameName?: string): Record<string, string> {
  return { store_name: storeName, country: REGIONS[region].label, currency: REGIONS[region].currency, ...(gameName === undefined ? {} : { game_name: gameName }) };
}

/**
 * ADR-028 addendum decision 13: only the exact literal tokens are replaced;
 * any other brace sequence is left verbatim. One pass, so a store name that
 * itself contains `{country}` is left as typed.
 */
export function renderTemplate(template: string, tokens: Record<string, string>): string {
  return template.replace(/\{(\w+)\}/g, (match, key: string) => (Object.hasOwn(tokens, key) ? tokens[key] : match));
}

function render(meta: PageMeta, tokens: Record<string, string>): PageMeta {
  return { title: renderTemplate(meta.title, tokens), description: renderTemplate(meta.description, tokens) };
}

export function pageMeta(key: PageMetaKey, storeName: string, region: RegionCode): PageMeta {
  return render((region === "MY" ? MY_PAGE_META : EN_PAGE_META)[key], metaTokens(storeName, region));
}

/** The game page's built-in title and description for `region`, tokens rendered. */
export function gameMetaDefault(gameName: string, storeName: string, region: RegionCode): PageMeta {
  return render(GAME_META[region === "MY" ? "MY" : "EN"], metaTokens(storeName, region, gameName));
}

/**
 * The one legal company text is shared by every brand (ADR-060 addendum), and
 * it names the operating company. Indexed on another brand, it ties that brand
 * to the primary in search and AI answers. So a legal page is indexed on the
 * primary brand only; elsewhere it stays reachable (payments need it) but is
 * `noindex`, and the sitemap leaves it out.
 */
export const LEGAL_PAGE_PATHS = ["/terms", "/privacy", "/about-us", "/refund-policy"] as const;

export function legalPageRobots(isPrimary: boolean): { robots?: { index: false; follow: true } } {
  return isPrimary ? {} : { robots: { index: false, follow: true } };
}

/**
 * ADR-140 2026-11-22 addendum (2): the metadata of a feature page on a brand
 * that does not offer the feature (`branding.capabilities`). The page body is a
 * 404, so the tab title and the search snippet must not name the feature either.
 */
export const CLOSED_PAGE_META = { title: "Page not found", robots: { index: false, follow: false } } as const;
