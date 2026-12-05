import { test } from "node:test";
import assert from "node:assert/strict";
import { groupChannels } from "./payment-groups.ts";

test("only the kinds with an active channel show, in display order", () => {
  const groups = groupChannels([
    { channelCode: "tng_a", label: "Touch 'n Go eWallet", category: "ewallet" },
    { channelCode: "fpx", label: "FPX", category: "fpx" },
    { channelCode: "dnqr", label: "DuitNow QR", category: "dnqr" },
  ]);

  assert.deepEqual(groups.map((g) => g.key), ["fpx", "duitnow_qr", "ewallet"]);
  assert.deepEqual(groups[2].channels.map((c) => c.label), ["Touch 'n Go eWallet"]);
});

test("a kind with nothing active is dropped, so no card tile without a card method", () => {
  assert.deepEqual(groupChannels([{ channelCode: "fpx", label: "FPX", category: "fpx" }]).map((g) => g.key), ["fpx"]);
});
