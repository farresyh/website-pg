import { test } from "node:test";
import assert from "node:assert/strict";
import { belowMinimumNote, channelFits, groupChannels, methodFits, noMethodFits } from "./payment-groups.ts";

const channel = (channelCode: string, category: string, categoryLabel: string, minOrderMinor = 0) => ({
  channelCode,
  label: channelCode,
  category,
  categoryLabel,
  methodKey: channelCode,
  minOrderMinor,
  currency: "SGD" as const,
});

test("groups follow the catalog's order and take the backend's names", () => {
  const groups = groupChannels([
    channel("fpx", "fpx", "Online Banking (FPX)"),
    channel("tng_b", "ewallet", "e-Wallet"),
    channel("grab_b", "ewallet", "e-Wallet"),
    channel("paylater_grab_a", "paylater", "PayLater", 2000),
  ]);

  assert.deepEqual(groups.map((g) => [g.key, g.label]), [["fpx", "Online Banking (FPX)"], ["ewallet", "e-Wallet"], ["paylater", "PayLater"]]);
  assert.deepEqual(groups[1].channels.map((c) => c.channelCode), ["tng_b", "grab_b"]);
});

test("the server says which method fits; unknown fits (ADR-154 PR 7b, point 14)", () => {
  const payLater = channel("paylater_grab_a", "paylater", "PayLater", 2000);
  const fits = methodFits([{ channel_code: "paylater_grab_a", fits: false }]);
  assert.equal(channelFits(payLater, fits), false);
  assert.equal(channelFits(payLater, methodFits([{ channel_code: "paylater_grab_a", fits: true }])), true);
  assert.equal(channelFits(payLater, null), true);
  assert.equal(channelFits(channel("paynow", "qr", "QR"), fits), true);
});

test("with none fitting, the smallest minimum is named in the method's currency", () => {
  const a = channel("paynow", "qr", "QR", 300);
  const b = channel("card", "card", "Card", 100);
  const none = methodFits([{ channel_code: "paynow", fits: false }, { channel_code: "card", fits: false }]);
  assert.equal(noMethodFits([a, b], none), b);
  assert.equal(noMethodFits([a, b], methodFits([{ channel_code: "paynow", fits: true }, { channel_code: "card", fits: false }])), null);
  assert.equal(noMethodFits([a, b], null), null);
  assert.match(belowMinimumNote(a), /S\$3\.00/);
});
