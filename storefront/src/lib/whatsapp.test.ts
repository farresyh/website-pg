import { test } from "node:test";
import assert from "node:assert/strict";
import { jokiQuoteMessage, optInHref, supportChatHref, supportGreeting, withPrefill } from "./whatsapp.ts";

// ADR-116 2026-11-26 addendum: every support link on every brand goes to the
// platform CS number (the one OpenWA reads); the brand's own number only when
// that is unset; the brand's WhatsApp social link (a Channel) never.

const brand = {
  orderSupportPhone: "+60 11-1234 5150",
  supportPhone: "+60 11-9999 0011",
  socialLinks: { whatsapp: "https://whatsapp.com/channel/0029VbA4mEe" },
};

test("the CS number wins over the brand's own number", () => {
  assert.equal(supportChatHref(brand), "https://wa.me/601112345150");
});

test("the brand's own number is the fallback when no CS number is set", () => {
  assert.equal(supportChatHref({ ...brand, orderSupportPhone: null }), "https://wa.me/601199990011");
});

test("the WhatsApp social link is never a support route", () => {
  assert.equal(supportChatHref({ ...brand, orderSupportPhone: null, supportPhone: null }), null);
  assert.equal(supportChatHref({ ...brand, orderSupportPhone: "  ", supportPhone: "" }), null);
});

test("a prefilled message is URL-encoded and joins an existing query", () => {
  assert.equal(withPrefill("https://wa.me/60111", "Salam support A&B, ok?"), "https://wa.me/60111?text=Salam%20support%20A%26B%2C%20ok%3F");
  assert.equal(withPrefill("https://wa.me/60111?lang=ms", "hi"), "https://wa.me/60111?lang=ms&text=hi");
});

test("the general messages name the brand and never carry an order number", () => {
  // An order number in a message opts the sender in (ADR-116 2026-11-01 addendum).
  for (const message of [supportGreeting("OhahaStore"), jokiQuoteMessage("OhahaStore")]) {
    assert.match(message, /^Salam support OhahaStore, /);
    assert.doesNotMatch(message, /PG-/i);
  }
});

// ADR-068 2026-11-29 addendum, decision 13: an opt-in goes to the OpenWA number only.

const store = { orderSupportPhone: "+60 11-1234 5150", canonicalOrigin: "https://ohahastore.com" };

test("an opt-in link names the store's host after the keyword", () => {
  assert.equal(optInHref(store, "NIGHT MARKET ON"), "https://wa.me/601112345150?text=NIGHT%20MARKET%20ON%20ohahastore.com");
  assert.equal(optInHref(store, "MEMBER REMIND ON", "M-7K2Q9X"), "https://wa.me/601112345150?text=MEMBER%20REMIND%20ON%20ohahastore.com%20M-7K2Q9X");
});

test("without the OpenWA number there is no opt-in link, never the brand's own number", () => {
  assert.equal(optInHref({ ...store, orderSupportPhone: null }, "NIGHT MARKET ON"), null);
});
