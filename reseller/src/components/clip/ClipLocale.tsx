"use client";

import { createContext, useContext } from "react";
import { useRouter } from "next/navigation";
import { dictionary, LOCALE_COOKIE, type Dictionary, type Locale } from "@/lib/clip/i18n";

/**
 * ADR-148 S8: the page's language. The server layout reads it from the `pekanclip_lang` cookie
 * (so Terms and Privacy render in it on the first load); changing it writes the cookie and
 * re-renders.
 */
const ClipLocaleContext = createContext<{ locale: Locale; t: Dictionary } | null>(null);

export function ClipLocaleProvider({ locale, children }: { locale: Locale; children: React.ReactNode }) {
  return <ClipLocaleContext.Provider value={{ locale, t: dictionary(locale) }}>{children}</ClipLocaleContext.Provider>;
}

export function useClip(): { locale: Locale; t: Dictionary } {
  const value = useContext(ClipLocaleContext);
  if (value === null) throw new Error("useClip() outside ClipLocaleProvider");
  return value;
}

export function writeLocaleCookie(locale: string): void {
  document.cookie = `${LOCALE_COOKIE}=${encodeURIComponent(locale)}; path=/; max-age=31536000; samesite=lax`;
}

export function useSetLocale(): (locale: Locale) => void {
  const router = useRouter();
  return (locale) => {
    writeLocaleCookie(locale);
    router.refresh();
  };
}
