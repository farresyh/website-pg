# ADR-147: Supplier cutoff and Price Sync revamp — one "sellable now" seam, cutoff as a preference, automatic sibling failover, resell at once

> **Standing (2026-12-18):** In force (Accepted after a grill and a three-layer money stress test, both 2026-11-22). Revises [ADR-067](./ADR-067-digiflazz-adapter-completion.md) decision 7 (cutoff no longer discarded), retires [ADR-100](./ADR-100-pending-reactivation-auto-approve.md)'s triggers (cutoff window and streak), extends [ADR-105](./ADR-105-order-resend-profit-recompute-correctness.md) (its money core shared with an automatic failover) and [ADR-138](./ADR-138-package-sale-lifecycle.md) (a status breaker beside the price breaker). [ADR-146](./ADR-146-digiflazz-seller-optimizer.md) reads cutoff through this ADR's seam. The **2026-11-22 addendum** settles how decisions 9–14 work (failover and hold requeue to NotStarted with a fresh reference; hold only when the window ends within the cap). The **2026-12-18 addendum** marks a product we switched off in our own Digiflazz panel `off_in_panel` and lists it apart from the supplier's, still reselling at the next sync once switched on.

**Status:** Accepted, 2026-11-22. PRD §16 item 202. Raised by the founder in Malay after the first dormancy run (2026-11-21): every Digiflazz seller has a daily cutoff, and the original integration set it aside. Audited by three read-only forks (pipeline, sale gates, downstream readers), grilled in four rounds (Q1–Q17, Q13b–d), then stress-tested by three more forks (checkout and pricing; fulfillment, ledger and compensation; sync and downstream). The stress test changed decisions 2, 6, 7, 9, 11, 12 and 14, and Q2 was reopened and reversed. The founder agreed every decision below.

## Context

**What a cutoff is.** Digiflazz's `/v1/price-list` returns `start_cut_off` / `end_cut_off` per product (`hh:mm`, WIB; the docs give no timezone, the founder's dashboard and ADR-100's evidence show WIB). Prod stores them unpadded (`"0:15"`, `"5:0"`, `"23:0"`). The founder's rule, from running the business: **start equal to end (`0:0-0:0`, `23:0-23:0`, ...) means the seller has no cutoff and sells 24 hours.** Any other pair is a real window. Digiflazz documents two refusal codes: `58 "Sedang Cut Off"` (Gagal, transaction formed) and `66 "Cut Off (Perbaikan Sistem Seller)"` (Gagal, not formed).

**What the system does with it today (prod, 2026-11-21/22).**
- ADR-067 decision 7 discarded the fields. ADR-100 brought them back for one job only: auto-approving a Pending Reactivation "inside the window".
- Of 1,592 Digiflazz products, about 1,366 have no cutoff and about 226 a real window (mostly 23:00–00:30 WIB; a few `23:0-5:0`, `0:0-6:0`, `12:0-5:0`). 189 of 1,214 active packages have one.
- **The price list rarely marks a product inactive during its cutoff**: only 15 of 140 deactivations of cutoff packages in 7 days fell inside the window. So the sale gates, which read only `is_active`, keep selling through it.
- **The stored window does not reliably predict refusals.** In 60 days, 5 paid orders were placed inside their package's stored window and all 5 delivered on the first attempt (e.g. #768 `PUBGG_1800_PG1`, `23:0-5:0`, at 23:56 WIB on 19 Nov). Conversely rc 66 hit 8 orders (13 attempts, 31 Oct–21 Nov), mostly outside the stored window, including `23:0-23:0` products. Only the current seller's window is stored, with no history. **Every one of those 8 orders was rescued by the founder's manual resend**, often to the sibling package.
- `rc 58` has never appeared in our orders.

**What the audit found (all verified against code and prod).**
1. `PendingReactivationAutoApprover::withinCutoffWindow()` compares unpadded strings, so `23:45–0:15` reads as 23:45–09:59 WIB. 42 of the 55 `cutoff_window` approvals in 7 days fell 05:00–08:59 WIB.
2. The trigger is inverted: it puts a package back on sale while inside its cutoff.
3. A product missing from a successful price list keeps its `consecutive_active_syncs`, so it passes the stability gate on its first reappearance.
4. `PendingReactivationFinder::find()` without a supplier matches `external_ref` across suppliers (used by both middleware controllers).
5. Stage 1 (`ProductSyncService`) upserts row by row with no transaction: about 3,170 queries and 1,585 row rewrites every 30 minutes, and a failure partway leaves a half-new snapshot.
6. No breaker on status: a Digiflazz-wide flip switches everything off in one run (82 packages on 2026-09-12).
7. "Is this product sellable" is decided in six places with three different staleness rules; "cheapest package" in three (two by cost, one by brand selling price).
8. The streak counts sync runs, not time, so it moved when the interval went 60→30 (2026-09-24). Its settings live in `.env`, against the founder's panel rule.
9. The 3-hour gate buys no safety: 3,643 auto-reactivations in 30 days; 8% went off again within 3 hours anyway; the 18 orders placed within 3 hours of a reactivation had 0 failures (5.9% otherwise). Every off spell cost at least 3 hours of sales.
10. `deactivation_logs` (8,664 rows) and `package_reactivation_logs` (7,715) are never pruned; deactivation rows carry no reason. Several docblocks are stale; `Asia/Jakarta` is hardcoded.

## Decision

### A. Cutoff data

1. **Parsed once, at the mirror.** `DigiflazzAdapter::normalizeProduct()` turns `start_cut_off` / `end_cut_off` into minutes of the day in WIB and carries them on `SupplierCatalogItem`. `supplier_products` stores `cutoff_start_min` / `cutoff_end_min` (nullable smallints). Start equal to end, a missing or an unparseable value is stored as **null: no cutoff, sell**. The raw strings stay for display. The window is `[start, end)`, wrapping midnight when start > end.
2. **One WIB helper** beside `MalaysiaTime`; no literal `Asia/Jakarta` anywhere else. A cutoff becomes an absolute instant through it, never a string comparison.

### B. One "sellable now" seam, cutoff as a preference

3. **`App\Services\Catalog\PackageAvailability`** (next to `PackageActivation`) answers, for one package or a collection at a given instant: is it on sale (`is_active`), is it inside its supplier product's cutoff (plus the buffer, decision 5), and when that ends. It preloads `supplier_products` in one query per call. A combo is in cutoff when any component is.
4. **Cutoff is a preference, not a ban (Q2, reopened after the stress test).** Every cheapest-pick ranks a sibling outside its cutoff ahead of one inside; among equals it keeps today's order. When every sibling is inside its cutoff, the package **still sells**; a real refusal is handled by decisions 9–12. Cutoff never touches `is_active`, writes no `deactivation_logs`, cascades no combo and resets no state.
5. **Buffer: a cutoff starts 5 minutes early for ranking** (per-supplier setting, decision 18; 0 allowed), covering checkout-to-payment and the 60 s backend caches.
6. **The picks.** `Package::cheapestActiveFor()` and `Package::dedupeActivePerGame()` (both by `cost_price`) become one function. `CatalogController::cheapestInGroup()` keeps its brand-selling-price order (prod: 0 of 511 groups pick differently today, but `markup_percent` takes two values, so the orders could split). The availability rank is applied before each. An invariant test pins that cost order and selling order pick the same package per group.
7. **Where it is used:** storefront checkout (`CheckoutController::sellableHere`), catalog listing and `price_from`, `ResellerCatalogService` (REST API and WhatsApp bot), the sandbox order and the admin resend picker (as a badge, not a block), and ADR-146's seller exclusion. The bot passes the price it listed as `maxPriceSen` (an existing field), so a pick that moves inside the 60 s listing cache can't debit more than quoted.
8. **Display time.** The backend sends instants in UTC (`available_at`); each frontend formats them in one display timezone, MYT today, beside where currency is formatted, so a future multi-country storefront changes one place (founder). The bot's text uses the same display zone.

### C. Automatic sibling failover

9. **When.** On a **confirmed** first-submit Gagal (`outcomeConfirmedFailed = true`) whose rc means "seller or product unavailable": `53, 55, 58, 62, 66, 68, 71`. Not on customer-input codes (`51, 54, 57, 59`), never on an unconfirmed result (a re-submit's formed code goes to NeedsReview, per ADR-102; a new reference there would break M-1). A first-submit Gagal already takes a new reference today (ADR-102 decision 9), so the failover adds no new reference rule.
10. **Where.** Inside `OrderFulfillmentService`, under the order lock, **before the Failed status is written**, at both places a confirmed Gagal lands: `fulfill()`'s failure branch and `finalizePendingDelivery()` (webhook or poll). One shared "on confirmed failure" method serves both. The order stays Processing; it becomes Failed only when no sibling qualifies. This keeps the reseller webhook, the group message, the storefront status and the every-minute wallet auto-refund (`RefundFailedWalletOrdersCommand`) from firing on an order that is about to deliver. The second supplier call runs as a fresh job on the same lane, never inside the held lock.
11. **Which sibling.** Same game and same `denomination` (or `catalog_code`); not a combo, joki or manual-supplier package; on sale and ranked by decision 4 through `PackageAvailability`. Once per order: counted by `order_resend_attempts` rows of a new `attempt_type = 'failover'` under the lock, so a reconcile re-dispatch can't loop it.
12. **Money (Q9, Q13b–d).** The money core of `OrderResendService::preflight()` and its swap write move into one shared method used by both the admin resend and the failover, so there is one formula (`Order::residualProfit`, `affiliate_profit` untouched, `cost_price` follows the package sent; ADR-105). The gate cost is the higher of the package's `cost_price` and its supplier product's latest synced price, because a held rise (ADR-138) or the landed-cost drift (ADR-139: real profit ≈ 94.56% of formula) can leave catalog cost below what Digiflazz charges.
    - **Storefront (owned and affiliate brands):** the affiliate's share is never touched; the extra cost comes out of the platform's profit; the platform's profit must stay **≥ 0** (per-channel floor, default 0 sen).
    - **Reseller:** the platform's profit must stay **≥ 0.5% of the selling price** (per-channel floor, default 0.5%), as headroom so real cost can't push it below zero. Below the floor, the order fails and the wallet is refunded as today; the reseller re-orders at the sibling's own price.
    - The override-reason escape of `ResendImpact::assertAllowed()` is unreachable from the failover.
    - The ADR-118 KOL share sits outside `residualProfit`. A zero-profit failover on an attributed order still accrues it, capped by the campaign's monthly profit (V28). Accepted as a few sen of exposure.
13. **Combos are out of failover.** `OrderResendService` already refuses a combo swap (ADR-094 decision 10). A combo leg refused for a cutoff follows ADR-107 as today. Decision 4 keeps a combo ranked behind when a component is in cutoff.

### D. Holding a paid order through a scheduled cutoff

14. **Only on an actual `rc 58` with no qualifying sibling.** The order is held, not failed: `orders.fulfil_not_before` is set to the window's end and one delayed dispatch carries the release. The gate lives in `fulfill()` phase 1 under the order lock, so every entry point (job, `ReconcilePendingDeliveriesCommand::retryStuckNotStarted`, admin retry) defers the same way; the reconcile sweep honours `fulfil_not_before`. The hold is capped by a per-supplier setting (default **2 hours**; real windows reach 5–6 hours); past the cap the order takes the normal failure path (voucher, or wallet refund). A held order still undispatched past `fulfil_not_before` plus a margin alerts. The storefront status page, the reseller API and the bot show "held until HH:MM" (display zone, decision 8). A reseller's debit stays debited while held; the dormancy anchor is unaffected.

### E. Price Sync pipeline

15. **Resell at once (Q5→Q8).** A package off for `supplier_sync` goes back on sale at the first successful sync that sees its product active, provided that evidence is newer than the deactivation (the existing `last_synced_at > deactivated_at` rule). One column, `supplier_products.status_since`, written by Stage 1 only when `status_raw` changes, replaces `consecutive_active_syncs`. A per-supplier "minimum minutes active before resale" setting (default **0**) reads `now − status_since`. `PendingReactivationAutoApprover`'s `cutoff_window` and `stability_confirmed` triggers are removed; its job becomes this one rule. `package_reactivation_logs` stays (combo cascade writes `combo_components_all_active`).
16. **Stage 1 is atomic and bulk.** One transaction per supplier, a bulk `upsert` (about a second for 1,600 rows; checkout and catalog read `supplier_products` without locks). `status_since` is computed in PHP from a pre-fetched map. **A promoted product missing from a successful price list is marked inactive** with `status_since = now`. A supplier skipped or failed (item 173: a 503) touches nothing. `PendingReactivationFinder` always takes a supplier.
17. **Status breaker (Q6, Q14), beside ADR-138's price breaker.** When a run would switch more than a per-supplier share of that supplier's sellable non-combo packages on or off (default 10%, about 120 for Digiflazz; prod: 33 runs in 30 days exceeded 30), only the packages whose new status was already seen by the previous successful sync (`status_since` before this run's `syncedAt`) change; the rest wait one run. A confirmed change goes into the daily digest, not a per-run email.
18. **Settings live per supplier in `/middleware`** (Q16) as validated numeric fields: a `number` type in `SupplierConfigSchema` that accepts 0 and treats blank as default. One `SupplierSyncPolicy` (grown from `PriceSwingPolicy`, which gains the same validation) reads them once per request: cutoff buffer, minimum minutes before resale, status breaker share, hold cap, and the two failover floors. The `.env` keys `PENDING_REACTIVATION_AUTO_APPROVE`, `REACTIVATION_STABILITY_SYNCS` and the retired flap keys are removed.
19. **Logs.** Every `deactivation_logs` row records its reason code (`supplier_sync`, `combo_component_deactivated`, `admin`, ...). `deactivation_logs` and `package_reactivation_logs` are pruned after 180 days by a daily scheduled task (ADR-122). `price_sync_runs` is kept (tiny, and three tables point at it with `nullOnDelete`). `price_change_logs` (51,523 rows in 30 days) is cost history and is never pruned; its growth is ADR-144's to watch.
20. **Pending Reactivation becomes "Off at supplier"** (Q15): each package off for a supplier reason with its reason, since when, its cutoff and seller. Dismiss stays (an admin's "never auto-sell this"); Approve goes. Product Manager shows each product's cutoff.
21. **Hygiene in the same work:** stale docblocks (`SyncSupplierPricesJob`, `config/packages.php`, the approver), the retired flap commentary, the finder's unscoped call.

### F. ADR-146

22. **The seller optimizer reads and writes cutoff through this ADR.** Its "inside its cut-off window" exclusion calls `PackageAvailability`. When it switches a seller, it writes the chosen seller's cutoff and price into the same `supplier_products` row through decision 1's normaliser, so the gate never runs on the previous seller's window for the 30 minutes until the next sync. Its cost at switch goes through `PackageCostService::apply` and the combo recompute.

### G. Build order

23. **Four PRs, all before ADR-146:** (1) cutoff data, the WIB helper, `PackageAvailability` and the picks (decisions 1–8), removing the buggy trigger; (2) the pipeline (15–21); (3) failover and hold (9–14), with subprocess concurrency proofs; (4) display: storefront, reseller API error and status fields plus the docs-site spec re-export, bot text, the admin screens.

## Rationale

- A cutoff is a schedule, not a broken product. Modelling it as a deactivation polluted the logs, cascaded combos and cost three hours of sales per spell. As a ranking input it costs nothing when the data is wrong and helps when it is right.
- The stored window is a weak predictor (5 of 5 in-window orders delivered; rc 66 mostly outside it), so a ban would hide bestsellers for hours on bad data (`PUBGG_325_PG1`, 75 orders a month, `0:0-5:0`). The reactive path is what actually rescued the 8 rc 66 orders; automating it removes the founder's manual work and holds up when the data is stale.
- Failover has to decide before the order is Failed, because Failed is not a private state here: it is a webhook, a group message, a status page and a refund within a minute.
- The no-loss floors use the founder's rule per channel. The gate reads the higher of catalog and live cost, so a held rise can't make a losing failover look profitable.
- One seam, one formula, one parser, one WIB helper: each concern has a single home that ADR-146 reuses, instead of a seventh "is it sellable" check.

## Money code trace (stress test, 2026-11-22)

Three forks, read-only, against code and prod:
- **Checkout and pricing.** Price shown equals price charged on the storefront: checkout prices the posted `package_id` server-side in both `store` and `previewTotal`. The revenue basis (`selling_price` net of promo; voucher as store credit) and the affiliate share in `ResendImpact` hold. Found and fixed above: the failover's place (10), the predictive ban (4), the hold's length (14), the bot's quote drift (7), the pick unification precondition (6), the KOL share (12), the window edges (1).
- **Fulfillment, ledger and compensation.** No double value: `fulfill()` re-checks compensation under the lock, and `settle()` needs Failed or PartiallyDelivered. Affiliate earnings credit the stored `affiliate_profit`. Supplier drawdown is recorded from the delivered response. Found and fixed above: resend's Failed precondition against the one-minute wallet refund and the reseller webhook (10), the async `finalizePendingDelivery` path (10), the sibling scope (11), the understated gate cost (12), the reconcile sweep against a hold (14), combos (13), the durable cap (11).
- **Sync and downstream.** Held prices stay safe under resell-at-once (a held drop is superseded while inactive; a rise applies), and `PackageActivation::activate()` re-checks the unfunded and supplier-off blockers. Found and fixed above: the breaker's threshold and its undefined "same" (17), pruning runs would erase cost history (19), `api_config` can't hold a 0 (18), stale cutoff around a seller switch (22).
- **Concurrency proofs required in PR 3** (`tests/Concurrency` subprocess pattern): failover against the wallet auto-refund sweep; failover against an admin voucher or settle; a deferred release against the reconcile re-dispatch; failover against a late webhook for the first reference.
- **Checked, out of scope:** 8 packages off with a null reason are joki-pool packages created off on 2026-11-03; joki suppliers never sync.

## Consequence to track

- **Live check of a cutoff.** A sample of `/v1/price-list` and of a real order inside a window (which rc, and whether Digiflazz routes to another seller) would confirm decision 4's premise; decision 4 is safe either way.
- **Flap churn under decision 15.** 75 Digiflazz packages went off 10+ times in 30 days even with the gate. With `status_since`, review after 2 weeks of data; the founder can raise the minimum wait from the panel without a deploy.
- **Failover reach for resellers.** PG1/PG2 cost gaps: median 1.05%, p75 3.2%, p90 8.7%. At Tier Supreme (1%) and a 0.5% floor, most reseller failovers won't qualify; that is the founder's choice (no platform loss).
- **Cutoff history.** Only the current seller's window is stored. If a later question needs "what window applied to this order", capture it at fulfillment.
- **`price_change_logs` growth** belongs to ADR-144's capacity triggers.

### 2026-11-22 addendum — how PR 3 builds failover and hold (decisions 9–14)

**Status:** Accepted, 2026-11-22. The founder answered the two points decision 14 left open; the rest are build choices that keep decisions 9–14 as written.

1. **A requeued order goes back to NotStarted with no reference.** Failover and hold both write `NotStarted` (a new `OrderStatusService::requeueAfterConfirmedFailure()`, from Processing or Pending only) and clear `reference_number`, so the next attempt is a fresh first submit under a new reference, as ADR-102 decision 9 already allows after a confirmed Gagal. The order never passes through Failed. A late webhook for the refused reference finds no order, the same as after today's admin resend from Failed.
2. **One seam, `OrderFailoverService::requeue()`**, called under the order lock from `fulfill()`'s confirmed-Gagal branch and `finalizePendingDelivery()`'s. It returns when the next attempt may run, or null to write Failed as before. The caller dispatches `FulfillOrderJob` after commit (delayed for a hold).
3. **Shared money core.** `ResendImpact::of()` (the formula) and `ResendImpact::apply()` (the swap write) are used by both `OrderResendService` and the failover. The gate cost (max of catalog and synced supplier price) only decides whether a sibling qualifies; the written `cost_price` is the package's catalog cost, as for an admin resend.
4. **Sibling scope.** Same game and denomination (else catalog code), active, not a combo, on an **active** API supplier (manual suppliers, the joki pool and a switched-off supplier are excluded). Ranked by `PackageAvailability` (outside cutoff first), then gate cost.
5. **Never swaps an admin's own choice.** An admin package resend (`fulfill(recordAttempt: false)`, or a Pending attempt whose row is `resend`) fails as before. An admin's plain retry of the same package may fail over. A NeedsReview order is never requeued.
6. **Attempt history.** The refused attempt is recorded first (`initial`/`retry`, failed). The failover or hold writes its own row (`attempt_type = failover` or `hold`, outcome pending, the package it sends), and the next attempt closes that row with its outcome instead of adding another. "Once" is a `failover` row existing; a hold happens once because `fulfil_not_before` is never cleared.
7. **Hold (founder, 2026-11-22).** Only on rc 58 with no qualifying sibling, only when the package's stored window is known **and** ends within the supplier's hold cap (default 120 minutes; 0 never holds). A window ending past the cap, or no stored window, fails at once: holding and then failing anyway only delays the voucher or wallet refund.
8. **Entry points.** `fulfill()` phase 1 returns without change while `fulfil_not_before` is in the future. `ReconcilePendingDeliveriesCommand` skips such an order, and alerts once (then re-dispatches as for any stuck order) when a held order is still unsent 15 minutes after its cutoff ended.
9. **Settings** (Digiflazz only, since its rc codes drive both): `hold_cap_minutes`, `failover_storefront_floor_sen`, `failover_reseller_floor_pct`, read through `SupplierSyncPolicy::failoverFloorSen()`.
10. **Display is PR 4.** Until it ships, the storefront badge reads "Waiting for Payment" for a paid NotStarted order, beside "Paid", for the seconds of a failover or up to two hours of a hold. PR 4 should be released with PR 3.

### 2026-11-22 addendum — what PR 4 shows, and where (decisions 8, 14, 20)

**Status:** Accepted, 2026-11-22. Build choices inside decisions 8, 14 and 20; none changes a decision.

1. **Two wire fields, UTC.** `held_until` (an order still waiting for its cutoff to end, else null; `Order::heldUntil()`) on the storefront's track-order payload and live push, the portal's order lists, and the Reseller API `Order`. `available_at` (when a listed package's cutoff ends, else null) on the Reseller API catalogue and the bot's `.list`. The storefront shows no per-package cutoff: the package still sells (decision 4), and a note would only put buyers off a product that usually delivers.
2. **One display timezone per surface**, Malaysia time: `storefront/src/lib/display-time.ts`, `formatDisplayTime()` in the portal's `lib/format.ts`, and `ResellerBotReplyFormatter::formatDisplayTime()` beside `formatSen()`.
3. **A paid NotStarted order reads "Processing"** on the storefront (never "Waiting for Payment"); held, it reads "Held until HH:MM". The portal badge reads "Held until HH:MM"; the bot's status reads "Ditahan hingga HH:MM (cut off pembekal)".
4. **The storefront's package listing and `price_from_sen` use the 60-second cache** (`scheduledCatalogCache`), since the cutoff-ranked pick moves with the clock and no save purges it. Storefront 60 s plus backend 60 s stays inside the 5-minute buffer.
5. **"Off at supplier"** lists packages off for `supplier_sync`, `supplier_issue` or `unfunded`, with the reason, how long, the supplier's status for the product and its cutoff. Dismiss (single and bulk) sets the reason to `admin`; Approve and its routes are removed. The stat card counts the same query. `PendingReactivationFinder` stays as the auto-approver's own query.
6. **Product Manager** shows a product's cutoff under its ID, as the supplier gives it (WIB).

### 2026-12-18 addendum — "Off at supplier" tells our own panel switch from the supplier's

**Status:** Accepted, 2026-12-18. Raised by the founder in Malay ("makin hari makin banyak item dekat Off at Supplier"), stress-tested against prod and the code the same day.

**What we found.** Of the 137 Digiflazz packages listed under "Off at supplier" on 2026-12-18, 110 were off because *we* had switched the product off in our own Digiflazz buyer panel (`buyer_product_status` false; most on 2026-11-20 to 24, e.g. 87 Mobile Legends Indonesia codes), and 27 because their seller was off. ADR-067 decision 3 maps both to `inactive`, so the list read as 137 supplier problems.

**Decision.**
1. **`DigiflazzAdapter` writes `status_raw = off_in_panel`** when `buyer_product_status` is false, whatever the seller says; `inactive` stays for a seller that is off. Every reader of `status_raw` asks only whether it is `active` (price sync, `PackageActivation`, `PendingReactivationFinder`, the Product Manager, the game's supplier flag), so a third value changes none of them.
2. **The package keeps `supplier_sync`.** Switching the product on in the panel resells it at the next sync, the same path as decision 15. No new package reason, so no new way back and no reason that has to follow the panel's state.
3. **"Off at supplier" flags `off_in_panel`** and labels it "Switched off in your supplier panel". The admin lists those rows apart, folded; the stat card counts only the supplier's.
4. **Not "Dismissed".** A dismissed package (`admin`) never comes back by itself, so a product switched on again in the panel would stay off.

**Rejected.** A new package reason: it needs its own way back and its own move between reasons whenever the panel and the seller change, which is the patching the founder asked to avoid.

**Consequence to track.** The first sync after the release moves 110 rows from `inactive` to `off_in_panel`, which restarts their "At supplier" time once (display only; package dates are unchanged).
