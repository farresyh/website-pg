import { test, expect } from "@playwright/test";
import { BACKEND_URL, STOREFRONT_URL, E2E_GAME_SLUG, E2E_VOUCHER_CODE, E2E_VOUCHER_EMAIL } from "./constants";
import { loginAdminApi } from "./helpers";

// ADR-023 2026-12-25 addendum (Trigger C). Store credit in the checkout modal
// ADR-157 splits up: the amount shown is the amount charged, and the credit is
// spent once the order is paid.
test("guest checkout with a voucher charges the reduced total and spends the credit", async ({ page, request }) => {
  test.slow();
  await page.goto(`${STOREFRONT_URL}/order/${E2E_GAME_SLUG}`);
  await page.locator("#playerId").fill("900000002");
  await page.getByRole("button", { name: "Continue", exact: true }).click();
  await page.getByRole("button", { name: "E2E Test Package" }).click();
  await page.getByRole("button", { name: "Maybank2u" }).click();
  await page.getByRole("button", { name: /Review & Pay/ }).click();

  await page.locator("#reviewEmail").fill(E2E_VOUCHER_EMAIL);
  await page.locator("#reviewName").fill("E2E Voucher Tester");
  await page.locator("#reviewPhone").fill("0123456789");
  const pay = page.getByRole("button", { name: /Confirm & Pay/ });
  const sen = async () => Math.round(Number((await pay.innerText()).replace(/[^\d.]/g, "")) * 100);
  await page.getByRole("checkbox", { name: /I agree to the Terms/i }).check();
  await expect(pay).toBeEnabled();
  const before = await sen();

  // Hold the server's quote: until it lands the total is not known, so the
  // customer can't pay an amount the button got wrong (it left out the fee).
  let release = () => {};
  const held = new Promise<void>((resolve) => (release = resolve));
  await page.route("**/api/checkout/preview-totals", async (route) => {
    await held;
    await route.continue();
  });
  await page.locator("#reviewVoucher").fill(E2E_VOUCHER_CODE);
  await page.getByRole("button", { name: "Apply" }).first().click();
  await expect(page.getByText("Voucher Discount")).toBeVisible();
  await expect(page.getByRole("button", { name: "Calculating total…" })).toBeDisabled();
  release();
  await expect(pay).toBeEnabled();
  expect(await sen()).toBe(before - 200);

  let checkout: { order_number: string; final_amount_money: { minor: number } } | undefined;
  await page.route("**/api/checkout", async (route) => {
    const response = await route.fetch();
    checkout = await response.json();
    await route.fulfill({ response });
  });
  await pay.click();
  await expect.poll(() => checkout?.final_amount_money?.minor, { timeout: 15_000 }).toBe(before - 200);

  const headers = await loginAdminApi(request);
  const orderNumber = checkout!.order_number;
  const { data } = await (await request.get(`${BACKEND_URL}/api/orders?search=${encodeURIComponent(orderNumber)}`, { headers })).json();
  const order = await (await request.get(`${BACKEND_URL}/api/orders/${data[0].id}`, { headers })).json();
  const webhook = await request.post(`${BACKEND_URL}/api/webhooks/chip`, {
    data: { event_type: "purchase.paid", reference: orderNumber, id: order.payment_ref, status: "paid", purchase: { total: order.final_amount } },
  });
  expect(webhook.ok()).toBeTruthy();

  await expect
    .poll(
      async () => {
        const list = await (await request.get(`${BACKEND_URL}/api/vouchers`, { headers })).json();
        return list.vouchers.find((v: { code: string }) => v.code === E2E_VOUCHER_CODE)?.remaining;
      },
      { timeout: 30_000 },
    )
    .toBe(0);
});

// A quote that fails must not trap the customer: the button opens again, but
// names no amount, since the only one it knows has no fee in it.
test("a failed quote still lets the customer pay, without naming an amount", async ({ page }) => {
  await page.route("**/api/checkout/preview-totals", (route) => route.abort());
  await page.goto(`${STOREFRONT_URL}/order/${E2E_GAME_SLUG}`);
  await page.locator("#playerId").fill("900000003");
  await page.getByRole("button", { name: "Continue", exact: true }).click();
  await page.getByRole("button", { name: "E2E Test Package" }).click();
  await page.getByRole("button", { name: "Maybank2u" }).click();
  await page.getByRole("button", { name: /Review & Pay/ }).click();
  await page.locator("#reviewEmail").fill(E2E_VOUCHER_EMAIL);
  await page.locator("#reviewName").fill("E2E Quote Tester");
  await page.locator("#reviewPhone").fill("0123456789");
  await page.getByRole("checkbox", { name: /I agree to the Terms/i }).check();

  await expect(page.getByRole("button", { name: "Confirm & Pay", exact: true })).toBeEnabled();
  await expect(page.getByText("The payment page shows the exact amount")).toBeVisible();
  await expect(page.getByText(/^RM[\d.]+ \+ fee$/)).toBeVisible();
});
