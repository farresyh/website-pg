import type { Metadata } from "next";
import Landing from "@/components/clip/Landing";
import { dictionary, fill } from "@/lib/clip/i18n";
import { CLIPPERS_ORIGIN, localizedPath } from "@/lib/clip/locale-path";
import { ruleVars } from "@/lib/clip/rules";
import { clipPageMetadata } from "@/lib/clip/seo";
import { serverLocale } from "@/lib/clip/server-locale";
import { clipStatus } from "@/lib/clip/server-status";

/** ADR-148 (PekanClip): the public front page, `/`, `/id`, `/en` (SEO/GEO addendum G2). */
export async function generateMetadata(): Promise<Metadata> {
  const [locale, status] = await Promise.all([serverLocale(), clipStatus()]);
  const { meta } = dictionary(locale);

  return clipPageMetadata({
    locale,
    page: "/",
    status,
    title: meta.title,
    description: status ? fill(meta.description, ruleVars(status.rules, locale)) : meta.descriptionPlain,
  });
}

export default async function ClipLandingPage() {
  const [locale, status] = await Promise.all([serverLocale(), clipStatus()]);
  const t = dictionary(locale);
  const vars = status ? ruleVars(status.rules, locale) : null;
  // G7: for AI engines (Google shows FAQ results only for government and health sites). The
  // answers are the visible FAQ text; an answer needing a figure is left out without one.
  const faq = t.landing.faq
    .map(([q, a]) => [q, vars ? fill(a, vars) : a] as const)
    .filter(([, a]) => !/\{\w+\}/.test(a));
  const jsonLd = [
    {
      "@context": "https://schema.org",
      "@type": "Organization",
      name: "PekanClip",
      url: `${CLIPPERS_ORIGIN}${localizedPath(locale, "/")}`,
      description: vars ? fill(t.meta.description, vars) : t.meta.descriptionPlain,
      parentOrganization: { "@type": "Organization", name: "PekanGame", url: "https://pekangame.com", legalName: "LWF Group Sdn. Bhd." },
    },
    {
      "@context": "https://schema.org",
      "@type": "FAQPage",
      inLanguage: locale,
      mainEntity: faq.map(([q, a]) => ({ "@type": "Question", name: q, acceptedAnswer: { "@type": "Answer", text: a } })),
    },
  ];

  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd).replace(/</g, "\\u003c") }} />
      <Landing initialStatus={status} />
    </>
  );
}
