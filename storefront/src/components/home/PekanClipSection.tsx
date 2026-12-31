import { FilmSlate } from "@phosphor-icons/react/dist/ssr";
import Button from "@/components/ui/Button";
import { PEKANCLIP_URL } from "@/lib/pekanclip";

/**
 * ADR-148 2026-12-31 addendum E6: what PekanClip is, with a link, on the primary brand's Malaysian
 * home page (clippers live in Malaysia or Indonesia). No figure here: the rate and the terms are on
 * PekanClip, from its own settings.
 */
export default function PekanClipSection() {
  return (
    <section className="mx-auto max-w-[1200px] px-4 py-9 lg:py-12">
      <div className="flex flex-col gap-5 rounded-lg border-2 border-ink bg-primary p-6 text-on-primary neo lg:flex-row lg:items-center lg:justify-between lg:gap-10">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:gap-5">
          <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-md border-2 border-ink bg-secondary-fixed-dim text-on-secondary-fixed-dim neo-sm">
            <FilmSlate size={28} weight="fill" aria-hidden />
          </div>
          <div>
            <h2 className="font-display text-headline-md tracking-tight">Love making clips? Join PekanClip</h2>
            <p className="mt-2 max-w-[640px] text-sm leading-relaxed">
              PekanClip is PekanGame&apos;s clipping site. Edit videos from our creators, post them on your own TikTok and get paid for your edits.
            </p>
          </div>
        </div>
        <Button href={PEKANCLIP_URL} variant="outline" className="shrink-0 self-start neo-hover-cyan lg:self-auto">
          Visit PekanClip
        </Button>
      </div>
    </section>
  );
}
