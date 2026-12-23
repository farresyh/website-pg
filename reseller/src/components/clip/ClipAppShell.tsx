"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { ClipLogo } from "@/components/clip/Brand";
import { localizedPath } from "@/lib/clip/locale-path";
import { useClip } from "@/components/clip/ClipLocale";
import { Link as LinkIcon } from "@primeicons/react/link";
import { Megaphone } from "@primeicons/react/megaphone";
import { ThLarge } from "@primeicons/react/th-large";
import { Trophy } from "@primeicons/react/trophy";
import { User } from "@primeicons/react/user";
import { Wallet } from "@primeicons/react/wallet";
import { ClapperIcon, rm } from "@/components/clip/kit";
import { LangSwitch } from "@/components/clip/LangSwitch";
import { useClipRules } from "@/components/clip/useClipRules";
import { useClipSession } from "@/components/clip/useClipSession";
import { logout } from "@/lib/clip/api";
import { fill, type Dictionary } from "@/lib/clip/i18n";
import { getClipSession } from "@/lib/clip/session";

/**
 * ADR-148 PR 8 (FigCraft v2 "App Shell / Sidebar"): the signed-in clipper frame.
 * - Desktop: a 264px sidebar (Workspace, Money, Account, "Coming later"), the payout-window card
 *   from the rules (F8), the clipper and Log out; a topbar with a mono breadcrumb and BM / ID / EN.
 * - Mobile: a topbar (logo, language, avatar menu) and a floating ink bottom nav with 4 tabs
 *   (F9: no "+" button, no notifications bell).
 */
export const CLIP_NAV = (t: Dictionary) => [
  {
    group: t.site.shell.workspace,
    items: [
      { href: "/dashboard", label: t.site.shell.overview, Icon: ThLarge },
      { href: "/campaigns", label: t.nav.campaigns, Icon: Megaphone },
      { href: "/clips", label: t.nav.clips, Icon: ClapperIcon },
    ],
  },
  { group: t.site.shell.money, items: [{ href: "/earnings", label: t.nav.earnings, Icon: Wallet }] },
  {
    group: t.site.shell.account,
    items: [
      { href: "/accounts", label: t.nav.accounts, Icon: LinkIcon },
      { href: "/profile", label: t.nav.profile, Icon: User },
    ],
  },
];

const isActive = (pathname: string, href: string) => pathname === href || pathname.startsWith(`${href}/`);

export default function ClipAppShell({ children }: { children: React.ReactNode }) {
  const { locale, t } = useClip();
  const router = useRouter();
  const pathname = usePathname().replace(/^\/clip(?=\/|$)/, "") || "/";
  const session = useClipSession();
  const rules = useClipRules();
  const [menu, setMenu] = useState(false);

  // No stored session behind the cookie (signed out in another tab, or storage cleared): sign out
  // cleanly instead of waiting. `session` re-runs this when another tab signs out.
  useEffect(() => {
    if (getClipSession() === null) {
      logout("").then(() => router.replace(`/login?next=${encodeURIComponent(pathname)}`));
    }
  }, [router, pathname, session]);

  async function signOut() {
    await logout(session?.token ?? "");
    router.replace("/login");
    router.refresh();
  }

  const nav = CLIP_NAV(t);
  const section = nav.find((s) => s.items.some((i) => isActive(pathname, i.href)));
  const current = section?.items.find((i) => isActive(pathname, i.href));
  const initial = (session?.clipper.display_name ?? "?").trim().charAt(0).toUpperCase();

  return (
    <div className="min-h-screen bg-pc-page font-pc-body text-pc-ink lg:flex">
      <aside className="hidden w-[264px] shrink-0 flex-col gap-1 border-r-2 border-pc-ink bg-pc-low px-4 py-6 lg:sticky lg:top-0 lg:flex lg:h-screen lg:overflow-y-auto">
        <ClipLogo href="/dashboard" />
        <nav className="mt-5 flex flex-col gap-1" aria-label={t.nav.menu}>
          {nav.map((section) => (
            <div key={section.group} className="mb-3 flex flex-col gap-1">
              <p className="px-1 pb-1 text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted">{section.group}</p>
              {section.items.map((item) => {
                const active = isActive(pathname, item.href);
                return (
                  <Link
                    key={item.href}
                    href={item.href}
                    aria-current={active ? "page" : undefined}
                    className={`flex items-center gap-3 rounded-[6px] border-2 px-3 py-2.5 text-[15px] font-semibold ${active ? "border-pc-ink bg-pc-fixed text-pc-on-fixed shadow-pc-2" : "border-transparent text-pc-ink hover:bg-pc-container"}`}
                  >
                    <item.Icon className={`size-5 shrink-0 ${active ? "text-pc-primary" : "text-pc-ink"}`} />
                    {item.label}
                  </Link>
                );
              })}
            </div>
          ))}
          <p className="px-1 pb-1 text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted">{t.site.shell.later}</p>
          <span aria-disabled className="flex items-center gap-3 rounded-[6px] border-2 border-transparent px-3 py-2.5 text-[15px] text-pc-outline">
            <Trophy className="size-5 shrink-0" />
            <span className="flex-1">{t.site.shell.leaderboard}</span>
            <span aria-hidden className="size-1.5 rounded-full bg-pc-outline-variant" />
          </span>
        </nav>

        <div className="mt-auto flex flex-col gap-3 pt-6">
          {rules && (
            <div className="rounded-[8px] border-2 border-pc-ink bg-pc-card p-4">
              <p className="text-xs font-semibold uppercase tracking-[0.08em] text-pc-muted">{t.site.shell.payoutWindow}</p>
              <p className="mt-1.5 font-pc-display text-base font-semibold">{fill(t.site.shell.payoutDays, { first: rules.payout_first_day, last: rules.payout_last_day })}</p>
              <p className="mt-1 font-pc-mono text-sm text-pc-muted">
                {fill(t.site.shell.minMy, { amount: rm(rules.payout_min_my_sen) })}
                <br />
                {fill(t.site.shell.minAbroad, { amount: rm(rules.payout_min_foreign_sen) })}
              </p>
            </div>
          )}
          <div className="flex items-center gap-3 border-t-2 border-pc-ink pt-4">
            <span aria-hidden className="grid size-9 shrink-0 place-items-center rounded-full border-2 border-pc-ink bg-pc-fixed font-semibold text-pc-on-fixed">{initial}</span>
            <div className="min-w-0 flex-1">
              <p className="truncate text-sm font-semibold">{session?.clipper.display_name}</p>
              <p className="truncate font-pc-mono text-xs text-pc-muted">{session?.clipper.email}</p>
            </div>
            <button type="button" onClick={signOut} className="text-xs font-semibold text-pc-primary hover:underline">
              {t.nav.logout}
            </button>
          </div>
        </div>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        {/* Desktop topbar */}
        <header className="hidden h-[72px] items-center justify-between border-b-2 border-pc-ink bg-pc-page px-10 lg:flex">
          <p className="font-pc-mono text-sm text-pc-muted">
            {section?.group ?? t.site.shell.workspace} / <span className="text-pc-ink">{current?.label ?? ""}</span>
          </p>
          <LangSwitch />
        </header>

        {/* Mobile topbar */}
        <header className="flex h-[60px] items-center justify-between gap-3 border-b-2 border-pc-ink bg-pc-page px-4 lg:hidden">
          <ClipLogo href="/dashboard" size="sm" />
          <div className="flex items-center gap-2">
            <LangSwitch />
            <div className="relative">
              <button
                type="button"
                onClick={() => setMenu((v) => !v)}
                aria-expanded={menu}
                aria-label={t.site.shell.more}
                className="grid size-9 place-items-center rounded-full border-2 border-pc-ink bg-pc-fixed font-semibold text-pc-on-fixed"
              >
                {initial}
              </button>
              {menu && (
                <div className="absolute right-0 top-11 z-30 w-52 rounded-[8px] border-2 border-pc-ink bg-pc-card p-1 shadow-pc-4">
                  {[
                    { href: "/profile", label: t.nav.profile },
                    { href: "/accounts", label: t.nav.accounts },
                  ].map((i) => (
                    <Link key={i.href} href={i.href} onClick={() => setMenu(false)} className="block rounded-[6px] px-3 py-2 text-sm font-semibold hover:bg-pc-low">
                      {i.label}
                    </Link>
                  ))}
                  <button type="button" onClick={signOut} className="block w-full rounded-[6px] px-3 py-2 text-left text-sm font-semibold text-pc-primary hover:bg-pc-low">
                    {t.nav.logout}
                  </button>
                </div>
              )}
            </div>
          </div>
        </header>

        <main className="flex-1 px-4 pb-32 pt-6 md:px-10 md:pt-10 lg:pb-12">
          <div className="mx-auto max-w-[1096px]">{children}</div>
          <footer className="mx-auto mt-14 flex max-w-[1096px] flex-wrap gap-x-4 gap-y-2 border-t-2 border-pc-outline-variant pt-5 text-xs">
            <Link href={localizedPath(locale, "/terms")} className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">{t.nav.terms}</Link>
            <Link href={localizedPath(locale, "/privacy")} className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">{t.nav.privacy}</Link>
            <a href="https://www.youtube.com/t/terms" target="_blank" rel="noreferrer" className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">{t.footer.youtubeTerms}</a>
            <a href="https://policies.google.com/privacy" target="_blank" rel="noreferrer" className="text-pc-muted underline underline-offset-2 hover:text-pc-ink">{t.footer.googlePrivacy}</a>
          </footer>
        </main>

        {/* Mobile bottom nav: 4 tabs (F9), hidden on a campaign page, which shows its own sticky bar. */}
        {!/^\/campaigns\/\d+$/.test(pathname) && (
          <nav aria-label={t.nav.menu} className="fixed inset-x-4 bottom-4 z-20 grid h-[68px] grid-cols-4 rounded-[34px] border-2 border-pc-ink bg-pc-ink px-2 shadow-pc-4 lg:hidden">
            {[
              { href: "/dashboard", label: t.site.shell.overview, Icon: ThLarge },
              { href: "/campaigns", label: t.nav.campaigns, Icon: Megaphone },
              { href: "/clips", label: t.nav.clips, Icon: ClapperIcon },
              { href: "/earnings", label: t.site.shell.money, Icon: Wallet },
            ].map((i) => {
              const active = isActive(pathname, i.href);
              return (
                <Link key={i.href} href={i.href} aria-current={active ? "page" : undefined} className="flex flex-col items-center justify-center gap-1 text-[11px] font-semibold">
                  <i.Icon className={`size-5 ${active ? "text-pc-cyan" : "text-pc-page/80"}`} />
                  <span className={active ? "text-pc-cyan" : "text-pc-page/80"}>{i.label}</span>
                </Link>
              );
            })}
          </nav>
        )}
      </div>
    </div>
  );
}
