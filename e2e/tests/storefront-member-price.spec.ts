import { test, expect, type Page } from "@playwright/test";
import { BACKEND_URL, STOREFRONT_URL, E2E_ACTIVE_MEMBER_EMAIL, E2E_GAME_SLUG, E2E_MEMBER_OTP } from "./constants";

const COOKIE = "krs_membership_token";
const QUOTA = "Member quota left this cycle: RM50.00";

/** What lib/membership-session.ts does on a sign-in or a sign-out in this tab. */
async function setSession(page: Page, token: string | null) {
  await page.evaluate(
    ([name, value]) => {
      document.cookie = value ? `${name}=${encodeURIComponent(value)}; Path=/; SameSite=Lax` : `${name}=; Path=/; Max-Age=0; SameSite=Lax`;
      window.dispatchEvent(new Event("krs-membership-token-change"));
    },
    [COOKIE, token] as const,
  );
}

// ADR-055 + ADR-071 PR2b, pinned before ADR-157 phase 4 moves the member
// session out of the order form. A member gets their own price and their
// verified email however the session arrives: already in the first page load,
// or by signing in while the page is open. Signing out takes both away.
test("a member's own price and email follow the session", async ({ page, request }) => {
  const verify = await request.post(`${BACKEND_URL}/api/membership/otp/verify`, {
    data: { email: E2E_ACTIVE_MEMBER_EMAIL, code: E2E_MEMBER_OTP },
  });
  expect(verify.ok()).toBeTruthy();
  const { token } = await verify.json();

  // The browser's own member calls: none are needed when the server had the session.
  const memberCalls: string[] = [];
  page.on("request", (r) => {
    if (r.method() === "GET" && r.headers()["authorization"] && r.url().startsWith(BACKEND_URL)) memberCalls.push(new URL(r.url()).pathname);
  });
  const card = page.getByRole("button", { name: "E2E Test Package" });
  const email = page.locator("#reviewEmail");

  // 1. A guest: the member price is only an offer.
  await page.goto(`${STOREFRONT_URL}/order/${E2E_GAME_SLUG}`);
  await expect(card).toContainText("Member: RM");
  await expect(page.getByText(QUOTA)).toHaveCount(0);

  // 2. Signs in with the page open: fetched in the browser.
  await setSession(page, token);
  await expect(page.getByText(QUOTA)).toBeVisible();
  await expect(card).not.toContainText("Member: RM");
  expect(memberCalls).toHaveLength(2);

  // 3. The same page loaded with the session: nothing left to fetch.
  memberCalls.length = 0;
  await page.reload();
  await expect(page.getByText(QUOTA)).toBeVisible();
  await expect(card).not.toContainText("Member: RM");
  await page.locator("#playerId").fill("900000005");
  await page.getByRole("button", { name: "Continue", exact: true }).click();
  await card.click();
  await page.getByRole("button", { name: "Maybank2u" }).click();
  await page.getByRole("button", { name: /Review & Pay/ }).click();
  await expect(email).toHaveValue(E2E_ACTIVE_MEMBER_EMAIL);
  await expect(email).not.toBeEditable();
  expect(memberCalls).toHaveLength(0);

  // 4. Signs out: a guest again, with an email of their own to type.
  await setSession(page, null);
  await expect(email).toHaveValue("");
  await expect(email).toBeEditable();
  await expect(page.getByText(QUOTA)).toHaveCount(0);
  await expect(card).toContainText("Member: RM");
});

// The contact kept on this device: written on "Confirm & Pay", read on the next review.
test("a remembered contact fills the next review, and can be forgotten", async ({ page }) => {
  await page.route("**/api/checkout", (route) => route.fulfill({ status: 500, json: { message: "Something broke." } }));
  const openReview = async () => {
    await page.goto(`${STOREFRONT_URL}/order/${E2E_GAME_SLUG}`);
    await page.locator("#playerId").fill("900000006");
    await page.getByRole("button", { name: "Continue", exact: true }).click();
    await page.getByRole("button", { name: "E2E Test Package" }).click();
    await page.getByRole("button", { name: "Maybank2u" }).click();
    await page.getByRole("button", { name: /Review & Pay/ }).click();
  };
  const confirm = async () => {
    await page.getByRole("checkbox", { name: /I agree to the Terms/i }).check();
    await page.getByRole("button", { name: /Confirm & Pay/ }).click();
    await expect(page.getByText("Something broke.")).toBeVisible();
  };

  await openReview();
  await page.locator("#reviewEmail").fill("e2e-remember@example.com");
  await page.locator("#reviewName").fill("E2E Remembered");
  await page.locator("#reviewPhone").fill("0123456789");
  await confirm();

  await openReview();
  await expect(page.locator("#reviewEmail")).toHaveValue("e2e-remember@example.com");
  await expect(page.locator("#reviewName")).toHaveValue("E2E Remembered");
  await expect(page.locator("#reviewPhone")).toHaveValue("0123456789");
  await page.getByRole("checkbox", { name: /remember/i }).uncheck();
  await confirm();

  await openReview();
  await expect(page.locator("#reviewEmail")).toHaveValue("");
});
