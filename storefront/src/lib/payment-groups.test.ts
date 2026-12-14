import { test } from "node:test";
import assert from "node:assert/strict";
import { channelFits, groupChannels } from "./payment-groups.ts";

const channel = (channelCode: string, category: string, categoryLabel: string, minOrderMinor = 0) => ({
  channelCode,
  label: channelCode,
  category,
  categoryLabel,
  methodKey: channelCode,
  minOrderMinor,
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

test("a method fits from its minimum up; unknown or a full voucher cover always fits", () => {
  const payLater = channel("paylater_grab_a", "paylater", "PayLater", 2000);
  assert.equal(channelFits(payLater, 1999), false);
  assert.equal(channelFits(payLater, 2000), true);
  assert.equal(channelFits(payLater, 0), true);
  assert.equal(channelFits(payLater, null), true);
});
