"use client";

import Link from "next/link";
import { useClip } from "@/components/clip/ClipLocale";
import { useClipSession } from "@/components/clip/useClipSession";
import { Panel } from "@/components/composites";

/** ADR-148 (PekanClip): the clipper dashboard. Until campaigns open it shows how to start. */
export default function ClipDashboardPage() {
  const { t } = useClip();
  const session = useClipSession();
  const links = ["/accounts", "/campaigns", "/clips"];

  if (session === null) return <p className="text-sm text-ink-muted">{t.common.loading}</p>;

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">
          {t.dashboard.welcome}, {session.clipper.display_name}
        </h1>
        <p className="mt-2 text-sm text-ink-muted">{t.dashboard.lead}</p>
      </div>
      <Panel title={t.dashboard.startTitle}>
        <ol className="divide-y divide-border">
          {t.dashboard.steps.map(([title, text], i) => (
            <li key={title}>
              <Link href={links[i]} className="flex items-start gap-4 px-5 py-4 hover:bg-subtle">
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-cyan-50 text-sm font-semibold text-cyan-700">{i + 1}</span>
                <span className="min-w-0 flex-1">
                  <span className="block text-sm font-semibold text-ink">{title}</span>
                  <span className="mt-0.5 block text-sm text-ink-muted">{text}</span>
                </span>
                <span className="shrink-0 rounded bg-canvas px-2 py-0.5 text-xs text-ink-subtle">{t.dashboard.comingSoon}</span>
              </Link>
            </li>
          ))}
        </ol>
      </Panel>
    </div>
  );
}
