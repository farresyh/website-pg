import type { Metadata } from "next";
import LegalPage from "@/components/clip/LegalPage";
import { dictionary } from "@/lib/clip/i18n";
import { termsDoc } from "@/lib/clip/legal";
import { clipPageMetadata } from "@/lib/clip/seo";
import { serverLocale } from "@/lib/clip/server-locale";
import { clipStatus } from "@/lib/clip/server-status";

/** ADR-148 decision 21: `/terms`, `/id/terms`, `/en/terms` (SEO/GEO addendum G2, G4). */
export async function generateMetadata(): Promise<Metadata> {
  const [locale, status] = await Promise.all([serverLocale(), clipStatus()]);

  return clipPageMetadata({ locale, page: "/terms", status, title: termsDoc(locale).title, description: dictionary(locale).meta.descriptionPlain });
}

export default async function ClipTermsPage() {
  return <LegalPage doc={termsDoc(await serverLocale())} />;
}
