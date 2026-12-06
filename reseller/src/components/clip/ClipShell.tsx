"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import { ClipLogo } from "@/components/clip/Brand";
import { localizedPath, parseLocalizedPath } from "@/lib/clip/locale-path";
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
  const home = parseLocalizedPath(usePathname().replace(/^\/clip(?=\/|$)/, "") || "/")?.page === "/";
  const [scrolled, setScrolled] = useState(false);
  const [menu, setMenu] = useState(false);

  useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 24);
    onScroll();
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setMenu(false);
    window.addEventListener("scroll", onScroll, { passive: true });
    window.addEventListener("keydown", onKey);
    return () => {
      window.removeEventListener("scroll", onScroll);
      window.removeEventListener("keydown", onKey);
    };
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
      {/* Founder, 2026-12-04: a floating pill, kept in the brand (solid paper, ink border, hard shadow;
          the design system has no blur or glass). It tightens once the page scrolls. */}
      <header className="sticky top-0 z-30 px-3 pt-3 sm:px-6 sm:pt-4">
        <div
          className={`mx-auto flex items-center gap-2 rounded-full border-2 border-pc-ink bg-pc-card shadow-pc-4 transition-[max-width,padding] duration-300 sm:gap-3 ${scrolled ? "max-w-4xl py-1.5 pl-3 pr-1.5" : "max-w-6xl py-2 pl-4 pr-2"}`}
        >
          <ClipLogo href={localizedPath(locale, "/")} size={scrolled ? "sm" : "md"} />
          {home && (
            <nav aria-label="Sections" className="ml-4 hidden items-center gap-5 text-sm font-semibold lg:flex">
              {sections.map(([href, label]) => (
                <a key={href} href={href} className="rounded-full px-2 py-1 hover:bg-pc-fixed hover:text-pc-on-fixed">
                  {label}
                </a>
              ))}
            </nav>
          )}
          <nav className="ml-auto flex items-center gap-2 text-sm sm:gap-3">
            <span className="hidden sm:inline-flex">
              <LangSwitch />
            </span>
            {signedIn ? (
              <ButtonLink href="/dashboard" variant="primary" className="rounded-full">
                {t.nav.dashboard}
              </ButtonLink>
            ) : (
              <>
                <Link href="/login" className="hidden font-semibold text-pc-primary hover:underline md:inline">
                  {t.nav.login}
                </Link>
                <ButtonLink href="/signup" variant="primary" className="rounded-full">
                  {t.nav.signup}
                </ButtonLink>
              </>
            )}
            {/* Phones and tablets: everything the pill hides is one tap away. */}
            <button
              type="button"
              onClick={() => setMenu((v) => !v)}
              aria-expanded={menu}
              aria-controls="clip-menu"
              aria-label={t.nav.menu}
              className="grid size-10 place-items-center rounded-full border-2 border-pc-ink bg-pc-card lg:hidden"
            >
              <span aria-hidden className="font-pc-mono text-lg leading-none">{menu ? "✕" : "☰"}</span>
            </button>
          </nav>
        </div>
        {menu && (
          <div id="clip-menu" className="mx-auto mt-2 max-w-6xl rounded-[20px] border-2 border-pc-ink bg-pc-card p-3 shadow-pc-4 lg:hidden">
            <nav className="flex flex-col">
              {sections.map(([href, label]) => (
                <a key={href} href={href} onClick={() => setMenu(false)} className="rounded-[12px] px-3 py-3 font-semibold hover:bg-pc-fixed">
                  {label}
                </a>
              ))}
              {!signedIn && (
                <Link href="/login" onClick={() => setMenu(false)} className="rounded-[12px] px-3 py-3 font-semibold text-pc-primary hover:bg-pc-fixed">
                  {t.nav.login}
                </Link>
              )}
            </nav>
            <div className="mt-2 flex items-center justify-between gap-3 border-t-2 border-pc-outline-variant px-3 pt-3">
              <span className="text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted">{t.nav.language}</span>
              <LangSwitch />
            </div>
          </div>
        )}
      </header>

      <main className="flex-1">{children}</main>

      <footer className="border-t-2 border-pc-ink">
        <div className="mx-auto flex max-w-6xl flex-col items-center gap-3 px-4 py-6 text-xs sm:px-6">
          <nav aria-label="Legal" className="flex flex-wrap justify-center gap-x-4 gap-y-2">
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
