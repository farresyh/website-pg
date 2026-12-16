import { test } from "node:test";
import assert from "node:assert/strict";
import { REGIONS, isRootOnlyPath, regionHref, splitRegionPath, suggestRegion } from "./region.ts";

test("the prefix is a whole lower-case segment", () => {
  assert.deepEqual(splitRegionPath("/sg/order/mlbb"), { region: "SG", rest: "/order/mlbb" });
  assert.deepEqual(splitRegionPath("/ph"), { region: "PH", rest: "/" });
  for (const path of ["/", "/sgame", "/phone-case", "/SG/order", "/membership", "/my/order"]) {
    assert.deepEqual(splitRegionPath(path), { region: "MY", rest: path });
  }
});

test("an internal link keeps its region; everything else passes through", () => {
  assert.equal(regionHref("/order/mlbb?package=1", "SG"), "/sg/order/mlbb?package=1");
  assert.equal(regionHref("/", "PH"), "/ph");
  assert.equal(regionHref("/?q=ml", "SG"), "/sg?q=ml");
  assert.equal(regionHref("/order/mlbb", "MY"), "/order/mlbb");
  for (const href of ["https://wa.me/60123", "//cdn.example.com/x", "#faq", "?tab=2", "mailto:a@b.c", "/sg/membership", "/order/status/PG-1"]) {
    assert.equal(regionHref(href, "SG"), href);
  }
});

test("a brand has one sitemap, robots, llms and API, at the root", () => {
  for (const rest of ["/sitemap.xml", "/robots.txt", "/llms.txt", "/api/revalidate", "/_next/data", "/icon", "/store-unavailable"]) {
    assert.ok(isRootOnlyPath(rest), rest);
  }
  for (const rest of ["/", "/order/mlbb", "/membership", "/apis"]) {
    assert.ok(!isRootOnlyPath(rest), rest);
  }
});

test("each region mirrors the backend's Region (path, currency, phone country, label)", () => {
  assert.deepEqual(
    Object.entries(REGIONS).map(([code, r]) => [code, r.prefix, r.currency, r.phoneCountry, r.label]),
    [["MY", "", "MYR", "MY", "Malaysia"], ["SG", "/sg", "SGD", "SG", "Singapore"], ["PH", "/ph", "PHP", "PH", "the Philippines"]],
  );
});

test("the popup suggests the visitor's own region, both ways, only where the brand sells", () => {
  assert.equal(suggestRegion("MY", "PH", ["MY", "PH"]), "MY");
  assert.equal(suggestRegion("SG", "MY", ["MY", "SG"]), "SG");
  assert.equal(suggestRegion("SG", "MY", ["MY"]), null);
  assert.equal(suggestRegion("MY", "MY", ["MY", "SG"]), null);
  assert.equal(suggestRegion("US", "SG", ["MY", "SG"]), null);
  assert.equal(suggestRegion(null, "SG", ["MY", "SG"]), null);
});
