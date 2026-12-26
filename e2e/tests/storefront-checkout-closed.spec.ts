import { test, expect } from "@playwright/test";
import { STOREFRONT_URL, E2E_GAME_SLUG, E2E_VOUCHER_CODE, E2E_VOUCHER_EMAIL } from "./constants";

// ADR-024 2026-10-04 addendum, pinned before ADR-157 phase 4 splits the
// checkout screens. `checkout_closed` means the attempt is dead (its voucher
// or quota went to another order): the next try is a new request with its own
// key and no voucher. Any other error keeps the key, so a retry after a
// timeout can't charge twice. Nothing is created: the answers are faked here.
test("a closed checkout starts over; any other error retries the same attempt", async ({ page }) => {
  await page.goto(`${STOREFRONT_URL}/order/${E2E_GAME_SLUG}`);
  await page.locator("#playerId").fill("900000004");
  await page.getByRole("button", { name: "Continue", exact: true }).click();
  await page.getByRole("button", { name: "E2E Test Package" }).click();
  await page.getByRole("button", { name: "Maybank2u" }).click();
  await page.getByRole("button", { name: /Review & Pay/ }).click();
  await page.locator("#reviewEmail").fill(E2E_VOUCHER_EMAIL);
  await page.locator("#reviewName").fill("E2E Closed Tester");
  await page.locator("#reviewPhone").fill("0123456789");

  // The preview only reads the voucher, so this spends none of its credit.
  await page.route("**/api/vouchers/preview", (route) =>
    route.fulfill({
      json: {
        selling_price_money: { minor: 500, currency: "MYR", display: "RM5.00" },
        discount_money: { minor: 200, currency: "MYR", display: "RM2.00" },
        remaining_after_money: { minor: 0, currency: "MYR", display: "RM0.00" },
      },
    }),
  );
  await page.route("**/api/checkout/preview-totals", (route) => {
    const body = route.request().postDataJSON();
    const money = (minor: number) => ({ minor, currency: "MYR", display: `RM${(minor / 100).toFixed(2)}` });
    const off = body.voucher_code ? 200 : 0;
    return route.fulfill({
      json: {
        member_discount_percent: null,
        channel_allowed: true,
        selling_price_money: money(500),
        promo_discount_money: money(0),
        voucher_discount_money: money(off),
        transaction_fee_money: money(100),
        final_amount_money: money(600 - off),
        night_market_saving_money: money(0),
        fee_base_money: money(500 - off),
        methods: [],
      },
    });
  });

  const sent: { idempotency_key: string; voucher_code?: string }[] = [];
  const answers = [
    { status: 500, json: { message: "Something broke." } },
    { status: 409, json: { message: "This checkout is closed.", code: "checkout_closed" } },
    { status: 500, json: { message: "Something broke." } },
  ];
  await page.route("**/api/checkout", (route) => {
    sent.push(route.request().postDataJSON());
    return route.fulfill(answers[sent.length - 1]);
  });

  const terms = page.getByRole("checkbox", { name: /I agree to the Terms/i });
  await page.locator("#reviewVoucher").fill(E2E_VOUCHER_CODE);
  await page.getByRole("button", { name: "Apply" }).first().click();
  await terms.check();
  const reduced = page.getByRole("button", { name: "Confirm & Pay RM4.00" });

  await reduced.click();
  await expect.poll(() => sent.length).toBe(1);
  await reduced.click();
  await expect(page.getByText("This checkout is closed.")).toBeVisible();

  // Back to a fresh review: no voucher, full price, terms to accept again.
  await expect(page.locator("#reviewVoucher")).toHaveValue("");
  await expect(page.getByText("Voucher Discount")).toHaveCount(0);
  await expect(terms).not.toBeChecked();
  await terms.check();
  await page.getByRole("button", { name: "Confirm & Pay RM6.00" }).click();
  await expect.poll(() => sent.length).toBe(3);

  expect(sent.map((s) => s.voucher_code)).toEqual([E2E_VOUCHER_CODE, E2E_VOUCHER_CODE, undefined]);
  expect(sent[1].idempotency_key).toBe(sent[0].idempotency_key);
  expect(sent[2].idempotency_key).not.toBe(sent[1].idempotency_key);
});
