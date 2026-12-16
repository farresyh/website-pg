"use client";

import Image from "next/image";
import RegionLink from "@/components/RegionLink";
import { Moon } from "@phosphor-icons/react/dist/ssr";
import type { NightMarketCard } from "@/lib/night-market";
import { cardBadge, cardReason } from "@/lib/night-market-display";
import { formatMoney } from "@/lib/money";

/**
 * One Night Market card (ADR-141 decisions 22–24): face down until
 * `faceUp`, then the game, the package, why it was dealt, the struck
 * normal price, the card price and the ringgit saving (never a
 * percentage). Colours are the brand's preset tokens only, so it reads
 * right on every owned brand's preset (`primary-on-surface` for the price,
 * which a yellow `primary` can't carry as text).
 */
export default function NightMarketCardTile({ card, faceUp }: { card: NightMarketCard | null; faceUp: boolean }) {
  const badge = card ? cardBadge(card) : null;

  return (
    <div className="nm-card h-[248px]" data-face={faceUp && card ? "up" : "down"}>
      <div className="nm-card-inner">
        <div aria-hidden={faceUp} className="nm-card-face flex items-center justify-center rounded-lg border-2 border-ink bg-primary text-on-primary neo">
          <Moon size={40} weight="fill" />
        </div>

        {card && (
          <div aria-hidden={!faceUp} className="nm-card-face nm-card-front flex flex-col overflow-hidden rounded-lg border-2 border-ink bg-surface-container-lowest neo">
            <div className="relative h-[64px] shrink-0 border-b-2 border-ink bg-surface-container">
              {card.game.image_url && (
                <Image src={card.game.image_url} alt="" fill sizes="180px" className="object-cover" />
              )}
              {badge && (
                <span
                  className={`absolute left-2 top-2 rounded border-[1.5px] border-ink px-1.5 py-0.5 text-[10px] font-bold ${
                    card.kind === "upsize" ? "bg-warning text-on-warning" : "bg-secondary-container text-on-secondary-container"
                  }`}
                >
                  {badge}
                </span>
              )}
              <span className="absolute bottom-1.5 left-2 rounded bg-ink/80 px-1.5 py-0.5 font-mono text-[10px] font-bold uppercase tracking-wide text-surface">
                {card.game.name}
              </span>
            </div>

            <div className="flex flex-1 flex-col gap-0.5 p-2.5">
              <p className="font-display text-sm font-bold leading-tight">{card.package.name}</p>
              <p className="text-[11px] leading-snug text-on-surface-variant">{cardReason(card)}</p>
              <p className="mt-0.5 text-[11px] text-on-surface-variant line-through">{formatMoney(card.normal_price_sen, "MYR")}</p>
              {card.price_sen !== null && card.saving_sen !== null ? (
                <>
                  <p className="font-display text-lg font-bold leading-tight text-primary-on-surface">{formatMoney(card.price_sen, "MYR")}</p>
                  <p className="self-start rounded bg-primary-fixed px-1.5 py-0.5 text-[11px] font-bold text-on-primary-fixed">
                    Save {formatMoney(card.saving_sen, "MYR")}
                  </p>
                </>
              ) : null}

              <div className="mt-auto pt-2">
                <CardAction card={card} />
              </div>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

function CardAction({ card }: { card: NightMarketCard }) {
  const base = "flex min-h-10 items-center justify-center rounded-md border-2 border-ink px-2 text-center font-display text-[13px] font-bold uppercase tracking-wide";

  if (card.status === "bought") return <span className={`${base} bg-surface-container text-on-surface-variant`}>Bought</span>;
  if (card.status === "reserved") return <span className={`${base} bg-surface-container text-on-surface-variant`}>Payment in progress</span>;
  if (!card.buyable) return <span className={`${base} bg-surface-container text-[11px] text-on-surface-variant`}>No longer available</span>;

  return (
    <RegionLink
      href={`/order/${card.game.slug}?nm_card=${card.id}&package=${card.package.id}`}
      className={`${base} bg-warning text-on-warning neo-sm active:translate-x-px active:translate-y-px`}
    >
      Buy
    </RegionLink>
  );
}
