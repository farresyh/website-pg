/**
 * ADR-148 S8: PekanClip's three languages as plain typed dictionaries. No i18n library exists in
 * any app and none is added. English is the shape every other language must match (the test checks
 * the keys). The locale comes from the clipper's profile after sign-in, or the `pekanclip_lang`
 * cookie before it.
 */

import { en, type Dictionary } from "./dict/en.ts";
import { id } from "./dict/id.ts";
import { ms } from "./dict/ms.ts";

export const LOCALES = ["ms", "id", "en"] as const;
export type Locale = (typeof LOCALES)[number];
export const DEFAULT_LOCALE: Locale = "ms";
export const LOCALE_COOKIE = "pekanclip_lang";
export const LOCALE_LABELS: Record<Locale, string> = { ms: "Bahasa Melayu", id: "Bahasa Indonesia", en: "English" };

export function isLocale(value: unknown): value is Locale {
  return typeof value === "string" && (LOCALES as readonly string[]).includes(value);
}

export type { Dictionary };

export const DICTIONARIES: Record<Locale, Dictionary> = { ms, id, en };

export function dictionary(locale: Locale): Dictionary {
  return DICTIONARIES[locale];
}

/** Countries offered at sign-up (ISO 3166 alpha-2). Malaysia and Indonesia first (ADR-148 decision 8). */
export const COUNTRIES: { code: string; name: string }[] = [
  { code: "MY", name: "Malaysia" },
  { code: "ID", name: "Indonesia" },
  { code: "SG", name: "Singapore" },
  { code: "BN", name: "Brunei" },
  { code: "PH", name: "Philippines" },
  { code: "TH", name: "Thailand" },
  { code: "VN", name: "Vietnam" },
];
