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

  // Here to share this test's login. The supplier catalog is stubbed: the e2e seed has none.
  await test.step("Product Manager: change game and save from inside a group", async () => {
    let refuse = true;
    await page.route(/\/api\/middleware\/supplier-products/, (route) => {
      const url = route.request().url();
      if (route.request().method() === "POST") {
        return refuse ? route.fulfill({ status: 422, json: { message: "Rule refused." } }) : route.fulfill({ json: { game: { id: 1, name: "Test Game" } } });
      }
      if (!url.includes("/categories")) return route.fulfill({ json: { data: [], current_page: 1, last_page: 1, total: 0 } });
      return route.fulfill({
        json: [{ supplier: { id: 1, slug: "gamevion", name: "Gamevion" }, group_label: "Test Group", total: 0, promoted_count: 0, game_id: 1, game: { id: 1, name: "Test Game", validation_rules: null } }],
      });
    });
    await page.goto(`${ADMIN_URL}/middleware/product-manager`);
    await page.getByRole("button", { name: "View", exact: true }).click();

    await page.getByRole("button", { name: "Change Game" }).click();
    await expect(page.getByRole("dialog")).toBeVisible();
    await page.getByRole("dialog").getByRole("button", { name: "Cancel" }).click();
    await expect(page.getByRole("dialog")).toBeHidden();

    await page.getByRole("button", { name: "Checkout Input" }).click();
    await page.getByRole("button", { name: "Update", exact: true }).click();
    await expect(page.getByText("Rule refused.")).toBeVisible();
    refuse = false;
    await page.getByRole("button", { name: "Update", exact: true }).click();
    await expect(page.getByText("Checkout input updated")).toHaveCount(1);
    await page.waitForLoadState("networkidle");
    await expect(page.getByText("Checkout input updated")).toHaveCount(1);
  });
  expect(errors).toEqual([]);
});
