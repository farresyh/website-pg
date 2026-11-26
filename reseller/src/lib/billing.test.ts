import { test } from "node:test";
import assert from "node:assert/strict";
import { billingStatus, type BillingPayment } from "./billing.ts";

// ADR-131 2026-11-26 addendum, decisions 3 and 4: what a Billing row's status
// says. Anything not paid is labelled "Not charged", with its reason when the
// attempt ended after the cause was stored.

const row = (status: BillingPayment["status"], end_cause: string | null = null) => ({ status, end_cause });

test("a paid row is paid, a pending one awaits payment", () => {
  assert.deepEqual(billingStatus(row("paid")), { label: "Paid", tone: "success", detail: null, charged: true });
  assert.deepEqual(billingStatus(row("pending")), { label: "Awaiting payment", tone: "warning", detail: null, charged: false });
});

test("an ended row is not charged and says why", () => {
  const cases: Array<[string, string]> = [
    ["portal_cancel", "Cancelled by you"],
    ["bot_cancel", "Cancelled by you"],
    ["bank_failed", "Declined by bank"],
    ["expired", "Expired after 30 minutes"],
    ["checkout_failed", "Payment page could not open"],
  ];
  for (const [cause, detail] of cases) {
    const status = billingStatus(row(cause === "expired" ? "expired" : "failed", cause));
    assert.equal(status.label, "Not charged", cause);
    assert.equal(status.detail, detail, cause);
    assert.equal(status.charged, false, cause);
  }
});

test("an ended row from before causes were stored shows its status alone", () => {
  assert.equal(billingStatus(row("failed")).detail, "Failed");
  assert.equal(billingStatus(row("expired")).detail, "Expired");
  assert.equal(billingStatus(row("failed", "something_new")).detail, "Failed");
});
