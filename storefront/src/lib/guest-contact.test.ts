import { beforeEach, describe, it } from "node:test";
import assert from "node:assert/strict";
import { forgetGuestContact, readGuestContact, saveGuestContact } from "./guest-contact.ts";

const KEY = "pg_guest_contact";
let store: Map<string, string>;

function stubStorage(storage: Pick<Storage, "getItem" | "setItem" | "removeItem">) {
  Object.defineProperty(globalThis, "localStorage", { value: storage, configurable: true });
}

beforeEach(() => {
  store = new Map();
  stubStorage({
    getItem: (k: string) => store.get(k) ?? null,
    setItem: (k: string, v: string) => void store.set(k, v),
    removeItem: (k: string) => void store.delete(k),
  });
});

describe("guest contact", () => {
  const contact = { email: "a@example.com", name: "Aina", phone: { number: "81234567", country: "SG" } };

  it("reads back what was saved, and nothing once forgotten", () => {
    saveGuestContact(contact);
    assert.deepEqual(readGuestContact(), contact);
    forgetGuestContact();
    assert.deepEqual(readGuestContact(), {});
  });

  it("keeps the format already on customers' devices", () => {
    saveGuestContact(contact);
    assert.deepEqual(JSON.parse(store.get(KEY)!), { name: "Aina", email: "a@example.com", phone: "81234567", phoneCountry: "SG" });
    // Saved before the country selector: typed as Malaysian.
    store.set(KEY, JSON.stringify({ name: "Aina", email: "a@example.com", phone: "0123456789" }));
    assert.deepEqual(readGuestContact().phone, { number: "0123456789", country: "MY" });
  });

  it("leaves out empty or wrong parts, and survives broken or blocked storage", () => {
    store.set(KEY, JSON.stringify({ name: "", email: 5, phone: "" }));
    assert.deepEqual(readGuestContact(), {});
    store.set(KEY, "{broken");
    assert.deepEqual(readGuestContact(), {});
    stubStorage({
      getItem: () => { throw new Error("blocked"); },
      setItem: () => { throw new Error("blocked"); },
      removeItem: () => { throw new Error("blocked"); },
    });
    assert.deepEqual(readGuestContact(), {});
    assert.doesNotThrow(() => saveGuestContact(contact));
    assert.doesNotThrow(() => forgetGuestContact());
  });
});
