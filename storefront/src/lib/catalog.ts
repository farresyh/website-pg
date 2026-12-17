import type { FaqEntry } from "@/lib/faq-json-ld";
import { z } from "zod";
import { type Money, MoneyWireSchema } from "@/lib/money";
import { isRegionCode, type RegionCode } from "@/lib/region";
import { apiFetch, ApiError } from "@/lib/api-client";
import { parseResponse } from "@/lib/schema-validation";
import { catalogCache, safeRead, scheduledCatalogCache } from "@/lib/cache";

/**
 * Real request/response contracts for the public catalog endpoints
 * (CatalogController; see docs/prd.md §15 "Storefront" row) — the
 * replacement for placeholder-data.ts's PLACEHOLDER_GAMES/
 * PLACEHOLDER_PACKAGES. Wire shapes below are snake_case exactly as
 * the backend returns them (same convention as checkout.ts); the
 * `Game`/`GamePackage` types are the UI-facing shape every component
 * already consumes (camelCase), so this file is the one place doing
 * the translation — no component needed to change field names.
 *
 * ADR-044: schemas are the source of truth for the wire shapes below
 * (`z.infer`), not separately hand-written interfaces.
 */


/** ADR-125 decision 6: one login-form field on the wire (also the `/joki` catalog's, ADR-126). */
export const CredentialFieldWireSchema = z.object({
  key: z.string(),
  label: z.string(),
  type: z.enum(["text", "email", "password", "select"]),
  options: z.array(z.string()).optional(),
  required: z.boolean(),
  secret: z.boolean(),
  is_identifier: z.boolean(),
});

export function toCredentialField(f: z.infer<typeof CredentialFieldWireSchema>): CredentialField {
  return { key: f.key, label: f.label, type: f.type, options: f.options, required: f.required, secret: f.secret, isIdentifier: f.is_identifier };
}

/** ADR-140 2026-12-17 addendum: the languages game content is written in (`Region::locale()` on the backend). */
export const CONTENT_LOCALES = ["ms", "en"] as const;
export type ContentLocale = (typeof CONTENT_LOCALES)[number];

const CatalogGameWireSchema = z.object({
  id: z.number(),
  slug: z.string(),
  name: z.string(),
  category: z.string().nullable(),
  image_url: z.string().nullable(),
  banner_url: z.string().nullable().optional(),
  extra_field: z.enum(["server_id", "zone_id"]).nullable(),
  /**
   * ADR-097 decision 9/17 — flat sibling of extra_field, present only
   * on the detail (`show()`) response, never the list — `.optional()`
   * (genuinely absent on a list row, per CatalogController's own
   * narrow-response-shape discipline), not `.nullable()`-only.
   */
  zone_options: z.array(z.string()).nullable().optional(),
  /** ADR-097 2026-10-05 addendum, decision 34 — detail-only, same shape as zone_options. */
  player_id_format: z.enum(["numeric", "text"]).optional(),
  /**
   * ADR-109 decisions 11/12 — same detail-only-response shape as
   * zone_options above. description/important_notes gate the "How to
   * Buy" popup's auto-open; delivery_mode/delivery_subtext feed
   * ProductHeaderCard's badge.
   */
  description: z.string().nullable().optional(),
  important_notes: z.array(z.string()).optional(),
  delivery_mode: z.enum(["instant", "manual"]).optional(),
  delivery_subtext: z.string().optional(),
  player_validator_enabled: z.boolean(),
  /** ADR-125 decision 6 — detail-only; empty for a Player ID game. */
  credential_fields: z.array(CredentialFieldWireSchema).optional(),
  credential_consent_text: z.string().nullable().optional(),
  // ADR-154 2026-12-16 PR 7b addendum, point 11: money only; null with no package or a closed region.
  price_from_money: MoneyWireSchema.nullable().optional(),
  created_at: z.string().optional(),
  seo_title: z.string().nullable().optional(),
  seo_description: z.string().nullable().optional(),
  seo_og_image: z.string().nullable().optional(),
  schema_brand: z.string().nullable().optional(),
  schema_category: z.string().nullable().optional(),
  no_index: z.boolean().optional(),
  // ADR-154 2026-12-16 PR 7b addendum, point 9: the brand's regions that sell this game (detail only).
  regions: z.array(z.string()).optional(),
  /** ADR-140 decision 7: the next three exist only for a published game on the primary brand. */
  content_summary: z.string().nullable().optional(),
  content_published_at: z.string().nullable().optional(),
  content: z
    .object({
      // ADR-140 2026-12-17 addendum, decision 4: the content's language, picked by the
      // backend from the region. Optional for a backend that predates it, which
      // only ever sent Malaysia's Malay (the storefront deploys first).
      locale: z.enum(CONTENT_LOCALES).default("ms"),
      summary: z.string().nullable(),
      about: z.string().nullable(),
      faq: z.array(z.object({ question: z.string(), answer: z.string() })),
      published_at: z.string(),
    })
    .nullable()
    .optional(),
});

type CatalogGameWire = z.infer<typeof CatalogGameWireSchema>;

const CatalogPackageWireSchema = z.object({
  id: z.number(),
  name: z.string(),
  // ADR-154 2026-12-16 PR 7b addendum, point 11: money only, null while the region is closed.
  selling_price_money: MoneyWireSchema.nullable(),
  /**
   * ADR-027's 2026-08-29 addendum, decisions 20/21: present only when
   * the membership feature is enabled — genuinely absent from the wire
   * response otherwise, never `null` (CatalogController's own
   * narrow-response-shape discipline), so this must stay `.optional()`
   * rather than `.nullable()`.
   */
  member_price_money: MoneyWireSchema.nullable().optional(),
  /**
   * True only when `member_price_money` reflects the caller's own
   * resolved membership tier (a valid session token was sent) — absent
   * for the anonymous "best tier" anchor. Bug fix, 2026-08-30: without
   * this, a logged-in Tier 1 member's storefront always showed Tier 2's
   * anchor price pre-payment even though checkout charged them
   * correctly at Tier 1 — see CatalogController::publicPackage().
   */
  member_price_personalized: z.boolean().optional(),
  has_denomination: z.boolean().optional(),
  has_catalog_code: z.boolean().optional(),
});

type CatalogPackageWire = z.infer<typeof CatalogPackageWireSchema>;

export interface Game {
  id: number;
  slug: string;
  name: string;
  category: string;
  imageUrl: string | null;
  /** No `publisher`/`developer` column exists on the real Game model — always undefined, never fabricated. */
  publisher?: string;
  /** RM, null when the game has no active packages yet — render sites must handle this, unlike the old placeholder's always-present number. */
  /** The cheapest package, as the API shows it. */
  priceFrom: Money | null;
  extraField: "server_id" | "zone_id" | null;
  playerValidatorEnabled: boolean;
  /** Mirrors games.created_at — powers NewArrivalsSection's client-side sort. */
  addedAt: string;
  /** ADR-140 decision 4: the admin's noindex switch, so the sitemap and llms.txt can leave the game out. */
  noIndex: boolean;
  /** ADR-140: the published summary, primary brand only; null everywhere else. */
  contentSummary: string | null;
  /** ADR-140 decision 4: when the content was last published; the sitemap's lastmod. */
  contentPublishedAt: string | null;
}

/** ADR-140 decision 6: what a published game's page shows. Absent unless primary brand and the region's locale is published. */
export interface GameContent {
  locale: ContentLocale;
  summary: string | null;
  about: string | null;
  faq: FaqEntry[];
}

export interface GameDetail extends Game {
  content: GameContent | null;
  seoTitle: string | null;
  seoDescription: string | null;
  seoOgImage: string | null;
  schemaBrand: string | null;
  schemaCategory: string | null;
  /**
   * ADR-097 decision 9 — admin-curated Zone ID picklist for this game.
   * null/empty preserves the free-text <input> exactly (decision 7) —
   * only a `zone_id` game with a real defined list switches to a
   * <select>.
   */
  zoneOptions: string[] | null;
  /** ADR-097 2026-10-05 addendum — `numeric` (digits only) unless the game is set to `text` (e.g. a Riot ID). */
  playerIdFormat: "numeric" | "text";
  /** ADR-109 — null/empty gates the "How to Buy" popup's auto-open and its manual re-open trigger. */
  description: string | null;
  importantNotes: string[];
  deliveryMode: "instant" | "manual";
  /** Never empty: `Game::effectiveDeliverySubtext()` falls back to the platform's delivery estimate (Settings → Platform). */
  deliverySubtext: string;
  /** ADR-125 decision 6: a login game's checkout form; empty for a Player ID game. */
  credentialFields: CredentialField[];
  /** ADR-124 decision 8: the consent box text, the same text the order snapshots. Null for a Player ID game. */
  credentialConsentText: string | null;
  /** The brand's regions that sell this game, the backend's rule (hreflang); absent on an older backend. */
  regions: RegionCode[] | undefined;
}

export interface CredentialField {
  key: string;
  label: string;
  type: "text" | "email" | "password" | "select";
  options?: string[];
  required: boolean;
  secret: boolean;
  isIdentifier: boolean;
}

/** ADR-125 decision 5: a login game is one with a credential form. */
export function isLoginGame(game: Pick<GameDetail, "credentialFields">): boolean {
  return game.credentialFields.length > 0;
}

export interface GamePackage {
  id: number;
  name: string;
  /** In the region's currency. A package with no price (a closed region) is never listed (PR 7b addendum, point 11). */
  price: Money;
  /** ADR-027's 2026-08-29 addendum, decision 21 — absent when the membership feature is off. */
  memberPrice?: Money;
  /** True only when `memberPrice` is this specific customer's real tier price, safe to use as a payable total. */
  memberPricePersonalized?: boolean;
  /** ADR-079: true when package has a numeric denomination (direct currency) */
  hasDenomination?: boolean;
  /** ADR-079: true when package has a catalog code (pass / bundle / special) */
  hasCatalogCode?: boolean;
}

function toGame(wire: CatalogGameWire): Game {
  return {
    id: wire.id,
    slug: wire.slug,
    name: wire.name,
    category: wire.category ?? "",
    imageUrl: wire.image_url,
    priceFrom: wire.price_from_money ?? null,
    extraField: wire.extra_field,
    playerValidatorEnabled: wire.player_validator_enabled,
    addedAt: wire.created_at ?? "",
    noIndex: wire.no_index ?? false,
    contentSummary: wire.content_summary ?? null,
    contentPublishedAt: wire.content_published_at ?? null,
  };
}

function toGameDetail(wire: CatalogGameWire): GameDetail {
  return {
    ...toGame(wire),
    // The detail payload carries `content`, not the list's `content_summary`.
    contentSummary: wire.content?.summary ?? null,
    contentPublishedAt: wire.content?.published_at ?? null,
    content: wire.content
      ? { locale: wire.content.locale, summary: wire.content.summary, about: wire.content.about, faq: wire.content.faq }
      : null,
    seoTitle: wire.seo_title ?? null,
    seoDescription: wire.seo_description ?? null,
    seoOgImage: wire.seo_og_image ?? null,
    schemaBrand: wire.schema_brand ?? null,
    schemaCategory: wire.schema_category ?? null,
    zoneOptions: wire.zone_options && wire.zone_options.length > 0 ? wire.zone_options : null,
    playerIdFormat: wire.player_id_format ?? "numeric",
    description: wire.description ?? null,
    importantNotes: wire.important_notes ?? [],
    deliveryMode: wire.delivery_mode ?? "instant",
    // The backend always sends it (`Game::effectiveDeliverySubtext()`, Settings → Platform); no second number here.
    deliverySubtext: wire.delivery_subtext ?? "Automatic delivery",
    credentialFields: (wire.credential_fields ?? []).map(toCredentialField),
    credentialConsentText: wire.credential_consent_text ?? null,
    regions: wire.regions?.filter(isRegionCode),
  };
}

/** Null for a package the region cannot price now: a closed region lists nothing to buy, never a ringgit fallback. */
function toPackage(wire: CatalogPackageWire): GamePackage | null {
  if (wire.selling_price_money === null) return null;
  return {
    id: wire.id,
    name: wire.name,
    price: wire.selling_price_money,
    memberPrice: wire.member_price_money ?? undefined,
    memberPricePersonalized: wire.member_price_personalized === true,
    hasDenomination: wire.has_denomination === true,
    hasCatalogCode: wire.has_catalog_code === true,
  };
}

/** `region` reads another region than the request's (the sitemap lists each). */
export async function listGames(region?: RegionCode): Promise<Game[]> {
  const path = "/api/catalog/games";
  return safeRead(
    "listGames",
    async () => {
      // ADR-147: `price_from_money` follows the cutoff-ranked pick, which moves with the clock.
      const raw = await apiFetch<unknown>(path, { next: scheduledCatalogCache, region });
      const wire = parseResponse(z.array(CatalogGameWireSchema), raw, "CatalogGameWire[]", path);
      return wire.map(toGame);
    },
    [],
  );
}

export async function getGame(slug: string): Promise<GameDetail | null> {
  const path = `/api/catalog/games/${encodeURIComponent(slug)}`;
  return safeRead(
    `getGame(${slug})`,
    async () => {
      try {
        const raw = await apiFetch<unknown>(path, { next: catalogCache });
        const wire = parseResponse(CatalogGameWireSchema, raw, "CatalogGameWire", path);
        return toGameDetail(wire);
      } catch (err) {
        // A 404 is an expected "unknown slug" — resolve to null quietly
        // (the page calls notFound()), don't log it as a failure.
        if (err instanceof ApiError && err.status === 404) return null;
        throw err;
      }
    },
    // Any other failure (backend down, schema drift) also resolves to
    // null → a clean 404 page rather than a 500 (ADR-071 PR1).
    null,
  );
}

/**
 * `membershipToken` (ADR-027, optional) personalizes `member_price_money`
 * to the caller's own tier instead of the anonymous "best tier"
 * anchor — see CatalogController::resolveMemberPlan(). Omit it for the
 * initial SSR fetch (no localStorage access server-side); OrderForm
 * re-fetches client-side once a membership token is available.
 */
export async function getGamePackages(slug: string, membershipToken?: string): Promise<GamePackage[]> {
  const path = `/api/catalog/games/${encodeURIComponent(slug)}/packages`;
  // Only the anonymous SSR read is cacheable — a `membershipToken`
  // personalizes `member_price_money` to the caller's own tier, and the
  // Data Cache keys on URL only (not the Authorization header), so
  // caching the personalized response would leak one member's price to
  // everyone. The tokened variant stays per-request.
  //
  // A game with zero promoted packages, or a transient backend error,
  // returns `[]` — OrderForm already renders a "no packages available
  // yet" state — rather than 500-ing the whole order page (ADR-071 PR1
  // graceful-degrade). The tokened client re-fetch is a display nicety
  // and swallows failures the same way (OrderForm's own `.catch`).
  return safeRead(
    `getGamePackages(${slug})`,
    async () => {
      const raw = membershipToken
        ? await apiFetch<unknown>(path, { token: membershipToken, cache: "no-store" })
        : // ADR-147: which sibling is listed moves with each supplier's cutoff, with no save to purge it.
          await apiFetch<unknown>(path, { next: scheduledCatalogCache });
      const wire = parseResponse(z.array(CatalogPackageWireSchema), raw, "CatalogPackageWire[]", path);
      return wire.map(toPackage).filter((pkg) => pkg !== null);
    },
    [],
  );
}
