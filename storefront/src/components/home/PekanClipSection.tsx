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
      <div className="flex flex-col gap-5 rounded-lg border-2 border-ink bg-surface-container-lowest p-6 neo lg:flex-row lg:items-center lg:justify-between lg:gap-10">
        <div>
          <h2 className="font-display text-headline-md tracking-tight">Love making clips? Join PekanClip</h2>
          <p className="mt-2 max-w-[640px] text-sm leading-relaxed text-on-surface-variant">
            PekanClip is PekanGame&apos;s clipping site. Edit videos from our creators, post them on your own TikTok and get paid for your edits.
          </p>
        </div>
        <Button href={PEKANCLIP_URL} variant="outline" className="shrink-0 self-start lg:self-auto">
          Visit PekanClip
        </Button>
      </div>
    </section>
  );
}
