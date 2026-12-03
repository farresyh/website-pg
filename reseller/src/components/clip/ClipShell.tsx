"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import { ClipLogo } from "@/components/clip/Brand";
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
  const { t } = useClip();
  const signedIn = useClipSession() !== null;
  // The landing's section links (FigCraft v2 nav), on the front page only.
  const home = (usePathname().replace(/^\/clip(?=\/|$)/, "") || "/") === "/";
  const [scrolled, setScrolled] = useState(false);

  useEffect(() => {
    const onScroll = () => setScrolled(window.scrollY > 24);
    onScroll();
    window.addEventListener("scroll", onScroll, { passive: true });
    return () => window.removeEventListener("scroll", onScroll);
  }, []);

  return (
    <div className="flex min-h-screen flex-col bg-pc-page font-pc-body text-pc-ink">
      {/* Founder, 2026-12-04: a floating pill, kept in the brand (solid paper, ink border, hard shadow;
          the design system has no blur or glass). It tightens once the page scrolls. */}
      <header className="sticky top-0 z-30 px-3 pt-3 sm:px-6 sm:pt-4">
        <div
          className={`mx-auto flex items-center gap-2 rounded-full border-2 border-pc-ink bg-pc-card shadow-pc-4 transition-[max-width,padding] duration-300 sm:gap-3 ${scrolled ? "max-w-4xl py-1.5 pl-3 pr-1.5" : "max-w-6xl py-2 pl-4 pr-2"}`}
        >
          <ClipLogo size={scrolled ? "sm" : "md"} />
          {home && (
            <nav aria-label="Sections" className="ml-4 hidden items-center gap-5 text-sm font-semibold lg:flex">
              {[
                ["#campaigns", t.landing.navCampaigns],
                ["#how", t.landing.navHow],
                ["#earnings", t.landing.navEarnings],
                ["#faq", t.landing.navFaq],
              ].map(([href, label]) => (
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
                <Link href="/login" className="hidden font-semibold uppercase text-pc-primary hover:underline md:inline">
                  {t.nav.login}
                </Link>
                <ButtonLink href="/signup" variant="primary" className="rounded-full">
                  {t.nav.signup}
                </ButtonLink>
              </>
            )}
          </nav>
        </div>
        {/* On a phone the language switch sits under the pill, so the pill stays one line. */}
        <div className={`mt-2 justify-end sm:hidden ${scrolled ? "hidden" : "flex"}`}>
          <LangSwitch />
        </div>
      </header>

      <main className="flex-1">{children}</main>

      <footer className="border-t-2 border-pc-ink">
        <div className="mx-auto flex max-w-6xl flex-col items-center gap-3 px-4 py-6 text-xs sm:px-6">
          <nav aria-label="Legal" className="flex flex-wrap justify-center gap-x-4 gap-y-2">
            <Link href="/terms" className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
              {t.nav.terms}
            </Link>
            <Link href="/privacy" className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">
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
