# ADR-160: One sandbox engine — a stored scenario, a test balance, and the real order services

> **Standing (2026-12-28):** In force; decision 8 is settled by [ADR-161](./ADR-161-partner-test-mode.md). Revises ADR-018 decisions 3, 4 and 5. Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted — 2026-12-28 (grilled with the founder; code-traced over every reader of a wallet balance and of `orders`).

## Context

The admin sandbox ([ADR-018](./ADR-018-sandbox-test-orders.md)) creates an order that has already failed and lets an admin resend it with a chosen outcome. The outcome lives in that one request, so nothing that happens later (a supplier's late answer, a hold, a refund) can be played. It cannot place a wallet or a combo order. PRD §16 item 152 refreshes it, item 241 adds an API tester, and item 151 gives partners a test API key. One engine should serve all three.

What the trace found in the code:

- The wallet balance is read by accounting, reports, rebates, dormancy, closure, the top-up figures and the portal, and each names the ledger account `reseller_wallet`.
- Five partner reads (portal, API, bot, closure, the portal's repeat-order warning) filter by reseller only. A test order on a wallet would have shown there.
- Three queries of the 15-minute delivery sweep, the supplier balance reading, the supplier switch-off and re-link checks and the seller optimizer's units counted test orders. A waiting test order would have been aged out, or have blocked real work.
- The webhook dispatcher would have told a partner about an order we placed for ourselves.

## Decision

1. **The scenario is stored with the order.** `sandbox_orders` holds one row per test order, written in `OrderFactory`'s transaction. `orders` gets no column. `SupplierAdapterFactory::forOrder()` builds `SandboxSupplierAdapter` from that row in any process. A test order with no row gets an exception, never a real supplier.
2. **Eight scenarios** (`SandboxScenario`): delivered, failed, pending then delivered, pending then failed, needs review, failed then refunded, a combo partly delivered, and a supplier cutoff. The adapter answers from the order and its scenario alone. A test order is held two minutes on a cutoff, whatever the real schedule, and is never moved to another package. Plain "failed" is not refunded by itself, so a resend can be tried; "failed then refunded" is.
3. **A test balance is its own ledger account**, `reseller_test_wallet`, one for each reseller, opened with RM1,000 of play money. Readers of `reseller_wallet` leave it out without being told. There is no "test reseller" row: it would show in the reseller list and its figures.
4. **The real services run**: pricing, `ResellerOrderPlacementService`, delivery, `OrderSettlementService`. A test wallet order is refunded to the test balance; a storefront test order is never compensated, since a voucher can be spent. `app:advance-sandbox-orders` does each minute what the webhook, the poll and the refund sweep do for a real order. Those leave test orders alone, and it is not a CRITICAL task.
5. **A search for orders says which ones it means.** `Order::real()` and `OrderDeliveryLeg::ofRealOrder()` were added to the readers above. `RealOrderReadersTest` fails on a new search that does not say, unless it is listed with a reason.
6. **Test work waits for real work.** Test orders run on the `sandbox` queue, served last by the existing default worker, with no new process. Placing one takes no lock on the real wallet.
7. **Test orders are deleted after 30 days.** Test balance entries stay, since a balance is their sum.
8. **No webhook leaves for a test order** until item 151 decides how a partner's own test orders send theirs.
9. **Not covered:** login and joki games, which need a login or a rank quote.

## Rationale

- **Rejected: an `is_test` flag on ledger entries.** Every present and future reader of the wallet would have to remember it. A separate account fails safe.
- **Rejected: a hidden-by-default global scope on `Order`.** Delivery and the queue reload orders by id through the same model, and a test order would vanish there.
- **Rejected: copying the catalog into test products** for partners. A copy drifts with each price sync. A test key will read the live catalog, and the player ID will choose the scenario.
- **Rejected: letting the real sweeps take test orders.** A sandbox fault would then turn a CRITICAL task red.

## Consequence to track

- Item 151 decides the idempotency key: `orders` has one unique key for each reseller, shared by test and real orders. The sandbox makes its own keys, so nothing collides before then.
- Item 151 also decides rate limits, the test webhook, and what a closed or unreviewed account may do.

## 2026-12-28 addendum: the screen

1. **The sandbox has its own Send again**, not the real Resend dialog in a sandbox mode. The real dialog now knows nothing of test orders. Behind it, `SandboxOrderService::replay()` takes the two paths a real order takes: `OrderResendService` for a package, a retry of the undelivered parts for a combo. The rules are checked before the new scenario is stored, so a refused replay changes nothing.
2. **A cutoff plays only on a new order.** It holds an order before its first send.
3. **The order says what comes next** (`next_step`: send, answer, refund). The screen shows it, and Continue now plays that step through the same `advance()` as the sweep.
4. **The old simulator is gone** (`SANDBOX_BINDING`, the free-text error codes). `FakeSupplierAdapter` stays as the always-delivering supplier of the `e2e` environment (ADR-023). A test order with no scenario, from the old screen, opens and can be sent again with one.
