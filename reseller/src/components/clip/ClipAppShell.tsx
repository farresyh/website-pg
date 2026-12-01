"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { useClip, useSetLocale } from "@/components/clip/ClipLocale";
import { useClipSession } from "@/components/clip/useClipSession";
import { logout } from "@/lib/clip/api";
import { isLocale, LOCALE_LABELS, LOCALES, type Dictionary } from "@/lib/clip/i18n";
import { getClipSession } from "@/lib/clip/session";

/** ADR-148 (PekanClip): the signed-in menu, grouped like the reference (work, earnings, account). */
export const CLIP_NAV = (t: Dictionary) => [
  { group: t.nav.groupWork, items: [
    { href: "/home", label: t.nav.dashboard },
    { href: "/campaigns", label: t.nav.campaigns, soon: true },
    { href: "/clips", label: t.nav.clips, soon: true },
  ] },
  { group: t.nav.groupMoney, items: [{ href: "/earnings", label: t.nav.earnings, soon: true }] },
  { group: t.nav.groupAccount, items: [
    { href: "/accounts", label: t.nav.accounts, soon: true },
    { href: "/profile", label: t.nav.profile },
  ] },
];

export default function ClipAppShell({ children }: { children: React.ReactNode }) {
  const { locale, t } = useClip();
  const setLocale = useSetLocale();
  const router = useRouter();
  const pathname = usePathname().replace(/^\/clip/, "") || "/";
  const session = useClipSession();
  const [open, setOpen] = useState(false);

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

  const nav = (
    <nav className="flex flex-1 flex-col gap-5 overflow-y-auto px-3 py-4" aria-label={t.nav.menu}>
      {CLIP_NAV(t).map((section) => (
        <div key={section.group}>
          <p className="px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-[0.08em] text-ink-subtle">{section.group}</p>
          <ul className="space-y-0.5">
            {section.items.map((item) => {
              const active = pathname === item.href;
              return (
                <li key={item.href}>
                  <Link
                    href={item.href}
                    onClick={() => setOpen(false)}
                    aria-current={active ? "page" : undefined}
                    className={`flex items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm ${active ? "bg-subtle font-semibold text-ink" : "text-ink-muted hover:bg-subtle hover:text-ink"}`}
                  >
                    <span className="min-w-0">{item.label}</span>
                    {item.soon && <span className="shrink-0 whitespace-nowrap rounded bg-canvas px-1.5 py-0.5 text-[10px] font-medium text-ink-subtle">{t.dashboard.comingSoon}</span>}
                  </Link>
                </li>
              );
            })}
          </ul>
        </div>
      ))}
    </nav>
  );

  const footer = (
    <div className="space-y-3 border-t border-border p-4">
      {session && (
        <div className="min-w-0">
          <p className="truncate text-sm font-semibold text-ink">{session.clipper.display_name}</p>
          <p className="truncate text-xs text-ink-subtle">{session.clipper.email}</p>
        </div>
      )}
      <select
        aria-label={t.nav.language}
        value={locale}
        onChange={(e) => isLocale(e.target.value) && setLocale(e.target.value)}
        className="w-full rounded-md border border-border bg-surface px-2 py-1.5 text-sm text-ink"
      >
        {LOCALES.map((l) => (
          <option key={l} value={l}>
            {LOCALE_LABELS[l]}
          </option>
        ))}
      </select>
      <button type="button" onClick={signOut} className="w-full rounded-md border border-border-strong px-3 py-1.5 text-sm text-ink hover:bg-subtle">
        {t.nav.logout}
      </button>
    </div>
  );

  const brand = (
    <Link href="/home" className="flex items-center gap-2.5">
      <span className="grid h-[30px] w-[30px] place-items-center rounded-md bg-ink text-[13px] font-bold tracking-tight text-surface">PC</span>
      <span className="text-[15px] font-bold tracking-tight text-ink">
        Pekan<span className="text-cyan-600">Clip</span>
      </span>
    </Link>
  );

  return (
    <div className="min-h-screen bg-canvas lg:flex">
      <aside className="hidden w-64 shrink-0 flex-col border-r border-border bg-surface lg:sticky lg:top-0 lg:flex lg:h-screen">
        <div className="px-5 py-4">{brand}</div>
        {nav}
        {footer}
      </aside>

      <header className="flex items-center justify-between border-b border-border bg-surface px-4 py-3 lg:hidden">
        {brand}
        <button type="button" onClick={() => setOpen((v) => !v)} aria-expanded={open} className="rounded-md border border-border px-3 py-1.5 text-sm text-ink">
          {t.nav.menu}
        </button>
      </header>
      {open && (
        <div className="flex flex-col border-b border-border bg-surface lg:hidden">
          {nav}
          {footer}
        </div>
      )}

      <main className="min-w-0 flex-1 px-4 py-6 sm:px-8 sm:py-8">
        <div className="mx-auto max-w-4xl">{children}</div>
        <footer className="mx-auto mt-12 flex max-w-4xl flex-wrap gap-x-4 gap-y-2 border-t border-border pt-5 text-xs">
          <Link href="/terms" className="text-ink-muted underline underline-offset-2 hover:text-ink">{t.nav.terms}</Link>
          <Link href="/privacy" className="text-ink-muted underline underline-offset-2 hover:text-ink">{t.nav.privacy}</Link>
          <a href="https://www.youtube.com/t/terms" target="_blank" rel="noreferrer" className="text-ink-muted underline underline-offset-2 hover:text-ink">{t.footer.youtubeTerms}</a>
          <a href="https://policies.google.com/privacy" target="_blank" rel="noreferrer" className="text-ink-muted underline underline-offset-2 hover:text-ink">{t.footer.googlePrivacy}</a>
        </footer>
      </main>
    </div>
  );
}
