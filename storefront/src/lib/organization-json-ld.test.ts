import { test } from "node:test";
import assert from "node:assert/strict";
import { organizationJsonLd } from "./organization-json-ld.ts";
import type { Branding } from "./branding.ts";

// ADR-140 2026-12-17 addendum (2), decisions 2 and 5: the operating company only on the primary.

const branding = {
  storeName: "PekanGame",
  canonicalOrigin: "https://pekangame.com",
  logoUrl: null,
  supportEmail: "support@example.com",
  orderSupportPhone: "60123456789",
  socialLinks: { tiktok: "https://tiktok.com/@pekangame", whatsapp: "https://wa.me/60123" },
  isPrimary: true,
  regions: ["MY", "PH"],
  company: { name: "LWF Group Sdn. Bhd.", regNo: "202601038896 (1700991-K)", address: "Kuala Lumpur" },
} as unknown as Branding;

const nodes = (b: Branding) => organizationJsonLd(b)["@graph"] as Record<string, unknown>[];

test("the primary names its company, countries and support", () => {
  const [org, site] = nodes(branding);
  assert.equal(org.legalName, "LWF Group Sdn. Bhd.");
  assert.deepEqual(org.identifier, { "@type": "PropertyValue", propertyID: "SSM", value: "202601038896 (1700991-K)" });
  assert.deepEqual(org.areaServed, [
    { "@type": "Country", name: "Malaysia" },
    { "@type": "Country", name: "Philippines" },
  ]);
  assert.equal((org.contactPoint as Record<string, string>).telephone, "+60123456789");
  assert.deepEqual(org.sameAs, ["https://tiktok.com/@pekangame"]);
  assert.equal(site["@type"], "WebSite");
  assert.deepEqual(site.publisher, { "@id": "https://pekangame.com/#organization" });
});

test("another brand states only itself", () => {
  const [org] = nodes({ ...branding, isPrimary: false, company: null, storeName: "FixFast", canonicalOrigin: "https://fixfastapp.com" } as Branding);
  for (const key of ["legalName", "identifier", "address", "areaServed", "contactPoint", "alternateName"]) {
    assert.equal(key in org, false, key);
  }
  assert.equal(org.name, "FixFast");
});
