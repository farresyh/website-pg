/**
 * ADR-120 decision 4: the one resolver for every SEO text field. Tokens
 * (`{game_name}`, `{store_name}`, `{country}`, `{currency}`: `metaTokens`) render in all of them — per-game,
 * template, default — because per-game SEO is global across brands
 * (ADR-029 decision 1), so `{store_name}` is the only way it stays
 * brand-correct. Dependency-free on purpose: pure string logic, no fetch.
 */

import { gameMetaDefault, metaTokens, pageMeta, renderTemplate } from "./page-meta.ts";
import type { RegionCode } from "./region.ts";

export interface SeoTextSettings {
  default_meta_title: string | null;
  default_meta_description: string | null;
  meta_title_template: string | null;
  meta_description_template: string | null;
}

type Tokens = Record<string, string>;

/** First non-blank candidate, token-rendered; null when every one is blank. */
function firstRendered(candidates: (string | null | undefined)[], tokens: Tokens): string | null {
  for (const candidate of candidates) {
    if (candidate && candidate.trim() !== "") return renderTemplate(candidate, tokens);
  }
  return null;
}

/**
 * The home page's meta (also the root layout's, so a page must set its own). The admin's
 * default fields win; when one is empty the registry's home entry fills it
 * (ADR-140 decision 1), so no page ever falls back to a sentence hardcoded here.
 */
export function resolveSiteMeta(settings: SeoTextSettings, storeName: string, region: RegionCode) {
  const tokens = metaTokens(storeName, region);
  const home = pageMeta("home", storeName, region);
  return {
    title: firstRendered([settings.default_meta_title], tokens) ?? home.title,
    description: firstRendered([settings.default_meta_description], tokens) ?? home.description,
  };
}

/** The most a meta description is cut to; Google shows about this much. */
const META_DESCRIPTION_MAX = 155;

/**
 * Collapse whitespace, then cut at a word boundary inside `max` characters and
 * end with an ellipsis. A prefix of the text, never a rewrite. A single word
 * longer than `max` is hard-cut. Pure.
 */
export function truncateAtWord(text: string, max: number): string {
  const flat = text.replace(/\s+/g, " ").trim();
  if (flat.length <= max) return flat;

  const room = flat.slice(0, max - 1);
  const lastSpace = room.lastIndexOf(" ");
  const cut = lastSpace > 0 ? room.slice(0, lastSpace) : room;
  return `${cut.replace(/[\s,;:.\-–—]+$/, "")}…`;
}

/**
 * Per-game override → the game's own summary (ADR-140 decision 3: primary brand,
 * published only, so an affiliate never has one) → template → built-in, all
 * token-rendered. Never the settings' default pair: that is the home page's
 * text, and every game page would share it (ADR-140 2027-01-01 addendum).
 *
 * ADR-154 PR 7b-3 addendum: the settings are already the page's region's (the
 * backend picks them; abroad a blank is blank, never Malaysia's). The per-game
 * override is Malaysia's only, so abroad it is skipped. The summary is the
 * region's own language (ADR-140 2026-12-17 addendum): English abroad, and
 * absent there until the English set is published, so it never shows Malay.
 */
export function resolveGameMeta(
  game: { name: string; seoTitle: string | null; seoDescription: string | null; contentSummary?: string | null },
  settings: SeoTextSettings,
  storeName: string,
  region: RegionCode,
) {
  const tokens = metaTokens(storeName, region, game.name);
  const own = region === "MY" ? game : { seoTitle: null, seoDescription: null };
  const builtIn = gameMetaDefault(game.name, storeName, region);
  return {
    title: firstRendered([own.seoTitle, settings.meta_title_template], tokens) ?? builtIn.title,
    description:
      firstRendered(
        [
          own.seoDescription,
          game.contentSummary?.trim() ? truncateAtWord(game.contentSummary, META_DESCRIPTION_MAX) : null,
          settings.meta_description_template,
        ],
        tokens,
      ) ?? builtIn.description,
  };
}

/**
 * ADR-140 2026-12-17 addendum (2), decision 6: the home page's visible `<h1>`,
 * the region's home title with the brand taken off either end ("Top Up Game
 * Murah di Malaysia | PekanGame" → "Top Up Game Murah di Malaysia"). The
 * title itself when the brand is all it would leave.
 */
export function homeHeading(title: string, storeName: string): string {
  const brand = storeName.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  const stripped = title
    .replace(new RegExp(`\\s*[|–—:-]\\s*${brand}\\s*$`, "i"), "")
    .replace(new RegExp(`^\\s*${brand}\\s*[|–—:-]\\s*`, "i"), "")
    .trim();
  return stripped || title.trim();
}
