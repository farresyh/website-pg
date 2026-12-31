"use client";

import { useEffect, useRef, useState } from "react";
import { Check } from "@primeicons/react/check";
import { ChevronDown } from "@primeicons/react/chevron-down";
import { useClip, useSetLocale } from "@/components/clip/ClipLocale";
import { LOCALE_LABELS, LOCALES, type Locale } from "@/lib/clip/i18n";
import { localizedPath, type PublicPage } from "@/lib/clip/locale-path";

const SHORT: Record<Locale, string> = { ms: "BM", id: "ID", en: "EN" };

/**
 * ADR-148 F10, 2026-12-24 addendum: the language dropdown (FigCraft "Language Switch"), the short code
 * closed and full names open. On a public language page (`page`) each language is a link to that
 * page's URL in it (SEO/GEO addendum G2; a full load, so the proxy sets the cookie and
 * `<html lang>`), in the HTML even while closed: search engines follow links, not buttons
 * (2026-12-31 addendum E5). Elsewhere it writes the cookie and re-renders.
 */
export function LangSwitch({ page = null }: { page?: PublicPage | null }) {
  const { locale, t } = useClip();
  const setLocale = useSetLocale();
  const [open, setOpen] = useState(false);
  const root = useRef<HTMLDivElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);

  // Not `onBlur`: Safari does not focus a clicked button, so nothing would blur.
  useEffect(() => {
    if (!open) return;
    const outside = (e: Event) => !root.current?.contains(e.target as Node) && setOpen(false);
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== "Escape") return;
      setOpen(false);
      trigger.current?.focus();
    };
    document.addEventListener("pointerdown", outside);
    document.addEventListener("focusin", outside);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("pointerdown", outside);
      document.removeEventListener("focusin", outside);
      document.removeEventListener("keydown", onKey);
    };
  }, [open]);

  const item = (l: Locale) => ({
    lang: l,
    "aria-current": l === locale ? ("true" as const) : undefined,
    className: `flex min-h-11 w-full items-center justify-between rounded-[4px] px-2.5 text-left font-pc-body text-sm text-pc-ink focus-visible:outline-2 focus-visible:outline-pc-cyan ${l === locale ? "bg-pc-fixed" : "hover:bg-pc-low"}`,
    children: (
      <>
        {LOCALE_LABELS[l]}
        {l === locale && <Check aria-hidden className="size-3.5" />}
      </>
    ),
  });

  return (
    <div ref={root} className="relative">
      {/* 64 × 44 to tap, 32 px tall to look at. */}
      <button
        ref={trigger}
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        aria-label={`${t.nav.language}: ${LOCALE_LABELS[locale]}`}
        className="flex h-11 w-16 items-center rounded-[6px] focus-visible:outline-2 focus-visible:outline-pc-cyan"
      >
        <span className="flex h-8 w-full items-center justify-between rounded-[6px] border-2 border-pc-ink bg-pc-card px-2.5 font-pc-body text-xs font-semibold text-pc-ink">
          {SHORT[locale]}
          <ChevronDown aria-hidden className="size-3.5" />
        </span>
      </button>
      <ul hidden={!open} className="absolute right-0 top-full z-40 w-[198px] rounded-[8px] border-2 border-pc-ink bg-pc-card p-1 shadow-pc-2">
        {LOCALES.map((l) => (
          <li key={l}>
            {page !== null ? (
              <a href={localizedPath(l, page)} hrefLang={l} {...item(l)} />
            ) : (
              <button
                type="button"
                onClick={() => {
                  setOpen(false);
                  if (l !== locale) setLocale(l);
                }}
                {...item(l)}
              />
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}
