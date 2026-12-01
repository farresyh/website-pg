"use client";

import { useClip } from "@/components/clip/ClipLocale";
import { useClipSession } from "@/components/clip/useClipSession";
import { Panel } from "@/components/composites";
import { isLocale, LOCALE_LABELS } from "@/lib/clip/i18n";

/** ADR-148 (PekanClip): the clipper's profile. Bank details and connected accounts come later. */
export default function ClipProfilePage() {
  const { t } = useClip();
  const session = useClipSession();
  if (session === null) return <p className="text-sm text-ink-muted">{t.common.loading}</p>;
  const { clipper } = session;

  return (
    <div className="space-y-6">
      <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">{t.nav.profile}</h1>
      <Panel title={t.dashboard.profileTitle}>
        <dl className="grid gap-4 p-5 sm:grid-cols-2">
          {[
            [t.nav.profile, clipper.display_name],
            [t.dashboard.email, clipper.email],
            [t.dashboard.country, clipper.country],
            [t.dashboard.language, isLocale(clipper.language) ? LOCALE_LABELS[clipper.language] : clipper.language],
          ].map(([label, value]) => (
            <div key={label} className="min-w-0">
              <dt className="text-xs text-ink-subtle">{label}</dt>
              <dd className="mt-0.5 truncate text-sm font-semibold text-ink">{value}</dd>
            </div>
          ))}
        </dl>
      </Panel>
    </div>
  );
}
