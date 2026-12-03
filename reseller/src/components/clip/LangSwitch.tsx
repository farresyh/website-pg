"use client";

import { useClip, useSetLocale } from "@/components/clip/ClipLocale";
import { LOCALES, type Locale } from "@/lib/clip/i18n";

const SHORT: Record<Locale, string> = { ms: "BM", id: "ID", en: "EN" };

/** ADR-148 F10: the BM / ID / EN switch; the active language is an ink fill. */
export function LangSwitch() {
  const { locale, t } = useClip();
  const setLocale = useSetLocale();

  return (
    <div role="group" aria-label={t.nav.language} className="inline-flex rounded-[6px] border-2 border-pc-ink bg-pc-card p-0.5">
      {LOCALES.map((l) => (
        <button
          key={l}
          type="button"
          aria-pressed={l === locale}
          onClick={() => l !== locale && setLocale(l)}
          className={`min-w-9 rounded-[4px] px-2 py-1 font-pc-body text-xs font-semibold ${l === locale ? "bg-pc-ink text-pc-page" : "text-pc-ink hover:bg-pc-low"}`}
        >
          {SHORT[l]}
        </button>
      ))}
    </div>
  );
}
