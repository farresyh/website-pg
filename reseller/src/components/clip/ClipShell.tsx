"use client";

import Link from "next/link";
import { useClip, useSetLocale } from "@/components/clip/ClipLocale";
import { useClipSession } from "@/components/clip/useClipSession";
import { isLocale, LOCALE_LABELS, LOCALES } from "@/lib/clip/i18n";

/**
 * ADR-148 (PekanClip): the frame of `clippers.pekangame.com`. The footer always shows the Terms
 * and Privacy links (TikTok's App Review wants them visible without a menu, decision 18) and the
 * YouTube Terms and Google Privacy links (YouTube Developer Policies §III.A.1–2).
 */
export default function ClipShell({ children }: { children: React.ReactNode }) {
  const { locale, t } = useClip();
  const setLocale = useSetLocale();
  const signedIn = useClipSession() !== null;

  return (
    <div className="flex min-h-screen flex-col bg-canvas">
      <header className="border-b border-border bg-surface">
        <div className="mx-auto flex max-w-4xl flex-wrap items-center gap-3 px-4 py-3.5 sm:px-6">
          <Link href="/" className="flex items-center gap-2.5">
            <span className="grid h-[30px] w-[30px] place-items-center rounded-md bg-ink text-[13px] font-bold tracking-tight text-surface">PC</span>
            <span className="text-[15px] font-bold tracking-tight text-ink">
              Pekan<span className="text-cyan-600">Clip</span>
            </span>
          </Link>
          <nav className="ml-auto flex items-center gap-4 text-sm">
            <Link href={signedIn ? "/home" : "/login"} className="text-ink-muted hover:text-ink">
              {signedIn ? t.nav.home : t.nav.login}
            </Link>
            <label className="flex items-center gap-1.5 text-ink-muted">
              <span className="sr-only">{t.nav.language}</span>
              <select
                aria-label={t.nav.language}
                value={locale}
                onChange={(e) => isLocale(e.target.value) && setLocale(e.target.value)}
                className="rounded-md border border-border bg-surface px-2 py-1 text-sm text-ink"
              >
                {LOCALES.map((l) => (
                  <option key={l} value={l}>
                    {LOCALE_LABELS[l]}
                  </option>
                ))}
              </select>
            </label>
          </nav>
        </div>
      </header>

      <main className="mx-auto w-full max-w-4xl flex-1 px-4 py-8 sm:px-6 sm:py-10">{children}</main>

      <footer className="border-t border-border">
        <div className="mx-auto flex max-w-4xl flex-col items-center gap-3 px-4 py-6 text-xs sm:px-6">
          <nav aria-label="Legal" className="flex flex-wrap justify-center gap-x-4 gap-y-2">
            <Link href="/terms" className="text-ink-muted underline underline-offset-2 hover:text-ink">
              {t.nav.terms}
            </Link>
            <Link href="/privacy" className="text-ink-muted underline underline-offset-2 hover:text-ink">
              {t.nav.privacy}
            </Link>
            <a href="https://www.youtube.com/t/terms" target="_blank" rel="noreferrer" className="text-ink-muted underline underline-offset-2 hover:text-ink">
              {t.footer.youtubeTerms}
            </a>
            <a href="https://policies.google.com/privacy" target="_blank" rel="noreferrer" className="text-ink-muted underline underline-offset-2 hover:text-ink">
              {t.footer.googlePrivacy}
            </a>
          </nav>
          <p className="text-center text-ink-subtle">{t.footer.operator}</p>
        </div>
      </footer>
    </div>
  );
}
