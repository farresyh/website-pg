"use client";

import { useClip } from "@/components/clip/ClipLocale";
import { EmptyState, Panel } from "@/components/composites";

type Section = "campaigns" | "clips" | "earnings" | "accounts";

/** ADR-148 (PekanClip): a menu page whose feature lands in a later PR; says what it will hold. */
export default function ComingSoon({ section, title }: { section: Section; title: (t: ReturnType<typeof useClip>["t"]) => string }) {
  const { t } = useClip();
  const [heading, text] = t.dashboard.soon[section];

  return (
    <div className="space-y-6">
      <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{title(t)}</h1>
      <Panel>
        <EmptyState title={heading} text={text} />
      </Panel>
    </div>
  );
}
