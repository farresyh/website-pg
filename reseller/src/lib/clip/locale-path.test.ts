import { test } from "node:test";
import assert from "node:assert/strict";
import { CLIP_LOCALES, PUBLIC_PAGES, localizedPath, parseLocalizedPath } from "./locale-path.ts";

test("every public page round-trips through its URL in every language", () => {
  for (const locale of CLIP_LOCALES) {
    for (const page of PUBLIC_PAGES) {
      assert.deepEqual(parseLocalizedPath(localizedPath(locale, page)), { locale, page });
    }
  }
  assert.equal(localizedPath("ms", "/"), "/");
  assert.equal(localizedPath("id", "/"), "/id");
  assert.equal(localizedPath("en", "/privacy"), "/en/privacy");
});

test("other paths are not public language pages", () => {
  for (const path of ["/ms", "/id/signup", "/signup", "/login", "/en/", "/dashboard", "/id/terms/x", "/fr"]) {
    assert.equal(parseLocalizedPath(path), null, path);
  }
});
