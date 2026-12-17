import type { Branding } from "./branding.ts";
import { spacedBrandName } from "./brand-name.ts";
import { REGIONS } from "./region.ts";

/**
 * ADR-029 addendum decision 12, ADR-120 decision 11, ADR-140 decision 4 and its
 * 2026-12-17 addendum (2), decision 5: the site's Organization and WebSite
 * nodes. Every brand states its own name, URL, logo and profiles. Only the
 * primary (`branding.company` set) names the operating company and the
 * countries it serves, so another brand never names the primary.
 */
export function organizationJsonLd(branding: Branding): Record<string, unknown> {
  // WhatsApp is a chat link, not a profile page, so it isn't an identity.
  const sameAs = Object.entries(branding.socialLinks)
    .filter(([network, link]) => network !== "whatsapp" && !!link && /^https?:\/\//.test(link))
    .map(([, link]) => link as string);
  // People type "pekan game", so the platform's own brand also names its spaced form.
  const alternateName = branding.isPrimary ? spacedBrandName(branding.storeName) : null;
  const company = branding.company;
  const id = `${branding.canonicalOrigin}/#organization`;

  const organization = {
    "@type": "Organization",
    "@id": id,
    name: branding.storeName,
    ...(alternateName ? { alternateName } : {}),
    url: branding.canonicalOrigin,
    ...(branding.logoUrl ? { logo: branding.logoUrl } : {}),
    ...(branding.supportEmail ? { email: branding.supportEmail } : {}),
    ...(sameAs.length > 0 ? { sameAs } : {}),
    ...(company
      ? {
          legalName: company.name,
          ...(company.regNo ? { identifier: { "@type": "PropertyValue", propertyID: "SSM", value: company.regNo } } : {}),
          ...(company.address ? { address: { "@type": "PostalAddress", streetAddress: company.address, addressCountry: "MY" } } : {}),
          areaServed: branding.regions.map((code) => ({ "@type": "Country", name: REGIONS[code].label.replace(/^the /, "") })),
          ...(branding.supportEmail || branding.orderSupportPhone
            ? {
                contactPoint: {
                  "@type": "ContactPoint",
                  contactType: "customer support",
                  ...(branding.supportEmail ? { email: branding.supportEmail } : {}),
                  ...(branding.orderSupportPhone ? { telephone: `+${branding.orderSupportPhone.replace(/\D/g, "")}` } : {}),
                  availableLanguage: ["English", "Malay"],
                },
              }
            : {}),
        }
      : {}),
  };

  const website = {
    "@type": "WebSite",
    "@id": `${branding.canonicalOrigin}/#website`,
    name: branding.storeName,
    url: branding.canonicalOrigin,
    publisher: { "@id": id },
  };

  return { "@context": "https://schema.org", "@graph": [organization, website] };
}
