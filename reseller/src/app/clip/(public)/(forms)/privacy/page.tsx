import type { Metadata } from "next";
import LegalPage from "@/components/clip/LegalPage";
import { dictionary } from "@/lib/clip/i18n";
import { privacyDoc } from "@/lib/clip/legal";
import { clipPageMetadata } from "@/lib/clip/seo";
import { serverLocale } from "@/lib/clip/server-locale";
import { clipStatus } from "@/lib/clip/server-status";

/** ADR-148 decision 21: `/privacy`, `/id/privacy`, `/en/privacy` (SEO/GEO addendum G2, G4). */
export async function generateMetadata(): Promise<Metadata> {
  const [locale, status] = await Promise.all([serverLocale(), clipStatus()]);

  return clipPageMetadata({ locale, page: "/privacy", status, title: privacyDoc(locale).title, description: dictionary(locale).meta.privacyDescription });
}

export default async function ClipPrivacyPage() {
  return <LegalPage doc={privacyDoc(await serverLocale())} />;
}
