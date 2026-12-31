"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import { ClipLogo } from "@/components/clip/Brand";
import { localizedPath, publicPageAt } from "@/lib/clip/locale-path";
import { useClip } from "@/components/clip/ClipLocale";
import { ButtonLink } from "@/components/clip/kit";
import { LangSwitch } from "@/components/clip/LangSwitch";
import { useClipSession } from "@/components/clip/useClipSession";

/**
 * ADR-148 (PekanClip): the frame of `clippers.pekangame.com`'s public pages, on the clip kit (F1).
 * The footer always shows the Terms and Privacy links (TikTok's App Review wants them visible
 * without a menu, decision 18) and the YouTube Terms and Google Privacy links (YouTube Developer
 * Policies §III.A.1–2).
 */
export default function ClipShell({ children }: { children: React.ReactNode }) {
  const { locale, t } = useClip();
  const signedIn = useClipSession() !== null;
  // The landing's section links (FigCraft v2 nav), on the front page only, in any language.
  const page = publicPageAt(usePathname());
  const home = page === "/";
  const [menu, setMenu] = useState(false);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setMenu(false);
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  const sections: [string, string][] = home
    ? [
        ["#campaigns", t.landing.navCampaigns],
        ["#how", t.landing.navHow],
        ["#earnings", t.landing.navEarnings],
        ["#faq", t.landing.navFaq],
      ]
    : [];

  return (
    <div className="flex min-h-screen flex-col bg-pc-page font-pc-body text-pc-ink">
      {/* Founder, 2026-12-24 (FigCraft v2.1 "Tab Timeline"): a flat full-width bar, the section tabs on one
          ink line. Replaces the floating pill of 2026-12-04. */}
      <header className="sticky top-0 z-30 border-b border-pc-outline-variant bg-pc-page">
        <div className="mx-auto flex h-16 max-w-6xl items-center gap-3 px-4 sm:px-6 lg:h-[78px]">
          <ClipLogo href={localizedPath(locale, "/")} />
          {home && (
            <nav aria-label="Sections" className="mx-auto mt-3 hidden h-[54px] items-center gap-3 self-start border-b border-pc-ink px-5 text-sm font-semibold lg:flex">
              {sections.map(([href, label]) => (
                <a key={href} href={href} className="whitespace-nowrap rounded-[6px] px-3 py-2 hover:text-pc-primary focus-visible:outline-2 focus-visible:outline-pc-cyan">
                  {label}
                </a>
              ))}
            </nav>
          )}
          <nav className={`flex shrink-0 items-center gap-2 text-sm sm:gap-3 ${home ? "ml-auto lg:ml-0" : "ml-auto"}`}>
            <span className="hidden sm:inline-flex">
              <LangSwitch page={page} />
            </span>
            {signedIn ? (
              <ButtonLink href="/dashboard" variant="primary" className="rounded-full">
                {t.nav.dashboard}
              </ButtonLink>
            ) : (
              <>
                <Link href="/login" className="hidden whitespace-nowrap font-semibold text-pc-primary hover:underline md:inline">
                  {t.nav.login}
                </Link>
                <ButtonLink href="/signup" variant="primary" className="rounded-full">
                  {t.nav.signup}
                </ButtonLink>
              </>
            )}
            {/* Phones and tablets: everything the bar hides is one tap away. */}
            <button
              type="button"
              onClick={() => setMenu((v) => !v)}
              aria-expanded={menu}
              aria-controls="clip-menu"
              aria-label={t.nav.menu}
              className="grid size-11 place-items-center rounded-[6px] focus-visible:outline-2 focus-visible:outline-pc-cyan lg:hidden"
            >
              <span aria-hidden className="font-pc-mono text-2xl leading-none">{menu ? "✕" : "☰"}</span>
            </button>
          </nav>
        </div>
        {menu && (
          <div id="clip-menu" className="absolute inset-x-4 top-full mt-2 rounded-[8px] border-2 border-pc-ink bg-pc-card p-3 lg:hidden">
            <nav className="flex flex-col">
              {sections.map(([href, label]) => (
                <a key={href} href={href} onClick={() => setMenu(false)} className="rounded-[6px] px-3 py-3 font-semibold hover:bg-pc-fixed">
                  {label}
                </a>
              ))}
              {!signedIn && (
                <Link href="/login" onClick={() => setMenu(false)} className="rounded-[6px] px-3 py-3 font-semibold text-pc-primary hover:bg-pc-fixed">
                  {t.nav.login}
                </Link>
              )}
            </nav>
            <div className="mt-2 flex items-center justify-between gap-3 border-t border-pc-outline-variant pl-3 pt-2">
              <span className="text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted">{t.nav.language}</span>
              <LangSwitch page={page} />
            </div>
          </div>
        )}
      </header>

      <main className="flex-1">{children}</main>

      <footer className="border-t-2 border-pc-ink">
        <div className="mx-auto flex max-w-6xl flex-col items-center gap-3 px-4 py-6 text-xs sm:px-6">
          <nav aria-label="Footer" className="flex flex-wrap justify-center gap-x-4 gap-y-2">
            <Link href={localizedPath(locale, "/campaigns")} className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
              {t.nav.campaigns}
            </Link>
            <Link href={localizedPath(locale, "/terms")} className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
              {t.nav.terms}
            </Link>
            <Link href={localizedPath(locale, "/privacy")} className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
              {t.nav.privacy}
            </Link>
            <a href="https://www.youtube.com/t/terms" target="_blank" rel="noreferrer" className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
              {t.footer.youtubeTerms}
            </a>
            <a href="https://policies.google.com/privacy" target="_blank" rel="noreferrer" className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
              {t.footer.googlePrivacy}
            </a>
          </nav>
          <p className="text-center text-pc-muted">{t.footer.operator}</p>
        </div>
      </footer>
    </div>
  );
}
