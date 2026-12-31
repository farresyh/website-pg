import { CLIP_BRAND } from "./brand.ts";
import { CLIP_LOCALES, type ClipLocale } from "./locale-path.ts";

/**
 * ADR-148 G7 and the 2026-12-31 addendum (E4): the landing's structured data. The Organization and
 * the WebSite are one entity with one address in every language; only the text follows the page.
 * Google takes a subdomain's site name from the WebSite node on its root page, and without one shows
 * the parent domain's name (developers.google.com/search/docs/appearance/site-names).
 *
 * The FAQ is for AI engines (Google shows FAQ results only for government and health sites).
 */
export function clipSiteJsonLd({ locale, description, faq }: { locale: ClipLocale; description: string; faq: (readonly [string, string])[] }): Record<string, unknown> {
  const { name, spacedName, url, logo, operator } = CLIP_BRAND;
  const organization = `${url}#organization`;
  const website = `${url}#website`;

  return {
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "Organization",
        "@id": organization,
        name,
        alternateName: spacedName,
        url,
        logo,
        description,
        parentOrganization: { "@type": "Organization", "@id": operator.id, name: operator.name, url: operator.url, legalName: operator.legalName },
      },
      { "@type": "WebSite", "@id": website, name, alternateName: spacedName, url, inLanguage: [...CLIP_LOCALES], publisher: { "@id": organization } },
      {
        "@type": "FAQPage",
        inLanguage: locale,
        isPartOf: { "@id": website },
        mainEntity: faq.map(([question, answer]) => ({ "@type": "Question", name: question, acceptedAnswer: { "@type": "Answer", text: answer } })),
      },
    ],
  };
}
