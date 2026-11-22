import { Lightning, ShieldCheck, Crown, ChatCircleDots, GameController } from "@phosphor-icons/react/dist/ssr";
import { whyChooseReasons, type HighlightFacts, type HighlightKind } from "@/lib/home-highlights";

const ICONS: Record<HighlightKind, typeof Lightning> = {
  speed: Lightning,
  payment: ShieldCheck,
  membership: Crown,
  range: GameController,
  support: ChatCircleDots,
};

/**
 * `storeName` is the serving brand's: another brand's home page never names the
 * primary. The cards come from `whyChooseReasons()`, which promises only what
 * this brand offers (ADR-140 2026-11-22 addendum 2).
 */
export default function WhyChooseUsSection({ storeName, facts }: { storeName: string; facts: HighlightFacts }) {
  return (
    <section className="border-y-2 border-ink bg-surface-container py-9 lg:py-12">
      <div className="mx-auto max-w-[1200px] px-4">
        <h2 className="font-display mb-9 text-center text-headline-md tracking-tight">Why Choose {storeName}?</h2>
        <div className="grid grid-cols-2 gap-6 lg:grid-cols-4">
          {whyChooseReasons(facts).map(({ kind, title, description }) => {
            const Icon = ICONS[kind];
            return (
            <div key={kind} className="flex flex-col items-center gap-3 text-center">
              <div className="flex h-14 w-14 items-center justify-center rounded-md border-2 border-ink bg-secondary-fixed-dim text-on-secondary-fixed-dim neo-sm">
                <Icon size={24} weight="fill" />
              </div>
              <h3 className="font-display text-base font-bold">{title}</h3>
              <p className="text-[12.5px] leading-relaxed text-on-surface-variant">{description}</p>
            </div>
            );
          })}
        </div>
      </div>
    </section>
  );
}
