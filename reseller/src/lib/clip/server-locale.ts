import { cookies, headers } from "next/headers";
import { DEFAULT_LOCALE, isLocale, LOCALE_COOKIE, type Locale } from "@/lib/clip/i18n";
import { LOCALE_HEADER } from "@/lib/clip/locale-path";

/**
 * The PekanClip language for a server component: what `proxy.ts` decided for this request (the
 * URL on a public language page, else the `pekanclip_lang` cookie; SEO/GEO addendum G2), the
 * cookie when the proxy did not run, else Malay.
 */
export async function serverLocale(): Promise<Locale> {
  const decided = (await headers()).get(LOCALE_HEADER);
  if (isLocale(decided)) return decided;
  const saved = (await cookies()).get(LOCALE_COOKIE)?.value;
  return isLocale(saved) ? saved : DEFAULT_LOCALE;
}
