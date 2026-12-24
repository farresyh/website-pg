import { test, expect } from "@playwright/test";
import { ADMIN_URL } from "./constants";
import { loginAsAdmin } from "./helpers";

// ADR-023 2026-12-25 addendum (Trigger C). The admin pages ADR-157 splits up:
// each still loads, opens its main dialog, and throws nothing. One test, one
// login: the login route allows five a minute.
const PAGES: { path: string; heading: string; open?: string[] }[] = [
  { path: "/admin/orders", heading: "Orders" },
  { path: "/admin/affiliates", heading: "Affiliates", open: ["Add Affiliate"] },
  { path: "/admin/resellers", heading: "Resellers", open: ["Create internal account"] },
  { path: "/admin/games", heading: "Games & Packages", open: ["View", "Edit Game"] },
  { path: "/admin/vouchers", heading: "Vouchers", open: ["Create Voucher"] },
  { path: "/middleware/product-manager", heading: "Product Manager" },
  { path: "/middleware/price-sync", heading: "Price Sync Center" },
];

test("the admin pages being split still load and open their dialogs", async ({ page }) => {
  const errors: string[] = [];
  page.on("pageerror", (error) => errors.push(`${page.url()}: ${error.message}`));
  page.on("response", (response) => {
    if (response.status() >= 500) errors.push(`${response.status()} ${response.url()}`);
  });

  await loginAsAdmin(page);
  for (const { path, heading, open } of PAGES) {
    await test.step(path, async () => {
      await page.goto(`${ADMIN_URL}${path}`);
      await expect(page.getByRole("heading", { name: heading, exact: true, level: 1 })).toBeVisible();
      await page.waitForLoadState("networkidle");
      for (const name of open ?? []) await page.getByRole("button", { name }).first().click();
      if (open) await expect(page.getByRole("dialog")).toBeVisible();
    });
  }
  expect(errors).toEqual([]);
});
