import { test } from "node:test";
import assert from "node:assert/strict";
import { buildLlmsTxt, gameLine } from "./llms-lines.ts";

// ADR-140 decision 10: a game's published summary rides on its llms.txt line.

const base = { origin: "https://pekangame.com", name: "Valorant Malaysia", slug: "valorant-malaysia", category: "FPS", priceFrom: "RM5.00" };

test("without a summary the line is what it always was", () => {
  assert.equal(gameLine({ ...base, summary: null }), "- [Valorant Malaysia](https://pekangame.com/order/valorant-malaysia) (FPS) - from RM5.00");
});

test("a summary is appended, and a missing category or price just drops out", () => {
  assert.equal(
    gameLine({ ...base, category: "", priceFrom: null, summary: "Top up Valorant Points pantas." }),
    "- [Valorant Malaysia](https://pekangame.com/order/valorant-malaysia): Top up Valorant Points pantas.",
  );
});

test("a summary can never start a second line of the file", () => {
  const line = gameLine({ ...base, summary: "Baris satu.\n\n## Pages\n- [Evil](https://evil.example)" });
  assert.doesNotMatch(line, /\n/);
});

// ADR-140 2026-12-17 addendum (2), decision 4: one section per region; facts and legal pages on the primary only.
const doc = {
  origin: "https://pekangame.com",
  storeName: "PekanGame",
  summary: "Game top-ups.",
  company: null,
  legalPages: false,
  pekanClipUrl: null,
  deliveryEstimate: "Average delivery: 1–5 minutes",
  supportEmail: "support@example.com",
  supportPhone: "60123456789",
  regions: [
    { label: "Malaysia", prefix: "", currency: "MYR", games: [{ name: "PUBG", slug: "pubg", category: "", priceFrom: "RM5.00", summary: null }], checkId: [{ name: "Mobile Legends", slug: "mobile-legends" }] },
    { label: "the Philippines", prefix: "/ph", currency: "PHP", games: [{ name: "PUBG", slug: "pubg", category: "", priceFrom: "₱60", summary: null }], checkId: [] },
  ],
};

test("each region lists its own prefixed pages", () => {
  const text = buildLlmsTxt(doc);
  assert.match(text, /## Games \(Malaysia, MYR\)\n- \[PUBG\]\(https:\/\/pekangame\.com\/order\/pubg\) - from RM5\.00/);
  assert.match(text, /## Games \(Philippines, PHP\)\n- \[PUBG\]\(https:\/\/pekangame\.com\/ph\/order\/pubg\) - from ₱60/);
  assert.match(text, /\(https:\/\/pekangame\.com\/check-id\/mobile-legends\)/);
});

test("a single-region brand has plain headings", () => {
  assert.match(buildLlmsTxt({ ...doc, regions: [doc.regions[0]] }), /^## Games$/m);
});

test("another brand names no operator and lists no legal pages", () => {
  const text = buildLlmsTxt(doc);
  assert.doesNotMatch(text, /## About|Operated by|\/terms|\/privacy|\/about-us/);
});

test("the primary brand states its facts", () => {
  const text = buildLlmsTxt({ ...doc, legalPages: true, company: { name: "LWF Group Sdn. Bhd.", regNo: "202601038896 (1700991-K)", address: "KL" } });
  assert.match(text, /- Operated by LWF Group Sdn\. Bhd\. \(202601038896 \(1700991-K\)\), Malaysia/);
  assert.match(text, /- Sells in: Malaysia \(MYR\), Philippines \(PHP\)/);
  assert.match(text, /- Support WhatsApp: \+60123456789/);
  assert.match(text, /\[Terms & Conditions\]\(https:\/\/pekangame\.com\/terms\)/);
});

test("PekanClip is named only where the brand links to it", () => {
  assert.doesNotMatch(buildLlmsTxt(doc), /PekanClip/);
  assert.match(buildLlmsTxt({ ...doc, pekanClipUrl: "https://clippers.example" }), /- \[PekanClip\]\(https:\/\/clippers\.example\): PekanGame's clipping site/);
});
