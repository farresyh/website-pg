import { test } from "node:test";
import assert from "node:assert/strict";
import { MARKER_TTL_MS, claimPurchase, markCheckout, type MarkerStore } from "./markers.ts";

// ADR-151 decision 7 (S1): only the checkout browser sends `purchase`, once.

function memoryStore(): MarkerStore & { data: Map<string, string> } {
  const data = new Map<string, string>();
  return {
    data,
    getItem: (k) => data.get(k) ?? null,
    setItem: (k, v) => void data.set(k, v),
    removeItem: (k) => void data.delete(k),
    get length() {
      return data.size;
    },
    key: (i) => [...data.keys()][i] ?? null,
  };
}

test("a browser that never confirmed the order gets no marker (receipt link, other device)", () => {
  assert.equal(claimPurchase(memoryStore(), "PG-1"), null);
});

test("the checkout browser claims purchase once; a refresh or second tab gets nothing", () => {
  const store = memoryStore();
  markCheckout(store, "PG-1", "topup", "KLUQ", 1000);
  assert.deepEqual(claimPurchase(store, "PG-1", 2000), { state: "pending", kind: "topup", coupon: "KLUQ", at: 1000 });
  assert.equal(claimPurchase(store, "PG-1", 3000), null);
});

test("an idempotent repeat of a sent order does not re-open it", () => {
  const store = memoryStore();
  markCheckout(store, "PG-1", "topup", null, 1000);
  claimPurchase(store, "PG-1", 2000);
  markCheckout(store, "PG-1", "topup", null, 3000);
  assert.equal(claimPurchase(store, "PG-1", 4000), null);
});

test("a stale marker is not claimed and is pruned on the next checkout", () => {
  const store = memoryStore();
  markCheckout(store, "PG-OLD", "topup", null, 0);
  assert.equal(claimPurchase(store, "PG-OLD", MARKER_TTL_MS + 1), null);
  markCheckout(store, "PG-NEW", "topup", null, MARKER_TTL_MS + 1);
  assert.deepEqual([...store.data.keys()], ["pg_track:PG-NEW"]);
});

test("the fixed membership key is replaced by a new subscription after a sent one", () => {
  const store = memoryStore();
  markCheckout(store, "membership", "membership", null, 1000, { ref: "MS-1", value: 20, currency: "MYR", name: "Gold" });
  claimPurchase(store, "membership", 2000);
  markCheckout(store, "membership", "membership", null, 3000, { ref: "MS-2", value: 35, currency: "MYR", name: "Platinum" });
  assert.deepEqual(claimPurchase(store, "membership", 4000)?.detail, { ref: "MS-2", value: 35, currency: "MYR", name: "Platinum" });
});

test("blocked storage never throws into checkout", () => {
  const broken: MarkerStore = {
    getItem: () => {
      throw new Error("blocked");
    },
    setItem: () => {
      throw new Error("blocked");
    },
    removeItem: () => {},
    length: 0,
    key: () => null,
  };
  assert.doesNotThrow(() => markCheckout(broken, "PG-1", "topup", null));
  assert.equal(claimPurchase(broken, "PG-1"), null);
});
