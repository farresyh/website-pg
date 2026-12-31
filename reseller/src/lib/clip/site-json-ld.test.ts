import { test } from "node:test";
import assert from "node:assert/strict";
import { clipSiteJsonLd } from "./site-json-ld.ts";
import { CLIP_LOCALES, type ClipLocale } from "./locale-path.ts";

const nodes = (locale: ClipLocale) =>
  Object.fromEntries((clipSiteJsonLd({ locale, description: `About, ${locale}`, faq: [["Q", "A"]] })["@graph"] as Record<string, unknown>[]).map((n) => [n["@type"], n]));

test("PekanClip is one organization and one site, with one address, in every language", () => {
  for (const locale of CLIP_LOCALES) {
    const { Organization, WebSite, FAQPage } = nodes(locale);
    for (const node of [Organization, WebSite]) {
      assert.equal(node.name, "PekanClip");
      assert.equal(node.alternateName, "Pekan Clip");
      assert.equal(node.url, "https://clippers.pekangame.com/");
    }
    assert.deepEqual(WebSite.publisher, { "@id": Organization["@id"] });
    assert.equal(Organization.description, `About, ${locale}`);
    assert.equal(FAQPage.inLanguage, locale);
  }
});

test("PekanGame is named by its own node, and no profile is claimed as PekanClip's", () => {
  const { Organization } = nodes("ms");
  assert.equal((Organization.parentOrganization as Record<string, string>)["@id"], "https://pekangame.com/#organization");
  assert.ok(!("sameAs" in Organization));
});
