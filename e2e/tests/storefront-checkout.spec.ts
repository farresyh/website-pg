import { test, expect } from "@playwright/test";
import { BACKEND_URL, STOREFRONT_URL, E2E_GAME_SLUG } from "./constants";
import { loginAdminApi } from "./helpers";

// Golden path — ADR-023. Covers the storefront's only revenue path:
// guest checkout -> payment -> order status. Needs no payment
// credential: since ADR-022's 2026-09-01 addendum the payment layer is
// faked at the backend's container-binding level for APP_ENV=e2e
// (AppServiceProvider::register() -> FakePaymentGateway), the same way
// Gamevion is (CHIP verifies webhooks with an RSA signature this spec
// can't forge). The webhook callback is simulated by POSTing CHIP's
// real flattened payload shape directly to /api/webhooks/chip after
// capturing the payment_ref the fake gateway's createPayment returned.
test("guest checkout -> payment -> order status", async ({ page, request }) => {
  // ~12-step flow ending in an async delivery + a cold-compiled status
  // route — legitimately over the 60s default on a cold CI runner.
  test.slow();

  // ADR-151 decision 19: no tracking hit leaves the runner. gtag still
  // queues into window.dataLayer with its script blocked, and this init
  // script copies each event name into sessionStorage so the funnel
  // survives the full-page redirects (to the fake gateway and back).
  await page.route(/googletagmanager\.com|google-analytics\.com|facebook\.(com|net)|tiktok(w)?\.(com|us)|clarity\.ms|c\.bing\.com/, (route) => route.abort());
  await page.addInitScript(() => {
    const layer: unknown[] = [];
    const push = layer.push.bind(layer);
    layer.push = (...items: unknown[]) => {
      for (const item of items) {
        const args = item as ArrayLike<unknown>;
        if (args && args[0] === "event") {
          const seen = JSON.parse(sessionStorage.getItem("e2e_events") ?? "[]") as string[];
          sessionStorage.setItem("e2e_events", JSON.stringify([...seen, String(args[1])]));
        }
      }
      return push(...items);
    };
    (window as unknown as { dataLayer: unknown[] }).dataLayer = layer;
  });

  // Meta's script is blocked here, so the click cookie it writes from ?fbclid= is set by hand, in its real shape.
  const fbc = "fb.1.1798519249134.IwTEST_probe-1798519236227";
  await page.context().addCookies([{ name: "_fbc", value: fbc, url: STOREFRONT_URL }]);

  await page.goto(`${STOREFRONT_URL}/order/${E2E_GAME_SLUG}`);

  await page.locator("#playerId").fill("900000001");
  // exact:true — the sidebar's disabled "Complete steps to continue"
  // button otherwise substring-matches "Continue" too.
  await page.getByRole("button", { name: "Continue", exact: true }).click();

  await page.getByRole("button", { name: "E2E Test Package" }).click();
  // The FPX channel (E2ESeeder activates channel_code 'fpx') shows a grid of
  // banks (ADR-130); picking one sends the customer straight to that bank.
  await page.getByRole("button", { name: "Maybank2u" }).click();

  await page.getByRole("button", { name: /Review & Pay/ }).click();

  // Typed char-by-char, not .fill(): every keystroke re-renders OrderForm
  // (contact state lives there), and a regression where ReviewModal's
  // focus-trap effect re-runs on each render would yank focus out of the
  // field after the first character. The assertion catches that.
  await page.locator("#reviewEmail").pressSequentially("e2e-checkout@example.com");
  await expect(page.locator("#reviewEmail")).toHaveValue("e2e-checkout@example.com");
  await page.locator("#reviewName").fill("E2E Checkout Tester");
  await page.locator("#reviewPhone").fill("0123456789");
  await page.getByRole("checkbox", { name: /I agree to the Terms/i }).check();

  // Routed through page.route(), not page.waitForResponse() — the app
  // calls window.location.assign(redirectUrl) as soon as its own
  // submitCheckout() promise resolves (OrderForm.tsx's
  // handleConfirmPayment), and that navigation reliably beats
  // Playwright's CDP round-trip to fetch the response body after the
  // fact ("Response body is not available for a response that was
  // navigated away from"). Intercepting the request ourselves via
  // route.fetch() reads the body independently of what the page does
  // with it next, then route.fulfill() hands the exact same response
  // back so the app's own flow is untouched.
  let checkoutJson: { order_number: string; final_amount_money: { minor: number; currency: string; display: string } } | undefined;
  let sentFbc: string | undefined;
  await page.route("**/api/checkout", async (route) => {
    sentFbc = route.request().postDataJSON()?.tracking?.fbc;
    const response = await route.fetch();
    checkoutJson = await response.json();
    await route.fulfill({ response });
  });
  await page.getByRole("button", { name: /Confirm & Pay/ }).click();
  await expect.poll(() => checkoutJson, { timeout: 15_000 }).toBeTruthy();
  if (!checkoutJson) throw new Error("unreachable — asserted truthy above");
  // ADR-151 decision 12: an ad click reaches the server's purchase only through this field.
  expect(sentFbc).toBe(fbc);

  const orderNumber = checkoutJson.order_number;
  expect(orderNumber).toBeTruthy();

  // Look up the payment_ref the gateway assigned — never exposed to
  // the storefront's own narrow response shape (ORD-9) — via the
  // already-authenticated admin API, the same way an operator would.
  const adminHeaders = await loginAdminApi(request);

  const search = await request.get(`${BACKEND_URL}/api/orders?search=${encodeURIComponent(orderNumber)}`, {
    headers: adminHeaders,
  });
  const { data } = await search.json();
  const orderId: number = data[0].id;

  const detail = await request.get(`${BACKEND_URL}/api/orders/${orderId}`, {
    headers: adminHeaders,
  });
  const order = await detail.json();
  expect(order.payment_ref).toBeTruthy();

  // Simulate CHIP's webhook callback (ADR-023 decision #6) — CHIP's
  // real flattened Purchase shape per ChipGateway::parseWebhookEvent();
  // FakePaymentGateway accepts it unsigned in the e2e env.
  const webhook = await request.post(`${BACKEND_URL}/api/webhooks/chip`, {
    headers: { "Content-Type": "application/json" },
    data: {
      event_type: "purchase.paid",
      reference: orderNumber,
      id: order.payment_ref,
      status: "paid",
      purchase: { total: order.final_amount },
    },
  });
  expect(webhook.ok()).toBeTruthy();

  // Delivery is async (queued FulfillOrderJob -> FakeSupplierGateway).
  // Wait for the terminal state on the admin API — fast JSON, no
  // Next.js route compile inside the loop — THEN assert the
  // customer-facing status page reflects it. ADR-023 wants a flake
  // fixed, not re-run: the bare status-page poll flaked repeatedly
  // (PRs #68, #69) because a cold-compile of the status route raced
  // the poll cadence, and a genuinely stuck job surfaced only as a
  // vague page timeout. Decoupling the two makes "job never ran" fail
  // here as "delivery_status never reached delivered".
  await expect
    .poll(
      async () => {
        const res = await request.get(`${BACKEND_URL}/api/orders/${orderId}`, {
          headers: adminHeaders,
        });
        return (await res.json()).delivery_status;
      },
      { timeout: 60_000, intervals: [1_000, 2_000, 3_000] },
    )
    .toBe("delivered");

  await page.goto(`${STOREFRONT_URL}/order/status/${encodeURIComponent(orderNumber)}`);
  // 15s flaked on a cold Next.js compile of this route on a loaded CI
  // runner (prd.md §16 item 5) — test.slow() already triples the
  // per-test budget to 180s, so this has ample room to widen.
  await expect(page.getByText("Delivered")).toBeVisible({ timeout: 30_000 });

  // ADR-151 decisions 5 and 7: the funnel in the real flow's order, each
  // step once, and purchase sent by this (the checkout) browser. No
  // player_check: the E2E game has no validator, so Step 1 is a plain
  // Continue and nothing is checked.
  await expect
    .poll(async () => JSON.parse((await page.evaluate(() => sessionStorage.getItem("e2e_events"))) ?? "[]"), { timeout: 15_000 })
    .toEqual(["view_item", "add_to_cart", "begin_checkout", "add_payment_info", "purchase"]);

  // ADR-151 decision 15: Clarity loads on an owned brand, and the Player ID
  // shown on the status page is masked from its recordings.
  expect(await page.evaluate(() => typeof (window as unknown as { clarity?: unknown }).clarity)).toBe("function");
  await expect(page.getByText("900000001").first()).toHaveAttribute("data-clarity-mask", "true");
});
