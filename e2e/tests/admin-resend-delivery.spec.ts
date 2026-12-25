import { test, expect } from "@playwright/test";
import { E2E_NEEDS_REVIEW_FIXTURE_ORDER_NUMBER, E2E_RESEND_FIXTURE_ORDER_NUMBER, E2E_VOUCHER_FIXTURE_ORDER_NUMBER } from "./constants";
import { loginAsAdmin, openOrder } from "./helpers";

// Golden path — ADR-023. Covers ORD-7/ADR-017's Resend Delivery — one
// of only two ways ADR-004 lets a stuck/failed order ever get fixed.
// Gamevion is faked to always succeed (APP_ENV=e2e binding, ADR-023
// decision #6), so the fixture order should reach "delivered".
test("admin login -> failed order -> Resend Delivery", async ({ page }) => {
  await loginAsAdmin(page);
  await openOrder(page, E2E_RESEND_FIXTURE_ORDER_NUMBER);

  await expect(page.getByText("delivery: failed")).toBeVisible();

  await page.getByRole("button", { name: "Resend Delivery…" }).click();

  // The modal defaults to the order's own (still-active) package —
  // wait for that auto-selection before submitting, matching
  // ResendDeliveryModal's real canSubmit gate. #resend_package is now
  // PrimeReact's SimpleSelect (ADR-038) — a composed trigger button,
  // not a native <select>, so there's no .value to assert on; check
  // the trigger's displayed label text instead.
  const packageSelect = page.locator("#resend_package");
  await expect(packageSelect).not.toHaveText("");

  await page.getByRole("button", { name: "Retry Delivery" }).click();

  await expect(page.getByText(/Resend queued/)).toBeVisible();

  // FulfillOrderJob runs on the real `orders` queue (boot-backend.sh) —
  // poll by reopening the order rather than assuming instant completion.
  await expect(async () => {
    await openOrder(page, E2E_RESEND_FIXTURE_ORDER_NUMBER);
    await expect(page.getByText("delivery: delivered")).toBeVisible();
  }).toPass({ timeout: 30_000 });

  // A combo's retry reason and message belong to the order they were typed
  // for. No combo fixture exists, so the order detail is made one here. Same
  // test, same login: the login route allows five a minute.
  await page.route(/\/api\/orders\/\d+$/, async (route) => {
    const response = await route.fetch();
    const json = await response.json();
    Object.assign(json.data ?? json, { delivery_status: "failed", is_combo: true, resend_unsafe_to_override: true, voucher: null, wallet_refunded: false, has_voucher_restored: false });
    await route.fulfill({ response, json });
  });
  await page.route(/\/retry-delivery$/, (route) =>
    route.request().method() === "POST" ? route.fulfill({ json: { message: "Delivery retry queued." } }) : route.continue(),
  );
  const reason = page.getByLabel("Override reason");

  await openOrder(page, E2E_VOUCHER_FIXTURE_ORDER_NUMBER);
  await reason.fill("Supplier asked for a retry");
  await page.getByRole("button", { name: "Retry Delivery…" }).click();
  await expect(page.getByText(/Delivery retry queued/)).toBeVisible();
  await reason.fill("Typed for this order only");

  // Through the list, not openOrder(): a page load would clear the state by itself.
  await page.getByRole("button", { name: "← Back to orders" }).click();
  await page.getByPlaceholder("Search order #, email or game…").fill(E2E_NEEDS_REVIEW_FIXTURE_ORDER_NUMBER);
  await page.locator("tr", { hasText: E2E_NEEDS_REVIEW_FIXTURE_ORDER_NUMBER }).getByRole("button", { name: "View" }).click();
  await expect(page.getByRole("heading", { name: E2E_NEEDS_REVIEW_FIXTURE_ORDER_NUMBER })).toBeVisible();
  await expect(reason).toHaveValue("");
  await expect(page.getByText(/Delivery retry queued/)).toHaveCount(0);
});
