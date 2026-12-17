import RegionLink from "@/components/RegionLink";
import type { RelatedGameInput } from "@/lib/related-games";

/**
 * ADR-140 2026-12-17 addendum (2), decision 7: the game page's last section,
 * after About and FAQ: the game's other server regions, then more games. Plain
 * server-rendered links in the visitor's region, so a crawler that lands on one
 * game page reaches the others.
 */
export default function RelatedGames({ gameName, variants, more }: { gameName: string; variants: RelatedGameInput[]; more: RelatedGameInput[] }) {
  if (variants.length === 0 && more.length === 0) return null;

  return (
    <section aria-label="Related games" className="pb-10 lg:pb-14">
      <div className="mx-auto max-w-[1200px] space-y-6 px-4">
        {variants.length > 0 && <LinkGroup heading={`${gameName}: other regions`} games={variants} />}
        {more.length > 0 && <LinkGroup heading="More games" games={more} />}
      </div>
    </section>
  );
}

function LinkGroup({ heading, games }: { heading: string; games: RelatedGameInput[] }) {
  return (
    <nav aria-label={heading}>
      <h2 className="font-display text-base font-bold uppercase tracking-tight text-on-surface">{heading}</h2>
      <ul className="mt-3 flex flex-wrap gap-2">
        {games.map((game) => (
          <li key={game.slug}>
            <RegionLink
              href={`/order/${game.slug}`}
              className="inline-flex min-h-11 items-center border-2 border-ink/15 px-3 text-sm font-medium text-on-surface hover:border-primary hover:text-primary-on-surface"
            >
              {game.name}
            </RegionLink>
          </li>
        ))}
      </ul>
    </nav>
  );
}
