import { test } from "node:test";
import assert from "node:assert/strict";
import { compensationNote, dateAndTime, deliveryBadge, domainPaymentsBadge, formatMalaysianPhone, ledgerRow, paymentBadge, signedRm, toSen } from "./format.ts";

test("formats a Malaysian mobile number and leaves anything else alone", () => {
  assert.equal(formatMalaysianPhone("+601143013150"), "+60 11-4301 3150");
  assert.equal(formatMalaysianPhone("0123456789"), "+60 12-345 6789");
  assert.equal(formatMalaysianPhone("+6531234567"), "+6531234567");
  assert.equal(formatMalaysianPhone("03-1234 5678"), "03-1234 5678");
});

test("status words follow the design system", () => {
  assert.deepEqual(paymentBadge("paid"), { tone: "success", label: "Paid" });
  assert.deepEqual(deliveryBadge("pending"), { tone: "warning", label: "Pending" });
  assert.deepEqual(deliveryBadge("needs_review"), { tone: "review", label: "Needs review" });
  assert.deepEqual(deliveryBadge("something_new"), { tone: "neutral", label: "something new" });
  // ADR-147: a held order shows when it will be sent, in Malaysia time.
  assert.deepEqual(deliveryBadge("not_started", "2026-11-22T17:30:00Z"), { tone: "warning", label: "Held until 01:30" });
  assert.deepEqual(deliveryBadge("not_started", null), { tone: "neutral", label: "Not started" });
});

test("a failed order says where the money went", () => {
  assert.equal(compensationNote({ wallet_refunded: true }), "Refunded to Purchase Balance");
  assert.equal(compensationNote({ has_compensation_voucher: true, has_voucher_restored: true }), "Customer's voucher restored");
  assert.equal(compensationNote({}), null);
});

test("dates are shown in Malaysia time", () => {
  assert.deepEqual(dateAndTime("2026-10-26T16:30:00Z"), { date: "27 Oct 2026", time: "12:30 AM" });
  assert.deepEqual(dateAndTime(null), { date: "—", time: "" });
});

test("a ledger row says where the money came from or went", () => {
  assert.equal(ledgerRow({ type: "wallet_topup", amount: 50000, reference_type: "wallet_topup_attempt", reason: null }).detail, "Paid online through CHIP");
  assert.equal(ledgerRow({ type: "wallet_topup", amount: 100000, reference_type: "wallet_topup_receipt", reason: null }).detail, "Credited by PekanGame");
  assert.equal(ledgerRow({ type: "adjustment", amount: -100, reference_type: null, reason: "Duplicate credit" }).detail, "Duplicate credit");
  assert.deepEqual(ledgerRow({ type: "wallet_refund", amount: 386, reference_type: "order", reason: null }).badge, { tone: "success", label: "Refund" });
  assert.deepEqual(ledgerRow({ type: "wallet_topup", amount: 50000, reference_type: "wallet_topup_attempt", reason: null }).badge, { tone: "info", label: "Balance added" });
  assert.equal(ledgerRow({ type: "wallet_debit", amount: -621, reference_type: "order", reason: null }).detail, "Paid from Purchase Balance");
  assert.deepEqual(ledgerRow({ type: "wallet_closure_refund", amount: -150000, reference_type: "reseller", reason: null }).badge, { tone: "neutral", label: "Closed account refund" });
  assert.deepEqual(ledgerRow({ type: "wallet_rebate", amount: 1900, reference_type: "rebate_milestone", reason: null, rebate: { period: "2026-11", kind: "step", step: 4, threshold_sen: 500000 } }), {
    badge: { tone: "success", label: "Rebate" },
    detail: "RM5,000.00 step (November 2026)",
  });
  assert.deepEqual(ledgerRow({ type: "wallet_rebate_forfeit", amount: -500, reference_type: "reseller", reason: null }), {
    badge: { tone: "neutral", label: "Rebate forfeited" },
    detail: "Unspent rebate removed when the account was closed",
  });
  assert.equal(signedRm(-621), "− RM 6.21");
  assert.equal(signedRm(50000), "+ RM 500.00");
});

test("typed ringgit becomes sen, or nothing when it isn't a plain amount", () => {
  assert.equal(toSen("200"), 20000);
  assert.equal(toSen("86.40"), 8640);
  assert.equal(toSen("0.1"), 10);
  assert.equal(toSen("1.005"), null);
  assert.equal(toSen("0"), null);
  assert.equal(toSen(""), null);
  assert.equal(toSen("12."), null);
});

test("only an Active domain shows a payments state, and never names a provider", () => {
  assert.equal(domainPaymentsBadge({ status: "pending", payments_approved: false }), null);
  assert.equal(domainPaymentsBadge({ status: "failed", payments_approved: true }), null);
  assert.equal(domainPaymentsBadge({ status: "suspended", payments_approved: false }), null);
  assert.deepEqual(domainPaymentsBadge({ status: "active", payments_approved: true }), { severity: "success", label: "Payments on", hint: null });
  const waiting = domainPaymentsBadge({ status: "active", payments_approved: false });
  assert.equal(waiting?.severity, "warn");
  assert.equal(waiting?.label, "Payments awaiting approval");
  assert.doesNotMatch(`${waiting?.label} ${waiting?.hint}`, /chip|vercel/i);
});


test("an order that earned less than nothing is a promo's cost, unless a reason says it is a correction", () => {
  const row = { type: "order_profit", amount: -65, reference_type: "order", reason: null };
  assert.equal(ledgerRow(row).detail, "Delivered order, promo discount above your margin");
  assert.equal(ledgerRow({ ...row, reason: "Wrong markup" }).detail, "Wrong markup");
});

test("a customer's voucher paid from the balance reads as one, and its row names it", () => {
  const issued = ledgerRow({ type: "voucher_issued", amount: -3000, reference_type: "voucher", reason: "Voucher VC-ABC issued to a customer" });
  assert.deepEqual(issued, { badge: { tone: "neutral", label: "Customer voucher" }, detail: "Voucher VC-ABC issued to a customer" });
  assert.deepEqual(ledgerRow({ type: "voucher_returned", amount: 3000, reference_type: "voucher", reason: null }).badge, { tone: "success", label: "Voucher returned" });
});
