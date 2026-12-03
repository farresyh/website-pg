"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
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

  return (
    <div className="flex min-h-screen flex-col bg-pc-page font-pc-body text-pc-ink">
      <header className="border-b-2 border-pc-ink bg-pc-page">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-3 px-4 py-3 sm:px-6">
          <ClipLogo />
          {home && (
            <nav aria-label="Sections" className="ml-6 hidden items-center gap-6 text-sm font-semibold lg:flex">
              {[
                ["#campaigns", t.landing.navCampaigns],
                ["#how", t.landing.navHow],
                ["#earnings", t.landing.navEarnings],
                ["#faq", t.landing.navFaq],
              ].map(([href, label]) => (
                <a key={href} href={href} className="hover:text-pc-primary">
                  {label}
                </a>
              ))}
            </nav>
          )}
          <nav className="ml-auto flex items-center gap-3 text-sm">
            <LangSwitch />
            {signedIn ? (
              <ButtonLink href="/dashboard">{t.nav.dashboard}</ButtonLink>
            ) : (
              <>
                <Link href="/login" className="hidden font-semibold uppercase text-pc-primary hover:underline sm:inline">
                  {t.nav.login}
                </Link>
                <ButtonLink href="/signup">{t.nav.signup}</ButtonLink>
              </>
            )}
          </nav>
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
