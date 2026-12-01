"use client";

import { useRouter } from "next/navigation";
import { useEffect } from "react";
import { useClip } from "@/components/clip/ClipLocale";
import { Panel } from "@/components/composites";
import { Button } from "@/components/ui/button";
import { logout } from "@/lib/clip/api";
import { LOCALE_LABELS, isLocale } from "@/lib/clip/i18n";
import { useClipSession } from "@/components/clip/useClipSession";
import { getClipSession } from "@/lib/clip/session";

/** ADR-148 (PekanClip): the signed-in home. Campaigns come in a later PR. */
export default function ClipHomePage() {
  const { t } = useClip();
  const router = useRouter();
  const session = useClipSession();

  // The cookie can outlive the tab's sessionStorage (a new tab): sign out cleanly instead of waiting.
  useEffect(() => {
    if (getClipSession() === null) {
      logout("").then(() => router.replace("/login"));
    }
  }, [router]);

  async function signOut() {
    await logout(session?.token ?? "");
    router.replace("/login");
    router.refresh();
  }

  if (session === null) return <p className="text-sm text-ink-muted">{t.common.loading}</p>;
  const { clipper } = session;

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-[24px] font-[650] leading-8 tracking-[-0.02em] text-ink">
            {t.home.title}, {clipper.display_name}
          </h1>
          <p className="mt-2 text-sm text-ink-muted">{t.home.lead}</p>
        </div>
        <Button variant="outlined" severity="secondary" onClick={signOut}>
          {t.nav.logout}
        </Button>
      </div>
      <Panel title={t.home.profile}>
        <dl className="grid gap-4 p-5 sm:grid-cols-3">
          {[
            [t.login.email, clipper.email],
            [t.home.country, clipper.country],
            [t.home.language, isLocale(clipper.language) ? LOCALE_LABELS[clipper.language] : clipper.language],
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
