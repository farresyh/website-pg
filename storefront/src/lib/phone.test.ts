import { test } from "node:test";
import assert from "node:assert/strict";
import { isPossiblePhone, phoneCountries, phoneFields, savedPhone } from "./phone.ts";

// ADR-116 2026-12-13 addendum: the same libphonenumber rules the backend reads with.

test("a number is possible in the country chosen", () => {
  assert.equal(isPossiblePhone({ country: "SG", number: "9123 4567" }), true, "Singapore is 8 digits");
  assert.equal(isPossiblePhone({ country: "SG", number: "912345678" }), false);
  assert.equal(isPossiblePhone({ country: "MY", number: "012-345 6789" }), true);
  assert.equal(isPossiblePhone({ country: "MY", number: "11-2345 6267" }), true, "no trunk 0");
  assert.equal(isPossiblePhone({ country: "PH", number: "0917 123 4567" }), true);
  assert.equal(isPossiblePhone({ country: "MY", number: "12" }), false);
  assert.equal(isPossiblePhone({ country: "MY", number: "" }), false);
});

test("a typed + wins over the country chosen", () => {
  assert.equal(isPossiblePhone({ country: "MY", number: "+65 9123 4567" }), true);
});

test("every country is offered, with its dial code and flag", () => {
  const countries = phoneCountries();
  const sg = countries.find((c) => c.code === "SG");
  assert.ok(countries.length > 200);
  assert.deepEqual([sg?.dialCode, sg?.flag, sg?.name], ["+65", "🇸🇬", "Singapore"]);
  assert.deepEqual(countries.map((c) => c.name), [...countries.map((c) => c.name)].sort((a, b) => a.localeCompare(b)));
});

test("the phone travels as two fields", () => {
  assert.deepEqual(phoneFields({ country: "SG", number: "91234567" }), { customer_phone: "91234567", customer_phone_country: "SG" });
});

test("a contact saved before the selector reads as Malaysian", () => {
  assert.deepEqual(savedPhone("0123456789", undefined), { number: "0123456789", country: "MY" });
  assert.deepEqual(savedPhone("91234567", "SG"), { number: "91234567", country: "SG" });
  assert.deepEqual(savedPhone("91234567", "XX"), { number: "91234567", country: "MY" });
  assert.equal(savedPhone("", "SG"), null);
  assert.equal(savedPhone(undefined, "SG"), null);
});
