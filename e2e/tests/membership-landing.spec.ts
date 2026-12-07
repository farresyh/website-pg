import { test, expect } from "@playwright/test";
import { STOREFRONT_URL, E2E_MEMBER_OTP } from "./constants";

const LANDING_EMAIL = "e2e-landing@example.com";

// The comparison's sums are unit-tested in storefront/src/lib/membership-calculator.test.ts.
// ADR-055 2026-11-07 addendum, v3.1 page. A phone-sized visitor sees the offer before any
// email field, chooses a plan, survives a reload on the way back from the mail
// app, and lands on that plan's payment step.
test("a signed-out phone visitor chooses a plan and reaches its payment step", async ({ page }) => {
  test.slow();
  await page.setViewportSize({ width: 390, height: 844 });

  // Loading the page never moves it: the scroll to top is only for a change of sign-in step.
  await page.addInitScript(() => {
    const scrollTo = window.scrollTo.bind(window);
    (window as unknown as { scrollCalls: number }).scrollCalls = 0;
    window.scrollTo = ((...args: [number, number]) => {
      (window as unknown as { scrollCalls: number }).scrollCalls += 1;
      scrollTo(...args);
    }) as typeof window.scrollTo;
  });
  await page.goto(`${STOREFRONT_URL}/membership`);
  await expect(page.getByRole("heading", { name: /Under \d+ sen a day/ })).toBeVisible({ timeout: 15_000 });
  await page.waitForLoadState("networkidle");
  expect(await page.evaluate(() => (window as unknown as { scrollCalls: number }).scrollCalls)).toBe(0);
  await expect(page.getByRole("textbox", { name: "Email address" })).toHaveCount(0);

  // No pass wins at RM100: each pass says when it would, and "No pass" is the pick.
  const compare = page.locator("#compare");
  await page.getByRole("button", { name: "RM100", exact: true }).click();
  await expect(compare.getByText("You don't need a pass yet")).toBeVisible();
  await expect(compare.getByText(/Pays off above RM\d+ a month/).first()).toBeVisible();
  await expect(compare.getByText(/Member price on up to RM\d+ of top-ups/).first()).toBeVisible();

  await page.getByRole("button", { name: "RM600", exact: true }).click();
  await expect(compare.getByText(/saves the most/)).toBeVisible();

  // The sticky bar waits until the hero's button is gone, and steps aside for the comparison and the page end.
  const sticky = page.locator("div.fixed").getByRole("link", { name: /^Choose a pass · from/ });
  await expect(sticky).toHaveCount(0);
  await page.getByRole("heading", { name: "Get it in 3 steps" }).evaluate((e) => window.scrollTo(0, e.getBoundingClientRect().top + scrollY - 120));
  await expect(sticky).toBeVisible();
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await expect(sticky).toHaveCount(0);
  await page.evaluate(() => window.scrollTo(0, 0));

  const choose = compare.getByRole("button", { name: /^Choose / }).first();
  await choose.scrollIntoViewIfNeeded();
  const planName = ((await choose.textContent()) ?? "").replace("Choose", "").trim();
  await choose.click();

  await expect(page.getByRole("heading", { name: `Subscribe to ${planName}` })).toBeVisible();
  // The fixture's code must survive: a real send would replace it.
  await page.route("**/api/membership/otp/send", (route) => route.fulfill({ json: { message: "sent" } }));
  await page.getByRole("textbox", { name: "Email address" }).fill(LANDING_EMAIL);
  await page.getByRole("button", { name: "Send Code" }).click();
  await expect(page.getByRole("heading", { name: "Enter Your Code" })).toBeVisible();

  await page.reload();
  await expect(page.getByRole("heading", { name: "Enter Your Code" })).toBeVisible();
  await expect(page.getByText(LANDING_EMAIL)).toBeVisible();

  const digits = page.locator('input[inputmode="numeric"]');
  for (const [index, digit] of [...E2E_MEMBER_OTP].entries()) await digits.nth(index).fill(digit);
  await page.getByRole("button", { name: "Verify" }).click();

  await expect(page.getByText(`Subscribing to ${planName}`)).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText("Best value")).toHaveCount(0);

  // Nothing of the sign-in is left behind for a later visit.
  expect(await page.evaluate(() => sessionStorage.getItem("krs_membership_signin"))).toBeNull();
});
