import { test } from "node:test";
import assert from "node:assert/strict";
import { reviewTotals, type ReviewTotalsInput } from "./review-totals.ts";
import type { CheckoutTotalPreview } from "./checkout.ts";

const money = (minor: number, currency = "MYR") => ({ minor, currency, display: `${currency} ${minor}` });

const preview = (over: Partial<Record<"selling" | "promo" | "voucher" | "fee" | "final" | "nightMarket", number>> & { member?: number | null; currency?: string } = {}): CheckoutTotalPreview => ({
  member_discount_percent: over.member ?? null,
  channel_allowed: true,
  selling_price_money: money(over.selling ?? 1000, over.currency),
  promo_discount_money: money(over.promo ?? 0, over.currency),
  voucher_discount_money: money(over.voucher ?? 0, over.currency),
  transaction_fee_money: money(over.fee ?? 100, over.currency),
  final_amount_money: money(over.final ?? 1100, over.currency),
  night_market_saving_money: money(over.nightMarket ?? 0, over.currency),
  fee_base_money: money(1000, over.currency),
  methods: [],
});

const totals = (over: Partial<ReviewTotalsInput> = {}) =>
  reviewTotals({
    pkg: { price: money(1000) },
    preview: preview(),
    voucherDiscountMinor: 0,
    promoCode: null,
    nightMarket: false,
    isMember: false,
    quotaRemaining: null,
    ...over,
  });

const memberPkg = { price: money(1000), memberPrice: money(900), memberPricePersonalized: true };

test("the server's breakdown wins over anything known here", () => {
  const t = totals({ preview: preview({ selling: 1200, voucher: 300, fee: 50, final: 950, currency: "SGD" }), voucherDiscountMinor: 1 });
  assert.equal(t.currency, "SGD");
  assert.equal(t.packagePrice, 1200);
  assert.equal(t.voucherDiscount, 300);
  assert.equal(t.transactionFee, 50);
  assert.equal(t.payable, 950);
});

test("without a breakdown: the package price less the voucher, no fee, never below zero", () => {
  assert.equal(totals({ preview: null }).transactionFee, null);
  assert.equal(totals({ preview: null, voucherDiscountMinor: 200 }).payable, 800);
  assert.equal(totals({ preview: null, voucherDiscountMinor: 5000 }).payable, 0);
});

test("a member price counts only when it is this member's own", () => {
  const own = totals({ preview: null, pkg: memberPkg });
  assert.equal(own.packagePrice, 900);
  assert.equal(own.chargedAsMember, true);

  const anchor = totals({ preview: null, pkg: { ...memberPkg, memberPricePersonalized: false } });
  assert.equal(anchor.packagePrice, 1000);
  assert.equal(anchor.chargedAsMember, false);
});

test("a member out of quota is charged the standard price and told so", () => {
  const t = totals({ pkg: memberPkg, isMember: true, quotaRemaining: money(0) });
  assert.equal(t.chargedAsMember, false);
  assert.equal(t.quotaUsedUp, true);
  // Not while the server hasn't answered, not for a guest, not under a promo (standard price by rule).
  assert.equal(totals({ pkg: memberPkg, isMember: true, preview: null }).quotaUsedUp, false);
  assert.equal(totals().quotaUsedUp, false);
  assert.equal(totals({ isMember: true, promoCode: "KOL" }).quotaUsedUp, false);
});

test("a member discount that stops at the quota says where", () => {
  const partial = { pkg: memberPkg, isMember: true, preview: preview({ member: 10, selling: 950 }) };
  assert.equal(totals({ ...partial, quotaRemaining: money(500) }).memberPriceStopsAtQuota, true);
  assert.equal(totals({ ...partial, quotaRemaining: money(950) }).memberPriceStopsAtQuota, false);
  assert.equal(totals({ ...partial, quotaRemaining: null }).memberPriceStopsAtQuota, false);
});

test("a promo dearer than the member's own price is pointed out", () => {
  const withPromo = (promo: number, isMember = true) =>
    totals({ pkg: memberPkg, isMember, promoCode: "KOL", preview: preview({ promo }) }).memberPriceBeatsPromo;
  assert.equal(withPromo(50), true);
  assert.equal(withPromo(100), false);
  assert.equal(withPromo(50, false), false);
});

test("a saving shows only for what this order carries", () => {
  const p = preview({ promo: 50, nightMarket: 70 });
  assert.equal(totals({ preview: p }).promoSaved, 0);
  assert.equal(totals({ preview: p }).nightMarketSaved, 0);
  assert.equal(totals({ preview: p, promoCode: "KOL" }).promoSaved, 50);
  assert.equal(totals({ preview: p, nightMarket: true }).nightMarketSaved, 70);
});
