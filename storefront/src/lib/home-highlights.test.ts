import { test } from "node:test";
import assert from "node:assert/strict";
import { heroTrustItems, popularPicksNote, whyChooseReasons, type HighlightFacts } from "./home-highlights.ts";

// ADR-140 2026-11-22 addendum (2): a home page promises only what its brand
// offers. The primary and an owned brand with Membership on sell it; an
// affiliate never does, so its page never mentions it.

const facts = (overrides: Partial<HighlightFacts> = {}): HighlightFacts => ({
  capabilities: { membership: true },
  deliveryEstimate: "Average delivery: 1–5 minutes",
  supportHours: "11am – 2am daily",
  gameCount: 34,
  ...overrides,
});

const text = (f: HighlightFacts) => JSON.stringify([heroTrustItems(f), popularPicksNote(f), whyChooseReasons(f)]);

test("a brand selling Membership shows the Membership card", () => {
  assert.deepEqual(
    whyChooseReasons(facts()).map((reason) => reason.kind),
    ["speed", "payment", "membership", "support"],
  );
});

test("a brand without Membership never mentions it, and shows its real game count instead", () => {
  const affiliate = facts({ capabilities: { membership: false } });

  assert.doesNotMatch(text(affiliate), /member/i);
  assert.deepEqual(whyChooseReasons(affiliate)[2], {
    kind: "range",
    title: "Wide Game Selection",
    description: "34 games and regions in one place",
  });
});

test("delivery and support hours come from the settings, never a hardcoded number", () => {
  const f = facts();

  assert.equal(heroTrustItems(f)[0], "Average delivery: 1–5 minutes");
  assert.equal(popularPicksNote(f), "Most top-ups are delivered automatically after payment · Average delivery: 1–5 minutes");
  assert.equal(heroTrustItems(f)[2], "WhatsApp Support 11am – 2am daily");
  assert.equal(whyChooseReasons(f)[3].description, "Friendly support on WhatsApp, 11am – 2am daily");
  assert.doesNotMatch(text(f), /24\/7|3 minutes|3-Minute/);
});

test("with no facts set, nothing states a time", () => {
  const bare = facts({ deliveryEstimate: null, supportHours: null, gameCount: 0 });

  assert.doesNotMatch(text(bare), /\d/);
  assert.equal(heroTrustItems(bare)[2], "WhatsApp Support");
});
