import { getBranding } from "@/lib/branding";
import { getSeoSettings } from "@/lib/seo";
import { listGames } from "@/lib/catalog";
import { listPlayerCheckFamilies } from "@/lib/player-check";
import { resolveSiteMeta } from "@/lib/seo-meta";
import { indexableGames } from "@/lib/indexable-games";
import { buildLlmsTxt } from "@/lib/llms-lines";
import { PEKANCLIP_URL } from "@/lib/pekanclip";
import { REGIONS } from "@/lib/region";

/**
 * ADR-029 addendum 4 (2026-08-22, same session, founder request):
 * llms.txt (llmstxt.org convention) — a curated markdown digest for
 * LLM/AI-agent consumption, a genuinely different concern from
 * robots.txt (access control) despite both being crawler-facing.
 * Auto-generated from existing catalog/branding data, so nothing drifts
 * out of sync with the real catalog. The one admin-authored text is a
 * game's published summary (ADR-140 decision 10, an exception to ADR-043
 * decision 22), which the backend sends for the primary brand only.
 * `/llms.txt` only (the concise root convention) — `/llms-full.txt`
 * deliberately not built, adoption for that variant isn't established
 * enough yet to justify it.
 *
 * force-dynamic for the same reason as robots.ts/sitemap.ts: a game
 * added/removed shouldn't need a rebuild to show up here.
 */
export const dynamic = "force-dynamic";

export async function GET() {
  // ADR-140 2026-12-17 addendum (2), decision 4: the sitemap's region loop,
  // each region read in its region by name.
  const [branding, settings] = await Promise.all([getBranding("MY"), getSeoSettings()]);

  const regions = await Promise.all(
    branding.regions.map(async (code) => {
      const [regional, games, playerCheck] = await Promise.all([getBranding(code), listGames(code), listPlayerCheckFamilies(code)]);
      return {
        label: REGIONS[code].label,
        prefix: REGIONS[code].prefix,
        currency: REGIONS[code].currency,
        // ADR-140 decision 4: the same rule as the sitemap, so a noindex game is not listed.
        games: indexableGames(games).map((game) => ({
          name: game.name,
          slug: game.slug,
          category: game.category,
          priceFrom: game.priceFrom?.display ?? null,
          summary: game.contentSummary,
        })),
        // ADR-123 decision 10: primary brand only, same rule as the sitemap.
        checkId: regional.capabilities.checkId && playerCheck.indexable ? playerCheck.families : [],
      };
    }),
  );

  // ADR-120 decisions 1 + 4: the serving brand's own origin, tokens rendered.
  const summary = settings.default_meta_description
    ? resolveSiteMeta(settings, branding.storeName, "MY").description
    : branding.description || `${branding.storeName}: fast, secure game top-ups.`;

  const body = buildLlmsTxt({
    origin: branding.canonicalOrigin,
    storeName: branding.storeName,
    summary,
    regions,
    company: branding.company,
    legalPages: branding.isPrimary,
    pekanClipUrl: branding.capabilities.pekanclip ? PEKANCLIP_URL : null,
    deliveryEstimate: branding.deliveryEstimate,
    supportEmail: branding.supportEmail,
    supportPhone: branding.orderSupportPhone,
  });

  return new Response(body, { headers: { "Content-Type": "text/markdown; charset=utf-8" } });
}
