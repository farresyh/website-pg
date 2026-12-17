/**
 * ADR-140 2026-12-17 addendum (2), decision 7: the links at the foot of a game
 * page, so a crawler that lands on one game reaches the rest. Dependency-free
 * and server-rendered; every link is a game this brand sells in this region
 * (the caller passes the region's catalog, already filtered to indexable games).
 *
 * "Other regions" are the game's server variants: games whose slugs differ only
 * in their last segment (`valorant-malaysia`, `valorant-singapore`). It is
 * derived, not configured: a wrong guess is one extra link, and the catalog has
 * no family field covering every game (validator families miss Valorant).
 */
export interface RelatedGameInput {
  slug: string;
  name: string;
  category: string;
}

const MORE_GAMES = 6;

function family(slug: string): string | null {
  const cut = slug.lastIndexOf("-");
  return cut > 0 ? slug.slice(0, cut) : null;
}

export function relatedGames<G extends RelatedGameInput>(current: RelatedGameInput, catalog: G[]): { variants: G[]; more: G[] } {
  const own = family(current.slug);
  const others = catalog.filter((game) => game.slug !== current.slug);

  const variants = own === null ? [] : others.filter((game) => family(game.slug) === own);
  const variantSlugs = new Set(variants.map((game) => game.slug));
  // One link per other family, so "More games" is not five Mobile Legends servers.
  const seen = new Set<string>(own ? [own] : []);
  const more: G[] = [];
  const sameCategoryFirst = [
    ...others.filter((game) => current.category !== "" && game.category === current.category),
    ...others.filter((game) => current.category === "" || game.category !== current.category),
  ];
  for (const game of sameCategoryFirst) {
    if (more.length >= MORE_GAMES) break;
    const key = family(game.slug) ?? game.slug;
    if (variantSlugs.has(game.slug) || seen.has(key)) continue;
    seen.add(key);
    more.push(game);
  }

  return { variants, more };
}
