import { test } from "node:test";
import assert from "node:assert/strict";
import { CLIP_LOCALES, PUBLIC_PAGES, internalPath, isCampaignPage, localizedPath, parseLocalizedPath, publicPageAt } from "./locale-path.ts";

test("every public page round-trips through its URL in every language", () => {
  for (const locale of CLIP_LOCALES) {
    for (const page of [...PUBLIC_PAGES, "/campaigns/16"] as const) {
      assert.deepEqual(parseLocalizedPath(localizedPath(locale, page)), { locale, page });
    }
  }
  assert.equal(localizedPath("ms", "/"), "/");
  assert.equal(localizedPath("id", "/"), "/id");
  assert.equal(localizedPath("en", "/privacy"), "/en/privacy");
});

test("other paths are not public language pages", () => {
  for (const path of ["/ms", "/id/signup", "/signup", "/login", "/en/", "/dashboard", "/id/terms/x", "/fr", "/browse", "/campaigns/x", "/campaigns/16/x", "/en/campaigns/", "/en/dashboard"]) {
    assert.equal(parseLocalizedPath(path), null, path);
  }
});

test("only the campaign list and a numbered campaign are campaign pages", () => {
  assert.ok(isCampaignPage("/campaigns") && isCampaignPage("/campaigns/16"));
  for (const path of ["/", "/terms", "/campaigns/", "/campaigns/16a", "/campaignsx"]) assert.ok(!isCampaignPage(path), path);
});

test("a public page is the same page by its address and by its file's path", () => {
  for (const page of [...PUBLIC_PAGES, "/campaigns/16"] as const) {
    assert.equal(publicPageAt(internalPath(page)), page);
    for (const locale of CLIP_LOCALES) assert.equal(publicPageAt(localizedPath(locale, page)), page);
  }
  assert.equal(internalPath("/campaigns/16"), "/clip/browse/16");
  for (const path of ["/clip/login", "/signup", "/dashboard"]) assert.equal(publicPageAt(path), null, path);
});
