"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useClip } from "@/components/clip/ClipLocale";
import { buttonClass, Panel } from "@/components/composites";
import { getSignupStatus } from "@/lib/clip/api";

/** ADR-148 (PekanClip): the public front page. Explains the program; sign-up only while open. */
export default function ClipLandingPage() {
  const { t } = useClip();
  const [open, setOpen] = useState<boolean | null>(null);

  useEffect(() => {
    getSignupStatus().then((s) => setOpen(s.open), () => setOpen(false));
  }, []);

  return (
    <div className="space-y-8">
      <section className="space-y-3">
        <h1 className="text-[28px] font-[650] leading-9 tracking-[-0.02em] text-ink">{t.landing.title}</h1>
        <p className="max-w-2xl text-[15px] leading-6 text-ink-muted">{t.landing.lead}</p>
        {open === true && (
          <div className="flex flex-wrap gap-3 pt-2">
            <Link href="/signup" className={buttonClass("primary")}>
              {t.landing.openCta}
            </Link>
            <Link href="/login" className={buttonClass("secondary")}>
              {t.landing.loginCta}
            </Link>
          </div>
        )}
      </section>

      {open === false && (
        <Panel title={t.landing.closedTitle}>
          <p className="p-5 text-sm text-ink-muted">{t.landing.closedText}</p>
        </Panel>
      )}

      <Panel title={t.landing.how}>
        <ol className="grid gap-4 p-5 sm:grid-cols-2">
          {t.landing.steps.map(([title, text], i) => (
            <li key={title} className="flex gap-3">
              <span className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-cyan-50 text-sm font-semibold text-cyan-700">{i + 1}</span>
              <div>
                <p className="text-sm font-semibold text-ink">{title}</p>
                <p className="mt-1 text-sm text-ink-muted">{text}</p>
              </div>
            </li>
          ))}
        </ol>
        <p className="border-t border-border px-5 py-4 text-sm text-ink-muted">{t.landing.rules}</p>
      </Panel>
    </div>
  );
}
