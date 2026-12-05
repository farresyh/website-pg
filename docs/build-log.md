# PekanGame — Build Log

> The running chronological record of what shipped, when, and why — every
> session, the bugs hit along the way, and the live-verification notes.
> Moved out of `prd.md` §14 on 2026-09-11 once it outgrew the spec doc.
>
> **This file is append-only history.** Current per-feature status lives in
> `prd.md` §15; the live backlog is `prd.md` §16; decision rationale is the
> ADR log (`adr.md` index → `adr/`). **Everything before 2026-11-05** lives verbatim in
> [`build-log-archive.md`](./build-log-archive.md): the foundation build, the
> old §14 table and PrimeReact tracker, and the production-era entries
> 2026-09-01 → 11-04 (moved in eleven passes, the last on 2026-11-20) to keep
> this file quick to read at session start.

---

## 2026-11-05 — Fix: Refresh on /admin/balance crashed the page

**Symptom (founder, prod).** Clicking Refresh on a supplier row at `/admin/balance` showed "This page couldn't load". A hard reload then showed the page, with the refreshed balance.

**Cause.** `POST /api/middleware/suppliers/{id}/refresh-balance` answered with the bare model (`$supplier->fresh()`). That answer has no `display_balance` and no `is_api_backed`. The page swaps the answer into its table, so `formatSupplierBalance(undefined)` threw on `toLocaleString`. The `/middleware/suppliers` page never showed the bug because it refetches the list after a refresh. Three more endpoints answered in the same bare shape: `status` (two branches), `store` and `update`.

**Fix.** `SupplierController::present()` is now the one shape for a supplier row. `index()` uses it, and so do all five single-supplier answers (`update` still adds `connection_probe`). The regression test `test_single_supplier_responses_match_the_index_row_shape` asserts that the refresh, status and update answers have exactly `index()`'s keys and never include `api_config`. Full backend suite green (3,632 tests).

## 2026-11-05 — Item 28: supplier buffer forecast and low-balance email (ADR-115 2026-11-05 addendum)

**Why now.** The 2026-10-14 trigger fell on 2026-11-05, two weeks after real payments. Real Digiflazz spend from 22 Oct to 4 Nov was IDR 9.57 million (about RM 2,289), and it came in bursts: 31 Oct and 1 Nov were IDR 7.58 million.

**Founder decisions (in Malay).**
- The buffer learns from sales.
- From Thursday it must last until Monday, because transfers do not land at the weekend.
- A check runs after every webhook.
- The email fires below the higher of the floor and the forecast.
- No recovery email.
- Malaysia calendar days.
- A margin setting, default 0%.

**The stress test changed the design before code:**
- **p90 → the 60-day maximum.** On the real data, p90 was IDR 0.77 million (RM 184), against a real two-day burst of IDR 7.58 million: 36 of the 59 two-day windows were empty.
- **Compute on read** instead of stored columns.
- **Lower of polled and ledger.** The polled balance moves only on a webhook, a poll or Refresh.
- **One seam per trigger.** `recordOrderDrawdown()` is shared by all five delivery paths. `Supplier::recordPolledBalance()` replaces five direct writers.
- **An atomic once-a-day claim**, the price-sync staleness pattern.
- **One assessment** replaces the Dashboard's and the daily command's separate threshold rules.

**Built.**
- `SupplierBufferService::assess()` and `SupplierBuffer`.
- `SupplierBufferAlert` (email through `BackupFailureAlerter`, area "Supplier balance"; one log line with each email).
- `CheckSupplierBufferJob`: unique per supplier, `default` lane.
- `GET /api/dashboard/supplier-buffers` (admin and super admin, like `/dashboard/health`).
- Supplier settings `topup_lead_days` and `buffer_margin_pct`; Low-balance Threshold is relabelled Low-balance Floor.
- `/admin/balance` restyled with the report kit (Campaigns layout): buffer cards, then the two tables as ReportTables. A Refresh now reloads the whole page's data, because the buffer moves with the balance.
- Migration `2026_11_07_120000_add_supplier_buffer_alert`: `suppliers.low_balance_alerted_at`, plus index `(supplier_id, type, created_at)` on `supplier_ledger_entries`.

**Tests.** 18 new tests in `SupplierBufferTest`:
- busiest window, with quiet days counted as zero;
- all six weekdays;
- lead time;
- the Malaysia-midnight boundary (Wednesday 23:59 against Thursday 00:00 MYT, and drawdowns either side of midnight);
- floor, margin and the lower-of balance;
- the email once a day, a reminder the next day, recovery that clears it, and a claim already taken;
- every trigger;
- the daily sweep;
- the Dashboard chip and the endpoint.

The guard tests (route list, `visible_config`) and the old daily-warning test were updated. Full suite: 3,649 tests green. Admin: tsc, lint, 22 unit tests and the build all pass.

**Browser check.** The founder's running dev servers served the branch (`localhost:3000`, API `:8000`).
- The real endpoint answered 200, with a 5-day window through Monday 9 Nov on Thursday 5 Nov.
- Both buffer states were rendered from prod-shaped fixtures intercepted in Playwright, so the dev DB was not written. They were checked in light, dark and 390 px, with no horizontal page overflow and no JS errors.
- Refresh no longer breaks the page.

**Gotcha.** `QueueFake` honours `ShouldBeUnique`: a second dispatch for the same supplier inside `uniqueFor` is dropped. That is intended, so the trigger test uses a second supplier for the drawdown path.

## 2026-11-05 — Released #699: supplier buffer forecast live

**What.**
- `staging` → `main` PR #699, merged on the founder's go-ahead as `d478522e`.
- It ships #695–#698: item 28, the supplier buffer forecast and low-balance email (ADR-115 2026-11-05 addendum); the `/admin/balance` Refresh fix (#697); two docs PRs.
- CI on the PR and on `main` was green on every job, including `backend-concurrency`, `playwright` and `deploy`.
- The box runs release `82151010` at `d478522`.

**Checked read-only after release.**
- Migration `2026_11_07_120000_add_supplier_buffer_alert` `Ran`. The column `suppliers.low_balance_alerted_at` and the index `sle_supplier_type_created_idx` exist.
- `/api/health` 200, Horizon running, and both WhatsApp sessions `ready`.
- `SupplierBufferService::assess()` on Digiflazz:
  - balance IDR 15,363,305 (RM 3,673.81 at the landed rate);
  - forecast IDR 8,716,246, from the busiest window, 30 Oct – 3 Nov;
  - required IDR 10,000,000 (the floor is higher than the forecast);
  - a 5-day window covering until Monday 9 Nov; not short.
- No supplier has an alert claimed.
- The manual suppliers assess to `null`, as designed.
- The four Vercel production deploys succeeded.

**Docs.** PRD §14, §15 (Supplier Management and Balance rows), §16 items 28 and 104 and the line on Error Handling now say released. Item 57's closed line still said "not released yet" after #694; it was corrected. §14 also records CHIP's 2026-11-05 reply on the additional payment methods.

## 2026-11-05 — Item 162 PR 1: package activation seam and the same-reference window

**Why.** Two money gaps found while tracing ADR-137 (Gamevion v2) decision 21, outside Gamevion itself. The stress test showed that the first fix, at two sites, was a patch; the founder accepted the root-cause fix (ADR-015 and ADR-102 2026-11-05 addenda).

**Gap A and B: package activation.**
- Checkout sells any package with `is_active`. Nine places switched a package on by writing `is_active = true, deactivated_reason = null` directly. Each cleared the one stored reason and checked nothing else.
- So a supplier's Reactivate brought back a package with an open price swing (sold at the old cost) or one its supplier no longer lists.
- Approving or dismissing a swing switched on a package that was off because its supplier was off, or because an admin turned it off.
- Prod, read-only, 2026-11-05: none of the 1,210 active API packages is affected.

**Built.**
- `App\Services\Catalog\PackageActivation`:
  - `activate($package, $clears)` and `blocker($package)`;
  - blockers are computed live: an open `PendingPriceChange`, supplier off, unfunded, not listed at the supplier's last sync, a combo component off;
  - a blocked package stays off with that blocker as its reason, so the path that owns the reason brings it back;
  - a caller clears only the reason it owns; `null` is an admin's own switch-on from `/games`.
- All nine writers route through it: Pending Reactivation approve and bulk, the auto-approver, Dismissed restore, swing approve and dismiss, the supplier's Reactivate (and a manual supplier switched on, and the unfunded sync), the `/games` toggle, the two combo cascades.
- The supplier's Reactivate now returns `skipped`, and the admin toast says how many stayed off.
- An invariant test fails CI if other code clears a package deactivation.

**The same-reference window.**
- `max_reconcile_age_days` was enforced by the poll and Check supplier / Confirm Failed, but not by Retry or Resend from NeedsReview, which re-submit the stored reference.
- `Order::sameReferenceWithinWindow()` is now the one rule:
  - `fulfill()` and the combo leg attempt refuse outside it;
  - Retry, Resend and Check supplier on a Pending order answer 422 with `Order::PAST_WINDOW_MESSAGE`.

**Tests.**
- 11 in `PackageActivationTest`.
- 5 added to `OrderConfirmFailedSupplierCheckTest`: Retry, Resend, `fulfill()`, a combo leg, and Check supplier past the window.
- Four tests that built `ComboPricingService` / `PendingReactivationAutoApprover` by hand now resolve them from the container.
- The auto-approver fixture's Digiflazz is MYR: an IDR supplier with no deposit is unfunded, which the seam rightly refuses.
- Full suite 3,666 green. Admin: `tsc` and `eslint` clean.

## 2026-11-05 — Item 162 PR 2: Gamevion v2 adapter, webhook and cutover guard (ADR-137)

**Built.**
- `GamevionAdapter`, rewritten for gamevion.cloud, behind the unchanged `SupplierAdapter` seam:
  - one `Authorization: Bearer gvk_…` key;
  - product reference `{game}:{sku}`;
  - `listProducts()` keeps `gametopup` games whose required `/fields` are `userid`/`serverid` only, paces pricelists 1.6 s apart (40/min limit), and fails whole on any failed call (a partial catalog would switch packages off);
  - `createOrder()` posts with our reference as `client_ref`; a re-submit and `checkStatus()` read `GET /api/orders/{client_ref}` first and post once only on a 404;
  - one mapping, `GamevionAdapter::responseFor()`: `successful`, `pending`, and `error`/`cancelled`/`refunded` as confirmed failures. No-order error codes (400/402/404/422, `price_changed`) are confirmed; 409 `request_in_progress`, 429, 5xx and 401/403 are unknown (401/403 and 5xx count against the breaker).
- `gamevion` joins `RESUBMIT_REPLAYS_OUTCOME`. Its same-reference window is a protocol constant of 30 days (`Supplier::SAME_REFERENCE_WINDOW_DAYS`), so a blank setting cannot fall back to 90.
- `POST /api/webhooks/gamevion` (`GamevionWebhookController`):
  - HMAC-SHA256 of `timestamp.raw body`, rejected past 5 minutes;
  - finalizes a plain order or a combo leg by `client_ref` through `finalizePendingDelivery[Leg]()`;
  - a `refunded` after delivery emails every admin (area "Supplier refund") and changes nothing;
  - `pending` or an unknown status is acknowledged and left to the poll.
- Cutover guard: saving a supplier's `api_config` with a new `base_url` is refused while it has an order or combo leg in Processing, Pending or NeedsReview. A key rotation at the same URL is allowed.
- Config: Gamevion's required keys are `base_url` and `api_key`; `webhook_secret` is optional; `bearer_token`/`sandbox` and the `GAMEVION_*` credential env defaults are gone. The admin form matches.
- `app:gamevion-smoke-test` uses the supplier row: balance, catalog, and with `--order` one order only at a zero balance (expects 402).
- `app:backfill-supplier-credentials` covers Digiflazz only.
- Dead code: `flagStaleDuplicateReferences()` removed. The sandbox's `duplicate_reference` convention stays (ADR-137 PR 2 build addendum).

**Money checks in tests.**
- A delivered Gamevion order records its drawdown and a real cost of RM4.20 = 420 sen at face value (MYR, no transfer).
- A repeated webhook writes one drawdown.
- An `error` writes none.

**Tests.**
- 20 in the new `GamevionAdapterTest`, 9 in `GamevionWebhookControllerTest`, plus the cutover guard and the 30-day window.
- Fixtures that used `gamevion` as a non-replaying or sandboxed supplier now use a generic `legacy-api` supplier or Digiflazz with `testing`, because Gamevion now replays and has no sandbox.
- Full suite 3,675 green. Admin `tsc` and `eslint` clean.
- Local curl: `POST /api/webhooks/gamevion` answers 503 against the dev DB, which has no `webhook_secret` (fail-safe).

**Gotcha.** A test with no `Queue::fake()` on a replay-safe supplier now also runs the recovery poll inline. A fixture supplier with no config then throws from the poll, not the order (`ResellerBotOrderTest`).

## 2026-11-05 — Item 162 PR 3: package repoint in Product Manager (ADR-137 decision 21)

**Why.** When a supplier changes system, its references change. Before this, a package could not be pointed at a new reference: Promote refuses an item that is already a package, and the package update never took `supplier_package_ref`. The only options were a second package beside a dead one, or delete and set up again.

**Built.**
- `POST /api/middleware/supplier-products/{item}/repoint` (`package_id`), super admin, with `RepointSupplierProductRequest`.
- Under a row lock it refuses when:
  - the item has no valid price;
  - the item is already in the catalog;
  - the package is from another supplier, a combo, or a manual supplier's;
  - the item's group is not linked to the package's game;
  - the package has an order or combo leg in Processing, Pending or NeedsReview.
- Otherwise it:
  - records `package_ref_changes` (old, new, admin);
  - closes any open price swing as `superseded`;
  - sets the new reference;
  - sets the cost from the new price through `PackageCostService::apply()` (a `PriceChangeLog` row with the admin; markup kept);
  - recomputes the combos that use the package.
- The package stays on or off as it was. Old orders keep their frozen reference; a resend uses the new one. The old catalog row is no longer protected, so the next sync prunes it.
- Migration `2026_11_08_120000_create_package_ref_changes_table`. On MySQL (docker test DB), `SHOW INDEX` shows a standalone index on `package_id` and `admin_user_id`.
- Admin: "Link to existing" beside "Add to Catalog" opens `RepointProductModal` (`components/ui` kit). It lists this game's packages from the same supplier and shows the current cost against the new price before confirming.

**Tests.** 7 in `SupplierProductRepointTest`. Full suite 3,682 green. Admin `tsc`, `eslint` and 22 unit tests pass.

**Browser check.** On the founder's running dev servers (`:3000`, API `:8000`):
- Product Manager → Arena Breakout (Gamevion, dev data) → Link to existing → pick a package → Link package.
- The POST was intercepted by Playwright, so the dev DB was not written. Its body was `{"package_id": 3}`.
- Checked in light, dark and 390 px: no horizontal overflow, no JS errors.
- The cost comparison showed a deliberately mismatched pick plainly (RM 3.25 → RM 165.24).

**Gotcha.** `php artisan migrate --env=testing` with no `.env.testing` runs against the dev DB. It ran this additive migration there, which lifecycle step 5 needs anyway.

## 2026-11-05 — Released #705: Gamevion v2 live; first sync failed; sync scope fix built (ADR-137 2026-11-05 addendum)

**Released.** #705 (`staging` → `main`, #700–#704) merged 11:28 UTC; the deploy job passed. Read-only checks on prod:
- `0344cf1` is live;
- migration `package_ref_changes` ran (batch 65);
- `/up` is 200;
- `POST /api/webhooks/gamevion` answers 503 "webhook not configured" until the secret is saved.

Gamevion had 71 packages (0 on) and 0 orders. The founder entered the `gvk_` key, Base URL and webhook secret and switched Gamevion on. The balance check passed (RM 0, VIP tier).

**Found.** The first sync (run 3287, 11:47) failed with `[service_unavailable]`. The request log shows ten games fetched cleanly, then `GET /api/games/ace_racer_id/fields` answering 503 on all four attempts. A later check from prod found:
- **Ace Racer, Valorant (generic) and Blood Strike Pass are down at Gamevion.** Both their `/fields` and `/pricelist` answer 503.
- **`/api/games` lists 1,344 games, 430 of them `gametopup`.** At the 40-a-minute pricelist pace that is about 12 minutes, over the 300 s `price-sync` limit (decision 16 put the ceiling near 150).
- **One job ran every supplier in turn under one 300 s limit.** Gamevion (id 1) runs before Digiflazz, which takes 25–79 s a run (7 days of runs).
- **The request log would grow about 7,300 rows a day.** Every catalog call is logged, which is about 550 MB at the 30-day retention. The table is 5.4 MB.

Every `partial` price-sync run in the last 7 days was Gamevion: the old API timing out on 1–4 Nov, then this. The 15 failed jobs (`cs-assistant`, 2026-11-03) were already fixed by `75570048`.

**Built** on `fix/gamevion-sync-scope` (ADR-137 2026-11-05 addendum):
- **Games picker.** `api_config.games` is an optional `list` key.
  - `GET /api/middleware/suppliers/gamevion/games` (super admin) returns `GamevionAdapter::listGames()`: one call, unwrapped, so it never counts against the order breaker.
  - `GamevionGamePicker` in the Edit modal groups the games by Gamevion's family, with a select-all per family, search, and "New" on an unticked game in a ticked family. Built on the ADR-104 tokens.
  - Migration `2026_11_09_120000_seed_gamevion_games_to_sync` writes the 74 agreed codes once, only while `games` is absent.
- **Per-game failure.** `listProducts()` fetches only the chosen games. A game whose `/fields` or `/pricelist` still fails after the retry is left out, with a warning. The whole sync fails on 401/403, a failed `/api/games`, or more than a quarter of the games failing. An empty list fails with "Choose them in Middleware → Suppliers".
- **One job per supplier.** `SyncSupplierPricesJob` dispatches one `SyncSupplierCatalogJob` per syncable supplier as a `Bus::batch` (`allowFailures`, same `price-sync` queue and worker).
  - Each job merges its counts into the run under a row lock (`PriceSyncRun::recordSupplierSynced` / `recordSupplierFailed`).
  - The batch's `finally` calls `finishBatch()`. It counts the suppliers that synced (`stats.synced_suppliers`), never the failures recorded so far, because a timed-out job's `failed()` may run after it.
- **Request log.** `SupplierRequestLogger::attach(..., failuresOnly: true)` for Gamevion's per-game catalog calls.
- **Batch rows.** `queue:prune-batches --hours=168` runs daily (`job-batch-pruning`, routine tier), so `job_batches` keeps a week (48 rows a day).

**Tests.**
- New: 9 adapter tests, 4 controller tests, 3 job tests, 3 migration tests.
- Changed: 15 job tests now go through `dispatchSync`, so the batch runs inline.
- Full suite: 3,701 green.
- Admin: `tsc`, `eslint` and 22 unit tests pass.

**Browser check** on the founder's dev servers (`:3000`, API `:8000`). The local proxy is on, so the picker endpoint was answered by Playwright with prod's real 430-game list; the endpoint itself is covered by the controller tests.
- Light and dark: 290 families, 74 ticked, "New" on Valorant and Blood Strike Pass.
- Ticking a family keeps it in place and doesn't toggle its `<details>`.
- Contrast: code text 5.3 / 5.8, the "New" tag 6.1 / 8.3.
- Save sent `api_config.games` with the codes.
- The error state shows "Gamevion did not return its games: …".

**Gotcha.** A checkbox inside `<summary>` doesn't toggle the `<details>` (the input is the activation target), so no `stopPropagation` was needed. Re-sorting families by live tick state made a ticked family jump under the cursor; the order now comes from the list the form opened with.

## 2026-11-05 — Deleting a game can no longer remove used packages (ADR-119 2026-11-05 addendum)

**Found** in the founder's stress test of catalog management (read-only on prod):
- `GameController::destroy()` was a plain `$game->delete()`.
- The schema then cascaded to every package of the game (`packages.game_id` CASCADE), past ADR-119's guard in `PackageController::destroy()`.
- It nulled the orders' `game_id` and `package_id` (SET NULL) and deleted price, deactivation and repoint history.
- Prod's foreign keys match the migrations. 10 of 40 games have orders (102 orders).
- Order #7 (a combo, 2026-09-15) already has no `package_id`: its package was deleted before the 2026-10-02 guard.

**Built** on `fix/game-delete-integrity`:
- Migration `2026_11_10_120000_restrict_deleting_used_games_and_packages`: `packages.game_id`, `orders.package_id` and `orders.game_id` → RESTRICT.
  - On sqlite, the llm_report_* views are dropped and re-created from their stored SQL around the table rebuild, as `2026_10_08_140000` does.
  - On MySQL (docker), the three rules read RESTRICT afterwards.
- `GameController::destroy()` refuses with "This game has order history and cannot be deleted. Deactivate it instead." when an order points at the game or one of its packages.
  - Otherwise, in one transaction it deletes combos, then the other packages, then the game. Product Manager groups are unlinked.
  - A racing order hits the restrict, rolls back, and gets the same 422.
- Three tests that deleted a used game or package on purpose now use the legacy null-link shape, or assert the refusal.

**Tests.** 4 new (3 controller, 1 database-level package delete). The 4 deletion tests also pass on MySQL. Full suite: 3,704 green.

**Browser check** (founder's dev servers, local DB): Arena Breakout (3 orders) → Edit Game → Delete Game answered 422 and showed the message in the modal. Its 4 packages are still there.

**Gotcha.** The MySQL test run first failed with `llm_report_orders already exists`: views were left in docker `kerox` by an earlier killed run (`backend/AGENTS.md` gotcha 8). Dropping them fixed it.

## 2026-11-05 — Released #707: Gamevion sync scope fix live; first sync clean; #708 merged to staging

**Released.** #707 (`staging` → `main`, #706) merged 13:40 UTC (`ba9a2c6f`), on the founder's go-ahead. CI and the `deploy` job were green, and the box runs release `82204655`.
- Migration `2026_11_09_120000_seed_gamevion_games_to_sync` ran (batch 66). `api_config.games` holds 74 codes; the `gvk_` key was untouched.
- `queue:prune-batches --hours=168` is in the schedule (daily). `/up` and `/api/health` answer 200.

**First run after it** (3293, started by the founder at 14:16 UTC):
- `success`, with `synced_suppliers` [gamevion, digiflazz] and no failed supplier.
- Batch `price-sync-run-3293`: 2 jobs, 0 failed.
- Gamevion synced 74 games and 1,541 products in about 2 min 40 s. Digiflazz followed in 17 s.
- Gamevion wrote one request-log row (the game list); none of its games failed.
- 116 old unpromoted Gamevion rows were pruned; the 71 old package references are kept.
- The 11 packages deactivated in the run are all Digiflazz's (its usual flapping). Gamevion still has 0 packages on.

**Match list for the 71 old packages** (read-only on prod, given to the founder):
- MLBB Malaysia (38) → `mlbb_sgmy`: 33 diamond denominations; Weekly Diamond Pass → `Weekly Pass`; First Topup 150+150 and 500+500 → the same First Recharge items. First Topup 50+50 and 250+250 match only `First Recharge 50 + 5` / `250 + 25`; to be checked on Gamevion or deleted.
- Free Fire Malaysia (11) → `freefire_mysg`.
- Honor of Kings (10) → `hok` (`800 Tokens` … `8000 Tokens` by name).
- PUBG Mobile Global (6) → `pubgm_global` (60 UC RM3.66 → RM4.00).
- Valorant Malaysia (6) → `valorant_my`.

Before a repoint, the five Gamevion groups must be linked to their games in Product Manager.

**#708** (a used game or package can't be deleted by any path, ADR-119 2026-11-05 addendum) merged to `staging` after green CI (`7ea13ddb`). Not released.

**Docs audit** (`docs/cleanup-2026-11-05`), each fact re-checked against prod read-only:
- PRD §14 headline: Gamevion's state, storefront counts (67 paid from 28 emails; OhahaStore 39), the second KOL campaign ("Mik4ca", code `4ARMY`, 31 clicks across both codes, no redemption), the latest release (#707) and what is on `staging` (#708).
- PRD §6 Gamevion row and ADAPT-4's example now describe the v2 API.
- §15 "not released" labels for #705 and #707 corrected, and `.batalbaki` (live since #660) no longer says "on `staging`".
- §16:
  - item 162 is now only the founder's steps (moved to group C);
  - 163 is next (moved to A);
  - 165 added: a KOL paid as a share of profit isn't supported, and the interim way to pay one is "Not a KOL fee".
- `backend/AGENTS.md` (Gamevion's state, the replay-safe suppliers, the smoke test) and `foundation-security.md` (Gamevion's quirks) corrected.
- ADR-031 and ADR-051 banners and index rows now note what ADR-137's addendum revised.

## 2026-11-06 — Item 163 seam audit reported; ADR-138 Accepted (design only, no code)

**#709 merged to `staging`** (`92acb151`), on the founder's go-ahead. #708 is still unreleased, so on production deleting a game can still cascade to used packages.

**Seam audit (item 163).** Three read-only forks, one per layer (order and delivery, stored value, pricing and catalog). Claude re-checked the top findings in code and read production; no test was run. Production: 104 orders, 3 combos, none in `needs_review`, no active combo with an off component, no affected voucher.
- **A.** A price swing switches a component off but leaves its combo on sale.
- **B.** A Paid after a Failed on a voucher order has no exit. Downgraded, see below.
- **C.** Combo legs: reference not durable before the supplier call, `NotStarted` rolled up as partial, combo decided two ways.
- **D.** Voucher merge ignores reserved redemptions; a restore onto a merged or revoked voucher is stranded.
- **E.** Approve writes a stale frozen price.
- **F.** New packages start on sale with no check.
- **G.** An API supplier off keeps selling but stops syncing.
- Six small items are PRD item 170. Ledger writes, wallet debits, withdrawals, the selling price formula and webhook-versus-poll finalization came back clean.

**B was overstated.** The founder asked whether it can really happen. CHIP's spec says `cancelled` and `expired` can't be paid, and `single_attempt` ends a purchase after one failed attempt. Production: 19 failed orders, none with a voucher, none in the 41 settlement rows; CHIP reads 8 `cancelled`, 6 `expired`, and 5 lookups gave 404 (cause unknown); no "Paid after a failed" in logs back to 2026-10-18. The one open path is a customer already at the bank when a purchase is cut off, which CHIP's documents don't cover. ADR-024 decision 10's rule stands: add a guard if it ever happens once. The founder may ask CHIP.

**Grill 1, ADR-138.** A, E, F and G are one problem: nothing owned switching off or creating a package. The founder challenged manual price approval (a rise can't lose money), which led to the direction rule. Production history backed it: package 412 fell 49.5% to RM4.79 for 3.5 hours, passing the 50% guard, while package 1538 sat off 7 days at a correct price.

**The stress test changed the design.** Three forks broke the first version:
- Removing the guard would have let one mistyped transfer reprice the catalog after 24 hours, worse than today, because ADR-134 decision 16 relied on it. Hence the breaker.
- An open row could stick when the price returned to exactly the held cost, then let a later false drop through at once.
- The hold now records the highest price seen, and Approve's live-price refusal was dropped as useless.

Measured for the breaker: at most 3 packages at 30% or more per run, no rise of 30% or more reversed within 24 hours, and the 2026-11-01 landed-cost run moved 1,399 packages at a median of 6.76%.

**Next:** build ADR-138 (item 166), then Grill 2 (item 167), Grill 3 (item 168), `max_price` (item 169).

## 2026-11-06 — Item 166 PR 1: one door for switching a package off (ADR-138)

**Why.** Seam A: a price swing switched a component off and left its combo on sale at the old cost, with no price cap sent to the supplier. Every off path also recorded something different.

**Built.**
- `PackageActivation::deactivate()` and `deactivateMany()` write the reason, the `DeactivationLog` row and the combo cascade in one transaction. The bulk form stays a few statements.
- The cascade moved out of `ComboPricingService`, which already depended on `PackageActivation`. `cascadeReactivate` stays there because it recomputes.
- Sync's two off paths, `flagPriceAnomaly`, `SupplierPackageStatusService::deactivate()` and the admin toggle all go through the door.
- An admin switch-off now stores reason `admin`, a time and a log row, so it reaches Dismissed.
- Migration `2026_11_11_120000` gives the same reason to packages off with none, leaving the Joki pool out. Sale state doesn't change. On prod 2026-11-06 that selected 85 Digiflazz rows, with 8 pool rows left out.
- The Dismissed list filters on `is_active = false`; a combo row reads "Combo" (it has no supplier ref).

**Tests.** `PackageSwitchOffTest`: the seam, a failed write changing nothing, the bulk form, swing to combo off to Approve back repriced, the backfill, every off path leaving no combo on sale, and a static check for writes outside the seam. Tests of the old cascade methods moved there.

**Gotcha.** `Package::create()` without `is_active` leaves it null in memory (the default lives in the database), so `deactivate()` sees it as off and returns false. Three combo tests hit this. PR 3's creation change has to pass `is_active` explicitly, as ADR-138 decision 16 says.

## 2026-11-06 — Item 166 PR 2: price swing rules by direction and the mass change breaker (ADR-138)

**#711 (PR 1) merged to `staging`** (`884103ff`) after green CI. Not released, by the founder's choice, and neither is #708. The founder Approved package 412 first: read-only on prod it shows approved, on sale, cost RM9.49, with no open row and no `price_anomaly` package left.

**Built.**
- `evaluatePriceChange()` goes by direction. A rise applies at once. A drop of 30% or more opens one row and the package keeps selling at the old cost. The row keeps the highest price seen and applies it after 24 hours as `auto_applied`.
- A price back in range, a rise, or a product not seen active closes the row as `superseded`. The check runs before the `price_sen !== cost_price` gate, which would skip a price back at exactly the held cost.
- `isMassChange()` counts a supplier's swings before the loop. Over the limit, both directions are held, auto-apply stops, and one email goes out per Malaysia day.
- Row work runs under the package lock on a freshly read package, and `approveHeld()` shares it.
- `PriceSwingPolicy` reads three new per-supplier fields in the Edit modal.
- Removed: the pending-row blocker, Dismiss for price changes, `price_swing_threshold_percent`. A `closeRow()` branch brings back any package a swing flagged before release; delete it once production shows none.
- Price Sync Center: the section is now "Held Price Changes", with a signed percent and "Approve all" per supplier behind a confirm dialog.

**Tests.** `PriceSwingRulesTest` (21). Tests pinning the old rule were deleted or moved to a drop case, including `PendingPriceChangeConcurrencyTest`.

**Verified:** `php artisan test` 3,723 of 3,723; `PendingPriceChangeConcurrencyTest` on local MySQL; admin `tsc` and `eslint` clean on the touched files. In a real browser on the local admin, with temporary rows removed afterwards: the section, signed percents, the confirm dialog and Approve all changing the rows and costs.

**Gotchas hit.**
- The browser check caught what the API tests couldn't: the first `approveAllPendingPriceChanges` passed `JSON.stringify(...)` to `apiFetch`, which stringifies again, so the server answered "supplier id field is required".
- Local Approve all then answered 500 "cache store does not support tagging" (`backend/AGENTS.md` gotcha 5: local cache is `database`, prod is `redis`, read-only checked), after the rows had applied. That showed the list could go stale on a part failure, so the page now refreshes in `finally`. The final cache forget therefore hasn't run in a browser on Redis; it's the same call single Approve makes.

## 2026-11-06 — Item 166 PR 3: new packages, Promote and repoint (ADR-138)

**#712 (PR 2) merged to `staging`** (`72faf935`) after green CI. Neither PR 1, PR 2 nor #708 is released, by the founder's choice.

**Why.** Seam F: a new package started on sale with no check, Promote trusted the `game_id` the UI sent, and repoint could move a package with orders still to be sent.

**Built.**
- `PackageActivation::activateNew()`: Promote, `storeCombo` and `storeManual` create off, then pass through `activate()`. No blocker means on sale, so the normal flow is unchanged. Joki's creation paths stay outside.
- A combo activates after attach and recompute, inside the transaction. One that stays off is still priced.
- Each response carries `notice`, and the admin shows "Added, but not on sale" with the reason.
- Promote takes the game from the product and refuses a product with none. The admin no longer sends `game_id`.
- Repoint refuses a product that isn't active, and an order paid or awaiting payment that hasn't been sent, including a combo order holding the package. Failed payments and finished deliveries don't block.

**Tests.** `PackageCreationTest` (9) and four new repoint tests. Promote's old refusal tests now give the product a game, or they would pass on the missing game instead of what they name.

**Verified:** `php artisan test` 3,735 of 3,735; admin `tsc` and `eslint` clean on the touched files. In a real browser on a built admin, with temporary rows removed afterwards: Promote under a switched-off supplier (package off, `supplier_issue`, warning shown, no `game_id` sent), Promote with no blocker, and a combo whose component went off while the modal was open. The manual warning was not seen in a browser: the modal lists active suppliers only, so it is covered by the backend test.

**Gotchas hit.**
- `backend/AGENTS.md` gotcha 5 again: the first browser run looked like a missing toast, but the cache forget had answered 500 after the package was saved. `CACHE_STORE=array php artisan serve --no-reload` avoids it without Redis.
- `:3000` was held by an unrelated process, so the admin ran on `:3010` with Playwright routing `localhost:3000` to it, which keeps the session cookie valid. Chromium then needs `--disable-features=LocalNetworkAccessChecks`.
- A test helper named `component()` is a fatal error: Laravel's test case already has one.

## 2026-11-06 — Item 166 PR 4: the supplier switch (ADR-138)

**#713 (PR 3) merged to `staging`** (`66a77f9b`) after green CI, on the founder's go-ahead.

**Why.** Seam G: an API supplier switched off kept selling but stopped syncing, so its packages sold at costs that grew older. On prod 2026-11-06 DigiFlazz has 1,195 packages on sale, so this switch now stops most of the store, which is why it asks first.

**Built.**
- Switching an API supplier off writes the flag first, closes its open price rows, then takes its packages and combos off through the seam as `supplier_issue`.
- Switching it on restores nothing. A manual supplier stays automatic both ways (ADR-125 decision 64).
- Reactivate is refused until the supplier has synced within its limit (default 90 minutes).
- `/middleware/suppliers`: Deactivate has a confirm dialog with the counts, and both dialogs say how packages come back.
- The stale limit moved from `CheckPriceSyncStalenessCommand` to `Supplier::priceSyncStaleMinutes()`, so the email and Reactivate read one setting.

**Tests.** `SupplierSwitchTest` (9). `PackageActivationTest`'s supplier now has a recent sync.

**Verified:** `php artisan test` 3,744 of 3,744; admin `tsc` and `eslint` clean on the touched files. In a real browser on a built admin, with temporary rows removed afterwards and the database read at each step: the dialog's counts, off (package `supplier_issue`, combo `combo_component_deactivated`), on (both stay off), Reactivate refused with a sync five hours old, then allowed after a fresh one (both on). The count line's wording was changed after that run, and only `tsc` and `eslint` saw the new text.

**Open.** A single package switched on after a long stop has no freshness check (ADR-138 PR 4 build notes). For the founder to decide.

## 2026-11-06 — Released #715: package sale lifecycle live; Gamevion key rejected; Dismissed list fixed

**#714 merged to `staging`** (`47d7bd61`) after green CI. **#715 released** on the founder's go-ahead: merge `e2a00fcb`, CI and `deploy` green, box release `82286819` at `e2a00fc`.

**Checked read-only before release:** the three foreign keys under their expected names, the app user's ALTER and REFERENCES, the backfill's 85 rows (all DigiFlazz), and nothing open: 0 price rows, 0 `price_anomaly`, 0 orders in flight, 0 running syncs.

**Checked read-only after release:** both migrations `Ran` (batch 67), three delete rules RESTRICT, 85 rows with reason `admin`, `/api/health` 200, Horizon running, 0 active combos with an off component, 0 open price rows, 0 orders in flight.

**Package count 1,277 to 1,265, not from the release.** Run 3336 brought 2 back and run 3338 took 14 Free Fire Malaysia off, all `status_raw` inactive from DigiFlazz and still inactive at 13:00 UTC. The same flapping ran before the release (2 in run 3317, 7 in 3327; 37 in one run in October).

**Gamevion answers 401 `Invalid access token`.** `GET /api/games` returned 200 at 00:30:06 UTC on 2026-11-06 and 401 at 01:00:08, on every run since, ten hours before this release. The stale alert was set at 02:15 UTC. Nothing on our side deployed then, but no table records a credential change, so the cause is unknown. No customer impact: 0 packages on, 0 orders. The founder is generating a new key. An earlier recap this session called Gamevion syncing, from docs, without checking; it wasn't.

**Dismissed list bug, found by the founder.** "There's no Call of Duty there." The backfill gave all 85 rows one `deactivated_at` and the list sorted on that alone, so MySQL's pages overlapped: 43 unique packages over five pages, 28 of them twice, no Call of Duty. Fixed with `id` as a second sort. SQLite doesn't show the overlap, so the new test pins the order, and the new query ran read-only on production: 87 unique, no duplicates, all 42 Call of Duty (2 more had been dismissed by then). Call of Duty Mobile is off as a game, so restoring those packages sells nothing until the game is on.

**Also in that PR:** `closeRow()` and `PRICE_ANOMALY` removed now production holds none, and tests that still set a held package off moved to it staying on sale. `DismissedPackageController`'s comment no longer says a restore ignores the supplier.

**Verified:** `php artisan test` 3,743 of 3,743.

**Gotcha.** Printing even a credential's prefix or length through tinker was refused in this session, rightly. Diagnose a supplier's auth from `supplier_request_logs`' status codes.

## 2026-11-06 — Released #717: Dismissed list fix live; Gamevion syncing again

**#716 merged to `staging`** (`06826a8d`), **#717 released** on the founder's go-ahead: merge `73008972`, CI and `deploy` green, box release `82305761`. No migration, no env change.

**Checked read-only after release:** the real controller's pages list 87 packages, each once, 42 of them Call of Duty; `closeRow()` and `PRICE_ANOMALY` are gone; `/api/health` ok; 0 open price rows; 0 active combos with an off component.

**Gamevion recovered.** `GET /api/games` still answered 401 at 13:57:20 UTC, `/api/balance` answered 200 at 13:59:17, and run 3341 at 14:00 UTC read `success` with both suppliers synced and `price_sync_alerted_at` cleared. That matches the founder saving a new key; the cause of the first 401 stays unknown.

**Packages on sale 1,265 to 1,248.** An admin switched two Mobile Legends Malaysia packages off at 13:20:36 UTC, and five combos went with them. Run 3340 then took 11 DigiFlazz packages off, Valorant among them, reported unavailable. That is 18 off; the net of 17 leaves one back on, with no reactivation log, so it was not through sync.


## 2026-11-07 — Item 167 designed: ADR-103 addendum Accepted (design only, no code)

**Trigger.** The founder asked to double-check item 163's seam C before fixing it. Combo volume had also changed: 6 combo orders, 3 of them on 2026-11-06, and an admin Retry on orders 111 and 121 that day.

**The audit undersold it.** Proofs run from a scratch test, repo untouched, found two paths it missed: a killed retry of a `Failed` leg loses its fresh reference, so a leg can be bought twice; and a webhook during the pass marks a fully delivered order partial, with RM0 settlement and a stuck leg. No production harm: all 15 legs delivered, and no worker-stop line in the retained logs.

**Grill, Q1 to Q7.** Leg `Processing` committed before the call; a dead pass parks legs and polls; a never-tried leg waits for an admin; one rollup; `Order::isCombo()`; drawdown left as ADR-083 decided (a crash window, not a seam: one writer, 89 of 89 delivered units recorded, variance 0); a past-window combo sends nothing.

**The stress test changed the design.** Three forks broke the first version:
- All three found the "wait while unfinished" rule stranded a dead pass at `Processing`, which can't be retried or settled. Now `Processing` always means a live pass, and the reconciler moves the order out before rolling up. Two forks proposed a flag; the order's status already carries the fact.
- The agreed leg lock deadlocks with a webhook once the reference is visible during the call (`ERROR 1213` on MySQL 8.4, in replica tables). Order then leg, as `fulfill()`.
- The reconciler couldn't write the attempt row correctly, so the row is written at the claim.
- An empty leg set counted as all delivered, with 1,500 sen credited in a test.
- `isCombo()` needed the admin payload and two `page.tsx` checks too.

**Next:** build it from ADR-103 decisions 10 to 17, tests first.

## 2026-11-07 — Item 167 built: combo leg safety (ADR-103 decisions 10 to 17)

**Built on `fix/combo-leg-safety`, into `staging`, not released.** No migration, no env change.
- A leg commits its reference, `Processing` and a `pending` attempt row before the supplier call (`claimLeg()`), then makes the call under order then leg locks.
- `DeliveryStatus::comboRollup()` is the one rule, and `confirmComboLegsFailed()` uses it too. A webhook during a pass records its leg and decides nothing.
- `recoverDeadComboPass()` is the reconciler's way out for a stale combo: it parks legs through `parkUnknownLeg()`, the same rule as the catch block, moves the order out of `Processing`, then rolls up.
- A combo past the same-reference window starts no pass, and Retry refuses it from any status.
- `Order::isCombo()` replaces the `package?->is_combo` reads, and the admin payload carries `is_combo`, so a paid combo with no legs can't be marked delivered.

**Verified.**
- `php artisan test` 3,776 of 3,776.
- Concurrency suite on real MySQL: only `BackupRestoreMysqlTest` fails, the known local gap (no `mysqldump`).
- The three new real-process tests (SIGKILL during a first attempt, SIGKILL during a retry, a webhook racing the leg in flight) fail on the old service and pass on the new one.
- Admin `tsc` and `eslint` clean, admin unit tests pass.
- In a real browser on a throwaway backend: a combo with no legs shows Retry Delivery and Confirm Failed, with no Mark as Delivered; a `processing` leg shows in the breakdown; a plain order keeps Resend Delivery and Mark as Delivered.

**One existing test changed:** `test_a_combo_leg_past_the_window_is_not_re_submitted` became `test_a_combo_past_the_window_sends_nothing`, the decision itself. No other existing test needed changing.

**Open at release:** the release needs no prod step. Confirm afterwards that no leg sits at `Processing` for long.

## 2026-11-07 — Item 168 built: a voucher in use can't be closed (ADR-036 2026-11-07 addendum)

**#720 merged to `staging`** (item 167, not released; the founder wants several items done before a release).

**The hole, proven.** A RM100 voucher with RM40 reserved, then merged or revoked, then the order fails: the RM40 lands on a voucher nobody can spend, and Cash Position and breakage both miss it. Production untouched: 0 reserved, one merge, 0 revokes.

**Built on `fix/voucher-close-guard`, into `staging`, not released.** No migration, no env change.
- `merge()` and `revoke()` refuse a voucher an order is using, and the message names both.
- A no-expiry source keeps the merged voucher without one. The founder asked whether expiry should go and giveaways move to Campaign; the check showed Campaign can't do a fixed-RM gift to a named person, so the line is: customer money never expires, gifts may, public discounts are Campaign.
- The panel hides "Valid until" when the rule applies.
- `/admin/vouchers`: Total Issued and Total Used count a merge once. They were overstated by RM460.42 each, display only.

**The stress test changed the design.** Two forks independently found the agreed locking read deadlocks with `restore()` (`ERROR 1213`, on replica tables), so it is a plain read after the voucher lock. Also: a revoke refusal would have been a 500, the "settle" wording was wrong for an unpaid order, and "Valid until" would have refused every date on today's vouchers. Two claims made to the founder were corrected: a refused revoke does leave the unreserved balance spendable, and Campaign covers the primary brand only (item 171).

**Verified.**
- `php artisan test` 3,785 of 3,785.
- Concurrency suite on real MySQL: 44 of 48, only `BackupRestoreMysqlTest` fails (no local `mysqldump`). It includes a new real-process race of `redeem` against `merge`.
- Admin `tsc`, `eslint` on the changed file, and 22 of 22 unit tests.
- In a real browser on a throwaway backend: "Valid until" hidden for no-expiry vouchers and kept for gifts; a revoke of a voucher in use shows the message naming the order, and the voucher stays active.

**One existing test changed:** `test_a_merge_uses_the_same_end_of_day_rule` now merges vouchers that have an expiry, because the old setup is what this rule refuses.

**Open at release:** confirm no reservation sits on a merged or revoked voucher.

## 2026-11-07 — Item 172 built: a game link belongs to the group (ADR-067 2026-11-07 addendum)

**Found.** The founder's first repoint (item 162) failed: `valorant_my:1000` to `1000 VP`, "This item's group is not linked to the package's game", and the group had no Link button. Confirmed in the live admin through Chrome (read-only, Link package not pressed). `Valorant (Malaysia)` held 6 old items linked since September and 6 new ones with no game; `categories()` calls a group linked if any row is, and the admin hides Link then. Release #705 didn't link anything.

**The audit (read-only prod).** Every package on sale sits in the right region's group, no duplicate references, no package on sale against an inactive item. 3 Gamevion and 5 Digiflazz groups were half-linked (217 rows, including 58 on-sale packages' rows, harmless: selling never reads the link). `MOBILE LEGENDS — Umum` showed as linked to Malaysia on the strength of one stale row, and the founder says it is Indonesia stock. Separately, Gamevion's catalog is shrinking (item 162) and its pricelist answers 503 (item 173).

**The stress test changed the design.** First proposal: a "link the rest" button plus a reactivation guard. Rejected at the founder's request to test it: every sync and returning item would bring the half-linked state back, and the guard protected one package. Trace showed one writer and three readers, all in `SupplierProductController`, so the link moved to the group. Simulated on prod data first: 49 groups, 0 with two games, 217 rows gain a link, 0 packages disagree, no case variants. The founder then asked what a change-game button would risk: a free one strands packages on the old game, so a group changes game only while no package would be left behind.

**Package 516.** The founder pointed out it can't be deleted, it has their failed test order. It isn't: only its reason moves to `admin`, the same write as Dismiss in Pending Reactivation, and the migration test proves the order row is identical afterwards.

**Built on `fix/group-level-supplier-link`, into `staging`, not released.** One migration, `2026_11_12_120000_move_game_link_to_supplier_groups`, which also drops `supplier_products.game_id`. No env change.

**Verified.**
- `php artisan test` 3,799 of 3,799.
- Concurrency suite on real MySQL: 44 of 48, only `BackupRestoreMysqlTest` fails (no local `mysqldump`).
- Migration and rollback on a throwaway real MySQL database: the em-dash label matched, Umum to Indonesia, 516 to `admin` with its date kept, unique and `game_id` indexes present.
- Admin `tsc` and `eslint` on the changed files clean, 22 of 22 unit tests.
- In a real browser on a throwaway backend: the founder's exact repoint answered 200 with a success toast and the package stayed off; a group with packages shows only View, one with none shows Change with its current game selected, an unlinked one shows Link.

**Gotcha.** sqlite refuses the table rebuild under the `llm_report_*` views, so the migration reuses `underViews()` from `2026_11_10_120000`.

**Open at release.** Check on prod: 49 links, Umum on Mobile Legends Indonesia, 516 in Dismissed, then the founder's repoint. Product Manager can error for the seconds between the migration and the release switch.

## 2026-11-07 — Released #723: combo leg safety, voucher close guard, group game link

**Released on the founder's go-ahead.** `main` `88edcdea`, box release `82355688`, CI and `deploy` green. #722 merged to `staging` first. Before release, read-only: 0 orders in flight, 0 in `needs_review`, 0 legs at `Processing`, 0 reservations on a merged or revoked voucher.

**Checked after release.** Migration `Ran` (batch 68). 49 group links, the number simulated. `supplier_products.game_id` gone. `MOBILE LEGENDS — Umum` on Mobile Legends Indonesia. Package 516 `admin`, its date, game and reference kept; order `PG-CGDZOLEHAIR8` unchanged; the only package off its group's game. `/api/health` ok, Horizon running. In the live admin through Chrome: Umum and Valorant (Malaysia) show as expected. The 36 `ERROR` lines in the log tail are all from before the release (Gamevion's 401 on 6 November, `CsGameInfo` on 3 November). Items 167, 168 and 172 closed.

**Gamevion's catalog came back by itself.** `/api/games` read 320 from 03:00 UTC and 1,315 at 05:30; new-API rows are 1,164, PUBG's 35 included. So the morning's drop was on Gamevion's side and temporary, and the earlier reading that PUBG had left the catalog was wrong. With prune deleting un-promoted rows, this is exactly the flapping the group link makes harmless for links; it is still open for packages (item 173).

**Not yet seen:** the founder's repoint on prod.

## 2026-11-07 — Item 175 built: KOL attribution gaps (ADR-118 V21 to V25)

**Why.** The founder asked whether every KOL order is really recorded, since reports can only use what the order and the ledger hold. The store was sound: every storefront checkout stamps through one path and profit reaches the order through the ledger. The stress test the founder asked for then found more than the one hole already named:
- an order placed before the first delivery was never stamped;
- a partly delivered customer belonged to nobody, though the new-customer rule treated them as existing and the discount they kept was charged to the KOL (item 170's finding, closed here);
- two matching redemptions had no defined winner;
- ending a campaign left its fee accruing, in the month close too.

**Built on `fix/kol-attribution-gaps`, into `staging`, not released.** No migration, no env change.
- `PromoCodeRedemption::kept()` is the one rule; `attributionFor()` and the scorecard read it, oldest first.
- `claimLaterOrders()` fills empty stamps after the delivery commits, so it holds no other order's row inside a delivery. A stamp with a value is untouched.
- `PATCH /campaigns/{id}` with `ended: true` needs `last_fee_month` while the fee is open, one transaction, through `setEndMonth()`.
- Order details always shows Promo Discount, and "Counts for KOL". The campaign page lists its customers, adding up to the scorecard's all-time sales.

**Verified.**
- `php artisan test` 3,809 of 3,809; promo and voucher concurrency tests on real MySQL 10 of 10.
- Admin `tsc`, `eslint` on the changed files, 22 of 22 unit tests.
- In a real browser on a throwaway backend, through the real `commit()`: a first order, a later order and a plain order each show the right rows; the customer row shows RM 36.32 on both sides; ending a campaign asks the month, answers 200, and the fee row shows November to November.

**Not proven on prod:** no code has been redeemed yet, so the first real redemption needs checking in the database.

## 2026-11-07 — Items 170 and 174: small findings, one seam each

**Item 174 closed, no code.** The three packages are `inactive` at DigiFlazz with streak 0 (read-only prod), so nothing holds them. After sync 3375, 0 packages were off with a streak of 6 or more; Twilight Pass came back by itself. The morning's "past 6 syncs" can't be rechecked: the streak keeps no history.

**Item 170, each finding re-verified first.**
- **Sandbox order:** Issue Voucher had no `is_test` check. `settle()` now refuses one, so every compensation path is covered; `storeFromOrder()` answers 404 like its siblings. Prod: 1 sandbox order, 0 vouchers.
- **Member above guest:** not reachable. Membership only runs on owned brands, which have no tier. Prod, 1,293 packages, both plans: member cheaper on all. `membershipEnabledEffective()` now checks `is_owned`, as Joki does, so a stale switch can't create the case. No pricing rule added.
- **Wallet-refund SQL:** Reports had its own stricter copy. `Order::walletRefundSql()` now has the owner check, and Reports calls it. Prod: 4 rows, 0 different.
- **Profit formula:** six places spelled it out. All go through `Order::residualProfit()`, with a test that fails on a new copy.
- **Same-reference window:** kept, recorded in ADR-102. It can only refuse, never buy twice.

**Gotcha: a wrong finding of ours.** A read-only simulation first reported OhahaStore's member price 7 sen above guest on one package. It called `wholesaleTierMarkupPct()` directly and so read a leftover "Test Tier" row, which `storefrontPriceTerms()`, the real seam, ignores for an owned brand. Real orders showed the standard price. Simulate through the seam, and compare with a real order, before reporting a number. `wholesaleTierMarkupPct()` is now removed: its one caller, `storefrontPriceTerms()`, holds the lookup, so a brand's tier can't be read past the owned-brand check.

**Tests changed.** Three fixtures sold membership on a third-party brand, which ADR-061 forbids; they are now owned. `test_a_test_order_never_messages_anyone` used Issue Voucher to reach the message code; it now calls `CustomerNotificationService` directly.

**Verified.**
- `php artisan test` 3,814 of 3,814.
- Report tests on real MySQL 62 of 62.
- Concurrency suite 44 of 48, run before the method was removed, which touches no locking; only `BackupRestoreMysqlTest` fails (no local `mysqldump`).
- A read-only prod check of each finding, above.

**Built on `fix/item-170-small-findings`, into `staging`, not released.** No migration, no env change.

## 2026-11-07 — Items 169 and 173 decided: no grace period, `max_price` parked

**Item 173, closed.** Two tests through `SyncSupplierCatalogJob` prove what the PRD had wrong. A package skipped on a 503 keeps its streak, because its row isn't touched, so it is back on the next good sync, about 30 minutes later. Only Gamevion's own `inactive` resets the streak and costs 6 syncs. The founder chose no grace period: it would sell at an unconfirmed price to save 30 minutes.

**Item 169, parked with a trigger.** The founder challenged the need: a selling price follows cost, so where is the loss? Production agreed. 1 loss in 86 delivered orders, 13 sen, on `PG-HMMEGKPYVN8K`: two failed attempts, then an admin's resend after the cost rose from RM17.94 to RM18.61, which `max_price` wouldn't have stopped. Of 67 orders with a real cost, 4 were above the stored cost, at most 18 sen, and none lost money through it. The design and the trigger are in ADR-137's 2026-11-07 addendum.

**Docs corrected.** The PRD said DigiFlazz doesn't document going over the limit. Its response codes have `rc 69`, Gagal, no transaction formed. Its test cases cover neither `rc 69` nor `max_price`, so the sandbox can't prove it.

**Verified.** `php artisan test` 3,816 of 3,816. Tests and docs only, no product code.

## 2026-11-07 — Item 163's last two inputs: Link dialog no longer edits a live game's checkout

**Why.** The audit report never answered two of its inputs.
- **A package can't move games:** deliberate, and enforced at the link and the repoint. On prod 1 of 1,477 packages differs from its group's game: package 516, by decision.
- **A group link merges the game's rules:** the merge is safe and `linkCategory()` is the one writer. The dialog's "Checkout input needed" dropdown, though, edits the whole game. Changing it while linking a Gamevion group could stop checkout asking for a server ID on live DigiFlazz packages.

**Built on `fix/link-modal-keeps-checkout-input`, into `staging`, not released.** Admin only, no migration, no env change. For an existing game the dialog shows the rule as text and sends no `validation_rules`; a new game keeps the dropdown. The Checkout Input tab is the one place an existing game's rule changes.

**Verified.** In a real browser on a throwaway backend: no dropdown for an existing game, the POST body carried only `supplier_id`, `group_label` and `game_id`, the link answered 200, the game stayed on `server_id`, and New game still shows the dropdown. A new backend test covers a link with no rules. `php artisan test` 3,817 of 3,817; admin `tsc`, `eslint` on the changed files, build, 22 of 22 unit tests.

## 2026-11-07 — Released #728: KOL attribution, item 170, Link dialog

**Released on the founder's go-ahead.** `main` `0df8b387`, box release `82362619`, CI and `deploy` green. Before release, read-only: 0 orders and 0 legs in flight, no migration in the diff. Ships #724 (item 175), #725 (item 170), #726 (items 169 and 173 decided) and #727 (Link dialog).

**Checked after release, read-only.**
- `/api/health` ok and `/api/health/whatsapp` 200. No `ERROR` in the log tail since the deploy.
- `Order::residualProfit()` present, `wholesaleTierMarkupPct()` gone.
- `storefrontPriceTerms()`: PekanGame and OhahaStore no tier and no markup, FixFast Demo tier 5 and markup 5, unchanged.
- Membership effective on PekanGame and OhahaStore, off on FixFast Demo.
- `Order::walletRefundSql()` totals 43,004 sen, equal to the ledger's `wallet_refund` total.
- All four Vercel projects success on the merge commit.

Items 163, 170 and 175 closed.

**Package count 1,389 to 1,365, not from the release.** Run 3378 at 08:30 UTC, before the merge, took 26 DigiFlazz packages off (Valorant Indonesia 17, Mobile Legends Global 5, Mobile Legends Brazil 4), all `inactive` at the supplier.

**Gotcha.** `gh pr checks --watch` right after opening a release PR exited 0 on the Vercel checks alone, before the Actions jobs had registered. The merge guard read the real checks and held. Watch the Actions run itself with `gh run watch <id> --exit-status`.

**Not yet seen:** the Link dialog on the live admin, and the first real KOL redemption.

## 2026-11-07 — Gamevion order test at RM0 balance; item 162 moved to group D

**Why.** The founder is not using Gamevion yet, so the repoint stops at 6 of 71 packages. Before parking it, one order at RM0 balance, as ADR-137 decision 11 planned: `supplier_request_logs` held no `createOrder` call for Gamevion, so the order path had never been exercised.

**What ran on production.** The founder ran the tinker script themselves: read the live balance, stop unless it was exactly 0, then `createOrder` through `SupplierAdapterFactory` for `hok:16`, reference `PG-GV402-20261107`, a made-up player ID. Before it: balance 0, debt 0, credit off.

**Result.** `POST /api/order` answered 402 at 10:40:03 UTC, log row 8095: `insufficient_balance`, "Insufficient balance (RM 0.00 < RM 0.71). Please top up." The adapter returned `outcomeConfirmedFailed: true`, `resendUnsafeWithSameReference: false`. RM 0.71 matches the synced price of `hok:16`. Checked afterwards, read-only: 0 orders with that reference, 0 Gamevion packages on.

**What it proves.** The key, the IP allowlist, the order endpoint and our error mapping work. With a made-up player ID it answered 402, not 422, so the balance check appears to come first, which answers ADR-137's open question. Not proven: a delivery, its webhook, drawdown and real cost. Those wait for the funded test order.

**Gotcha.** Supplier Reactivate would not switch on all 71, as earlier notes said. Through `PackageActivation::blocker()` on production today: 6 repointed packages have no blocker, 65 are blocked `supplier_sync`. At RM0 balance those 6 would still sell, so the warning stays, with the right number.

## 2026-11-07 — Signed-out membership page

**Why.** A visitor to `/membership` saw only an email field and learned nothing about the offer. The founder designed a new page; the content and calculation come from the backend (ADR-055 2026-11-07 addendum).

**Built on `feature/membership-page-v2`, into `staging`, not released.** No migration, no env change. New public `GET /api/membership/offer`. New `MembershipLanding` and `MembershipCalculator`, `lib/membership-calculator.ts`, and `lib/membership-signin.ts` so a sign-in survives a reload. The plan chosen in the calculator carries through to its payment step. `chargeSen()` is extracted so subscribe and the page share one charge calculation.

**Departures from the founder's design, after a mobile UX review the founder accepted.** The hero shows the price and a real example instead of an email form. The final band has a button, not an email field. On a phone only the winning plan is a full card. See the Difference comes before How It Works. Copy changed from "billed monthly" to "30 days", because nothing renews by itself. The hero example uses the top plan. The desktop mascot is the kit's `pointing-camera` pose on a flat yellow panel, primary brand only: the design's thumbs-up wasn't in the package, the `hype` pose was cut at its edges, and the founder found the lavender panel with its diagonal stripe generic.

**Calculator changed after the founder's review.** Showing a loss at low spend worked against the point of membership, so the page now shows one number, the saving, with the cost under it, the break-even as a goal, and a 30-day try with no auto-renewal. Copy was rewritten in the plainest words (ADR-055 addendum, decision 10).

**Verified.** Backend 3,825 tests pass. `tsc` and `eslint` clean. Playwright: the calculator's maths on production's plan figures, and a 390px visitor going from the offer through a reload at the OTP step to the plan's payment step. The existing subscribe spec still passes. Screenshots at 390px and 1440px with production's plans; no sideways scroll; hero and FAQ are in the server HTML.

**Gotchas.**
- A throwaway fixture with a mispriced representative package produced a negative saving, shown as `+-RM22.50`. The storefront now floors the percentage at 0.
- An `IntersectionObserver` misses a jump straight past a section, so the sticky button stayed on at the page end. A very large `rootMargin` makes "above the viewport" count as intersecting.
- `text-tertiary` fell to about 2:1 on the light Bumblebee, Red Giants, Emerald and Cobalt presets, so the page doesn't use it.

- The first offer was cached once for every brand, so a game hidden on a brand could still appear as an example there. OhahaStore hid nothing on 2026-11-07, so nothing showed; a test now covers it.

**Not yet seen:** the page on a real phone, the mail-app round trip in a TikTok or Instagram in-app browser, or OhahaStore itself: local has no such brand, so its panel was checked by forcing the non-primary branch with the Bumblebee theme.

## 2026-11-07 — KOL link applies its code; bank logos load up front

**Why.** 109 KOL clicks, 0 redemptions. The check found the codes work on production and end to end in e2e, but a phone customer could pay full price without noticing the code wasn't applied. Most visitors never reach checkout, so this alone won't fix redemptions. The founder also saw blank bank tiles in TikTok's browser.

**Built on `feature/kol-code-auto-apply`, into `staging`, not released.** Storefront only, no migration, no env change. A link's code applies once email and phone are in; a note under the header says the code is saved (ADR-118 2026-11-07 addendum). Bank logos are webp, unoptimized, eager, cached 30 days (ADR-130 2026-11-07 addendum).

**Verified.** Playwright: link to note to auto-apply, Remove stays removed, note stays closed, no note without a link; the checkout spec still passes. Production read-only: all four codes quote RM1.07 on RM21.55.

**Gotcha.** A failed tinker seed looked like an "invalid code" bug: `createCampaign()` needs an admin id, and the error was hidden. Prod's real codes were checked before blaming the code path.

**Not yet seen:** either change in a real TikTok or Instagram browser.

## 2026-11-08 — The proxy stops holding visitors, and the game card stops over-downloading

**Why.** The founder still felt pages load slowly. PageSpeed scored the homepage 95 and 96 on mobile, because it tests one page once, and it had no real-user data. A read-only stress test found the waits it couldn't see: see the ADR-078 2026-11-08 addendum for the measurements.

**Built on `fix/storefront-proxy-off-the-hot-path`, into `staging`, not released.** No migration, no env change. `lib/stale-cache.ts` serves an expired answer and refreshes behind it, one load per key; `proxy.ts` uses it for both reads, reads them together, and times out at 2 s. `images/` leaves the matcher. `ProductCard` has `sizes`, and an ESLint rule requires `sizes` on a `fill` Image. The storefront gains `npm test`, run in CI.

**Verified.** 8 unit tests, red first. New `storefront-proxy.spec.ts` drives the real file: a saved redirect fires, an unknown host gets 503, and an image on that host gets 200. With the old matcher put back, that last test failed 503 against 200, so it can fail. The checkout, SEO, membership and promo-link specs pass. `tsc` and `eslint` clean; a test file with a bare `fill` Image failed lint.

**Gotchas.**
- The first origin control was wrong: `api.pekangame.space/robots.txt` answered `cf-cache-status: HIT`, so it never reached the box. A unique query string forces a real origin read.
- `npx lighthouse` is blocked in auto mode, and the PageSpeed API hit its daily quota. Expanding the rows on `pagespeed.web.dev` with Playwright reads the same detail.

**Not yet seen:** the same measurements on production after release, and a refresh running behind a response on Vercel. If one never ran, the hour limit would still force a fresh read.

## 2026-11-08 — OPcache was full; cleared by hand; a full cache now shows

**Why.** While measuring the slow pages, an empty route took 340 ms straight to PHP-FPM and 1 ms inside Laravel. OPcache was on and full. Cause and decisions: ADR-066 2026-11-08 addendum.

**What ran on production.** The founder ran both, 2026-11-07 about 16:15 to 16:20 UTC. Each wrote one temp PHP file in `~`, outside the web root, ran it through the FPM socket, and deleted it.
1. A read of `opcache_get_status()`: enabled, full, 128 of 128 MB, strings 8 of 8 MB, wasted 0%, 4,520 scripts, hit rate 22.64%, 0 restarts of any kind, started 2026-11-04 06:21 UTC.
2. `opcache_reset()`: returned true. No restart; running requests were untouched.

**Before and after.**

| Measure | Before | After |
| --- | --- | --- |
| `/up`, straight to PHP-FPM | 340 ms | 17 ms |
| `/api/catalog/seo/redirects`, straight to PHP-FPM | 430 ms | 45 ms |
| Public API | about 450 ms | about 100 ms |
| Page, warm | 0.5 s | 0.2 s |
| Page after 18 s of quiet | 0.9 to 3.0 s | 0.3 to 0.5 s |
| 20 bank logos after 17 s of quiet | about 10 s | 0.7 to 1.7 s |

`/api/health` ok afterwards, no new `ERROR`. The reset doesn't last: each release adds to the cache again, which is §16 item 176.

**Built on `fix/opcache-full-is-visible`, into `staging`, not released.** No migration, no env change. `PhpCodeCache` reads OPcache inside PHP-FPM. A full cache fails `/api/health` as `php_code_cache`, and the Dashboard's System details shows size and hit rate.

**Verified.** Tests red first. A full cache fails health, a cache with room passes, and OPcache off, as in the console and the tests, never counts as full. Backend suite, admin `tsc`, `eslint` and unit tests pass.

**Gotchas.**
- Reading OPcache from the console says nothing: it is off there, and FPM's memory is its own. Timing a large file through the FPM socket showed it with no write: 40 to 47 ms against 58 ms with no cache at all, and 5 ms after the reset.
- A reload isn't free: `process_control_timeout` was 0, so the obvious one-line fix would have ended running requests. That setting goes first.

**Not yet seen:** the row on the live Dashboard, and a release clearing the cache by itself.

## 2026-11-07 — Released #733: membership page, KOL auto-apply, bank logos

**Released on the founder's go-ahead.** `main` `45561549`, box release `82375880`, CI, `deploy` and all four Vercel projects green. Ships #731 and #732, plus the docs of #729 and #730. No migration, no env change. Recorded late, in the 2026-11-08 docs audit.

**Checked after release, read-only.**
- `/api/health` ok, Horizon running, 0 failed jobs in 24 hours, no paid order undelivered. Order 133, created after the deploy, was paid and delivered.
- `/membership` loads with no console error on PekanGame and OhahaStore at phone width, with no sideways scroll. `/api/membership/offer` answers on both with the same plans.
- All 20 bank logos answer 200 as webp with a 30-day cache on the storefront. No code refers to the old `.png` files, which now 404.

**Not checked:** auto-apply and the saved note on production, because opening a KOL link records a click; a real TikTok or Instagram browser; a paid checkout.

**Seen by chance.** `/order/<a wrong slug>` shows "Page not found" with HTTP 200, not 404.

## 2026-11-08 — Item 176 on the box: FPM timeout, OPcache size, reload in the deploy script

**What ran on production.** The founder ran these in the droplet console, 2026-11-07 17:18 UTC, then edited the Forge deploy script. Exact values: ADR-066 2026-11-08 addendum.
- `process_control_timeout = 35s` in `php-fpm.conf`, was 0.
- New `conf.d/99-pekangame-opcache.ini`: `memory_consumption=256`, `interned_strings_buffer=32`, `max_accelerated_files=32531`, were 128, 8 and 10000.
- `php-fpm8.4 -t`, then a restart.
- Forge deploy script: the reload right after `$ACTIVATE_RELEASE()`, and `/up` at `--max-time 40`. The script as it stood had no reload.

**Checked after, read-only.** PHP-FPM reports all three values; `process_control_timeout` reads 35s. `/api/health` ok, Horizon running, 0 failed jobs in 2 hours, no paid order undelivered. `/up` straight to PHP-FPM 16 to 21 ms, and the public API 0.06 to 0.09 s, so the gain held through the restart.

**Not yet seen:** a release running the reload line and emptying the cache. If it doesn't, the socket reset in the ADR comes back.

## 2026-11-08 — Docs audit after release #733

**Why.** The founder asked for one after the release: nothing outdated or contradictory against the live system.

**Corrected in `prd.md`.** §14's latest release, whose "no migration" sat over a migration bullet that belonged to #723. "Not released" on three §15 rows, one of them (ADR-119) out of date since #715. Customer and KOL figures, with the fourth campaign and two missing fees. The domain list, missing `admin.` and `onboarding.`. A Digiflazz SKU count that had drifted. Item 159: OpenWA had shipped the fix, and the doc still called v0.27.1 the latest; it is now upgraded and closed.

**Fired for the first time.** The low-balance alert (ADR-115), 2026-11-07 15:59 UTC: DigiFlazz at about RM 2,375 against the RM 2,391 floor. So it left §14's "not yet seen". The log line is proven; the email's arrival is not.

**Checked and right.** The ADR index, 138 rows for 138 files, no duplicates, no last-addendum date older than its file. No broken doc link, no missing path in the guides. Stack versions, the eight required checks, API v1.5.0, region `sin1`. Payment methods, October's close at RM129.22, CS in Shadow with 9 knowledge entries, no Joki order or partner application, 3 resellers, Gamevion 0 of 71, 1 active member. No §16 item both open and closed.

**Not audited.** The text of each ADR against the code, `docs-site` content, and §6 to §9 requirement by requirement.

## 2026-11-08 — OpenWA v0.29.1: the chat list survives a restart (item 159)

**Why.** rmyndharis/OpenWA#1992, the founder's own request, ships from v0.28.0. v0.29.1 also stops a Baileys start blocking on a large store.

**Checked first.** Release notes for v0.28.0 to v0.29.1 against what we use: five API calls and three webhook events. Our session ids are UUIDs, so the new `404` doesn't apply. `message.ack` now fires for group messages, and neither webhook subscribes to it. The daemon stops on `SIGTERM`, and it can read `.env` and `data/.env.generated`.

**What ran on production.** The founder ran each step at 01:50 MYT with 0 orders in the last hour, 0 open payments and 0 notifications waiting: `scripts/openwa-upgrade.sh build v0.29.1`, daemon stopped in Forge, `switch v0.29.1`, daemon started. Backup: `~/openwa-backups/openwa-v0.27.1-20261107-1751.tar.gz` (62 MB). Rollback is `switch v0.27.1` plus that tarball.

**Checked after, read-only.** Offline 17:51:31 to 17:53:06 UTC for `reseller-bot`, 17:53:11 for `customer-support`, about 1m40s. `/api/health/whatsapp` 200, both `ready`. Laravel recorded both `ready` from the `session.status` webhook, so the webhook path works. No webhook delivery failure. Horizon and `/api/health` untouched; no process was killed by the build. The index migration ran at boot.

| Chats listed after a restart | v0.27.1 (2026-11-04) | v0.29.1 |
| --- | --- | --- |
| `reseller-bot` | not recorded | 19, 10 one-to-one |
| `customer-support` | 8, 1 one-to-one | 38, 31 one-to-one |

The 2026-11-04 row is as item 159 recorded it, without naming the session; it is shown under `customer-support` as the nearest match.

**Gotchas.**
- Auto mode refuses piped remote scripts, so the founder ran `build` and `switch` with `!`. `build` passes the 120 s command limit and carries on in the background: that isn't a failure, and running it twice would stop on "already exists".
- `API_KEY_PEPPER is not set` is a boot warning, not new (22 earlier boots). Leave it: setting it now locks out every key.

**Not yet seen:** a real message in and out on v0.29.1. Nothing has arrived at this hour.

## 2026-11-08 — Released #737: storefront speed, code cache check, docs audit

**Released on the founder's go-ahead.** `main` `dc828aee`, box release `82383059`, CI, `deploy` and all four Vercel projects green. Ships #734, #735 and #736. No migration, no env change. 0 paid orders undelivered before it.

**Measured after release, the same way as before.**

| Measure | Before the work | After |
| --- | --- | --- |
| Order page, load event, desktop | 9 to 14 s | 0.5 to 0.7 s |
| Order page, load event, phone | 4 to 6 s | 0.5 to 0.6 s |
| Page after 18 s of quiet | 0.9 to 3.0 s | 0.22 to 0.29 s |
| 20 bank logos after 17 s of quiet | about 10 s | 0.19 to 0.40 s |
| `/up`, straight to PHP-FPM | 340 ms | 18 to 21 ms |

**Item 176 closed.** The deploy output shows `Restarting FPM...` for the first time. A read of OPcache through FPM, run by the founder: started 2026-11-07 18:43:55 UTC, the deploy's moment, not full, 73 of 256 MB, strings 15.7 of 32 MB, 1,581 scripts, hit rate 99.18%. So a reload does clear it on this box, and the socket reset stays unneeded.

**OpenWA v0.29.1 proven both ways.** The founder's test message reached `cs_messages` (272) with a Shadow draft. Three notifications went out with a WhatsApp id: a status card, a voucher and a delivered receipt.

**Seen while checking, not from this work.**
- Order `PG-7JUVSOBGJWJJ` failed at DigiFlazz, `rc` 02, on First Top Up 250+250. Voucher 13 (RM17.69) was issued and spent on order 137, which delivered.
- The low-balance alert fired at 15:59, 18:33 and 18:43 UTC, and then cleared: DigiFlazz's floor went from IDR 10,000,000 to 5,000,000, and 9,533,687 is above the 7,581,286 forecast. Recovery resets the claim, so a floor moved up and down can send it twice in one day. By design.

**Gotcha.** `gh run list --limit 1` straight after a push returned the previous run, so a watch finished early. The merge guard read the real checks and held. Pick the run by `--commit`.

**Not yet seen:** a KOL link and the bank logos in a real TikTok or Instagram browser.

## 2026-11-08 — Admin ↔ Middleware switch link under the sidebar brand

**Asked by the founder.** Switching panels meant editing the URL by hand. A small link now sits under each panel's brand: "Middleware Panel" under "PekanGame Admin" (super_admin only, since the Middleware layout sends anyone else back to `/admin`) and "Admin Panel" under "Middleware Panel". It opens in a new tab (founder's choice). It first sat in a "Panels" section at the foot of the menu; the founder moved it up because the admin menu needs scrolling to reach its end. `PanelSidebar` takes an optional `switchTo`; collapsed, the link shows its icon only.

**Verified** on a local admin dev server (`:3005`, the API given `ADMIN_URL` / `SANCTUM_STATEFUL_DOMAINS` for that port because `:3000` was busy with a video render): signed in as super_admin, light and dark, expanded and collapsed. The link carries `target="_blank" rel="noopener noreferrer"`, the click opens `/middleware` in a new tab with the original left on `/admin`, and the way back works the same. Computed colour `ink-muted` on `surface` in both themes. `tsc` and `eslint` clean.

## 2026-11-08 — Item 164: Suppliers page on the ADR-104 tokens

**Built** on `feature/164-middleware-suppliers-restyle`, a pure reskin: `/middleware/suppliers` and its Create, Edit and Manage Packages modals carry no `gray-*`, `brand-*` or `white/[…]` class any more. Mapping, benchmarked on admin `/orders`: page title `text-page-title text-ink`, card title `text-section-title`, labels `text-ink-muted`, values and form labels `text-ink`, cards `bg-surface border-border`, hand-rolled inputs on the kit input's colours (`border-border-control`, `focus-ring` outline), error banner `danger-surface/ink`, the Reactivate note `info-surface/ink`, the "Not configured" pill `neutral-surface/ink`. The one layout touch: "Add Supplier" no longer wraps to two lines beside the long description (`gap-3`, `shrink-0`).

**Verified** with Playwright screenshots, light and dark, of the page and all three modals beside `/orders`; `getComputedStyle` on the title (26 px), labels and values in both themes; 390 px phone width with no horizontal scroll. `tsc`, `eslint` and `color-tokens.test.ts` pass.

**Gotcha.** A Next dev server left running across a `git checkout` threw a sidebar hydration error (the server still rendered the other branch's module). A fresh load on each branch had none: not a bug.

## 2026-11-08 — Item 164: Price Sync Center on the ADR-104 tokens

**Built** on `feature/164-middleware-price-sync-restyle`, a pure reskin of `/middleware/price-sync` and its three parts (`SyncDetailsModal`, `PendingPriceChangeSection`, `FxRateHistorySection`): 160 old classes, now none. Same mapping as Suppliers, plus table rules `divide-border` / `border-border`, the empty-state box `bg-subtle`, the "Combo — recomputed" pill `cyan-50` / `cyan-ink`, and the run errors and flags `danger-ink` / `warning-ink`. Section headings take `text-section-title`. One layout touch: "Refresh" and "Sync All Prices Now" were squeezed to three lines beside the description; the header now wraps like `/orders` (buttons stay right on desktop, drop below the text on a phone).

**Verified** with Playwright, light and dark, the full page and the Sync Details modal, and the header at 1440, 1024 and 390 px (no horizontal scroll). `tsc`, `eslint` and `color-tokens.test.ts` pass. Checked against the founder's own `./scripts/dev.sh` servers, which had taken `:3000` and `:8000`.

## 2026-11-08 — Item 164: Middleware Dashboard on the ADR-104 tokens

**Built** on `feature/164-middleware-dashboard-restyle`, a pure reskin of `/middleware` (34 old classes, now none), same mapping as Suppliers and Price Sync: page title, section titles, `surface` cards on `border-border`, inner tiles and API-call rows on `border-border`, muted text `ink-muted`, the error banner `danger-surface` / `danger-ink`.

**Verified** with Playwright, light and dark at 1440 px and light at 390 px (no horizontal scroll), against the founder's `./scripts/dev.sh` servers. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Item 164: Payment Gateways on the ADR-104 tokens

**Built** on `feature/164-middleware-payment-gateways-restyle`, a pure reskin of `/middleware/payment-gateways` and its Edit modal (33 old classes, now none), same mapping as Suppliers: the card title takes `text-section-title`, the modal's inputs the kit input's colours and `focus-ring` outline, the Configured / Not configured pills `success-*` / `neutral-*`, errors `danger-*`.

**Verified** with Playwright, light and dark at 1440 px with the Edit modal open, and light at 390 px (no horizontal scroll). `tsc`, `eslint` and `color-tokens.test.ts` pass. **Seen, not changed:** this modal and the supplier Edit modal are narrow (about 210 px of input), so placeholders cut off; that is layout, outside a reskin.

## 2026-11-08 — Item 164: Validators on the ADR-104 tokens

**Built** on `feature/164-middleware-validators-restyle`, a pure reskin of `/middleware/validators`, `ValidatorCard`, `CreateValidatorModal` and `ValidateByGamePanel` (about 80 old classes, now none). Beyond the shared mapping: the country chips and their arrow on `cyan-50` / `cyan-ink` / `cyan-600`, the text actions (Edit, Game ID Checker, Test this validator) `text-cyan-ink` with an underline on hover, Delete `danger-ink`, the dashed "Add Country" button and add form on `border-border-strong`, result pills on the `success` / `danger` / `warning` surface and ink pairs, the inline inputs on `border-border-control`.

**Verified** with Playwright, light and dark at 1440 px and light at 390 px. The local dev DB has no validator, so the cards were rendered from a mocked `GET /api/middleware/validators` (route interception, nothing written to the DB) with the add-country form open. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Item 164: Payment Methods on the ADR-104 tokens

**Built** on `feature/164-middleware-payment-methods-restyle`, a pure reskin of `/middleware/payment-methods` (42 old classes, now none): shared mapping, the fee inputs on `border-border-control` / `surface`, the active category chip `bg-cyan-600 text-on-cyan` (the kit's primary button colours), the failed test result `danger-ink`.

**Verified** with Playwright, light and dark at 1440 px and light at 390 px. `tsc`, `eslint` and `color-tokens.test.ts` pass. **Seen, not changed (layout, not colour):** at 390 px the channel table is clipped inside its card (Last Test and Actions are off to the right) and the category chips wrap.

## 2026-11-08 — Item 164: Developer / API Tester on the ADR-104 tokens

**Built** on `feature/164-middleware-developer-tools-restyle`, a pure reskin of `/middleware/developer-tools` (54 old classes, now none): shared mapping, the selected endpoint `bg-cyan-50 text-cyan-ink` (the sidebar's active look) with `hover:bg-subtle` on the rest, the Create Order note `warning-surface` / `warning-ink`.

**Verified** with Playwright, light and dark at 1440 px with Digiflazz chosen and an endpoint selected, and light at 390 px. `tsc`, `eslint` and `color-tokens.test.ts` pass. The screenshot script now signs in once and reuses the session: the fifth sign-in in a few minutes hit the login rate limit.

## 2026-11-08 — Item 164: Backups on the ADR-104 tokens

**Built** on `feature/164-middleware-backups-restyle`, a pure reskin of `/middleware/backups` (68 old classes, now none), the shared mapping only: stat cards and the table card on `surface` / `border-border`, muted labels and cells `ink-muted`, the error banner `danger-*`.

**Verified** with Playwright, light and dark at 1440 px and light at 390 px. The local DB has no backup, so the table showed its empty state; its row cells use the same classes as the header and stat cards. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Item 164: Request Logs on the ADR-104 tokens

**Built** on `feature/164-middleware-request-logs-restyle`, a pure reskin of `/middleware/request-logs` and its View modal (85 old classes, now none), the shared mapping, plus `text-ink` on the payload `<pre>` blocks: they had no text colour of their own, the gap ADR-104 found rendering black on a dark card.

**Verified** with Playwright, light and dark at 1440 px with a log's View modal open (52 local rows, payloads readable in both themes), and light at 390 px. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Item 164: Sandbox on the ADR-104 tokens

**Built** on `feature/164-middleware-sandbox-restyle`, a pure reskin of `/middleware/sandbox` and `CreateSandboxOrderModal` (about 60 old classes, now none): the shared mapping, the search box on `border-border-control` / `surface` with the `focus-ring`, the back link `hover:text-ink`. The order detail it opens reuses the admin Orders components, which are not touched here.

**Verified** with Playwright, light and dark at 1440 px (page, and the Create Test Order modal open), and light at 390 px. The local DB has no test order, so the list showed its empty state. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Item 164: Product Manager on the ADR-104 tokens

**Built** on `feature/164-middleware-product-manager-restyle`, a pure reskin of `/middleware/product-manager` and its Link Category, Promote and Repoint modals (about 150 old classes, now none): the shared mapping, the group search and the in-group search on `border-border-control` / `surface` with a cyan focus, the three group tabs on `/orders`' own active style (`border-cyan-600 text-cyan-ink`, `hover:text-ink` on the rest), the back link `hover:text-ink`.

**Verified** with Playwright, light and dark at 1440 px: the group list (21 local groups), a group's Available Packages tab, and the Link Category modal; light at 390 px. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Middleware dialogs get a width; Payment Methods chips stop wrapping

**Found during item 164.** A `DialogPopup` with no width class sizes to its content, so the supplier Edit modal and the Payment Gateway Edit modal shrank to about 210 px of input and cut every placeholder, while Manage Packages stretched to about 950 px around its one long note. Fifty-seven dialogs in the admin already pass `w-full max-w-*`; ten did not, seven of them under `/middleware`.

**Fixed** on `fix/middleware-modal-and-table-layout`: the supplier Create, Edit and Manage Packages modals take `max-w-lg`; the Payment Gateway Edit modal and the Activate / Deactivate / Delete / backup confirms on the Suppliers and Backups pages take `max-w-md`. On Payment Methods the category chips no longer break "E-Wallet" over two lines (`flex-wrap`, `whitespace-nowrap`).

**Corrected claim.** The Payment Methods table at 390 px was not clipped, as an earlier entry said: the DataTable's own container scrolls sideways (356 px wide, 600 px of table) and the Test button is reachable by a swipe, the same as admin `/orders`.

**Verified** with Playwright: dialog widths 512 / 448 px at 1440 (inputs 474 and 410 px, from about 210), 326 px at 390; every chip 32 px tall at 390. `tsc` and `eslint` clean. **Left:** the four dialogs without a width outside `/middleware` (admin Resellers, admin Suppliers, Affiliates, Partner Applications).

## 2026-11-08 — `DialogPopup` gets a default width

**Why.** The entry above fixed the seven width-less dialogs under `/middleware` one by one; the cause is the kit itself, where a `DialogPopup` with no width class sized to its content. The founder asked for the fix at the source so a new dialog can't repeat it.

**Built** on `fix/dialog-popup-default-width`: `admin/src/components/ui/dialog.tsx` now defaults to `w-full max-w-md`. A caller's own `max-w-*` still wins (`cn` runs tailwind-merge). The portal copy was regenerated with `node scripts/sync-shared-files.mjs`; the portal uses no `DialogPopup` today, so no portal screen changes. Affected in the admin: the four width-less dialogs left outside `/middleware` (Resellers: Deactivate, Change tier, Delete tier; Suppliers: Reply SLA, Deactivate; Affiliates: Deactivate, Delete, Delete tier; Partner Applications: Approve / Decline / Delete), now 448 px instead of content width, and the Request Logs View modal, which passed `max-w-2xl` without `w-full` and now opens at 672 px instead of about 310 px, so payloads read without wrapping.

**Verified** with Playwright at 1440 and 390 px: each of those dialogs 448 px (Request Logs 672 px), 326 px on a phone; a dialog with its own width keeps it (Repoint `max-w-lg` 512 px, Promote `max-w-md` 448 px). `tsc` for admin and portal, `eslint` clean.

## 2026-11-08 — Admin Orders components: the last old colour classes

**Built** on `style/orders-components-tokens`, the same pure reskin as item 164 for the three admin Orders components the Middleware Sandbox reuses: `DeliveryLogsTable`, `OrderDetailCards` and `ResendDeliveryModal`. They were already on `ink` / `surface`; the cards, table rules and Resend option boxes still drew `border-gray-*` / `divide-gray-*` with `dark:` pairs, now `border-border` / `divide-border`. The negative profit figure and the Resend error banners move to `danger-ink` / `danger-surface`, and the Resend warning banner to `warning-surface` / `warning-ink` (its dark text had been `orange-400`).

**Verified** with Playwright, light and dark, on a failed order's detail page (cards and Delivery & Activity Logs). The Resend modal could not be opened locally: every failed order in the dev DB is already compensated, so the button is hidden; its change is borders and banners only, with the mapping checked on the other pages. `tsc`, `eslint` and `color-tokens.test.ts` pass.

## 2026-11-08 — Released #755: middleware restyle, panel switch link, dialog widths

**Released on the founder's go-ahead.** `main` `261345ca`, box release `82402542`, CI (all jobs) and `deploy` green, Vercel production rebuilt admin and portal from that commit (storefront and docs skipped by their ignore step, as intended). Ships #738 to #754: item 164 (#740 to #751), the panel switch link (#739), the middleware dialog widths and Payment Methods chips (#752), the `DialogPopup` default width (#753) and the admin Orders detail components (#754). Frontend only: no backend change, no migration, no env change. 0 paid orders in flight before it.

**Checked after release.** `/api/health` ok, `php_code_cache` true; `/api/health/whatsapp` 200; storefront, admin, portal, docs and onboarding all 200; the box's `current` at `261345c`; 0 paid orders in flight.

**Gotcha.** Thirteen page PRs that each appended a build-log entry would conflict with each other at every merge and re-run CI each time. Moving the entries to one docs PR left the page PRs touching disjoint files, so they merged in any order on their first green run.

## 2026-11-08 — ADR-139 proposed: reseller milestone rebate and automatic refund (docs only)

The founder reopened item 161. Asked why they won't switch, agents said our price is about the same as their leader's (both at the floor). They proposed a rebate themselves: reach a monthly milestone, claim it, credited to Purchase Balance, "like a battle pass".

**Decided with the founder:**
- A monthly ladder (RM500 to RM20k to start), with a fixed RM reward per step that is set per tier.
- The reward is funded from a share of our own actual profit, rising from 10% to 35%. We keep at least 65%, and a 50% hard ceiling sits in code.
- The reseller claims every step in the portal only.
- Claims are open until the end of the next month.
- Unspent rebate is forfeited at account closure.
- Tier changes take effect on the 1st.
- The ladder is changed only with MFA, effective next month.
- The automatic refund is only for a supplier-confirmed Failed. Tier SSS is the one at the leader's price.

**Code trace:** three read-only forks (pricing; ledger; readers and accounting), with the top findings re-checked in code. It found:
- Closure would have cashed out rebate credit.
- A `wallet_topup` row reads as bank cash in the Register.
- No profit report or month-close line sees a wallet credit.
- Delivery rewrites `platform_profit` from real cost. Production has a delivered wallet order at −13 sen.
- Splitting the wallet into two ledger accounts would touch about 26 balance readers. Unspent rebate is therefore derived by replaying the ledger instead.

**Production, read-only:** 3 resellers, 1 buying (Tier SS, RM446.56 sales / RM12.69 profit to date). 4 failed wallet orders and 4 manual refunds (RM430.04). 0 late contradicting supplier results in 138 orders.

**Grill (three rounds, 18 questions) and simulation, same day:**
- **Simulation:** read-only on production through `OrderPricingResolver::resolveResellerWallet()`.
  - 9 of 11 delivered wallet orders reproduce their selling price exactly.
  - Actual profit is 94.56% of formula profit, which is real-cost drift.
  - Repricing 100 delivered orders shows no rounding loss at any tier.
  - So the ladder top share went from 35% to 32% under a 35% cap. We keep 70% at RM10k and 68% at RM20k.
- **Final stress test, eight findings folded in:**
  - one entitlement function, so an early cut self-heals and is never "claim late, get more";
  - tier change history, so finalise reads the right tier;
  - the claim deadline is checked by date;
  - the refund sweep skips sandbox orders and closed resellers, which `settle()` refuses;
  - a `WalletEntryType` enum makes the unspent-rebate replay exhaustive;
  - step notifications come from a scheduled task, not the money path.
- **Accepted.** The accountant confirms the accounting decisions before PR 3.
- **Accountant review, same day.** The accountant confirmed the treatment: a revenue reduction recognised at reach; a claim moves the liability to Purchase Balance; revenue is recognised on use. Two changes:
  - an unclaimed reward that expires reverses the revenue reduction rather than being breakage;
  - the open month's rebate line is live from `RebateEntitlement` rather than provisional.

  Added:
  - versioned programme terms, accepted at the first claim;
  - per-row calculation inputs and a CSV export, for income tax.

  The founder confirmed there is no marketing obligation and that the business charges no SST (a scope check with a tax agent is company-level, not a gate). ADR-139 addendum; PR 3 unblocked.
- **Programme terms version 1 approved by the founder** and recorded verbatim in the ADR-139 addendum. Clause 2 was aligned with mid-month claims and the monthly cap. Clause 7's notice promise is enforced in code: a ladder version must be saved at least 7 days before its month, and saving it notifies every eligible reseller (portal banner and bot).

## 2026-11-08 — ADR-139 PR 1: automatic refund of a Failed wallet order

Branch `feature/auto-refund-failed-wallet-orders`, into `staging` (not released).

**Shipped:**
- `app:refund-failed-wallet-orders` runs every minute (`CRITICAL`, `wallet-order-auto-refund`). It settles each uncompensated Failed wallet order through `OrderSettlementService::settle()`, with the system as actor.
- It reuses `Order::needsAction()`. It skips sandbox orders, closed resellers (which `settle()` refuses) and orders with a late supplier Success.
- Each order is isolated, and an email goes out on the third failed run.
- `settle()` accepts a null actor for wallet orders only. The `wallet_refund` row now records `created_by`.
- `finalizePendingDelivery()` emails every admin on any late contradicting Success.

**Found while building:** a Success arriving after Failed but before the sweep would have been refunded on top of a possible delivery. It is now skipped and alerted (ADR-139 PR 1 addendum).

**Tests:**
- 7 new, using a sqlite trigger for a real failure inside `settle()`.
- Full suite: 3,837 passed.
- The concurrency suite was not run: no locking changed, and `settle()`'s lock is already proven by `RefundToWalletConcurrencyTest`.
- Production has 0 uncompensated Failed wallet orders (all 4 refunded by hand), so the first run after release refunds nothing old.

## 2026-11-08 — ADR-139 PR 2: wallet tier changes take effect on the 1st; markup fixed per tier

Branch `feature/reseller-tier-from-the-1st`, into `staging` (not released).

**Shipped:**
- `reseller_wallet_tier_changes`, backfilled with each reseller's current tier. The local dev DB has 1 row for 1 tiered reseller after a plain `migrate`.
- `ResellerTierChangeService` is the one writer. A reseller's first tier is immediate. A later change waits for the next 1st (KL); a new choice replaces it and the current tier cancels it.
- An hourly `CRITICAL` `app:apply-reseller-tier-changes`.
- The admin list shows "→ Tier X from 1 Dec 2026". The Change Tier dialog says when the change takes effect.
- A tier's markup is fixed after creation: the API answers 422 with guidance, and the admin edit form disables the field. The founder chose this over hard-coding five 1–5% tiers.
- A tier that a pending change points to can't be deleted.

**Gotcha:** the sqlite `date` cast stores a time, so a string `<=` on `effective_on` missed midnight on the 1st. The comparison uses `whereDate`. Caught by a test pinning 23:59 and 00:00 KL.

**Verified:**
- `php artisan test`: 3,844 passed. Two old tier tests that edited markup now assert the refusal.
- Admin: `tsc`, lint, 22 unit tests and a build.
- Browser, on a local built admin and backend with a throwaway admin, deleted afterwards:
  - scheduled Scenario Reseller → Tier SS and saw it pending until 1 Dec 2026;
  - the Edit Tier form shows markup disabled with the note;
  - cancelled the test change by choosing the current tier, leaving 0 pending rows.
- Fixed an outdated "direct FK assignment" line under Wallet tiers.

## 2026-11-08 — ADR-139 PR 3a: rebate core (ladder, entitlement, claim)

Branch `feature/rebate-core`, into `staging` (not released). It changes no live behaviour: production has no ladder version, and nothing calls the claim yet.

**Shipped:**
- Ladder versions with notice and on-paper ceiling validation.
- `RebateEntitlement`, the one function every amount comes from.
- `RebateClaimService`: claims in order, pays `min(ladder at k, cap) − paid`, accepts terms once per version, and refuses after the window, for an inactive or ineligible account, or for a login of another account.
- `WalletEntryType` across all wallet writers.
- `wallet_rebate` added to the ledger dedupe backstop.

**Build decisions** (ADR-139 PR 3a addendum): the ladder grid is JSON (5 tables, not 6); claims go in order; the master switch is the ladder itself.

**Verified:**
- `php artisan test`: 3,858 passed (14 new).
- On MySQL, `RebateClaimConcurrencyTest` gives one credit from two simultaneous claims. `RefundToWalletConcurrencyTest` and `OrderSettlementConcurrencyTest` still pass after the dedupe-key rebuild.
- Full local concurrency run: 45 of 49 passed. The 4 errors are `BackupRestoreMysqlTest`, which needs `mysqldump`; that tool is not installed on this machine but is in CI's `backend-concurrency` job.
- Local dev DB migrated with a plain `migrate`.

**Gotcha:** the docker MySQL still held the `llm_report_*` views from an earlier killed run (backend AGENTS gotcha 8). Dropped them before the run.

## 2026-11-08 — ADR-139 PR 3b-i: rebate month end and the closure forfeit

Branch `feature/rebate-month-close`, into `staging` (not released). It is inert until a ladder version exists.

**Shipped:**
- `RebateMonthService`: finalise writes available rows and the adjustment row, and alerts on a cut, an adjustment or an overpayment. Expire dates each row at its deadline.
- Two daily `CRITICAL` tasks.
- Claims of finalised and adjustment rows.
- `UnspentRebate`, the ledger replay, which fails closed on an unknown type.
- Closure forfeits unspent rebate, refunds only the rest, and lapses unclaimed rewards.
- `close-check` returns the refund. The admin close modal shows it, with the forfeited part explained.

**PR 3b is split in two** (ADR-139 addendum). 3b-ii carries the accounting lines together with their admin display.

**Verified:**
- `php artisan test`: 3,865 passed (7 new).
- `ResellerClosureConcurrencyTest` and `RebateClaimConcurrencyTest` pass on MySQL.
- Admin: `tsc`, lint and 22 unit tests pass.
- Local dev DB migrated.
- Browser, on a local build with a throwaway admin deleted afterwards: the close modal shows "Balance to refund" from `refund_sen`.


## 2026-11-09 — ADR-139 PR 3b-ii: rebate accounting lines and the month-close gate

Branch `feature/rebate-accounting`, into `staging` (not released). It is inert until a ladder version exists, and no ladder can exist before PR 4.

**Shipped:**
- `RebateLiability`: the revenue reduction, breakage and payable. A month not finalised yet is live, through `RebateMonthService::liveTotalSen()`. That method shares finalise's reseller set and skip rule, so finalising moves no figure.
- Monthly Summary: "Less: reseller rebates" (subtracted in operating profit) and "Reseller rebate breakage" (added).
- Cash Position: the rebate payable claim.
- Reports profit Bridge: both rows.
- A month cannot close while its ladder month is not finalised.
- Admin: definitions for both lines, the cash-equation row and the Bridge rows.

**Found in the code trace, fixed here:** making a reseller eligible again after its month was finalised let a claim add a new row to that month, which may already be closed (invariant 2). A finalised month now takes no claim for a step finalise did not write.

**Moved to PR 4** (ADR-139 2026-11-09 addendum): decision 24's rebate line in Reports' profit totals, export and channel split; the Customer Analytics and Report Assistant labels; the notify tasks. The founder's answers on PR 4's three open points are recorded in the same addendum.

**Verified:**
- `php artisan test`: 3,874 passed (9 new).
- `RebateClaimConcurrencyTest` passes on MySQL.
- The new `FinancialScenario` step: the October gap does not move when a ladder starts, a step is claimed, the account closes with rebate unspent, or the month is finalised; the Bridge has nothing unexplained.
- Admin: `tsc`, lint and the unit tests pass.
- Browser, on a throwaway sqlite backend and admin deleted afterwards:
  - the Summary shows "Less: reseller rebates RM 6.00";
  - September's cash equation shows "Reseller rebates earned, not claimed yet RM 6.00", with the envelopes RM 6.00 lower;
  - the Reports Profit bridge shows the "−" rebate row;
  - the close is blocked with the rebate message until finalise runs.
- No migration in this PR.

**Gotcha.** The first scenario run expected a 25 sen reward and got 21: the scenario reseller's October profit is 43 sen, so the 50% cap applied. That is correct behaviour; the test's rewards were lowered below the cap.

**Same day, a review before PR 4.** The founder asked whether the rebate's money logic and code met our bar before PR 4 started. Three read-only forks ran, one per layer (AGENTS.md money-critical review). None found wrong money; I verified each finding against the code before fixing it. Fixed test-first in the same PR (#762), details in the ADR-139 2026-11-09 addendum, item 6:
- A ragged ladder could make a column fall to 0 (reachable only once PR 4's editor exists).
- A late expiry run could date reversals into a closed month. Month close now also waits for expiry.
- A claim at midnight could put the payable and the balance in two months. Both now take the ledger row's instant.
- Hygiene: one home for the claim deadline; month close asks the rebate module; constructor injection; no repeated claimed-sum query; a `ponytail:` scale note; the wallet-balance text.

Read-only production check: wallet ledger types are only `wallet_topup`, `wallet_debit` and `wallet_refund`.

`php artisan test`: 3,877 passed (3 new). The MySQL concurrency tests for rebate and closure pass. Admin `tsc` and lint pass.

## 2026-11-09 — ADR-139 PR 4a: rebate admin and portal API, bot messages

Branch `feature/rebate-api`, into `staging` (not released). PR 4 is split in three (4a API, 4b admin screens, 4c portal screens; ADR-139 addendum). Nothing reaches resellers yet: no ladder can be saved without 4b's screen, except by a super admin with MFA calling the API directly.

**Shipped:**
- Admin endpoints: ladders (list, plus save behind the step-up, which sends the notice), month view, CSV export, and an eligibility switch behind the step-up with a recorded reason.
- Portal endpoints: the Rebate page data, with the reseller's own tier only and no share, and the claim.
- Rebate detail on statement lines.
- `RebateNotifier` and the `rebate-progress-notify` task (`ROUTINE`, every 10 minutes).
- The `reseller_rebate_eligibility_changes` table.

**Found while building:**
- `SendCustomerWhatsAppJob` sent every bot-session message through `SupplierGroupNotifier::prepare()`, which skips anything without an order, so rebate messages would never have been sent. It now routes by event.
- The `dedupe_key` backstop applies only when `reason` is null, so the statement label is read from the milestone row rather than stored as a reason.

**Gotcha:** a Pint run given the whole `app/` folder reformatted about 30 unrelated files. I reverted them before committing; run Pint only on changed files.

**Verified:**
- `php artisan test`: 3,888 passed (11 new).
- Local dev DB migrated.
- A live check with `curl` on a throwaway sqlite backend (deleted afterwards): the page, the terms refusal, a claim (+RM1.00), a repeat refused, the statement detail, and 401 without a portal login.

**For the founder:** the three draft bot messages are in the ADR-139 PR 4a addendum, item 4.

## 2026-11-09 — ADR-139 PR 4b: rebate admin screens and the Reports rebate line

Branch `feature/rebate-admin-screens`, into `staging` (not released). The founder approved the three bot messages as drafted. A ladder can now be saved from the panel, behind the MFA step-up; nothing reaches resellers until the first one is saved.

**Shipped:**
- Admin → Reseller Rebate:
  - Ladder tab: the next and in-force versions, the no-column warning, all versions, and the New version dialog (effective date, ceiling flag, step-up).
  - Month tab: cards, standings, rows and Export CSV.
- Resellers: a Rebate button for eligibility (reason and step-up required) and a "rebate off" marker.
- Wallet history: rebate labels.
- Reports: a rebate line on the summary, the wallet channel, the CSV and the PDF; owner profit is labelled as before rebates.
- Customer Analytics and the Report Assistant prompt: profit labelled as before rebates.

**Found in the browser check:** a live month's "Waiting to be claimed" read only finalised rows and showed RM0.00 while a step was unclaimed. It now uses entitlement minus claimed, the payable's own figure.

**Gotcha:** the admin's own unit test refuses a `JSON.stringify` body passed to `apiFetch`, which encodes the body itself.

**Verified:**
- `php artisan test`: 3,890 passed (2 new, plus one new assertion).
- Admin: `tsc`, lint and 22 unit tests pass.
- Browser (Playwright, throwaway backend and admin deleted afterwards): ladder page, editor, month view, CSV, eligibility dialog, wallet label and Reports note. Saves answered `mfa_not_enabled` for the MFA-less throwaway admin, as designed; the request payload was correct.

## 2026-11-09 — ADR-139 PR 4c: rebate portal screens

Branch `feature/rebate-portal-screens`, into `staging` (not released). This completes ADR-139's build. Nothing reaches a reseller until the founder saves the first ladder, and that waits for this PR to merge.

**Shipped:**
- Portal → Rebate (`/rebate`, in the reseller nav under Orders & money):
  - the notice for a new table;
  - unspent rebate;
  - this month and last month, each with purchases counted, progress to the next target, and every step with its reward and state;
  - Claim buttons in step order, plus "Claim all";
  - the terms dialog on the first claim;
  - reward history and the programme terms.
- Dashboard: a Rebate card showing "RM X more to reach RM Y" and a Claim button with the count, which also carries the new-table notice. It loads on its own, so a rebate error never blanks the dashboard.
- Statement: `wallet_rebate` is labelled "Rebate" with its step and month, and `wallet_rebate_forfeit` is labelled "Rebate forfeited".
- Backend: the portal history rows now carry `threshold_sen`, so a history line reads like its statement line.

**Verified:**
- Rebate tests: 45 passed (one new assertion).
- Portal: `tsc`, lint, build and 22 unit tests pass (`rebate.test.ts` is new, and `format.test.ts` gains the rebate labels).
- Browser (Playwright, on a throwaway sqlite backend and the portal dev server, both deleted afterwards). Seeded with one SS reseller, a 4-step ladder from October, a new table from December, October finalised at RM1,600 and November at RM2,000:
  - the first claim opened the terms and sent `accept_terms: true`;
  - "Claim all" sent steps 1 and 2 in order;
  - the second claim did not ask for the terms again;
  - unspent rebate reached RM7.00;
  - the statement labels were right;
  - checked in light and dark, and at 390px with no horizontal overflow.

## 2026-11-09 — ADR-139 money review: no wrong money; three small fixes

The founder asked whether rebate profit, accounting and ledger are right. Three read-only forks ran in parallel (entitlement/claim/ledger, accounting, downstream readers). Each simulated through the real services on a throwaway sqlite DB.

**Found no wrong money.** Proven with numbers:
- an early capped claim pays itself back, and finalise writes an adjustment;
- double claims are blocked, and claims must go in order;
- closure forfeit + closure refund = balance;
- over three months, Σ reduction = Σ claimed, and the payable rolls forward exactly and equals Cash Position;
- the cash equation does not move;
- operating profit = profit − rebate + breakage, and the Bridge's unexplained difference stays 0;
- a claim at 00:00 KL lands in the right month;
- no reader counts a rebate as a cash top-up, a CHIP payment or a receipt.

**Accepted risks, unchanged** (ADR-139 by design):
- an overpayment against the final cap after a negative-profit order is not clawed back; admins get an email;
- turning eligibility off is final for a month that has ended.

**Fixed, branch `fix/rebate-report-labels`:**
- The Reports "Before reseller rebates" note now says which months count: each month whose 1st is in the range, less lapses. A range such as 2–30 Nov shows RM0 by design.
- Partners tab: "Reseller rebates, net of lapsed rewards". The figure can be negative.
- Transaction Register: rows for a rebate claim (`reseller_rebate`, with its step and month) and a closure forfeit (`reseller_rebate_forfeit`). Before, the year-end record had no trace of either. `RebateRegisterTest` covers it.
- `RebateLiability::payableSen`: a `ponytail` note. For an open month it uses entitlement as of now, which is exact for every reader today (month-end only).

**Gotcha:** `RebateFixtures::delivered()` writes no `paid_at`, so any test that reaches the register's `orderRecognitionRows` must set one. Real orders always have one.

**Verified:**
- `php artisan test`: 3,891 passed.
- Admin: `tsc`, lint and 22 unit tests pass.
- Pint is clean.

## 2026-11-09 — ADR-139 decision 46: ladder simulation re-run

The re-run happened before the first ladder is saved. Result: decision 3's grid is used as is. Numbers are in the ADR-139 addendum.

**Production, read-only:**
- Nothing new since 2026-11-08: 11 delivered wallet orders, none in November, and every month below RM500.
- SS drift is 97.6%, so the 94.56% design figure stays.

**Grid through the real `RebateEntitlement`** (a scratch test on sqlite, deleted afterwards):
- At 94.56% drift, none of 30 tier/step points is cut, and we keep 66.2–94.5%.
- At 90% and 85% drift, the 35% cap cuts the top steps and holds us at ≥ 65%.

**Gotcha:** on `main`, `monthBounds()` lives on `MonthlyAccountingSummaryService`, not `RecognisedRevenue`. A production script written against staging failed on it first.

**#765 (portal screens) and #766 (review fixes) were merged to `staging`.**

## 2026-11-10 — Cyber Bumblebee dark: the "Bumblebee Dark v3" palette

Branch `feature/bumblebee-dark-v3-palette`, into `staging`. The founder sent a Figma redesign of Bumblebee dark and asked for its colours only; layout, borders and shadows are unchanged. `tokensDark` in `storefront/src/lib/theme-presets.ts` was changed and synced to the portal copy. Affects PajoStore and FixFast Demo (production branding, read-only); PekanGame stays on Digital Architect light. Decision and deviations: ADR-113 2026-11-10 addendum. DESIGN.md's Tinted-Surface Rule names the exception.

**Constraint found:** `--color-ink` is both the 2px border and the bottom-nav pill whose labels are `surface`. A hairline-dark ink (v3's 8% white) would put the labels at 2.4:1, so ink is `#8C8983`.

**Verified** (throwaway e2e backend with the primary brand on Bumblebee dark; production storefront build on :3011; both deleted afterwards):
- Before and after screenshots of home, order and track order, at 1440 and 390. Layout is identical and there is no horizontal overflow.
- Measured with `getComputedStyle`: heading 15.8:1, muted 7.0:1.
- Computed: bottom-nav active label 5.4:1 (was 4.8). Inactive label 2.9:1 (was 2.7), below 4.5 before and after.

**Then the bottom nav** (founder reviewed the mobile screens and approved it):
- What was wrong: the grey `ink` pill looked off on charcoal, and the More drawer's backdrop lightened the page.
- The fix: `BottomNav` now reads `nav` / `on-nav` / `on-nav-muted` / `scrim`. Their defaults are the old ink and `surface`.
- Bumblebee dark: a charcoal pill, the active label in yellow (11.3:1), the inactive labels at 7.0:1, and a black scrim.
- Regression check with `getComputedStyle` on each preset: Digital Architect light and Bumblebee light are identical to before (6.32 / 15.64 and 6.52 / 16.18).
- Red Giants dark is unchanged (2.69 / 4.55). The same four tokens would fix it and the other dark presets.

**Gotchas:**
- A `git worktree` with a symlinked `node_modules` fails `next build`, because Turbopack refuses a `node_modules` outside its root. Build in the real checkout instead.
- Switching a throwaway brand's preset needs `.next/cache/fetch-cache` cleared and both servers restarted; this is the "scripted loop did not switch" mystery in the verification recipes. In zsh, pass `${=t}` to split a "preset mode" pair; a plain `$t` writes one bad value, which the storefront's schema check rejects, so it falls back to the default.
## 2026-11-10 — Release #769: ADR-139 reseller rebate and the Bumblebee Dark v3 palette

The founder asked for it. `staging` → `main`, merge `aac82832`, carrying #756–#768.

**Pre-release checks (production, read-only):**
- 5 new migrations;
- `ledger_entries` holds 267 rows, so the `dedupe_key` rebuild is instant;
- 0 failed wallet orders would be picked by the auto-refund sweep (the 4 Failed are already refunded);
- no pending migrations; health 200.

**CI incident:**
- The `main` run's `backend-concurrency` died after 50 minutes with "The hosted runner lost communication with the server". It was a GitHub runner failure: the same code passed on `staging` 20 minutes earlier, in 19 minutes.
- `deploy` was skipped as a result. The backend stayed on the old release (`/api/reseller-portal/rebate` answered 404) while Vercel had already deployed the frontends from `main`. No money was at risk: no ladder existed and no claim was possible.
- `gh run rerun --failed`: concurrency passed in 15 minutes and `deploy` succeeded.
- The workflow has no `timeout-minutes`, so a hung job would hold a deploy for up to 6 hours. A 30-minute limit is proposed.

**Checked after release (production, read-only):**
- `current` is `aac8283`. The 5 migrations ran in batch 69.
- `reseller_wallet_tier_changes` backfilled 3 rows (resellers 1, 2, 3 on tiers 4, 1, 5).
- `dedupe_key` includes `wallet_rebate`, and its unique index is present; 267 ledger rows, unchanged.
- 0 ladders and 0 milestones; all 3 resellers are eligible.
- Scheduler: `refund-failed-wallet-orders` (every minute), `apply-reseller-tier-changes` (hourly), `expire-rebate-rewards` 16:05 UTC and `finalize-rebate-months` 16:10 UTC (00:05 and 00:10 KL), `notify-rebate-progress` every 10 minutes.
- `/api/health`: ok (database, queue, Horizon, scheduler). `/api/reseller-portal/rebate` answers 401 (live).
- The laravel.log errors are all from before the release: 9 Nov 03:38 memory exhaustion (admin user 2) and a 13:02 Plunk 422.
- Storefront: pajostore.com serves `--color-surface: #111113` and `--color-nav: #18181B`; ohahastore.com (Bumblebee light) still `#fff8e1`. The Vercel production deployments for admin, portal and storefront are on `aac8283`.

**Next:** the founder saves the first ladder by 24 Nov (KL) for 1 Dec, then announces it to agents.

**Separate findings:**
- The 9 Nov dependency audit lists 7 advisories in 4 Symfony packages (for example `symfony/http-foundation`, `symfony/filesystem`).
- A memory-exhaustion error hit an admin request on 9 Nov at 03:38.

## 2026-11-10 — Release follow-ups: report date bounds, CI timeout, Symfony advisories

Branch `fix/release-followups`, into `staging`. These are the three findings from the #769 release check.

1. **Production memory exhaustion (9 Nov 03:38 UTC, four times in 45 s, admin user 2).**
   - nginx's error log names the request: `GET /api/reports/trend?from=0002-10-01`, a year typed half-way into the date filter.
   - The trend zero-fills one row per day, so it tried to build about 740,000 rows and ran out of the 512 MB limit.
   - `ReportService::dateRangeFromDates()` is the one parser behind 12 admin date filters (Reports, Orders, Transaction Register, supplier transfers, Joki, Campaigns, request log, customer analytics, settlement reconciliation). It now accepts only a strict `Y-m-d` between 2020 and 2100. Anything else is a 422 keyed by the field.
   - `ReportDateRangeBoundsTest` is new. Its HTTP case reproduced the crash before the fix: the test process died silently.
2. **CI:** `backend-concurrency` gets `timeout-minutes: 40`. It normally takes 14–26 min; GitHub's default limit is 6 h.
3. **`composer audit`** had failed on `main` since 9 Nov: 7 advisories in `symfony/filesystem`, `http-foundation`, `http-kernel` and `routing`. Those four were updated with their dependencies, all patch releases within 8.1 (for example `http-foundation` 8.1.9 → 8.1.11). The audit is now clean.

**Verified:** `php artisan test` 3,893 passed; Pint is clean; `composer audit` reports no advisories.
## 2026-11-10 — CS knowledge: the Merge modal opens on the entry the AI suggested (ADR-136)

Branch `fix/cs-merge-suggested-entry`, into `staging`. Admin only.

**Found (founder, while reviewing suggestions).** A suggestion row said "Looks like entry #8: consider Merge". But the Merge modal's dropdown showed no numbers and always opened on the first approved entry (#9, the membership entry), so the founder couldn't tell which entry the AI meant. The modal never read `ai_entry_id`.

**Checked first (prod, read-only):** all 11 earlier merges that had an AI match went into the matched entry. Nothing was merged into the wrong entry.

**Fixed:**
- `MergeSuggestionModal` now starts on `ai_entry_id` and marks it "(suggested)". Every option shows `#id`.
- "New way of asking" starts from the AI's cleaned question, falling back to the first line of the raw message as before. The raw message was a chat line like "ok fhm2 tq ah".
- The row hint names the entry: "Looks like entry #8 (Order status: Boleh tolong check order saya?)".

**Verified:** `tsc` and `eslint` pass. Not checked in a browser.

## 2026-11-10 — Storefront dark theme: modal backdrops dim the page; payment logos on a white plate (ADR-113)

Branch `fix/storefront-dark-readability`, into `staging`. Storefront only. The founder reported both from the Bumblebee Dark v3 storefront.

1. **The modals blended into the page.** All four storefront modals used `bg-ink/50` as the backdrop: GameInfo (the "How to Buy" notes), MembershipTransition, RateOrder and Review. Under the Light-Ink Rule a dark preset's `ink` is the light stroke #8C8983, so the backdrop lightened the page to mid-grey instead of dimming it. ADR-113's 2026-11-10 addendum had already given the More drawer the `scrim` token for this reason; the modals were missed. They now use `bg-scrim/50`. In a light preset `scrim` is `ink`, so nothing changes there.
2. **Bank and DuitNow logos were hard to see.** These logos are drawn for white, and the tiles take the theme's dark surface. In `PaymentChannelPicker` each FPX bank logo and each channel icon now sits on a white plate inside its tile. The tile keeps the theme's border, hover and selected colours. This is the same plate the homepage payment cards already use.

**Verified (e2e harness, Bumblebee dark and light tokens injected, screenshots):**
- Dark backdrop computes to `oklab(0 0 0 / 0.5)`; light is unchanged (ink at 50%).
- Every bank logo is readable on dark. The selected tile still shows its yellow border.
- Contrast in the notes popup on dark (unchanged colours, now on a dimmed page): description #A6A39B on #111113 7.5:1, note text on the box 10.8:1, the heading 7.8:1.
- `tsc` and `eslint` pass.

3. **The other dark presets.** Red Giants, Emerald and Cobalt set no `scrim`, so their dark mode still fell back to their light-grey `ink`. Each `tokensDark` now sets `--color-scrim: #000000` (the founder's go-ahead). Only popup backdrops change, in dark mode only: the four modals and the More drawer. No brand on prod uses these presets in dark (read-only: Bumblebee dark 2, Bumblebee light 1, default light 1). The portal's copy was regenerated with `sync-shared-files.mjs`.

**Not changed:** the `neo` shadows are a fixed navy (`rgb(25 25 47)`), which shows as a dark-blue block behind a modal on a dark preset. The founder didn't raise it.

## 2026-11-10 — Horizon: run broadcasts off the long-job lanes; wait thresholds fixed; every failed broadcast logged (ADR-047, ADR-048)

Branch `fix/horizon-wait-keys`, into `staging`. Backend only.

**Alert (founder's email, 2026-11-10):** "redis-long:price-sync long wait, 149s".

**Checked first (prod, read-only):**
- Every queue was empty, with no failed job in 24 h.
- The 16 price syncs in the last 8 h all succeeded, each taking 160–208 s.

**Cause:**
- `PriceSyncRunUpdated` broadcast on the `price-sync` queue. That lane has one worker, and it is busy with the sync job that triggers the broadcast, so the "running" update waited out the whole ~3-minute sync. This was traced in code, not seen on screen: the admin Price Sync card could not show a run live. `BackupRunUpdated` did the same on `backups`.
- The wait alert fired at 60 s, not 300 s. `horizon.waits` is keyed by `connection:queue`, both supervisors run on `redis-long`, and the keys said `redis:`. K-4 (orders-combo) was the same slip.

**Fixed:**
1. Both run broadcasts are queued on `default`, beside `OrderStatusUpdated`. A one-worker lane now holds only its own run jobs.
2. The waits keys are now `redis-long:price-sync` and `redis-long:backups`, at 300 s. Only a run queued behind another run can wait there now.
3. `LogFailedBroadcastJob` logs a failed `BroadcastEvent` on any queue. Its list (orders, price-sync, backups) had drifted: `OrderStatusUpdated` broadcasts on `default`, so a failed push to a customer's live order page was never logged.

**Guards:**
- `HorizonQueueCoverageTest` fails when a `waits` key matches no supervisor lane, and when any broadcast event is queued off `default`.
- `LogFailedBroadcastJobTest` covers a failure on `default`.
- All three were red before the fix.

**Verified:** `php artisan test` 3,897 passed; Pint is clean on the changed files.

**Finding, not changed:** a price sync takes 160–208 s against the supervisor's 300 s timeout. The `ponytail` note in `config/horizon.php` names a bulk upsert once a sync passes ~150 s. The founder decides whether to do it next.

## 2026-11-10 — Follow-ups to #772 and #773: no default merge target; dark scrim guard

Branch `fix/cs-merge-and-scrim-guards`, into `staging`. These came from the founder's ask to check today's fixes for patchwork.

- **CS Merge modal (#772):** with no AI match (9 of the 18 pending suggestions on 2026-11-10), the modal still opened on the first entry, one careless click from the wrong merge. It now opens on "Choose an entry…", and Merge stays disabled until one is picked.
- **Dark scrim (#773):** `storefront/src/lib/dark-scrim.test.ts` fails if a dark preset sets no `--color-scrim`, or if a full-screen overlay (`fixed inset-0`) draws its backdrop with `bg-ink/`. It was red with one preset's scrim removed and one modal reverted. It runs in CI's storefront `npm test`.

**Verified:** admin `tsc` and `eslint` pass; storefront `npm test` 10 passed.

## 2026-11-10 — Price sync: the real ceiling is Gamevion's rate limit, not the database

Branch `docs/price-sync-ceiling`, into `staging`. Comment and docs only.

**Question:** the `ponytail` note on `supervisor-price-sync` said to move price sync to a bulk upsert once it passed ~150 s, and whole runs were taking 160–208 s.

**Measured (prod, read-only, run 3517):**
- The 300 s limit applies to each supplier's own `SyncSupplierCatalogJob` (ADR-137), not to the whole run.
- Digiflazz took ~18 s and Gamevion ~152 s, from the batch start to each supplier's `last_price_sync_at`.
- Gamevion's time is nearly all the 1.6 s pause between pricelist calls that its 40-a-minute limit forces, over 74 chosen games: ~117 s of waiting, plus the HTTP calls.

**Decision (founder):** no bulk upsert; it would save seconds. The note now records the measured split and the real ceiling: about 140 chosen Gamevion games per 300 s. Past that, the fix is a warning on the Gamevion game picker. Gamevion is unfunded and unused (PRD §16 item 162), so nothing is near the ceiling.

## 2026-11-10 — Release #777: #770–#776 to `main`

The founder asked for it. `staging` → `main`, merge `b1c2b459`, box release `82558237`.

**Carried:**
- #771: report date bounds (the 9 Nov memory exhaustion), Symfony patches, CI timeout
- #774: run broadcasts on `default`, Horizon `waits` keys, a failed broadcast logged on any queue
- #772, #775: the CS Merge modal
- #773, #775: storefront dark readability and its guard test
- #770, #776: docs

No migration, no env change.

**Pre-release (prod, read-only):** health 200, no pending migrations, 0 paid orders in flight, no sync running, 0 failed jobs in 24 h.

**Deploy:** every CI job and `deploy` passed on the first run (no runner incident this time).

**Gotcha:** the deploy landed at 07:01 UTC, inside the 07:00 price sync. `/api/health` answered 503 (`horizon: false`) for about two minutes. The old Horizon master, told to terminate, kept only the price-sync worker alive until its job finished at 07:03:23; then the new Horizon started every supervisor and health went back to `ok`. That run (3519) succeeded. Nothing was lost, but a deploy in the first ~3 minutes after :00 or :30 will show this.

**Checked after release (production, read-only):**
- `current` → `releases/82558237`.
- `horizon.waits` has `redis-long:price-sync` and `redis-long:backups` at 300.
- `PriceSyncRunUpdated` broadcasts on `default`.
- Every supervisor is running; `/api/health` ok; `/api/health/whatsapp` 200.
- 0 paid orders in flight; 0 failed jobs.
- The four frontends and the onboarding page answer 200; Vercel production for admin, storefront and portal is on `b1c2b459`.

**Not yet seen live:** the Price Sync card showing "running" during a sync (the #774 change); a long-wait alert no longer arriving.

## 2026-11-11 — Full docs audit after release #777; `docs-check` in CI

Branch `docs/audit-2026-11-11`, into `staging`. The founder asked for a full audit and clean-up of every doc before building more. Three read-only reviewers (status docs vs prod, the ADR log, the spec and guidance docs), then every finding re-checked against code or prod before it was written.

**Wrong for partners (fixed first):** the public API guides still said a failed order waits for PekanGame to decide on a retry before an admin refunds it. Since #769 (ADR-139 decisions 26–29) a Failed wallet order is refunded within a minute by `app:refund-failed-wallet-orders`, a refunded order is never resent (`OrderResendService`), and `order.refunded` comes from `OrderSettlementService::settle()`. `wallet.md` "Refunds" is now the one home for the rule; docs revision v1.6.0 (`scramble.php`, spec re-exported, only `info.version` changed). Three backend comments named the admin action as the only `order.refunded` source.

**Stale or contradicting:**
- PRD §14 counts were restated in §14, §15 and §16, so each release left them stale (92 orders on the page, 166 on prod). §14 now keeps who the customers are plus one dated snapshot line, the only home for counts. Added PajoStore (third-party affiliate, payments approved 2026-11-09; the founder confirmed with CHIP on 2026-11-11 that it may collect), the 4 redeemed KOL codes (the page said none), the saved rebate ladder, the current DB cluster, and the missing not-yet-seen lines (first auto-payout ticket due 1 Dec, first rebate month, #774's card and email).
- PRD §1–13 still described a "spend-only" reseller and an admin-only wallet refund, a manual affiliate payout and the ADR-033 FX rate; the Glossary listed three wallet ledger types of six. Lists that code owns (wallet ledger types, pricing bases) now point to their enums instead of restating them.
- §16: item 161 sat in "needs a grill" with build-plan text though released; 104 and 151 waited on triggers that had fired; 158 was "buildable now" while PR 4 waits on the Live gate; closed 28 and 57 were still in Details. Next up is back to one short entry per item, the long bodies are in Details, and the old preambles and replaced text moved verbatim to `build-log-archive.md` ("PRD §16 text moved 2026-11-11"). Recently closed gets a 30-day rule; nothing was older than that yet.
- ADR log: 137–139 said "Accepted" while 125 others say "In force"; ADR-001, 031 and 051 carried a banner-refresh or supersede date as "Last addendum"; seven Standing cells ran to 450–1,100 characters. One Standing vocabulary, the revise rule aligned with AGENTS.md step 7, rows trimmed to current effect + latest revision (the banners keep the history).
- Two founder decisions had no ADR home: ADR-136 2026-11-10 (Live gate kept) and ADR-137 2026-11-10 (the price-sync ceiling is Gamevion's 40/min limit, about 140 games; PRD §16 item 177).

**Prevention:** `scripts/check-docs.mjs` (no dependencies, `--self-test`) and the CI job `docs-check`: every ADR indexed, Standing words, Last addendum against the file's last dated addendum (three heading formats in use), relative links, no closed item in §16 Details. Run against pre-audit `staging` it reports 13 of this audit's findings. Not a deploy need or a required check.

**Gotchas:**
- The addendum-date parser first matched `**Context:** … addendum … <date>` lines (ADR-112, ADR-120); only a bold label or `###` heading that names an addendum counts.
- The first rebate ladder was saved at 18:55 UTC on 2026-11-09, which is 2026-11-10 in Malaysia; the docs use the Malaysia date.

**For the founder (not docs), answered the same day:** item 108, `pajostore.com` was not on the Game ID Checker's Turnstile widget; the founder added it. Digiflazz's balance (IDR 4.73 million, under its IDR 10 million alert since 2026-11-10 16:10 UTC) is known to the founder. Item 161 closed: the ladder save had already sent the announcement to all three resellers' groups (checked read-only).

## 2026-11-11 — SEO meta strategy built (ADR-140 PR 1)

Branch `feature/seo-meta-strategy`, into `staging`. ADR-140 decisions 1–5; the build choices are in the ADR's PR 1 addendum. Not released.

**Built:**
- **Static page meta.** `storefront/src/lib/page-meta.ts` gives home, `about-us`, `terms`, `privacy`, `refund-policy`, `track-order`, `price-list` and `check-id` each its own title and description (`{store_name}` token; Malay with English gaming terms; no delivery-time or payment-method claim). The seven pages read it. An empty admin `default_meta_*` falls to the registry's home entry instead of the old hardcoded English sentence.
- **Sitemap and `llms.txt`.** The rows are a pure function (`lib/sitemap-entries.ts`): static pages carry no `lastmod`, a game with no date has none, a `noindex` game is left out. `llms.txt` uses the same filter (`lib/indexable-games.ts`). The catalog index summary now carries `no_index`.
- **Organization JSON-LD** gets `alternateName` ("Pekan Game") for the primary brand only; the branding payload carries `is_primary`.
- **Dead fields out of the code:** `seo_title_local`, `seo_description_local`, `seo_keywords` leave `Game::$fillable`, `UpdateGameSeoRequest`, `CatalogController`, the admin screen and its type. The columns stay until a later release drops them.

**Verified:**
- Backend suite 3,901 passed (4 new in `Adr140SeoMetaStrategyTest`, each seen red for the right reason first). Storefront `npm test` 27 passed (17 new), admin 22; `tsc` and `eslint` clean in both; `next build` passed in both.
- Throwaway backend (`APP_ENV=e2e`, sqlite in the scratchpad) with the storefront dev server, read with `curl`: six pages, six different descriptions (before: home, about-us, refund-policy and track-order shared one); the sitemap has no `lastmod` on static pages and a real one on a game; a game set `noindex` is in neither the sitemap nor `llms.txt`; the primary's Organization has `alternateName: "Pekan Game"`; an affiliate host shows its own name (`AcmeStore`) and origin and no `alternateName`.
- Admin in a real browser (Playwright, throwaway admin): the three inputs are gone, the title field fills the row (900 px, same as the description), the save request carries only `seo_title`, `seo_description`, `seo_og_image`, `schema_brand`, `schema_category`, `no_index`, and the saved title is in the database. Throwaway servers, admin and sqlite file removed afterwards.

**Gotchas:**
- The storefront's `node --test` cannot resolve the `@/` alias, so every unit-tested piece lives in a dependency-free module that imports with a `.ts` extension.
- Moving `noIndex` from `GameDetail` to `Game` made `tsc` find a hand-built `Game` in `JokiOrderForm.tsx`; fixed there.
- A branch cut with `git switch -c <name> origin/staging` inherits `origin/staging` as its upstream, so a bare `git push` would aim at the protected branch; unset it right after cutting.

**Not seen live:** anything on prod. The founder still fills the primary's `default_meta_title` and `default_meta_description` in the admin after release (record before and after here), and the three columns drop in a later PR. Next: PR 2, the per-game content (ADR-140 decisions 6–12).

## 2026-11-11 — Per-game content built (ADR-140 PR 2)

Branch `feature/game-content`, into `staging`. ADR-140 decisions 6–12; the build choices are in the ADR's PR 2 addendum. Not released.

**Built:**
- **Backend.** An additive migration (`content_summary`, `content_about`, `content_faq`, `content_published_at` on `games`). `Game::publishedContentFor($brand)` is the one place content is let out (primary brand and published only); `CatalogController` calls it for the game detail (`content`) and the index summary (`content_summary`, `content_published_at`), and a surface that must not carry content has no key. `Admin\GameContentController` (`PUT /api/seo/games/{game}/content`) is the one writer: the limits from the decision, "nothing to publish" refused with 422, and a `content_published_at` that moves only on first publish or a text change. The admin SEO list and overview report Empty/Draft/Published instead of the title-and-description completeness, which read "missing" for every game after ADR-120 and made the overview ask the founder to fill what had been left blank on purpose.
- **Storefront.** `GameAbout` under the reviews (`lang="ms"`, server-rendered, visible), `FAQPage` through one builder shared with the home FAQ, the summary as the meta description (cut at a word inside 155 characters) ahead of the template, the Product JSON-LD description, the `llms.txt` line and the sitemap `lastmod`.
- **Admin.** Admin → SEO → Games → [game] rebuilt on the PrimeReact kit: summary, About, FAQ (up to 8), a Published switch, with the old meta overrides below.

**Verified:**
- Backend suite 3,918 passed (15 new in `Adr140GameContentTest`, including the invariant matrix: primary and affiliate × empty, draft and published, on the detail and the index summary; the two old SEO admin tests were replaced on purpose). Storefront `npm test` 36 passed (19 new since PR 1), admin 22; `tsc`, `eslint` and `next build` pass in both; the migration ran on the throwaway sqlite and on the local dev DB with a plain `php artisan migrate`.
- Throwaway backend + storefront dev + admin, driven in a real browser. After publishing in the admin, with the storefront caches warmed first and nothing restarted, the page's meta description, the `llms.txt` line and the sitemap `lastmod` were updated at once through the purge and Next revalidation webhook. The page showed the section, `lang="ms"`, two About paragraphs and the FAQ, and the `FAQPage` questions equalled the rendered ones. An affiliate host (same game) showed no section, no FAQ, no `FAQPage`, no summary, its own description and the creation date as `lastmod`. Unpublishing removed everything at once; publishing with every field empty was refused with "Add some content before publishing." and changed nothing.
- Screenshots on desktop and a 390 px phone: no horizontal overflow, text contrast 8.43:1 to 15.64:1.
- Throwaway servers, admin and sqlite file removed afterwards.

**Gotchas:**
- Next's Data Cache outlives a dev-server restart and `rm -rf .next/cache/fetch-cache` did not clear it (the first page load after a fresh DB still showed content from the earlier run). The webhook (`NEXT_REVALIDATE_URL` and `NEXT_REVALIDATE_SECRET` on the backend, `REVALIDATE_SECRET` on the storefront) is what keeps it fresh; without it a change shows within 300 s.
- My first browser run of "publish with every field empty" cleared the summary and About but left the FAQ, so it published; the FAQ alone is content. The script, not the code, was wrong.
- Pint rewrites test imports (`fully_qualified_strict_types`); run it on a new test file.

**Not seen:** the section's place relative to the reviews (the throwaway DB has no reviews; the order is the JSX order: checkout, reviews, About, footer), and anything on prod. Whether prod has the revalidation webhook set is not checked. **For the founder after release:** fill the home meta in Admin → SEO → Global Settings, then the content for each game (the drafts come from Claude for review), request indexing for five pages, and put links to game pages on the brand's social profiles. The three dead `seo_*` columns drop in a later PR once PR 1 is on `main`.

## 2026-11-11 — Release #783: ADR-140 SEO meta strategy and per-game content, and the first content published

The founder asked for it. `staging` → `main`, merge `dac033e1` at 11:39 UTC, carrying #778–#782 (the docs audit, ADR-140, PR 1 and PR 2). One additive migration.

**Pre-release checks (production, read-only):** 5 merges and 1 migration in the delta; production had no other pending migration; `games` held 40 rows (four nullable columns are instant); `/api/health` 200; box release `82558237`; 11:22 UTC, away from the :00/:30 price-sync window.

**CI and deploy:** the release PR was green on `55a324c4`; the `main` run `43013753500` was green in every job including `deploy`; the four Vercel deployments succeeded.

**Checked after release (read-only):**
- Box release `82696074`; migration `2026_11_15_110000` ran (batch 70); the four `content_*` columns exist; 40 games, 0 published at that moment; `/api/health` ok.
- Live: the static pages carry the registry titles; home, about-us, refund-policy and track-order have four different descriptions (before: one); the sitemap has 48 URLs, none of the 11 static pages has a `lastmod` and all 37 games have a date; a game page was unchanged (no About yet); FixFast's titles carry its own name.

**Seen on prod:**
- Organization JSON-LD lacked `alternateName` ("Pekan Game") for about 27 minutes although the API returned `is_primary: true`. Next's Data Cache keeps the old branding payload across a deploy; the founder's first admin save (Global SEO Settings) purged it and it appeared. Not a bug.
- The storefront was fresh within the same minute of every publish, so the revalidation webhook is set on production (ADR-140's "check on prod at release" is answered).

**Admin actions (the founder; Claude drove the founder's Chrome session where noted):**
- **Global SEO Settings → Default Meta.** Before: title and description empty (the registry text was served). After: description `Top up diamond Mobile Legends, UC PUBG Mobile, Free Fire dan game popular lain di {store_name}. Pilih game, masukkan ID dan bayar terus tanpa akaun.` and title `{store_name} - Top Up Game Murah di Malaysia | {store_name}`, which prints the brand twice ("PekanGame - Top Up Game Murah di Malaysia | PekanGame") and was still so at the end of the day. Meta Templates are unchanged: the game template still says "harga diskaun ahli" and "saat demi saat", and it also shows for FixFast and PajoStore, which have no Membership.
- **Content, drafts.** 36 games got drafts: Mobile Legends Malaysia typed into the form, the other 35 through the admin's own `PUT /api/seo/games/{id}/content` from the founder's logged-in session (`published: false`, each game read back afterwards); every stored text equalled the reviewed draft by hash. Zenless Zone Zero was skipped (0 packages); Call of Duty Mobile, Joki MLBB and Roblox stayed empty. The region siblings were 0.80 to 0.96 similar, so only the three family pages were to be published. At the founder's request two FAQ answers (time and failed order) were changed on every game, 68 answers, read-modify-write with the publish state kept; PUBG's own "why longer" FAQ was left because it states manual delivery.
- **Content, published.** The founder published Mobile Legends Malaysia, Aniimo, Arena Breakout and Blood Strike; on the founder's word Claude published PUBG Mobile Global, Genshin Impact, Honkai: Star Rail, Wuthering Waves, Honor of Kings, Magic Chess: Go Go and Free Fire Malaysia (13:15 UTC); the founder fixed and published Kingshot, Pokémon UNITE, Rainbow Six Mobile, Racing Master, Gangstar Mirage City, Where Winds Meet and Valorant Malaysia. 18 games are live. The other drafts (Mobile Legends 9 regions, Free Fire 5, Valorant 4) stay drafts on purpose.
- **Verified live for all 18:** the section and `lang="ms"`; `FAQPage` questions equal the rendered and the API questions; the meta description and the `llms.txt` line come from the summary; the sitemap `lastmod` is the publish date. FixFast, OhahaStore and PajoStore carry nothing on any of the 18; the unpublished pages carry nothing.
- **Request Indexing** in Search Console for five pages (Mobile Legends Malaysia, Free Fire Malaysia, PUBG Mobile, Genshin Impact, Honor of Kings) through the founder's Chrome; Honor of Kings needed one retry after a Google-side error.

**What went wrong:** the founder published Aniimo with the "belum disahkan" placeholder sentence in its FAQ, and it was live from about 13:06 to 13:28 UTC. Claude's pre-publish scan covered only the sixteen games it was about to change and its verification script had no placeholder check, so it was found only by the next full scan; the founder removed the sentence. Rule: scan every published game for placeholder text, not only the ones being changed.

**Gotchas:**
- `/api/csrf-token` is rate limited (429). A loop that fetched one token per write got a 419 after 29 writes; fetch one token and reuse it.
- In Search Console the Request indexing button must be clicked by element reference on a freshly loaded inspection; one click by coordinate showed no dialog. Each request waits about a minute for the live test.

**Baseline for the checks (2026-11-11):** 10 pages indexed, 41 "Discovered – currently not indexed", no game page crawled, Crawl Stats HTML 9% and Discovery 2%, 0 external links, 177 clicks (3-month view). Checks on 25 Nov, 9 Dec and 6 Jan 2027.

**Open:**
- the founder's backlinks from the brand's social profiles to game pages (the likeliest lever; external links are 0);
- the home title's doubled brand, and the game template's "harga diskaun ahli" on brands without Membership;
- the Aniimo pack named "Lumin Cystals" (an admin data typo);
- Zenless Zone Zero's content once it has packages;
- the FAQ says 1-10 minutes while the page header says "Average Delivery: 1-5 Minutes" (editable per game in the admin);
- the three dead `seo_*` columns drop in a PR now that PR 1 is on `main`.

## 2026-11-11 — The three dead `seo_*` columns dropped (ADR-140 decision 5, contract release)

Branch `feature/drop-dead-seo-columns`, into `staging`, stacked on the release record (#784). Not released.

**What:** migration `2026_11_16_100000_drop_dead_seo_columns_from_games_table` drops `seo_title_local`, `seo_description_local` and `seo_keywords` from `games`; its `down()` restores the shape, not the data. PR 1 (#781) had already stopped every read and write of them, and it has been on `main` since release #783, so no running code touches them. The Game SEO list's subtitle no longer says "keywords". Nothing visible changes in the admin: the three inputs went with PR 1.

**Production before the drop (read-only, 2026-11-11):** 40 games; `seo_title_local` and `seo_description_local` filled on 38 of them with **one** distinct value each (the seed template with unreplaced `{game_name}` tokens); `seo_keywords` filled on 0; no database view and no index references any of the three. So nothing of value is lost.

**Verified:**
- Backend suite 3,920 passed. A new schema test (`Adr140DropDeadSeoColumnsTest`, seen red first) and the ADR-140 tests: 21 passed on sqlite; the schema test also passed on the real MySQL container, where the `llm_report_*` views are created before the drop.
- On that MySQL database `migrate` dropped the three columns, `migrate:rollback --step=1` restored all three, and `migrate` dropped them again.
- The local dev DB migrated with a plain `php artisan migrate`. Admin `tsc` and `eslint` clean; Pint clean.

**For the release:** the deploy runs the migration on production: three columns removed from `games` (40 rows), instant, no lock of note. Check afterwards that `Schema::hasColumn('games', 'seo_keywords')` is false and a game page and the Game SEO screen still load.

## 2026-11-11 — SEO follow-ups: tracked-games count, small hygiene

Branch `fix/seo-tracked-games-hygiene`, into `staging`. Not released. Found in a read-only review of the ADR-140 work.

**What:**
- **Tracked games** (ADR-140 2026-11-11 addendum). Production showed 38 tracked games in the admin and 37 games in the sitemap; the extra one was `joki-mlbb`. `Game::scopeTracked()` now uses the catalog's visibility rule (`AffiliateGame::hiddenGameIdsFor` for the primary brand), so joki and primary-hidden games are out of "Published N of M" and `sitemap_url_count`. A new invariant test (seen red first) ties the scope to the primary catalog listing.
- A docblock for `scopeJoki()` had been left above `scopeTracked()`; it is back on its method.
- `test_saving_game_seo_ignores_the_removed_fields` was deleted: since the columns were dropped it asserted `null` on attributes that no longer exist, so it could not fail. `Adr140DropDeadSeoColumnsTest` covers the drop.
- The `llms.txt` route comment no longer says it has "no admin-authored field" (the published summary is ADR-140 decision 10's exception).

**Noted for the record:** #785 was merged with the `playwright` check red, on the founder's word. Both runs failed at `npx playwright install chromium --with-deps`, because the GitHub runner could not resolve the Ubuntu apt mirrors (14:14 and 14:36 UTC). No test ran, and every other check was green.

**Verified:** backend ADR-140, SEO and catalog tests 192 passed.

## 2026-11-11 — CI `playwright` no longer depends on apt

Branch `fix/ci-playwright-no-apt`, into `staging`. CI only; nothing deploys.

**Why:** the `playwright` job failed three times on 2026-11-11 (#785 twice, #786 once) at `npx playwright install chromium --with-deps`. The runner could not resolve Ubuntu's apt mirrors (`Temporary failure resolving 'archive.ubuntu.com'`), so no test ran.

**Root cause, checked in the logs:** `--with-deps` runs `apt-get update` and installs system packages. On the runner image (Ubuntu 26.04), every library Chromium needs is already present ("libnss3 is already the newest version"). In six green runs, apt installed the same 9 packages, all fonts: `fonts-freefont-ttf`, `fonts-ipafont-gothic`, `fonts-tlwg-loma-otf`, `fonts-unifont`, `fonts-wqy-zenhei`, `xfonts-cyrillic`, `xfonts-encodings`, `xfonts-scalable` and `xfonts-utils`. No spec needs them: there is no screenshot assertion in `e2e/`. So the job's only apt dependency bought nothing, and it was what failed.

**What:** the flag is gone. The browser binary still comes from Playwright's CDN, now cached by `actions/cache`, keyed on `e2e/package-lock.json` (which pins Playwright and therefore the Chromium build). CI runs only on pull requests and on pushes to `main`, and a PR can read only its own caches and the default branch's. So the cache serves later commits of the same PR at once, and every PR after the next release's `main` run saves it. Proven on #788: 17 passed, no apt step, `Cache saved`.

**Rejected:**
- apt retries: they make a failing dependency fail less often instead of removing it;
- the `mcr.microsoft.com/playwright` container: the job also needs PHP 8.4, and inside a container `setup-php` installs PHP through apt, which only moves the problem.

**If a future runner image lacks a library,** Chromium fails at launch and names the library. Pin `runs-on` then, rather than bringing apt back.

## 2026-11-11 — Reseller API docs v1.6.1: one `Order` schema, headers, guidance, private-terms guard

Branch `fix/reseller-api-spec`, into `staging`. Not released (docs-site deploys from `main`). ADR-084 2026-11-11 addendum.

**Why:** the founder had an AI agent (Hermes + DeepSeek) read docs.pekangame.space as a developer building against PekanGame. It rated the prose 8/10 and the spec 5/10, and listed 17 findings. Claude checked each against the code and the live spec. Confirmed:
- `POST /v1/orders` was typed as a string;
- the status enums were missing;
- no response headers were listed;
- `orderNumber` had no description;
- request examples were missing;
- there was no `llms.txt` or `robots.txt`;
- the docs offered "test credentials", which do not exist.

Not so:
- retention, which is already "indefinitely" on the Idempotency page;
- the "missing" sitemap: Starlight serves `sitemap-index.xml`.

Skipped as low value: portal screenshots, which go stale.

**What shipped:**
- `OrderResource` replaces `ResellerOrderPayload`. One `Order` component is referenced by all four order responses, with enums and `date-time`.
- Response headers are documented, each one proven by a test.
- The request body has examples, and `orderNumber` has a description.
- docs-site:
  - guidance for `needs_review` (do not re-place the order);
  - two keys mean two orders;
  - a client timeout for `POST /v1/orders`;
  - the bot commands are gone;
  - the false test-credentials line is gone;
  - the spec is linked;
  - `llms.txt`, `robots.txt` and the PekanGame favicon are added;
  - changelog v1.6.1.
- `check-docs.mjs` now fails CI on private terms in the public docs.

**Found on the way:** example order numbers were 10 characters; the real ones are 12 (`OrderNumberService`; production's 15 reseller orders all match `PG-` + 12). `order_number` is now documented as opaque.

**Not done:** webhook events in the spec (Scramble cannot emit OpenAPI `webhooks`; see the addendum); the partner sandbox stays PRD §16 item 151.

**Gotcha:** `vendor/bin/pint` with no path reformats about 60 unrelated backend files; run it on the changed files only.

**Verified:**
- Backend suite 3,921 passed. `OrderWireShapeTest` was green before and after the refactor, so the wire shape and the webhook body did not change.
- `scramble:export` reproduces the committed spec.
- docs-site `check` (0 errors) and `build` pass; the built POST page shows the headers, the enum values, the examples and the 12-character number.
- `check-docs` and its self-test pass.

## 2026-11-12 — Cash refund of a failed-order voucher designed (ADR-004 addendum); VC-FO21NVDK revoked by mistake

**Designed** on `feature/voucher-cash-refund`: the ADR-004 2026-11-12 addendum (PRD §16 item 179), in three grill rounds and a stress test against the code. The stress test found that a late supplier Success never changes `delivery_status`, so "the source order is still Failed" would never have caught one. The check reads the recorded late result instead, through one scope shared with the automatic wallet refund.

**Found (read-only, production).** VC-FO21NVDK (id 12) was revoked at 2026-11-12 01:28 UTC, by mistake. It is the merge of two failed-order vouchers, VC-IGUQCF24 (PG-MLH49GJRX6D2) and VC-NPXPMSDU (PG-8CSW9QS6BPNB), RM230.21 each. RM453.88 had been spent on PG-ECHHWBZQFKGA (delivered), and the revoke booked the remaining RM6.54 as November breakage. The admin Revoke button (list and detail) had no confirmation, and any admin could press it without the step-up. Left as history, with no data patch (founder). If the customer asks, an admin issues a RM6.54 voucher with the reason "replaces VC-FO21NVDK, revoked by mistake".

**Production scale on 2026-11-12:** 231 paid retail orders, 16 failed or partly delivered, 14 order vouchers (RM573.13), 1 merge, no gift voucher, no compensated order with a late supplier result, 3 active admins (all super_admin), `ACCOUNTING_DISK=r2_accounting`.

## 2026-11-12 — Cash refund of a failed-order voucher built (ADR-004 addendum, PRD §16 item 179)

**Built** on `feature/voucher-cash-refund`. The backend:
- Migration `2026_11_17_100000`: `vouchers.source`, backfilled in id order so a merge target follows its sources, plus `revoked_reason`, `revoked_by` and the `voucher_cash_refunds` table.
- `VoucherService::refundInCash()`, the one writer, with the refusals from the ADR.
- `Voucher::balanceAsOf()` reads the refund.
- `Order::withLateSupplierResult()` / `withoutLateSupplierResult()`, one JSON path, also used by `app:refund-failed-wallet-orders`.
- `AccountingPeriod::assertTransferDate()`, shared with the reseller closure.
- A Transaction Register row (`voucher_cash_refund`) and a Monthly Summary information line (`failed_order_credit_refunded_sen`).
- Revoke limited to gift credit, with a reason, and moved to Super Admin behind the step-up. The refund route is too, and the proof downloads from `GET /vouchers/{id}/cash-refund/proof`.

In the admin: a "Refund in cash" modal on the voucher detail (the source orders, blocked while a late result is recorded), a Revoke confirmation with a reason, a "Refunded by bank transfer" card, the `refunded` status, and both accounting labels.

**Verified.**
- `php artisan test`: 3943 passed. On the way, two existing tests changed on purpose. The pinned step-up route list gained the two new routes. `test_only_admin_issued_vouchers_debit_the_platform_ledger` merged a gift voucher with a failed-order voucher, which is now refused, so it merges two failed-order vouchers instead (the ledger invariant is unchanged).
- Concurrency suite on MySQL: two refunds pay out once, and a refund racing a redeem never pays out a reserved balance. Voucher merge and closure stay green.
- `FinancialScenarioTest`: a cash refund leaves the October Cash Position gap and operating profit unchanged, and September does not move.
- Mutation-checked: dropping the refund from `balanceAsOf()` or the late-result check fails its test.
- Admin `tsc`, `lint` and `build` pass.
- Browser, on a throwaway sqlite backend with an MFA admin (Playwright, prod build on `localhost:3000`): the late-result voucher's modal blocks the submit. A failed-order voucher refunded through the real step-up prompt (403 `mfa_step_up_required`, then code, then 201) ends `refunded` with RM0.00 left, and the proof is filed under `accounting/voucher-cash-refunds/2026/11/`. Revoke is offered only on the gift voucher, and the confirm button stays disabled until a reason is typed. The local dev DB migrated cleanly (no merge rows lost).

**Gotchas.**
1. `revoked_by` as a foreign key made SQLite rebuild `vouchers`, and the rebuild's drop cascaded into `voucher_merges`. The backfill test caught it. It is a plain column now, like `created_by` and `approved_by`.
2. A late supplier Success never changes `delivery_status`, so the check reads the recorded result (found in the stress test, recorded in the design entry above).
3. In the Playwright check, a TOTP code already used to log in is refused for the step-up within the same 30-second window.

## 2026-11-12 — Portal password reset and the bot's top-up method (ADR-058 and ADR-076 addenda, PRD §16 item 181)

**Why.**
- A portal user who forgot a password had no way back. The admin's Resend invite refused a user with a password.
- `.topupbaki` sent DuitNow QR only because `duitnow_qr` sorts before `fpx`. DuitNow costs the reseller 1%, FPX a flat RM1.
- The trigger: AyrisShop's RM1,000 DuitNow top-up `WT-ILISAXAY52` sat at CHIP `pending_execute` on 2026-11-12. Its `.batalbaki` kept answering that the bank was processing it, which was correct, but the reply never said when the top-up would end. Checked read-only: CHIP `pending_execute`, `paid_on` null, expiry 19:04 MYT. It is the first `pending_execute` seen on production.

**Built** on `feature/portal-password-reset-bot-topup-method`:
- `POST /api/affiliate/forgot-password`: one generic answer, mail sent with `defer()` after the response, 5 requests a minute per IP.
- `AffiliateInviteService::sendPasswordReset()` through the broker's `sendResetLink()`, so the 60-second per-user throttle holds. `sendInviteOrReset()` backs the admin button on both user lists.
- `setPassword()` deletes the user's Sanctum tokens.
- The portal has a `/forgot-password` page and a link on sign-in.
- `PaymentMethod::offered()` is shared by the portal catalog and the bot.
- `platform_settings.bot_topup_payment_method_id` (FK, `nullOnDelete`; the migration sets FPX) is chosen in Settings → Purchase Balance, with a warning when it is switched off.
- The `.topupbaki` reply names the method. The `.batalbaki` in-flight reply gives the end time.

**Verified.**
- `php artisan test`: 3953 passed. The pinned public-route list gained `forgot-password`.
- New tests: `PortalPasswordResetTest` (Reseller and Affiliate, generic answer, throttle, rate limit, old sessions end, single use, admin refusals) and the bot's chosen-method, fallback and same-list tests.
- Mutation-checked: dropping the token revocation fails its test.
- Admin and portal: `tsc`, `lint`, `test` and `build` pass.
- Browser, on a throwaway backend with Plunk pointed at a local catcher so no real mail was sent (Playwright, prod builds):
  - An unknown and a known email got the identical message, and only the known one got a mail.
  - The emailed link set a new password, and sign-in with it reached the dashboard.
  - The admin modal shows "Send password reset" for a user with a password and "Resend invite" for a pending one. The reset sent a mail.
  - The Purchase Balance dropdown saved FPX through the real step-up prompt.

**Gotchas.**
1. `dispatch(closure)->afterResponse()` serialized the closure and failed on a service holding a WeakMap; `defer()` runs it in-process.
2. An invite token counts toward the broker's one-a-minute throttle, so a reset within a minute of an invite is refused with its own message.
3. On a fresh database the setting stays null (payment methods are seeded after migrations), which means "the first offered". On production the FPX row exists, so the migration sets it.

## 2026-11-12 — Release #791: cash refund of a failed-order voucher, portal password reset, the bot's top-up method

The founder asked for it. `staging` → `main`, merge `ea0f8036` at 12:18 UTC, carrying #784–#790 (the #783 release record, the dead `seo_*` column drop, tracked games, Reseller API docs v1.6.1, CI playwright without apt, PRD §16 item 179, item 181). Three migrations, including the column drop.

**CI and deploy:** the `main` run `43216768340` was green in every job including `deploy`.

**Checked after release (production, read-only):**
- `/api/health` 200; the three migrations ran.
- `vouchers.source`: all 18 rows are `customer_cash` (15 at design time, plus three issued that day: VC-WNWGYJPZ RM206.66 for PG-YKY3NIKNYEKW, VC-OPHBR9LC RM41.28 for PG-1RRM6Z4CACM1, VC-IHYB0CRU RM12.48). VC-FO21NVDK is `customer_cash` and stays revoked, as decided. The 5 active vouchers are all failed-order credit, so none can be revoked. 0 rows in `voucher_cash_refunds`.
- `platform_settings.bot_topup_payment_method_id` is 1 (FPX).
- The portal's `/forgot-password` is live on `reseller.pekangame.space`.
- PG-YKY3NIKNYEKW's failed leg: Digiflazz confirmed it Gagal (rc 02) at 11:11 MYT, so its voucher is right.

**Open:** found while answering a NeedsReview question the same day, a late supplier Success on a combo leg that is already Failed is dropped silently. `finalizePendingDeliveryLeg()` throws `InvalidOrderTransitionException`, and `DigiflazzWebhookController` logs it at INFO as "already finalized". No `late_supplier_result` is stored, no admin alert goes out, and no supplier drawdown is recorded, so the cash-refund guard and `app:refund-failed-wallet-orders` can't see it. Single orders store the result and alert, but also record no drawdown on a contradicted Success. No compensated order had a late result on 2026-11-12. The fix needs an ADR-127/ADR-102 addendum and a code trace; the founder will take it up in a new session.

## 2026-11-14 — WhatsApp outbox hardening: one idempotent send path, stale bot commands, alerts (ADR-116 and ADR-075 2026-11-14 addenda)

**Why (read-only prod, 2026-11-13).**
- Duplicate messages: OpenWA's `messages` held 18 bot and 3 customer-support outgoing duplicates (same chat and text within 2 minutes), 5 of them that day. `send-text` timed out at our 10 s (`cURL error 28`, 22:48 and 22:59 MYT) while OpenWA still sent it, and the job retried. Order PG-FXORY5HG2BW3 got its receipt three times.
- Every reseller and supplier bot reply went through `sendText()` → `SendResellerBotReplyJob` (3 tries in about 25 s, then lost); the customer job failed a row after about 6 minutes, not the 2 days `retryUntil` suggested.
- No bot order went without a reply between 2026-09-25 and 2026-11-13 (31 bot orders checked against OpenWA's `messages`), and no "reply lost" since the logs start on 2026-10-31.
- WhatsApp holds messages while the gateway is down and delivers them on reconnect with their original time, so an `.order` sent in an outage could run much later. OpenWA's own automation skips messages older than 5 minutes for this reason.
- OpenWA v0.29.1 (prod) already supports `Idempotency-Key` on send routes; v0.30.0 adds nothing we need for this.

**Process.** Founder grill (three rounds), then a stress test with one fork per layer (outbound, inbound and order path, monitoring) against the code. It changed the plan: `afterCommit()` on the dispatch (jobs ran before their row existed), a real retry-until-back for an unreachable gateway, frozen text (re-rendered joki text broke the key), the DB order key deciding a stale `.order` (a redelivered webhook keeps its old time), `.batalbaki`/`.topupbaki` treated as money, no guard on the supplier bot, restriction read live in the health check instead of from webhooks, and alerts reusing the existing throttle pattern with no recovery email. Found during the build: freezing a supplier post would store its login link (ADR-125 decision 52), so that template is re-rendered and its retry ends `unknown`, never sent twice.

**Built (#793).**
- `WhatsAppOutbox` owns lane, lifetime and supersede by event; `reply()` for bot groups; `afterCommit()`; `due_at` column.
- `SendCustomerWhatsAppJob`: expiry, supersede, frozen text, `Idempotency-Key: cn-{id}-{hash}`, outcome mapping (`OpenWaUnavailableException` → retry with backoff up to 5 min; `OpenWaOutcomeUnknownException` → `unknown`), unconfigured session → `skipped`.
- `OpenWaClient`: `sendText()` removed; `sendNow()` takes the key; `sessionStatus()` returns `restricted`; `isConfigured()`.
- All 12 bot send sites moved to the outbox (reseller bot, order listener, refund notice, wallet top-up notices, supplier bot). An architecture test allows `sendNow()` only in the outbox job and the retired `SendResellerBotReplyJob` (kept one release to drain).
- `ResellerBotService`: stale guard after parsing and before the limiters; `.order` checks its idempotency key first. `PlatformSettings.bot_command_max_age_minutes` (default 3) in Settings → Purchase Balance.
- Webhook: one inbound message handled once (`Cache::add`, released on exception), the message time passed to the bot, media with no text ignored quietly, `message.failed` marks the customer row.
- `/api/health/whatsapp` 503 on a restriction; `app:alert-whatsapp-outbox` every minute (CRITICAL); Horizon `supervisor-whatsapp-reply`; Middleware → WhatsApp (read-only list); portal `/bot-status` and the degraded banner (polled every 60 s, reseller with a bot group only).

**Verified.** Backend 3,987 tests pass (25 new: outbox job, stale commands, webhook once, `message.failed`, restricted health, alert throttle, bot-status, architecture). Admin and portal: `tsc`, lint, build and unit tests pass. Local dev DB migrated. Browser (Playwright, throwaway sqlite backend, after merge): Middleware → WhatsApp lists all seven statuses and the status filter narrows to one; the Settings field shows 3; the portal shows the bot banner for a reseller with a bot group while the session is not ready. The masked phone wrapped onto three lines and the Error text ran off the edge at 1440 px; fixed in a follow-up PR (error truncated with the full text on hover; the table now fits).

**Gotchas.**
1. Removing the fallback fields `data.text` / `data.messageId` is safe: OpenWA's `message.received` carries only `body` and `id` (docs §6).
2. Every existing bot test called `handle()` without a time, which the fail-safe now rejects for money commands; all 66 calls pass `now()`.
3. With the sync queue (tests), an outbox job runs inside the caller's request; an unconfigured session had to skip, not throw, or an admin refund returned 500.
4. Found by CI on the follow-up PR: `PlatformSettings::current()` lists every default because Eloquent never reads back a DB default after INSERT, and the new `bot_command_max_age_minutes` was missing from that list. A freshly created row read the limit as null, a 0-minute limit, so any money command a second old was rejected (a test crossed a second boundary). Production's row already exists and has 3 from the column default; the default is now in `current()` with a regression test.

**Open after release:** PRD §16 items 182 (founder's OpenWA settings), 183 (v0.30.0 upgrade and deleting the retired job), 185 (upstream "skip typing" request), and 184 (receipts without opt-in, design). Item 186 (RedxGame 403 for Free Fire and the other RedxGame-only games) was found in the same session.

## 2026-11-14 — Night Market recorded as a proposal (ADR-141, PRD §16 item 187)

Design only, nothing built. The founder wants a large customer base over the next two to three months (break-even is acceptable) and brought two references: Panera's coffee subscription and VALORANT's Night Market. A read-only production check backed the discussion: 69% of 201 storefront customers bought once, orders under RM10 are 43% of orders but 6% of profit, RM60+ orders are 14% of orders but 64% of profit, Friday is the busiest day and 16:00 MYT the busiest hour. ADR-141 records the founder's four decisions (unique cards per customer, visible to everyone, third-party affiliates too, weekly on Friday) and Claude's draft for the rest, as Proposed. The founder chose to finish PRD §16 groups A and B before grilling it.

## 2026-11-14 — One payment-method lookup by channel code, and a started payment keeps its gateway (PRD §16 item 180, ADR-022 addendum); item 178's column drop confirmed on production

**180.** Found in the 2026-11-12 stress test: 11 places looked up a `PaymentMethod` by `channel_code` inline. A first pass put them behind two scopes. The founder asked whether that was still patching, and a stress test with a second gateway in mind (CHIP for FPX and DuitNow QR, HitPay or Fiuu for e-wallets and cards) found the real cause: an order stamps `payment_gateway` when its payment starts, but a wallet top-up attempt and a membership attempt didn't, so five places looked the gateway up again from the current method row. That was safe only because the admin can't change a row's `gateway`. What shipped (ADR-022 2026-11-14 addendum):
- `wallet_topup_attempts.gateway` and `membership_checkout_attempts.gateway`, not null and no default, stamped at creation and backfilled `chip` (production read-only: 26 attempts, all CHIP). Re-check, cancel, resume and both reconcile commands read the attempt's own gateway. A storefront checkout replay uses its order's `payment_gateway`.
- `PaymentMethod::chargeableForChannel()` for a new charge (checkout, wallet top-up, membership subscribe, the fee resolver) and `forChannel()` for a payment already made (the wallet receipt's label). The four FormRequests share one rule, `ChargeablePaymentChannel`.
- A guard test fails when `app/` looks a method up by `channel_code`, validates `exists('payment_methods'…)` or reads a gateway through a channel lookup outside `PaymentMethod`. Run against `staging`'s files it flags all 15 old sites.
- New tests: a started top-up is reconciled on its own gateway after its method row was pointed at another gateway and switched off; the wallet and membership attempts stamp `gateway`.

95 test fixtures created attempts without the new column; each now passes `'gateway' => 'chip'`. Full suite 3992 passed; the concurrency suite ran on MySQL, which also ran the migration's column change. The second-gateway prerequisites the stress test found (`method_key` values carry the gateway, `channel_code` unique across gateways, `chip_payment_ref`, CHIP-only settlement) are recorded in the addendum and PRD §16 item 189, not built.

**178, part 2.** The dead `seo_*` columns were released in #791 (2026-11-12). Read-only on production on 2026-11-14: migration `2026_11_16_100000_drop_dead_seo_columns_from_games_table` has run and `games` has none of the three columns. Item 178 stays open for the founder's backlinks and the Search Console checks on 25 Nov, 9 Dec and 6 Jan.

## 2026-11-14 — Release #797: WhatsApp outbox hardening, a started payment keeps its gateway; OpenWA settings (PRD §16 item 182)

The founder asked for it. `staging` → `main`, merge `3b815832` at 15:07 UTC (23:07 MYT, Saturday), carrying #792–#796: the #791 release record, WhatsApp outbox hardening (#793, #794), the Night Market proposal (#795, docs only) and item 180 (#796). Two migrations.

**CI and deploy:** the `main` run `43608473123` was green in every job, `deploy` included.

**Checked after release (production, read-only):**
- The box runs `3b81583`; both migrations ran (`2026_11_19_100000_whatsapp_outbox_hardening`, `2026_11_20_100000_add_gateway_to_payment_attempts`).
- `wallet_topup_attempts` (16) and `membership_checkout_attempts` (11) are all `gateway = chip`, none null. `platform_settings.bot_command_max_age_minutes` = 3; `customer_notifications.due_at` exists.
- Horizon running with `supervisor-whatsapp-reply`; `/api/health` 200; `/api/health/whatsapp` 200 with both sessions `ready`.

**Item 182, OpenWA settings (founder, with Claude checking each step read-only):**
1. `~/openwa-deploy/shared/.env`: `SIMULATE_TYPING_MAX_MS=1500` and `WEBHOOK_FAILURE_PAYLOAD_RETENTION_HOURS=72` appended; backup `.env.bak-20261114`.
2. Forge daemon `daemon-1105837` (OpenWA): `stopwaitsecs` 15 → 75, which restarted OpenWA at 15:38:42 UTC. Both values loaded; `customer-support` was `ready` about 12 s later. The other three daemons keep 15.
3. Customer-support webhook events are now `message.received`, `session.status`, `message.sent`, `message.failed`; the reseller-bot webhook is unchanged.
4. Both operator keys (Reseller Bot, Customer Support) have `allowedIps` 127.0.0.1; the admin key is unrestricted. Both operator keys were used successfully at 15:45:22 UTC, after the change; no IP rejection in either log.
5. Cloudflare Access application `bot` on `bot.pekangame.space`, policy "founder only" (the account owner's email, one-time PIN), session 24 h. From outside, `/` and `/api/health` now answer 302 to the Access login. Claude drove the founder's browser for this step and the next.
6. UptimeRobot: the `bot.pekangame.space/api/health` monitor still showed Up while it only reached the Access redirect, a false green, so it is paused. `api.pekangame.space/api/health/whatsapp` (item 95) covers OpenWA down, a session not ready, and a restriction.

**Found:** OpenWA logs "X-Forwarded-For is present but TRUSTED_PROXIES is empty", so every dashboard request shares one rate-limit bucket. Small, since only the founder uses the dashboard; noted on item 183 for the next OpenWA maintenance window.

**Open:** item 183 (OpenWA v0.30.0, delete `SendResellerBotReplyJob`) is now unblocked.

## 2026-11-15 — The first real loss (order 437): `max_price` still not built, a daily loss email instead (ADR-137 and ADR-111 2026-11-15 addenda, PRD §16 item 169)

**What happened.** Checking PRD §16 group D triggers against production (read-only) found item 169's trigger had fired: order 437 (`reseller-wallet`, 571 Diamonds, 2026-11-13 10:47 UTC) was paid at a catalog cost of RM36.52 and a price of RM36.89, and Digiflazz charged RM38.06 (167,325 IDR). The price sync at 11:05 saw the new cost. Loss RM1.17, `profit_reconciled_flagged` set, seen by no one: the flag shows only on Order Detail.

**Evidence (read-only, prod, 2026-11-15).** 367 delivered orders with a real cost: 7 above the stored cost, 2 losses, both reseller-wallet (46: −13 sen, a pre-ADR-134 resend; 437: −117 sen). Margins: Standard min 4.3%, Affiliate 4.2%, Member 4.5%, Reseller wallet −0.7% to a 1.0% median. Of 13 resends at a higher cost only order 46 lost money. Busiest wallet hour: 7 orders. Digiflazz reported a price on all 338 single-package deliveries since 2026-11-01; the 43 combos take their cost from legs.

**Decided (grilled, then stress-tested, with the founder).** Not `max_price` now (a refused wallet order is auto-refunded by ADR-139, but the reseller still sees a failure, for RM1.30 saved so far), not a wallet price cushion (charges every reseller during a growth period). Watch it: a daily email, with a self-checking trigger (over RM20 a month or RM5 on one order → build `max_price` for wallet orders only). The stress test moved the alert from a hook at the two reconciliation sites in `OrderFulfillmentService` to a sweep over stored results, the ADR-139 auto-refund pattern: every writer of `platform_profit` covered, and no change to the money-critical file. It also corrected an earlier claim in the session that a failed order has no automatic compensation (wallet orders do, ADR-139).

**Built.** `app:alert-order-losses` (`order-loss-digest`, daily 00:00 UTC = 08:00 MYT, ROUTINE): orders delivered on the previous Malaysia day with `platform_profit < 0`, not test, not `partially_delivered`; each line has basis, a resend label, expected vs real cost and the loss; the month's total, and item 169's trigger named when crossed. `AlertOrderLossesCommandTest` (6 tests: window edges, exclusions, both triggers, resend label, the 1st of a month). Full suite 3,998 green. The email rendered with one line per order. The same query on production gives order 437 for 13 Nov, order 46 for 17 Oct and nothing for 14 Nov.

**Founder habit, not code:** after switching a Digiflazz seller on the dashboard, run Price Sync before resending, so the resend preview shows the new cost.

## 2026-11-15 — Late supplier results kept for combo legs, in their own table; the drift check emails (ADR-102, ADR-127 and ADR-083 2026-11-15 addenda, PRD §16 item 188)

**The gap.** A Sukses on a Failed combo leg (or a Gagal on a Delivered one) was logged and dropped: `finalizePendingSuccess()` threw, the transaction rolled back, and the webhook answered "already finalized" at INFO. No evidence, no alert, and the refund guards could not see it.

**What the code trace added.** (1) The single-order evidence in `supplier_response.late_supplier_result` was erased by any later `supplier_response` write (fulfill, resend, finalize: six sites), held one result, and mixed a late Gagal with a late Sukses, so a Gagal blocked refunds too. (2) A retry of a Failed order or leg mints a new reference and the webhook matches only the current one, so a late result on a superseded reference is a 404 at INFO, for single orders as well. (3) Settle and Order Detail never looked at the evidence.

**Production (read-only).** No late result ever recorded (0 order rows; 0 contradiction log lines since 2026-11-01; none of 549 references in the supplier request log since 2026-10-16 went Gagal then Sukses). The Digiflazz funding ledger equals the polled balance to the rupiah (76,081,225 IDR; only 2 manual adjustments, both on 2026-09-15), so no Digiflazz charge has gone unrecorded. 51 combo orders; 11 Failed legs in 5 orders (PUBG, 11–13 Nov), all compensated by voucher. One of them (PG-YKY3NIKNYEKW, leg 1, `rc 02`) carries a serial number on its Gagal, unlike the others: worth a look in the Digiflazz history.

**Decided (grilled, then stress-tested).** The stress test replaced the first plan (put leg evidence in the same JSON key) with an append-only table, after the trace showed the key is erased by later writes. Ledger adjustments stay manual (one drawdown per order or leg, ADR-127; precedent ADR-137 decision 14). Superseded references: no registry yet; the drift email catches their money effect (PRD §16 item 190 has the trigger).

**Built.**
- `late_supplier_results` (migration `2026_11_21_100000`), unique on reference and outcome; `OrderFulfillmentService::recordLateResult()` is its one writer, for single orders and legs; `alertLateResult()` emails both directions with the price and the adjustment to record.
- `Order` scopes read only late Successes, so the wallet auto-refund and the voucher cash refund block on a late Success and not on a late Gagal; `VoucherController` reads the table.
- Order Detail returns `late_supplier_results`; a banner lists them; the Issue Voucher and Resend modals warn on a late Success.
- `app:refresh-supplier-balances` emails a drift over the threshold and skips the check while an order or leg of that supplier is pending or processing; the email counts Needs Review orders.
- Tests: leg Sukses-on-Failed recorded once and alerted once across a redelivered webhook; leg Gagal-on-Delivered recorded, alerted, not blocking; evidence survives a later `supplier_response` write; the Order Detail payload; drift email, in-flight skip, Needs Review count; existing tests moved off the JSON key (one cleared evidence by nulling `supplier_response`, the hole this closes). Backend suite 4,004 green; admin `tsc`, lint, 22 tests green; dev DB migrated.

**Founder action:** set Digiflazz's Drift Threshold to 1,000 IDR in Middleware → Suppliers (PRD §16 item 191).

## 2026-11-16 — MLBB player check: isan first, then UniPlay; RedxGame out of the MLBB chain (ADR-005 and ADR-123 2026-11-16 addenda)

**Found (read-only prod).** UniPlay's checker page answers 503 to our server (2 fallbacks in the log on 2026-11-15, 12 on 2026-11-16; `curl` from the box: 503), and RedxGame has 403'd us since about 2026-11-06 (PRD §16 item 186). RedxGame offers official access only to its resellers. So every MLBB check ended `region_unknown`. Bypassing Redx's block was ruled out again. Two GitHub projects the founder found were read: `web-mlbb-checker` calls another store's endpoint through a public CORS proxy (not used); `mlbbchatidbot` uses isan's API (`ihsangan/valid`), which led here.

**Checked from the prod box.** `mlbb-api.isan.eu.org/find`: a known ID → 200 with `countryCode`, 0.13 s; a made-up ID → 404 `success:false`. The `api.isan.eu.org/nickname/ml` wrapper crashes on an unknown ID (500, Cloudflare 1101), so it is not used. No first-top-up bonus field.

**Built** on `fix/mlbb-isan-validator`: `IsanMlbbValidator` (only 404 + `success:false` is invalid; WAF, 429, 5xx, timeout or an odd body is unavailable), MLBB chain isan → UniPlay for checkout, the reseller bot and the public checker; Redx bound only for Free Fire, Genshin, HSR and ZZZ (standalone), its MLBB `timeout` config removed. The founder first said drop UniPlay, then corrected it mid-build: keep UniPlay, drop Redx from MLBB.

**After release, check:** the first real MLBB checks have `player_validations.provider = isan` and a Malaysian ID returns `country_code = MY` (only the README's Indonesian sample was tried live).

## 2026-11-16 — Release #802: MLBB player check restored (isan → UniPlay), loss email, late supplier results

The founder asked for it, to restore MLBB checks. `staging` → `main`, merge `5f1bc5cf`, carrying #798–#801. One migration. CI run `43805670052` green in every job, `deploy` included.

**Checked after release (production, read-only):**
- The box runs `5f1bc5c` (release `83074420`); `2026_11_21_100000_create_late_supplier_results_table` ran (batch 73); Horizon running; `/api/health` ok; Vercel production green for all four apps.
- The bound MLBB chain via tinker on the box: README sample ID → valid, `provider = isan`, "Outrageous Dominance", `ID`; a made-up ID → invalid, `isan`.
- One paid order was in flight at merge (`PG-MDOEVYENJSYA`, `pending` at the supplier); it was `delivered` at 04:46 UTC, after the restart.

**isan beyond MLBB (from the box, 2026-11-16):** Free Fire returns a nickname for a real ID and `success: true` with no name for a made-up one, never a region. Genshin and HSR answered 404 "Not found" for the founder's own real UIDs, as did every README sample for Genshin, HSR and ZZZ; isan's last commits say its author stopped maintaining the Codashop-based lookups ("use gopay games, I'm tired with coda", 2026-02-10). So isan is not a source for those three. PRD §16 item 186 holds the founder's open decision.

**Open:** a real Malaysian MLBB check (`player_validations.provider = isan`, `country_code = MY`); item 191 (Drift Threshold 1,000 IDR) can now be set.

## 2026-11-16 — Gamevion's price sync timed out on every run; the founder switched Gamevion off (PRD §16 items 177, 162)

**Found (read-only prod, in a backlog check).** 183 `SyncSupplierCatalogJob` failures in 7 days, from 2026-11-12, all Gamevion, all `TimeoutExceededException` (300 s). Gamevion synced in 20 of 48 runs on 12 Nov, 4 on 13 Nov, 1 on 14 Nov and 0 of 49 on 15 Nov; runs averaged ~165 s on 7–11 Nov and ~320 s after. The stale/recovered CRITICAL emails alternated, and Digiflazz, on the same single `price-sync` worker, synced ~5 minutes late each run behind it.

**Cause: Gamevion, not our code** (no sync or Gamevion commit between 10 and 13 Nov). Timed from the box, every one of the 74 chosen pricelists answered 200, but about 19 now take 4–10 s instead of ~0.3 s (`freefire_latam`, `valorant_sg/ph/th`, `mlbb_id`, `wwm`, `arena_breakout`, `bloodstrike_*` and others). Pricelists ~184 s + the forced 1.6 s pauses ~117 s + field calls ~7 s ≈ 310 s, and a call over our 10 s timeout is retried up to three times. `supplier_request_logs` agrees: 10 s `exception` rows only from 12 Nov (26–62 a day). Item 177's "about 140 games per 300 s" (2026-11-10) assumed Gamevion answers fast.

**Impact:** none on money (Gamevion unfunded, 0 active packages); false CRITICAL alerts and a late Digiflazz sync.

**Done (founder, 10:04 UTC):** Gamevion (API) switched off in Middleware → Suppliers; 0 packages and 0 combos taken off sale. **Checked after:** `is_active = 0`; the 10:30 run took 31 s, Digiflazz only, synced at 10:30:36; no failed job since 10:06.

**Open:** item 177 now holds the fix to make before Gamevion is switched back on (item 162 step 0).

Also seen in the same check, not yet acted on: three storefront `TrackedOrder` schema-drift warnings (2026-11-14 to 16, delivered orders, a 2xx body that was not JSON, cause unknown); real Malaysian MLBB checks after release #802 (5 `isan/valid/MY`, 1 `uniplay/valid/MY`), which closes release #802's open check.

## 2026-11-16 — Affiliate deactivation hardened: read-only by route, bank-detail changes recorded (ADR-058 2026-11-16 addendum)

**Why.** The founder asked for an audit of affiliate and reseller deactivation before redesigning reseller deactivation (ADR-142, next). The affiliate findings are fixed here first, because they do not touch reseller code and one is money: `Affiliate\ProfileController::update()` had no `assertWritable()`, so a deactivated affiliate could change its payout bank details, and the monthly payout copies them when a ticket opens.

**Built** (`fix/affiliate-deactivation-hardening`):
- `EnsureAffiliateWritable` (`affiliate.writable`) on the whole affiliate portal group; opt-outs `pricing/preview` and `impersonation/end` pinned in `RouteAccessTest`. The `AssertsAffiliateWritable` trait and its 16 per-method calls are gone.
- `AffiliateStatus` enum cast on `affiliates.status`, `Affiliate::isActive()` at the nine former string comparisons; the model's `$attributes` default mirrors the column.
- `AffiliateBankDetailsService::change()`: the bank fields are no longer fillable; a locked write plus an `affiliate_bank_changes` row (migration `2026_11_22_100000`; FK column `impersonation_session_id`, since the long name was 65 characters, over MySQL's 64); after the commit, emails to the affiliate's logins and contact email (`emails.affiliate-bank-changed`) and to every admin through `BackupFailureAlerter` (area "Affiliate bank"). The three fields are required together.
- `AffiliateController::updateStatus()`: 422 for the primary affiliate; status, impersonation end and domain suspension in one transaction; `propagateChange()` flushes caches after the commit.
- The portal profile returns `writable` and locks its form with the existing `InactiveNotice`; the admin dialog no longer says "503".

**Found on the way.** The admin Withdrawals page already flags a ticket whose bank details differ from the last approved payout, so that was not rebuilt. Three tests set `status` to `'deactivated'` or `'suspended'`, values the code silently treated as inactive; production holds only `active`.

**Verified.** Backend suite 4,017 green; `AffiliateWithdrawalConcurrencyTest` green on MySQL (the new migration runs there); portal `tsc`, lint and 22 tests; admin `tsc` and lint. Dev DB migrated. Live on the local Herd backend with a throwaway inactive affiliate: profile `writable: false`, `PUT /profile` and `PUT /storefront/branding` 403, `POST /storefront/pricing/preview` 200; the portal profile page (Playwright) shows the notice with all five inputs and Save disabled. The throwaway rows were deleted afterwards.

**For ADR-142 (reseller), recorded here so it is not lost:** the bot's `.topupbaki` (and `.info`, `.checkid`, `.list`, `.batalbaki`) still runs for a deactivated reseller: `ResellerBotService` blocks only `.baki`, `.trackorder` and `.listharga`, and `ResellerWalletTopupService::initiate()` has no `is_active` check, despite a comment saying it does. `ResellerOrderPlacementService` checks `is_active` before taking the wallet lock.

## 2026-11-16 — Reseller dormancy and one reseller status seam (ADR-142, PRD §16 item 193)

**Why.** The founder wants approved resellers who never use the platform switched off: no transaction for 7 days → warned, then deactivated (not closed, so no refund) until an admin reactivates. Grilled in three rounds and stress-tested against the code (ADR-142). Production: three resellers, all active; with 7 days, all three would have been deactivated at some point.

**Built** (`feature/reseller-dormancy`):
- `ResellerAccountStatus`: the one writer of `resellers.is_active` (no longer fillable; the model default mirrors the column). `deactivate()` / `reactivate()` hold the wallet `ledger_accounts` row, write `deactivation_reason` (`manual`, `dormant`, `closed`), `deactivated_at` and a `reseller_status_changes` row, and end portal tokens. The admin toggle and Close account go through it.
- One denial (`ResellerDenial`, English and Malay): the portal login now refuses a deactivated reseller with the reason; `EnsureAccountType`; `EnsureResellerApiKey` (`RESELLER_INACTIVE`, message names the reason); the bot refuses every command except `.batalbaki` (ADR-135 decision 8, found in the trace); `ResellerWalletTopupService::initiate()` checks too. This closes the live bug: `.topupbaki` ran for a deactivated reseller.
- `ResellerOrderPlacementService` re-reads the flag under the wallet lock.
- `ResellerDormancyService` + `app:deactivate-dormant-resellers` (02:00 UTC = 10:00 MYT, `ROUTINE`): activity is the latest `wallet_debit` or `wallet_topup` ledger entry; anchor = latest of activity, approval, last reactivation, switch-on time; warning at day (period − lead); deactivation only when a warning for the same anchor went out the full lead earlier, never with a pending top-up, re-checked under the lock; `reseller_dormancy_notices` unique per spell; WhatsApp via the outbox, email via Plunk, an admin digest only on a day something happened.
- Settings on `platform_settings` (switch off by default, 7 days, 3-day lead, WhatsApp number), `PUT /settings/reseller-dormancy-policy` behind step-up; Admin → Settings → Reseller Inactivity; the Resellers page shows the reason and date, a status filter, the auto-deactivate state and a status-history dialog.
- Reseller API docs v1.6.2 (the `RESELLER_INACTIVE` message names the reason; code unchanged).

**Two gotchas hit.**
1. **The concurrency suite caught a double spend I introduced.** The first version of the seam's lock called `openAccount()` (a plain `firstOrCreate` SELECT) before `lockForUpdate()`. MySQL REPEATABLE READ fixes a transaction's snapshot at its first plain read, so the debit's later balance read missed a rival order's committed debit: two simultaneous orders of RM9.45 both passed on a RM10 balance (`ResellerOrderPlacementConcurrencyTest`). Fixed: only locking reads before the lock; the account is opened only when missing. Rule worth keeping: inside a money transaction, take the lock before any plain SELECT.
2. **The first migration broke the local dev DB.** A foreign key on `resellers` made sqlite rebuild the table, and the `llm_report_*` views blocked the rename, leaving only `__temp__resellers` (4 rows, intact). Recovered from a file copy taken first: in one transaction the views were dropped, `resellers` recreated from a fresh schema's DDL, rows copied, the temp table dropped and the views recreated; `integrity_check` and `foreign_key_check` clean, schema identical to a fresh migrate. The migration now adds plain nullable columns only (who made a change lives in the history). Recorded as `backend/AGENTS.md` gotcha 10.

**Verified.** Backend suite green after merging `staging` (count below in the PR); reseller concurrency tests green on MySQL (placement, closure, top-up, refund). The two key tests fail without their fix (order from a stale active copy; `.topupbaki` while deactivated). Admin `tsc` and lint. Live on local: a dormant reseller's portal login answers 422 with the reason and the WhatsApp number; Playwright screenshots of Settings → Reseller Inactivity, the Resellers page (warn tag "inactive", "for inactivity, 16 Nov 2026") and the history dialog ("Deactivated for inactivity · automatic"). Throwaway rows deleted afterwards.

**After release (founder):** turn the switch on and set the WhatsApp number. Resellers #1 and #2 would then be warned 4 days later and deactivated 3 days after that unless they transact.

## 2026-11-17 — Release #806: affiliate deactivation hardening, reseller dormancy (switch off)

The founder asked for it. `staging` → `main`, merge `9a3b9674`, carrying #803 (docs: #802 record, Gamevion timeouts), #804 (ADR-058 2026-11-16 addendum) and #805 (ADR-142). Two additive migrations. CI run `43911091142` green in every job, `deploy` included.

**Checked before release (production, read-only):** no pending or processing order, no pending top-up, no pending migration. The 33 failed jobs of the previous 24 hours were all `SyncSupplierCatalogJob` timeouts, the last at 10:05 UTC on 2026-11-16, before Gamevion was switched off.

**Checked after release (production, read-only):**
- The box runs `9a3b967` (release `83143684`); both migrations ran (batch 74); Horizon running; `/api/health` ok on every check; Vercel production green for all four apps.
- `app:deactivate-dormant-resellers` is scheduled at 02:00 UTC (10:00 MYT); dormancy is off (7 days, 3-day lead); the 3 resellers are active with no deactivation reason; the three new tables exist; no failed job since the deploy.

**Open (founder):** turn on Admin → Settings → Reseller Inactivity and set the support WhatsApp number (PRD §16 item 193); item 191 (Drift Threshold 1,000 IDR).

## 2026-11-17 — Founder switches after release #806: dormancy on, drift threshold 1,000 IDR, player checks off for FF/GI/HSR/ZZZ

All three set by the founder in the admin; checked read-only on production.
- **Reseller dormancy (ADR-142, PRD §16 item 193):** on since 09:14 UTC, 7 days, 3-day lead, support WhatsApp set. Every reseller's clock starts 2026-11-17 (last transactions: FixFast 2026-10-05, Naeem Industries 2026-10-22, AyrisShop 2026-11-17), so the first warnings are due 2026-11-21 and deactivations 2026-11-24 unless they transact. FixFast's login was given to CHIP for its review; the founder leaves it to deactivate and an admin reactivates it if CHIP asks. (An existing account can't be marked internal: `internal_reason` is set only at creation.)
- **Digiflazz Drift Threshold (item 191, closed):** `api_config.drift_threshold` = 1000.
- **Player checks (item 186):** `player_validator_enabled` = 0 on the six Free Fire games, Genshin, HSR and ZZZ; the nine MLBB games stay on. The founder leaves the check off until RedxGame gives official access or another official checker appears; the item moves to group D.

## 2026-11-18 — Database memory alert: root cause, ADR-144, backups that restore every table

**Trigger.** DigitalOcean emailed "Memory Utilization is running high" (critical, above 90% for 5 minutes) for `topup-prod-mysql`, four times on 18 Nov (90.2% to 91.3%). The founder asked for the cause and for a decision, not a patch.

**Found (read-only: SSH, `SELECT`, DO Insights).** The cluster is 1 GiB / 1 vCPU, not ADR-020's 2 GiB, and nothing recorded the change (ADR-114 rebuild). Memory sat flat for 14 days (about 83% → 86%, spikes to about 91%), no restart, 9–10 connections; November orders went from 39 (October) to 613 with no change in memory. Pulse was the database's main workload: 217k entries a week against about 22k business rows, 87% of them `cache_hit`/`cache_miss`, and `pulse_*` was 72 MB of the 101 MB database. Small tables (4–5 rows) answered in 0.3–2 s now and then; 2.4 million table-cache overflows. Full numbers: ADR-144 Context.

**Found while tracing the backup path (a latent bug, since ADR-039).** `exclude_tables` is `mysqldump --ignore-table`, which drops structure as well as rows, so no backup ever held `player_validations` or `order_credentials`. A disaster restore would have lacked both (Game ID check and Login Top-up down) while `migrations` said they existed. The restore test passed because it skipped them. mysqldump 8.4 on the box has no `--ignore-table-data`.

**Decided (ADR-144, grilled in three rounds, then stress-tested).** Keep 1 GiB on purpose; upgrade at the 95% alert, a database restart, or the 2026-12-03 small-table check (PRD §16 item 195). Pulse's `CacheInteractions` off by default. A structure-only companion dump for the excluded tables. Audit tables kept in full, revisit at 1 million rows or 500 MB. The stress test changed two answers (Redis `INFO` cannot stand in for Pulse's per-key hit rate; an order-count trigger had already been passed 15x without memory moving) and found four details that would have broken the build, below.

**Built (`fix/db-telemetry-hygiene`).**
- `config/database.php`: one `$dumpExcludedTables` list; a `mysql_dump_schema` connection, the mysql connection with the same dump flags plus `include_tables` and `do_not_dump_data`.
- `config/backup.php`: the companion is dumped only on MySQL; `database_dump_filename_base` = `connection`.
- `BackupRestorer`: `extractDumps()` returns every dump; `restore()` restores all of them under one empty-target check; `verify()` adds `excluded_tables_with_rows` (fails) and `excluded_tables_absent` (reported). `BackupRestoreTester` demands every live table once backups carry the companion. `app:restore-backup` warns when an older archive lacks the excluded tables.
- `config/pulse.php`: `CacheInteractions` defaults to off; the dashboard shows the Cache card only while it is on.

**Gotchas the stress test caught before they shipped.**
1. Spatie names a dump `{type}-{database}.sql`: the companion, being the same database, would have **overwritten the full dump** in the archive. Fixed by naming dumps by connection.
2. `extractDump()` returned only `$dumps[0]`, so the companion would never have been restored.
3. A companion without `--set-gtid-purged=OFF` and `--single-transaction` would fail to restore on DigitalOcean (the 2026-09-14 GTID incident) or lock live tables (ADR-099). Both dumps now share one flag set, and a test asserts both commands carry the flags.
4. Spatie silently skips a dump option it does not know, so a typo in `do_not_dump_data` would copy customer PII into every backup with no error. The new invariant (an excluded table must come back empty) fails the restore test in that case.

**Verified.** Backend suite 4047/4047 green locally; new tests: the real mysqldump commands for both dumps (`BackupDumpConfigTest`), restore of every dump, the excluded-table checks, and the operator command's warning. The real-MySQL proof (`BackupRestoreMysqlTest::test_the_excluded_tables_come_back_empty_with_their_structure`, a seeded `player_validations` row must not come back) runs in CI's concurrency job; this machine has no MySQL client. `config:cache` with `DB_CONNECTION=mysql` resolves both dump sources and the Pulse default.

**Done the same day (founder's request, through the founder's browser):** the DigitalOcean policy "Memory Utilization is running high" on `topup-prod-mysql` changed from 90% to 95% for 5 minutes, same email recipient; re-opened afterwards and confirmed at 95 (PRD §16 item 11).

**Open.** After release: Pulse's weekly entries down about 87%, the next nightly archive holds two dumps and its restore test passes with `excluded_tables_absent` empty, then the 2026-12-03 check (item 195).

## 2026-11-18 — Release #811: ADR-144 (backups restore every table, Pulse cache recorder off)

The founder asked for it and merged it. `staging` → `main`, merge `77762e37`, carrying #810 (ADR-144) and the docs PRs #807 and #808. No migration, no env change. CI green, `deploy` job succeeded.

**Checked before release (production, read-only):** no pending or processing order, 0 failed jobs in the previous 24 hours, backup run #109 (02:07 UTC) success with restore test passed, no pending migration.

**Checked after release (production, read-only):**
- The box runs `77762e3` (release `83310044`). Horizon was inactive and `/api/health` 503 for about 40 s while the deploy restarted it (release created 07:44:42 UTC, health 200 from 07:45:26); then `running`, 13 workers.
- Config: backup sources `["mysql","mysql_dump_schema"]`, dump names by connection; `CacheInteractions` off. Pulse entries after 07:45:30 UTC: `user_request` only, no `cache_hit`/`cache_miss`.
- **Backup run #110** (manual, the founder's "Backup Now", 07:48 UTC): success. The archive holds `db-dumps/mysql-mysql.sql` (44 MB) and `db-dumps/mysql-mysql_dump_schema.sql` (3.4 KB, structure only), both AES-256. Restore test passed with 140 tables (#109: 138; the two are `player_validations` and `order_credentials`), `excluded_tables_absent` and `excluded_tables_with_rows` both empty. Nothing left in `storage/app/backup-temp`.

**Open:** PRD §16 item 195's check on 2026-12-03 (small-table slow queries, Pulse volume).

## 2026-11-19 — Digiflazz Gagal callbacks lost the failure reason (PRD §16 item 196)

**Found (read-only prod audit, founder's request).** Every failed combo leg on production (20 of 20) had `order_delivery_legs.failure_reason` = NULL, so the admin's combo leg breakdown showed "—"; the reason ("Nomor Tujuan Salah", "Transaksi Gagal") was only in `laravel.log`. Tracing every writer and reader showed it was wider: 21 failed plain orders stored the raw callback with no `error_code`/`error_message`, so Order Detail's "Latest supplier result" showed no code or message either (the raw JSON sat behind the disclosure).

**Cause.** Five producers hand the finalize seam its evidence: the first attempt, the poll for an order and for a leg, the Gamevion webhook, and the Digiflazz webhook. Only the Digiflazz webhook passed Digiflazz's raw payload (`rc`, `message`); the others write `error_code`/`error_message`, which is what every reader uses (leg `failure_reason`, Order Detail, NeedsReview banner, Resend modal, `Order::deliveryRetryUnsafeWithSameReference()`, the reconcile reclassification).

**Built (`fix/digiflazz-webhook-failure-evidence`).** `DigiflazzWebhookController::evidenceFrom()`, used by the plain and combo branches: on Gagal it adds `error_code` = `rc` and `error_message` = `message` (the same mapping `DigiflazzAdapter` uses for `SupplierResponse::failure()`) and keeps the raw payload. Fixed at the one producer that drifted, not at the leg reader, so plain orders are fixed too and there is one evidence shape.

**Checked for delivery-state effects.** `error_code` drives two pieces of logic: the reconcile reclassification (needs_review → failed, Digiflazz codes) and the Resend disable (NeedsReview only). A Gagal callback always passes `outcomeConfirmedFailed`, so it lands on Failed, never NeedsReview; neither path changes for these orders, and the code written is the one the poll already writes.

**Verified.** The existing Gagal webhook tests now assert the evidence keys (plain) and `failure_reason` (both combo tests); red before the fix, green after. Backend suite 4047/4047; concurrency `FinalizePendingDelivery|OrderDeliveryLeg` 3/3 on MySQL. The 41 old rows stay as they are (history; the raw payload still holds the reason).

## 2026-11-19 — CHIP fee counted twice on overlapping settlement files (PRD §16 item 197, ADR-110 addendum)

**Found (read-only money audit, three forks: money in, cost and ledger, reports).** Every money-in, cost and ledger invariant held on production (details in the ADR-110 2026-11-19 addendum and below). One reporting bug: November's "Payment processing net gain/(loss)" read −RM14.81; the real figure is −RM0.03. Consecutive CHIP exports share their boundary day; the shared transaction is reconciled once (by the first upload), but the line subtracted the later file's whole fee total, shared day included.

**Built (`fix/settlement-fee-overlap-double-count`).** `MonthlyAccountingSummaryService::paymentProcessingGainLoss()` sums `local_fee_sen − fee_sen` over the `chip_settled_transactions` of the settlements whose `date_to` is in the month. One seam, every reader (Monthly Summary, operating profit, the Reports profit bridge, the month close) follows. No migration, no frontend change (the line's definitions still read true).

**Stress-tested before the code.** Unmatched rows (CHIP's fee still a loss, as before), the Settlement re-check (writes no settlement row), concurrent uploads (a losing row is never inserted), the period key (kept on `date_to`: per-row `settled_on` would move #7's 31 October rows into closed October). On prod, the new formula equals the old for settlements #1–#7 and differs on #8/#9 by exactly the shared day; September 0 and October 0 as closed, November −3 sen.

**Verified.** New end-to-end test (two overlapping files through the real ingest; −100 sen before the fix, 0 after) and the three existing period tests rewritten onto reconciled rows, with file totals set to a decoy so a regression to file totals fails. Backend 4048/4048.

**Audit notes for the November close (founder).** CHIP settlement files for 11–19 Nov not uploaded yet (380 orders, RM14,504.75); no KOL fee payment recorded for November (RM1,600 accrued). Accepted by ADR: about RM35 order-level cost above funded cost in November, from deposits recorded hours into the transfer day (ADR-134 decision 14). Voucher liability rolls forward to the sen (RM39.20); Digiflazz ledger equals its balance; every wallet and ledger invariant holds.

## 2026-11-20 — KOL fee as a share of sales, with a frozen monthly statement (PRD §16 item 165, ADR-118 2026-11-19 addendum)

**Decided (founder grill, 2026-11-19; stress test, 2026-11-20).** A share of the campaign's recognised **sales**, not profit: sales can be proven to a KOL line by line and reveal no cost. One fee row carries a fixed fee, a share (basis points) and an optional cap. The share never exceeds the campaign's profit that month and is at most the promo margin floor (one setting). The two-fork stress test (money, code) changed four decisions before any code: a reopen voids the statement and the re-close freezes a new one (the first text relied on drift, which carries only operating profit, and KOL fees sit outside it); the floor can't be lowered under a running share; terms are kept apart from amounts (`covers_until` counts the fixed fee only); closed months read frozen rows (a per-month recomputation was ~3,600 queries at 50 campaigns × 24 months).

**Built (`feature/kol-revenue-share`).**
- Migration `2026_11_24_100000`: `campaign_fees.revenue_share_bp` (default 0) and `revenue_share_cap_sen`; table `campaign_month_statements` (one per campaign per close, append-only except `voided_at`, unique on campaign + close).
- `RecognisedRevenue::attributedSales()`: the one base for the share, the profit limit and the statement lines (delivered orders at `selling_price`, settled partials at their kept amount; Failed and test orders never).
- `CampaignFeeSchedule`: `termsFor()` (the deal), `feeForMonth()` (frozen payable once closed, else live), `monthFigures()`, `freezeMonth()` / `voidMonth()` (the only statement writers), `assertFloorAllows()`. Every existing fee reader (Campaigns page, scorecard, Monthly Summary KOL lines, close net, Envelope preview) already routed through it.
- `MonthCloseService::close()` freezes after writing the close, in its transaction; `reopen()` voids with the close.
- `GET /api/campaign-statements/{statement}/pdf`: the Sales Statement (dompdf, the receipt pattern): shortened order number, date, game, package, player ID masked by `ContactMask::identifier()`, sales; the share computed once on the total; no cost or profit; a re-close says what it replaces, a voided one says it was replaced.
- Admin: the fee form takes "Share of sales (%)" and "Share cap"; the list and the Envelope campaign picker show terms ("RM 100.00 + 2% of sales"); the campaign page shows this month's live share and a Statements table with the PDF.

**Verified.** `CampaignRevenueShareTest` (9, red first): the share base (attributed, recognised, partial kept amount; Failed, test, other month and other campaign excluded), the profit and cap limits (never negative, the fixed fee stands), the floor at row write and on the setting, the close freezing every covered campaign with masked lines and `profit_lines.kol_fees_accrued_sen` = Σ frozen payable, a late stamp not moving a closed month, reopen → void → re-close, the fixed-only `covers_until`, ≤ 3 queries for 5 campaigns' accrued totals, the API and the PDF. Backend 4057/4057; admin `tsc`, lint, tests. Browser (throwaway sqlite backend, admin dev server): list terms, campaign page, the PDF downloaded and read (KLuq October: RM 450.50 sales, 2% = RM 9.01 + RM 100 fixed = RM 109.01; Mik4ca capped at RM 5), and the floor error on a 3% row.

**Gotcha.** CI's MySQL job failed on the first push: Laravel's default name for the statement table's unique index is 72 characters, over MySQL's 64 (sqlite accepts it). Named explicitly; the KOL, fee and month-close tests then passed on local MySQL (26/26).

**Not done.** No production data changes; the four live campaigns are fixed-fee rows (`revenue_share_bp` 0) and read exactly as before. Months closed before this release (September, October) have no statements; their fee is the fixed fee, which no row can change.

## 2026-11-20 — Server patching: a daily alert, a patch-window runbook, a smaller attack surface (ADR-145, PRD §16 item 198)

**Trigger.** The founder forwarded another company's internal notice about the 2026-11-19 PHP security release (8.5.13, 8.4.28, 8.3.37, 8.2.36; seven critical issues) and handed Claude the decision.

**Audit (read-only).**
- The box runs PHP 8.4.27. Ondrej's PPA, through both the `ppa.setup-php.com` mirror and Launchpad, still had 8.4.27 on 2026-11-20.
- unattended-upgrades covers Ubuntu's security pocket only, so PHP, nginx, Redis, Node and the MySQL client are never patched by it.
- `/var/run/reboot-required` is present: the running kernel is 6.8.0-124, with 142 to 149 and `libc6` installed but waiting. 40 packages are upgradable.
- CVE exposure: FPM smuggling needs `fastcgi_keep_conn` (not set). Upload progress needs a runtime switch of a non-default `serialize_handler` (ours is `php`; Laravel uses its own sessions). The timezone use-after-free has no published preconditions yet.
- The origin rejects non-Cloudflare requests (Authenticated Origin Pulls: 400 when hit directly).
- Redis and Memcached listen on `0.0.0.0` but are closed from outside. All Redis clients are local; Memcached has none.
- FPM loads six extensions the app doesn't require (`composer check-platform-reqs`).
- The quietest hours over the last 30 days are 03:00 and 06:00 MYT.

**Decided (ADR-145).**
- No maintenance mode.
- Third-party repositories are patched in planned windows (full upgrade, then reboot), not automatically.
- A daily alert closes the "no signal" gap.
- The first window also binds Redis to localhost and purges Memcached and the unused extensions.

**Built (`feature/server-patch-alert`).**
- `App\Services\Ops\ServerPatchCheck` checks the running PHP against `php.net/releases/?json=&version=<branch>`, plus `reboot-required` and its package list, de-duplicated.
- `app:check-server-patches` runs as task `server-patch-check`, daily at 01:00 UTC (09:00 MYT), routine tier. It emails through `BackupFailureAlerter` (area "Server") once per problem, then every 7 days while open. When php.net fails, it logs a warning and sends nothing.
- Checked on the box (read-only tinker): php.net answers 200 with 8.4.28, and the reboot file and its package list are readable as `forge`.

**Verified.** `CheckServerPatchesCommandTest` (5 tests, red first) and `TaskScheduleTest` pass. Backend 4062/4062.

## 2026-11-20 — OpenWA v0.29.1 → v0.30.3, `TRUSTED_PROXIES`, retired reply job deleted (PRD §16 item 183)

**Why v0.30.3, not v0.30.0.** Item 183 named v0.30.0 for the inbound-media crash fix (`TypeError: terminated`) and the `passkey_required` restriction. v0.30.1–v0.30.3 add, among others, an ack for the top-level `<status>` stanza that made WhatsApp end a Baileys stream about 50 minutes later (`Stream Errored (ack)`). Read before upgrading: the release notes and `docs/14-migration-guide.md` for v0.30.0–v0.30.3 (every upgrade hazard is MCP-only, and we don't use MCP), no OpenWA DB migration between the two tags, `.env.example` changed only an MCP comment, engines `node >=22.19` (box: 22.23.4). Nothing in the repo filters on `baileys_connection_dropped`, which v0.30.0 renamed for the post-link 515 close.

**`TRUSTED_PROXIES`.** The path is Cloudflare → nginx on the box → `127.0.0.1:2785`. nginx already rewrites `$remote_addr` to the real client from the Cloudflare ranges (`/etc/nginx/conf.d/cloudflare.conf`, `real_ip_header X-Forwarded-For`) and appends it to `X-Forwarded-For`; OpenWA walks that header right to left past trusted hops (`src/common/utils/ip.ts`). So `127.0.0.1,::1` is enough, without the Cloudflare ranges.

**What ran (founder, 2026-11-20).**
- `scripts/openwa-upgrade.sh build v0.30.3`: built in the background past the 120 s tool limit, as expected. Both new install-time patches applied (`patch-baileys-media-stream`, `patch-baileys-status-ack`).
- `TRUSTED_PROXIES=127.0.0.1,::1` appended to `~/openwa-deploy/shared/.env` (idempotent guard).
- Daemon stopped in Forge, `switch v0.30.3` (backup `~/openwa-backups/openwa-v0.29.1-20261120-0825.tar.gz`, 232M), daemon started. Down about 08:25–08:26:43 UTC.

**Before / after (read-only).**
- Before: `/api/health/whatsapp` `ok`, both sessions `ready`; OpenWA 0.29.1; 20 "TRUSTED_PROXIES is empty" warnings in the daemon log.
- After: the process runs from `releases/v0.30.3`; both sessions auto-started and `ready` within 6 s; `/api/health/whatsapp` `ok`; five `session.status` and one `message.sent` webhook events `dispatched`, 0 delivery failures since the restart; a real CS message sent at 08:27:07 UTC; 0 `TRUSTED_PROXIES` warnings since boot.
- The boot warnings `API_KEY_PEPPER is not set` and `No explicit CORS_ORIGINS` are not new: 26 of each since 2026-09-25.

**Code.** `SendResellerBotReplyJob` and its test deleted (no dispatcher since the ADR-116 2026-11-14 addendum; 0 queued on prod). Its 7 old `failed_jobs` rows can no longer be retried, which is fine: they are lost bot replies from before the outbox. `HorizonQueueCoverageTest` loses its queue-pin test; `WhatsAppHardeningEdgesTest` now asserts `SendCustomerWhatsAppJob` is the only `sendNow()` caller.

## 2026-11-21 — First server patch window: PHP 8.4.28, kernel 6.8.0-151, Redis on localhost (PRD §16 item 198, ADR-145)

**What ran (founder, over SSH as `forge`, 20:59–21:12 UTC = 04:59–05:12 MYT).** The `forge` sudo password had been lost. Forge doesn't store it and has no reset button, and our SSH key is refused for `root`. The founder set a new one with `passwd forge` from DigitalOcean's Droplet Console, which needs no reboot. Then the ADR-145 runbook:
- The PPA had `php8.4-fpm` 8.4.28-2 as candidate.
- `redis.conf` line 93 `bind 0.0.0.0 -::1` → `bind 127.0.0.1 -::1`, then Redis was restarted. `ss` showed only `127.0.0.1:6379` and `[::1]:6379`, and `redis-cli ping` answered `PONG`. Claude checked right after: Horizon running, `/api/health` 200.
- Purged `memcached`, `php8.4-{memcached,imap,swoole,pgsql,soap,imagick}`.
- `apt update`: the Ondrej PPA's label changed to "PPA for PHP (deprecated)", and the founder accepted it with `y` (ADR-145 2026-11-21 addendum).
- Non-interactive `full-upgrade` with `--force-confold`: 61 upgraded, 14 new, 11 systemd packages deferred by Ubuntu's phasing. `redis.conf` was kept ("Keeping old config file as default"). `autoremove` removed kernel 149 and the Memcached/IMAP/pgsql libraries.
- `sudo reboot` at 21:10:49 UTC. SSH answered again within a minute.

**Before → after.**

| | Before | After |
| --- | --- | --- |
| PHP CLI / FPM | 8.4.27 / 8.4.27 | 8.4.28 / 8.4.28 |
| Running kernel | 6.8.0-124 (up 57 days) | 6.8.0-151 (124 kept as the GRUB fallback) |
| `/var/run/reboot-required` | present (`libc6`, kernels 142–149) | gone |
| nginx / Redis / MySQL client / Node | 1.31.6 / 8.8.1 / 8.4.11 / 22.23.4 | 1.31.9 / 8.10.3 / 8.4.13 / 22.23.5 |
| Listeners | Redis `0.0.0.0:6379`, Memcached `0.0.0.0:11211` | Redis `127.0.0.1` and `[::1]` only, 11211 closed |
| Pending upgrades | 74 | 11 (phased systemd) |

**Verified after the reboot (read-only).**
- `php8.4-fpm`, nginx, redis-server, supervisor active, `systemctl --failed` empty.
- `/api/health` 200, Horizon running.
- `SchedulerLiveness::criticalTasksHealthy()` true, with tasks recorded at 21:13 UTC.
- OpenWA auto-started, both sessions `Session ready` at 21:11:56 and 21:11:59 UTC, local health 200.

**nginx CVEs closed by this window.** DigitalOcean emailed the founder at 03:46 MYT the same morning about CVE-2026-123633 and CVE-2026-123007: critical, CVSS 9.2, unauthenticated code execution through HTTP/2, fixed in 1.30.7 stable and 1.31.9 mainline. The box serves HTTP/2 (`http2 on;` in 5 server blocks), from nginx.org's mainline repository, so the upstream version is the proof. After the window it runs 1.31.9, with a master process started at 21:11:33 UTC, after the reboot. Exposure ran from disclosure on 2026-11-18 to this window, with the origin reachable only through Cloudflare.

**Not yet seen.** A paid order created after the reboot that delivers. The daily `server-patch-check` sending nothing can't be checked until #816 is released: it is on `staging` only.

**Gotchas.**
- A plain `apt full-upgrade -y` would have stopped at dpkg's conffile question for the edited `redis.conf`. The runbook now uses `--force-confold` (ADR-145 addendum).
- Harmless noise: apparmor's postinst `Illegal number: yes`, `my.cnf` alternative "broken" (the stopped local `mysql-server`), and the motd showing 100% swap before the reboot (12 MB after).
- Not caused by the window: order #853's leg 1 failed at Digiflazz with "Cut Off (Perbaikan Sistem Seller)", a supplier maintenance cut-off. Its first attempt was at 20:41 UTC, before the window. Leg 2 delivered, so the order shows `partially_delivered` for an admin to resend or settle.

## 2026-11-21 — Pre-release review of #820: KOL share input fix, patch-alert wording

The founder asked for a review of everything in release #820 (#813–#819) before it merges to `main`: maintainable, reliable, no patching over.

**Checked and kept.**
- `CampaignFeeSchedule`: the share, limit and freeze maths.
- Settled partials: `platform_profit` is already the kept profit (`OrderSettlementService`), the same base the ADR-139 rebate reads.
- Every `feeForMonth` reader: the Monthly Summary and the ReportService scorecard.
- The frontend move from `monthly_fee_sen` to `terms`.
- #814's other readers of `file_fee_sen` / `matched_fee_sen`: none feed the P&L.
- #813's `evidenceFrom()`.
- The append-only guard on `CampaignMonthStatement`'s model events. It mirrors `LedgerEntry` and `BudgetEnvelopePosting`, and the one write path (`freezeMonth` / `voidMonth`) is the real seam.

**Fixed: a typed "2%" saved a 0% KOL share.** The admin fee form turned the share with `Math.round(Number(share) * 100)`. `"2%"` and `"1,5"` gave `NaN`, which JSON sends as `null`, and the backend saved `revenue_share_bp` = 0 with no error. A fee row can't be edited once saved, and a new row must start after the latest one, so that month could not be corrected. `admin/src/lib/campaign-input.ts` `toBasisPoints()` accepts `2`, `2%` and `1.5`, and turns anything unreadable into -1, which the server rejects (`campaign-input.test.ts`, 3 tests). It is a separate module because `campaigns.ts` imports `@/` aliases, which the admin's `node --test` runner can't resolve.

**Wording: the patch alert no longer hardcodes `php8.4-fpm` or names Ondrej's PPA.** The branch comes from the running PHP, and the source is about to move (PRD §16 item 199).

## 2026-11-21 — Release #820 (`staging`→`main`)

**What shipped.** #813, #814, #815, #816, #818, #821, and docs #809, #812, #817, #819 (PRD §14). The founder merged #820 after the first patch window and the pre-release review (#821). Main CI was green on every job, including `deploy` and `playwright`. Merge `74385e7d`, box release `83604218`.

**Checked on prod after the deploy (read-only).**
- Migration `2026_11_24_100000_add_revenue_share_to_campaign_fees` ran in batch 75.
- `/api/health` 200, Horizon running, `criticalTasksHealthy()` true, 0 failed jobs since the deploy.
- All 7 `campaign_fees` rows read `revenue_share_bp` = 0, so every KOL fee is unchanged until a share is set. `campaign_month_statements` is empty. November's close (in December) freezes the first ones.
- `server-patch-check` is scheduled (`0 1 * * *`, 09:00 MYT). `ServerPatchCheck::problems()` run by hand returns `[]`: PHP 8.4.28 is current, and no reboot is waiting. The first scheduled run should send nothing.

## 2026-11-21 — CS assistant: our own sends were kept as staff in `@lid` chats (ADR-136 2026-11-21 addendum)

**Found** while reviewing CS knowledge with the founder, from `cs_bot_drafts` graded "different" against what were plainly our status cards.
- On prod, 110 of 801 outgoing messages labelled staff are our own customer notifications: 84 status cards and receipts. Zero notifications had ever been classified as system.
- `CsSenderClassifier` narrowed every rule to the chat (`chat_id`, or `phone` + `@c.us`). WhatsApp echoes a send to a phone in the chat's `@lid` privacy id, so even an exact message-id match was missed. CS message 1851 and notification 321 share `3EB0AABC70C7356E13DBEF`.
- `CsMessageCaptureTest` only ever used `@c.us`.

**Every reader of the label, checked.**
- `CsShadowJudge::staffAnswer()`: 46 drafts were graded against a card.
- `CsShadowDrafter::burst()`: stopped at a card, cutting the question short.
- Live's staff pause: would have paused after every receipt.
- `CsKnowledgeSuggester`: skips system, so cards read as staff leaked into suggestions.

The fix is at the one seam they share, the classifier.

**Fixed (`fix/cs-classifier-lid`).**
- The classifier looks across the whole `customer-support` session for the message id, the exact text within 2 minutes, and a send in flight. `forChat()` is deleted and `classify()` loses its chat argument (two callers).
- Three red-first tests cover an `@lid` chat: id, text and wait.
- `cs:reclassify-outgoing` (`--dry-run`, idempotent, tested twice) repairs stored rows through the classifier, and ungrades the Shadow drafts whose 120-minute answer window held one. The nightly judge grades them again. Their old judge cost is overwritten, a few cents in all.
- The founder runs it after release (PRD §16 item 201).

**Also fixed: no Shadow draft for what the inbound service answers itself.** Prod had 32 such drafts: 24 were only the storefront's prefilled "Notify Me" text ("Salam, saya nak terima update order … di WhatsApp.") and 8 were `STOP`/`START`. `CsShadowDrafter::hasQuestion()` already skipped a burst that was only an order number. It now also skips these, with their exact masked text in one constant that names `OrderStatusTracker.tsx`. The same text followed by a real question still drafts (`CsShadowTest`). Backend 4060/4060 before this last change, CS tests 29/29 after.

## 2026-11-21 — CS knowledge review: 11 new entries, the 237-suggestion backlog cleared (data only, ADR-136)

The founder approved, in Malay, 11 new entries drafted from the 54 "no knowledge" handovers and staff's real answers, and a plan for the backlog. Claude ran it in the founder's logged-in admin tab through the same endpoints the buttons call (`/api/cs-knowledge/...`, recorded as the founder's review). No deploy: entries are data.

**New entries (ids 10–20), all brands unless noted:**
- 10 admin hours, 11am–12am; website orders run 24 hours.
- 11 PUBG Mobile takes 5–30 minutes.
- 12 a refund is a voucher, not cash.
- 13 vouchers have no expiry (prod: 0 of 36 have one), and the balance is paid as usual.
- 14 a cancelled unpaid order frees its voucher after about 30 minutes (CHIP's `due`).
- 15 open TikTok links in Chrome or Safari.
- 16 payment trouble: try the other method, then send a screenshot and the bank.
- 17 we don't sell game accounts.
- 18 PUBG Mobile Global is the normal PUBG.
- 19 becoming a reseller: the onboarding form, tiers by monthly sales, docs (PekanGame only; no tier markup, per AGENTS.md).
- 20 reseller application follow-up (PekanGame only).

**Backlog, 237 pending → 0.**
- 48 merged as distinct phrasings: 24 into existing entries, 24 into the new ones. Only 8 of the 86 near-identical "check my order" phrasings went into entry 8, to keep it readable.
- 189 rejected. Their answers depended on one order ("kejap ya kita check"), were our status cards mis-kept as staff (the classifier bug above), described a passing incident (PUBG checker, Midas lock, UC closed for the day), were small talk, or were brand-specific or stale.
- Duplicate questions were removed from 8 entries afterwards. Every entry is at 19 questions or fewer, under the 20 the edit form allows.
- Knowledge now holds 20 approved entries.

**Deliberately not knowledge:** incidents. Use an entry with `valid_until` while one is live, or let `order_failed` hand over as it does.

## 2026-11-21 — Reseller dormancy WhatsApp never sent: the bot sender treated it as a supplier post (ADR-142, ADR-116)

The first dormancy run (21 Nov, 10:00 MYT) warned the right two resellers (#1 FixFast, #2 Naeem Industries, both idle since the 17 Nov switch-on). Email went out (no Plunk failure logged), but both group messages (outbox #322, #323) ended `skipped` with "The order is no longer waiting for this supplier".

**Cause.** `SendCustomerWhatsAppJob::text()` sent every bot-session row that was not a reply or a rebate event to `SupplierGroupNotifier::prepare()`. That method re-checks the row's order and returns null when there is none, so a dormancy row, which has no order, was always skipped. Rebate (ADR-139) had been special-cased; dormancy (ADR-142) was not. The dormancy tests ran with `Queue::fake()` and checked only that the row was queued.

**Fix.** The routing is inverted, so no new bot event needs a special case:
- `SupplierGroupNotifier::isOrderEvent()` names the only rows finished at send time (`supplier_order_post`, `supplier_sla_reminder`).
- Every other bot row (replies, rebate, dormancy, anything later) sends its queued text.
- `RebateNotifier::isRebateEvent()` lost its only caller and was removed.
- A red-first test runs the sender on both dormancy rows and asserts `sent`. It reproduces the prod error without the fix.

**Still open after release.** The 21 Nov group warnings stay skipped. Re-sending them is a prod write that needs the founder's go-ahead. Without a transaction, Naeem Industries is deactivated on 24 Nov, so this fix must reach `main` before then for that group notice to arrive. FixFast transacted later on 21 Nov, so its idle spell restarted.

## 2026-11-22 — ADR-147 PR 1: Digiflazz cutoff parsed once, one "sellable now" seam, cutoff as a preference (item 202)

First of ADR-147's four PRs (decisions 1–8).

**What changed.**
- `SupplierCutoff` is the one parser of Digiflazz's `start_cut_off`/`end_cut_off`. It reads prod's unpadded values (`0:15`, `23:0`, `5:0`), the window is `[start, end)` in WIB and may wrap midnight, and start equal to end (the founder: no cutoff, sells 24 hours), missing or unreadable is null. `WibTime` is the only place that names `Asia/Jakarta`.
- `supplier_products.cutoff_start_min/end_min` hold the parsed window, backfilled from the raw strings by the migration. The raw strings stay for display.
- `PackageAvailability::snapshot()` loads every cutoff a listing needs in one query (plus two for combos) and answers per package: in cutoff (with a 5-minute buffer, a constant until PR 2's per-supplier setting), and when it ends (UTC). A combo is in cutoff when any component is.
- `AvailabilitySnapshot::cheapest()` is the one pick: outside cutoff first, then the caller's price, then id. `Package::cheapestActiveFor()` (reseller API and bot) and `dedupeActivePerGame()` (reseller listing) use it with cost. `CatalogController` uses it with the brand's selling price, and `price_from_sen` now follows the package the listing shows. An invariant test pins that the two picks agree.
- A package in cutoff still sells when every sibling is in cutoff, and `is_active` is never touched (decision 4).
- The bot's `.order` passes the price `.list` shows now as `maxPriceSen`, and a pick that moved inside the 60 s listing cache is refused with "Harga baru berubah…", nothing debited (decision 7).
- `PendingReactivationAutoApprover`'s `cutoff_window` trigger is removed; its two tests are replaced by one proving a cutoff never resells on its own.

**Gotchas.**
- Every old cutoff test used padded `'23:00'`/`'01:00'`, which is why the string-compare bug never showed. The new tests use prod's formats.
- `ResellerCatalogServiceTest`'s query bound went 2 → 3 (one cutoff query, still flat in the game count).
- Local `/api/catalog/games` 500s under `CACHE_STORE=database` (`backend/AGENTS.md` gotcha 5), not this change. Checked with `CACHE_STORE=redis php artisan serve --no-reload`: both catalog endpoints return 200.

`php artisan test`: 4,089 passed.

## 2026-11-22 — ADR-147 PR 2: resell at once, atomic Stage 1, status breaker, validated supplier settings (item 202)

Second of ADR-147's four PRs (decisions 15–21).

**What changed.**
- **Resale.** `supplier_products.status_since` (written by Stage 1 only when `status_raw` changes) replaces `consecutive_active_syncs`, which the migration drops. `PendingReactivationAutoApprover` is now one rule: a package off for `supplier_sync` goes back on sale at the first successful sync that sees its product active after the deactivation, once the supplier's `resale_min_wait_minutes` (default 0) has passed. Its log trigger is `supplier_confirmed`. The `PENDING_REACTIVATION_AUTO_APPROVE` / `REACTIVATION_*` env keys are gone from config and `.env.example`.
- **Stage 1.** `ProductSyncService` writes one transaction per supplier with bulk `upsert`s in chunks of 500, instead of about 3,170 queries. A product missing from a successful price list turns inactive with `status_since` now, but its `last_synced_at` stays stale so the vanish check still sees it. An empty list marks nothing, the same guard as the prune.
- **Status breaker.** `SupplierSyncPolicy::throughStatusBreaker()` is shared by both directions. When more than `status_breaker_pct` (default 10%, at least 1, 0 = off) of a supplier's sellable non-combo packages would switch in one run, only changes the previous sync already saw apply. The run's `stats.status_breaker` records what was held.
- **Finder.** `PendingReactivationFinder` keys products by (supplier, ref), so one supplier's product can no longer vouch for another supplier's package.
- **Logs.** `deactivation_logs.code` records why a package went off. `app:prune-sync-logs` (daily, `sync-log-pruning`) drops `deactivation_logs` and `package_reactivation_logs` rows older than 180 days. `price_sync_runs` and `price_change_logs` are kept.
- **Settings.** `SupplierSyncPolicy` replaces `PriceSwingPolicy` and is the one reader. `SupplierConfigSchema` has a `number` type: blank is the default, 0 is kept, and anything else is refused on save, only for the keys sent so a legacy value never blocks a save. Every numeric supplier setting now uses it. The admin form (`SUPPLIER_FIELD_DEFINITIONS`) mirrors it and adds Cutoff Buffer, Resale Wait and Status Breaker %. `PackageAvailability` reads each supplier's buffer, querying suppliers only when a cutoff is present.

**Gotchas.**
- The breaker needs a floor of 1: with nothing on sale its limit was 0, so one comeback tripped it.
- `datetime` columns drop microseconds, so "seen before this run" compares whole-second timestamps, as `PackagePriceSyncService` already does.
- Dropping a column on `supplier_products`, which `llm_report_catalog` reads, was checked on a copy of the dev sqlite first (`backend/AGENTS.md` gotcha 10). Laravel uses sqlite's native `DROP COLUMN`, so the views survive.
- Item 173's "waits six syncs" test became "resells on the next sync" (decision 15).

`php artisan test`: 4,094 passed. Admin: `tsc`, `lint` and 25 unit tests pass. The admin form change was not checked in a browser; check it on the PR's Vercel preview.

## 2026-11-22 — ADR-147 PR 3: automatic sibling failover and the rc 58 hold (item 202)

Third of ADR-147's four PRs (decisions 9–14, and the 2026-11-22 build addendum).

**What changed.**
- **`OrderFailoverService::requeue()`**, called under the order lock from `fulfill()`'s confirmed-Gagal branch and from `finalizePendingDelivery()`, before Failed is written. On rc 53, 55, 58, 62, 66, 68 or 71 from Digiflazz it swaps once to the cheapest sibling (same game and denomination or catalog code, active, not a combo, on an active API supplier, outside cutoff first) whose gate cost leaves the platform at least its channel's floor. The order goes back to NotStarted with no reference, and a fresh `FulfillOrderJob` sends the sibling under a new reference. Failed is never written in between, so the reseller webhook, bot message and wallet auto-refund don't fire.
- **Hold.** On rc 58 with no sibling, when the stored window ends within `hold_cap_minutes` (default 120), the order waits as NotStarted with `orders.fulfil_not_before` and one delayed job. `fulfill()` phase 1 returns without change before then, the reconcile sweep skips it, and it alerts once if still unsent 15 minutes after. The founder chose to fail at once when the window ends past the cap or isn't stored.
- **One money formula.** `ResendImpact::of()` / `apply()` hold the resend's formula and swap write, used by the admin resend and the failover. The affiliate share is kept; the platform absorbs the cost difference. The gate cost is the higher of catalog cost and the synced supplier price.
- **History.** The refused attempt is recorded first, then a `failover` or `hold` row (pending) that the next attempt closes with its outcome.
- **Settings.** `hold_cap_minutes`, `failover_storefront_floor_sen` (0), `failover_reseller_floor_pct` (0.5) on Digiflazz in `/middleware`.

**Gotchas.**
- `supplier_id, supplier_package_ref` is unique on `packages`, so a "same seller product under another package" exclusion would be dead code. Dropped.
- An admin's package resend is never swapped (`recordAttempt: false`, or a Pending `resend` row), and a NeedsReview order is never requeued: `requeueAfterConfirmedFailure()` accepts only Processing or Pending.
- The storefront labels a paid NotStarted order "Waiting for Payment". PR 4 owns the held display and should ship with this.
- A stale `llm_report_*` view in docker MySQL broke the first concurrency run (`backend/AGENTS.md` gotcha 8).

**Tests.** `OrderFailoverTest` (17 cases: floors per channel, live price gate, once only, rc 51 never, cutoff ranking, excluded siblings, admin resend, hold, cap, unknown window, webhook path, reconcile). `OrderFailoverConcurrencyTest` covers the four proofs ADR-147 requires: failover against the wallet auto-refund sweep, against an admin settle, a released hold's job against the reconcile re-dispatch, and two webhooks for the refused reference. `php artisan test`: 4,111 passed. Admin: `tsc` and `eslint` clean.

## 2026-11-22 — ADR-147 PR 4: held status, cutoff times and "Off at supplier" on every surface (item 202)

Last of ADR-147's four PRs (decisions 8, 14 and 20; the second 2026-11-22 addendum).

**What changed.**
- **Held orders.** `Order::heldUntil()` (NotStarted with `fulfil_not_before` in the future) reaches the storefront track page and live push, the portal's order lists, the Reseller API `Order` (`held_until`) and the bot's status reply. The storefront shows "Held until HH:MM", and any paid NotStarted order now reads Processing instead of "Waiting for Payment".
- **Cutoff times.** The Reseller API catalogue and the bot's `.list` carry `available_at` for a package inside its supplier cutoff. It still orders. Each surface formats UTC in Malaysia time from one helper.
- **Storefront cache.** The package listing and the games index (`price_from_sen`) moved to the 60-second `scheduledCatalogCache`, since the cutoff-ranked pick changes with the clock.
- **Off at supplier.** `OffAtSupplierController` replaces `PendingReactivationController`: packages off for `supplier_sync`, `supplier_issue` or `unfunded`, with reason, age, supplier status and cutoff; Dismiss and bulk Dismiss only. The admin section is its own component, which takes the Price Sync page from 760 to about 610 lines. The stat card is `off_at_supplier_count`.
- **Product Manager** shows each product's cutoff (WIB) under its ID.
- **Docs-site.** `openapi.json` re-exported; `first-order.md` explains `held_until` and the one-time return to `not_started`.

**Gotchas.**
- Scramble published `available_at` as plain `string` whatever the docblock said (`?string` or `string|null`), because it infers from the code. An explicit `!== null ? (string) … : null` made it `string|null`. A `//` comment on that line also reached the public spec as the field's description, so it is now a partner-facing docblock.
- Calling `refreshAll()` from the page's mount effect tripped `react-hooks/set-state-in-effect` once it bumped the section's reload key. The mount effect now loads only what has no effect of its own.
- `PackageSwitchOffTest`'s allow-list named the old controller file.

**Tests.** `php artisan test`: 4,112 passed (new: `OffAtSupplierControllerTest`, `Adr147HeldOrderDisplayTest`, the catalogue `available_at` case; `OrderWireShapeTest` and the catalogue shape updated). Admin, storefront and portal: `tsc`, `eslint` and unit tests pass (`display-time.test.ts`, portal `deliveryBadge` held case). Checked in a browser on a local stack (this branch's backend on the dev DB, rows set temporarily and restored after): "Off at Supplier" lists reason, age, supplier status and cutoff, the stat card follows, Dismiss moves a row to Manually Dismissed; Product Manager shows the cutoff; the Digiflazz form shows the three failover settings; the storefront status page of a held order reads PAID, PROCESSING and "Held until 20:28" (12:28 UTC). The browser check showed the cutoff unpadded ("23:0–0:30"), so `SupplierCutoff::label()` and the admin's `formatCutoff()` now pad it ("23:00–00:30 WIB"). The Vercel previews call the production API, which runs `main`, so they could not show these screens. Not checked in a browser: the portal's held badge (covered by its unit test).

## 2026-11-22 — Another brand no longer names PekanGame in search (ADR-140 2026-11-22 addendum)

The founder saw Google answers placing OhahaStore "under PekanGame".

**Found (live HTML, read-only).** ohahastore.com and pajostore.com showed "Why Choose PekanGame?" on the home page (hardcoded), and the shared legal text still carried literal "PekanGame"/"Pekan Game" in Terms (4, plus a link to `pekangame.com/refund-policy`), About Us (4) and Refund Policy (2). Privacy was already clean. pekangame.com names no other brand. Robots, sitemaps and `llms.txt` were clean.

**Production content change (founder asked, 2026-11-22).** Through the admin's own editor (Settings → Footer Settings), every remaining "PekanGame"/"Pekan Game" became `{store_name}` and the refund link became `/refund-policy`, then Save. Prod after: Terms 15 `{store_name}` / 0 "pekangame"; Privacy 12 / 0; About Us 6 / 1 (the email); Refund 2 / 2 (the email, text and `mailto`). Before: Terms 12/5, About 2/5, Refund 0/4. The shared email stays (founder).

**Code.** The home heading takes the serving brand's name. Legal pages are `noindex, follow` and out of the sitemap on every brand but the primary (`legalPageRobots`, `buildSitemapEntries({ legalPages })`). Storefront `tsc`, `eslint` and unit tests pass (new: sitemap without legal pages, `legalPageRobots`). Not checked in a browser: a Vercel preview cannot pose as another brand's host; check the live `<meta name="robots">` on ohahastore.com/terms after release.

**Gotcha.** "Cheaper With Membership" in the same home section also shows on an affiliate brand, which has no membership. Not a search issue; left as is.

## 2026-11-22 — A brand promises only what it offers: `BrandCapabilities`, storefront facts in settings, shared text never names the primary (ADR-140 2026-11-22 addendum 2)

The founder asked for a whole-wording audit after PajoStore's home page said "Cheaper With Membership". Their words: "maintainable, reliable, scalable, no patching".

**Found (read-only, live HTML of all four domains + prod `SELECT`s).** The owned/affiliate toggle was not the cause: `membershipEnabledEffective()` already held the rule and the menus, `/membership` and checkout obeyed it. The storefront inferred each feature separately (layout from `listPlans().length`, footer and sitemap from the Game ID Checker families, sitemap from the joki catalog), and the home page's hero, Popular Picks note and "Why Choose" cards asked nothing. They promised Membership, "within 3 minutes" and 24/7 on every brand. Shared admin content had the same gap: the central Meta Templates ("Nikmati harga diskaun ahli, proses automatik saat demi saat") rendered on every brand's game pages, and the delivery time appeared five different ways. **The About Us "Partnership Email" link on every brand, the primary included, was `mailto:business.fixfastapp@gmail.com` behind the text `business@pekangame.com`**, so partnership mail went to an affiliate. It predates the session's earlier edit, which had counted text, not link targets. The founder fixed it in the admin; after: DB and all four live About Us pages carry only `mailto:business@pekangame.com` (checked 12:24 UTC). Robots, sitemaps and `llms.txt` of all four brands name only themselves. Every shared text field in prod (FAQ, central SEO settings, games' SEO/description/notes/delivery text, brandless CS entries) has zero "pekan game" in any form, so the new rule refuses nothing that exists.

**Code.** `App\Support\BrandCapabilities` (each flag calls its feature endpoint's own rule; Joki also needs the calculator set up, which the endpoint 404s without, a gap found while writing the test). It is on `/api/catalog/branding`, read fresh outside the cache. The storefront reads `branding.capabilities` in `SiteConfigProvider`, the footer, sitemap, `llms.txt`, the home page and the metadata of the four feature pages (`CLOSED_PAGE_META`; the 404 title used to name the feature, on `/check-id` and `/price-list` too, not just the two the audit saw). The home copy is `lib/home-highlights.ts`. `platform_settings.delivery_estimate` (default "Average delivery: 1–5 minutes", also `Game::effectiveDeliverySubtext()`'s fallback, read once per request) and `support_hours` are edited in Settings → Platform; a change purges the storefront cache. `App\Rules\SharedBrandText` sits on the FAQ, SEO settings, game SEO, game edit, login-game create, platform settings and brandless CS entry requests; `SharedTextNote` is in the four SEO/FAQ editors.

**Verified.** Backend suite 4120 passed (new: `BrandCapabilitiesTest`, each flag equal to its endpoint on the primary, an owned brand and an affiliate; `SharedBrandTextTest`). Storefront `tsc`, `eslint`, 42 unit tests; admin `tsc`, `eslint`, 25 tests. Local `migrate` ran the new migration. A local dev server rendered the home page per brand: primary and OhahaStore (owned, Membership on) show the Membership card and menu, the local affiliate shows "Wide Game Selection" and no Membership anywhere, none shows "within 3 minutes", "24/7" or "3-Minute".

**Gotcha.** Local `listGames` failed on the affiliate host with "This cache store does not support tagging" (backend gotcha 5, `CACHE_STORE=database`), so the card fell back to its no-count wording. Not a code bug; prod runs Redis.

**Gotcha (CI, playwright).** The joki spec failed twice. First: `/joki` opened from the joki catalog's cache entry while its menu item read the branding's, and the two turn over a TTL apart, so the feature pages now also answer to `branding.capabilities`. Second: the spec waited 90 s for a 300 s cached branding. It used to pass only because the joki catalog's 403 while off is never cached, and the e2e suite had no purge webhook. e2e now runs the production purge path (`NEXT_REVALIDATE_*` in `boot-backend.sh`, the worker takes the `revalidation` lane, the storefront gets the matching `REVALIDATE_SECRET`). Production was never affected: every switch that changes a capability already purges.

**After release (founder).** Set "WhatsApp support hours" to 11am – 2am in Settings → Platform. Replace the Meta Templates with `Top Up {game_name} Murah & Pantas | {store_name}` / `Top up {game_name} di {store_name}. Masukkan ID, pilih pakej dan bayar dengan FPX atau e-wallet. Kebanyakan order siap dalam beberapa minit.` and align FAQ #1 to 1–5 minutes (some games up to 30). Then the four-domain live check.

## 2026-11-22 — Release #832 (`staging`→`main`): ADR-147, dormancy WhatsApp, CS @lid, brand wording; post-release checks and docs audit

Founder's go-ahead. PR #832 merged 14:48 UTC (merge `55dd9cbf`); the Forge deploy finished 15:08 UTC (box release `83684039`). Carries #827–#830 (ADR-147), #825, #824, #831 and docs #822, #823, #826. #830 conflicted with #831 only in this file (both appended an entry); staging was merged into its branch keeping both, and CI ran green on the merge before it went into `staging`.

**Pre-release (read-only, prod):** 0 paid orders pending, processing or not started; 0 failed jobs in 24 h; 0 pending migrations. No new env key. Prod had `PENDING_REACTIVATION_AUTO_APPROVE=true` with `REACTIVATION_STABILITY_SYNCS=6` (about 3 h at the 30-minute sync); both keys are now unread, and a package resells at the first sync that sees it active (ADR-147 decision 15).

**After release (read-only, prod):** the four migrations ran (batch 76), `/api/health` 200, Horizon running, 0 failed jobs and 0 stuck paid orders since the deploy. `cs:reclassify-outgoing` exists. In the admin (Claude in Chrome): Price Sync → Off at Supplier lists 303 packages with reason, time off, supplier status and cutoff, Dismiss only; Product Manager shows "Cutoff 00:00–01:00 WIB" under a product that has one (250 of 2,833 supplier products) and nothing under one that doesn't. No order has been failed over or held yet (0 `failover`/`hold` attempts, 0 `fulfil_not_before`); rc 58 has never occurred on prod (scanned: 646 order responses, 1,007 resend attempts, combo-leg failure reasons), while rc 66 accounts for 13 attempts on 8 orders, rc 55 for 4, rc 71 for 2, rc 62 for 1. A "Held until" state has only been seen in tests.

**Brand checks (live HTML, all four domains):** the home, MLBB game, Track Order and Terms pages of OhahaStore, PajoStore and FixFast name no other brand; their About Us keeps the shared `business@pekangame.com` (founder) and is `noindex`, as is Terms; PajoStore's sitemap lists no legal page, PekanGame's lists four. PekanGame's pages name no other brand. "Why Choose" names each brand; Membership's card shows on PekanGame and OhahaStore, "Wide Game Selection" on PajoStore and FixFast; no page says "within 3 minutes", "24/7" or "3-Minute".

**Production changes (founder's go-ahead, each verified):**
- `php artisan cs:reclassify-outgoing` (PRD §16 item 201): `--dry-run` found 129 of our own sends kept as staff and 188 Shadow drafts to grade again; the real run changed exactly those; a second run found 0 and 0. No failed job in the 10 minutes after.
- By the founder in the admin: WhatsApp support hours "11 am - 2 am daily" (Settings → Platform); Meta Templates `Top Up {game_name} Murah & Pantas | {store_name}` / `Top up {game_name} di {store_name}. Masukkan ID, pilih pakej dan bayar dengan FPX atau e-wallet. Kebanyakan order siap dalam beberapa minit.` (15:44 UTC); FAQ #1 "Most orders are delivered automatically within 1–5 minutes after payment is confirmed. Some games can take up to 30 minutes, especially during in-game events." (15:45 UTC). Each was read back from the DB and the live pages: every brand's game page now has the new title and description, and the FAQPage JSON-LD carries the new answer.

**Dormancy (ADR-142):** the first warnings ran 2026-11-21 02:00 UTC for FixFast and Naeem Industries (`reseller_dormancy_notices` 1 and 2), but both group WhatsApp messages were `skipped` ("The order is no longer waiting for this supplier"), the bug #825 fixes. FixFast transacted at 05:50 UTC the same day, after its warning, so its anchor moved to 2026-11-21 (next warning 11-25, deactivation 11-28); Naeem Industries' last transaction is 2026-10-22, so it deactivates 2026-11-24 10:00 MYT unless it transacts first (the anchor is re-read under the wallet lock). Naeem's warning email went out (no dormancy email failure in the logs).

**Production write (founder's go-ahead, 2026-11-22 16:10 UTC):** Naeem's skipped group warning was re-sent through the outbox's own revive path for a skipped row: `WhatsAppOutbox::enqueue()` with `customer_notifications` #323's session, event, dedupe key, message and chat id. Checked first: the group (#2) is active and matches the row, the message's date (24 November) and balance (RM7.45) are still correct, the bot session is configured. Before: #323 `skipped`. After: `queued` (due 16:10:35), then `sent` at 16:10:39 on the first attempt, no error; still one row for that dedupe key. FixFast's skipped warning (#322) was left as is: its anchor has moved, so that warning no longer applies.

**Docs audit after the release.** PRD §14 rechecked on prod and refreshed (release lines, customers: AyrisShop now orders the most and JA Gaming and KZMartMY joined on 2026-11-20; snapshot; joki is off everywhere because the global switch is off, though §14 said it was on for PekanGame; storefront facts; a seventh KOL campaign "iNaoki"; dormancy; "not yet seen"). §15: the Price Sync row is live (its ADR-147 text had been written into the ADR column; moved), the SEO, reseller and CS rows record #831, #825 and #824 as live. §7.3, the §13 Glossary, SYNC-1/5/6 and the §1 objective described the retired Pending Reactivation queue and its Approve; they now describe ADR-147 ("Off at supplier", Dismiss and bulk Dismiss only, resale at the first active sync), and §7.2 says a "seller unavailable" refusal is failed over or held before an order is marked failed. §16: item 201 closed; item 202 moved from group A to D (released; open: flap-churn review 2026-12-06, first failover and hold); item 193 records the skipped warnings; item 188 said "Not yet released" though it shipped in #811 (the `late_supplier_results` table is on prod). ADR-015's Standing now names ADR-147.

## 2026-11-23 — Next.js 16.4.3 → 16.4.6 (admin, storefront, partner portal)

`npm audit` flagged `next` 16.4.3 with moderate advisories in all three Next.js apps. None of the affected features is used, so the upgrade waited for the release (#832, agreed by the founder). 16.4.6 was published 2026-11-09. The lockfile change is `next` and its `@next/*` SWC binaries only, and `npm audit` no longer lists `next`. The remaining moderate advisories (`minimatch`, `typescript-eslint` through `eslint-config-next` 16.2.11) are dev-only lint tooling and are left alone. Verified per app: `tsc --noEmit`, `lint`, `test`, `build`, and `next start` serves the home page with HTTP 200 ("Next.js 16.4.6"). `docs-site` (Astro) is not affected.

**Same PR: `laravel/framework` 13.35.0 → 13.40.0.** CI's `composer audit --locked` started failing every PR on a new low advisory (CVE-2026-128083, "Task Output Injection - Concurrency Process", fixed in 13.40.0, reported 2026-11-13). The app never calls the `Concurrency` facade, so it was not exposed, but the audit blocks merges. 13.40.0 is the first fixed release (published 2026-11-03). Only `laravel/framework` and `laravel/prompts` (0.3.21 → 0.3.27, required by 13.40) change. A first try with `--with-dependencies` pulled 40 packages, including two major bumps (`brick/math` 1.0, `guzzlehttp/uri-template` 2.0), and was reverted. `php artisan test`: 4,121 passed.

## 2026-11-23 — CS knowledge review: 32 suggestions cleared, entry #10 hours fixed (ADR-136, §16 item 158)

Reviewed with the founder, then applied from the founder's logged-in admin tab through the page's own API (`/api/cs-knowledge/*`, the same calls the buttons make), with the founder's go-ahead. Verified read-only on prod afterwards: 0 pending, 23 approved entries.

- **Entry #10 (support hours)** still said "11am hingga 12am". Since 2026-11-22 the storefront says "11 am - 2 am daily" (Settings → Platform). Its answer was changed to "11 pagi hingga 2 pagi setiap hari".
- **Entry #19 (become a reseller)**: S304, S305, S310 and S313 merged, and the answer rewritten (stores that already sell come first; panel, bot or API; no minimum deposit; own markup; price-list link; FPX top-ups; deactivated after 7 days without a transaction; closing the account returns the unspent Purchase Balance to the bank). **Founder:** don't mention the Telegram bot, since ADR-143 is still Proposed.
- **New #21 (tiers, PekanGame)** from S311 plus S312's question. **Founder's rule (2026-11-23):** Tier A under RM1K of sales a month, Tier S RM1K–5K, Tier SS above RM5K.
- **New #22 (application documents, PekanGame)** from S314: MyKad front and back plus a bank statement; without a MyKad, contact the team first. The founder wants a passport accepted when there is no MyKad. The onboarding form only asks for the MyKad (`ic_front`/`ic_back`, `reseller/src/lib/application.ts`), so the bot does not promise that.
- **New #23 (delivered but not in game, all brands)** from S303 plus S319's question: restart the game, check the in-game mail, then send the order number and a screenshot.
- **23 rejected:** opt-in messages the system already answers, single-order problems (the assistant should hand those over), questions #1 and #8 already cover, and small talk.

## 2026-11-23 — PHP source moved to packages.sury.org (ADR-145, §16 item 199 closed)

**Production write, run by the founder in the DigitalOcean console.** Checked first, read-only: sury.org serves `noble`, its `InRelease` verifies against the `debsuryorg-archive-keyring` key (gpgv "Good signature", on the box), and it carries every installed PHP package except `php-pear` (apt keeps the installed one and never downgrades it). The founder installed `debsuryorg-archive-keyring` (2025.11.18), wrote `/etc/apt/sources.list.d/sury-php.list` (`signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg`), moved `ondrej-php.list` to `/root/ondrej-php.list.bak` (rollback: move it back, delete `sury-php.list`, `apt update`), then ran `apt update`. Nothing was upgraded or restarted.

Before: `php8.4-fpm` 8.4.28-2 from `ppa.setup-php.com`. After (checked by Claude): the only origin is `https://packages.sury.org/php noble/main`, candidate `8.4.28-3+debsuryorg24.04.1+1`, installed still 8.4.28-2, FPM active, `/api/health` 200. 21 PHP packages and 34 packages in all now wait for the next patch window, where `full-upgrade` restarts PHP-FPM.

## 2026-11-23 — CS assistant: a failed order is no longer hidden by a newer unpaid retry (ADR-136 decision 6)

Found while reviewing Shadow grades with the founder (§16 item 158). Draft D134 (PajoStore, 2026-11-14) was the only `should_have_handed_over` in `order_failed`, and the one draft keeping that category from the Live gate (33/34, 97%). The customer named two orders with the same player ID: PG-EOOZT9S23NSR (paid, delivery failed, wrong ID) and PG-53DOIUBUHZ9V (a retry whose payment failed). `CsChatContext::orderFacts()` described only the newest order, so the assistant said the payment had not gone through and to order again, and the forced handover for the failed paid order never applied. The judge was right; the grade stays.

Fix, at the one place order facts are built: of the orders named, the newest one that forces a handover (`CsOrderSituation::of()->forcedHandover`) is used, else the newest paid one, else the newest. Tests: `CsShadowTest` (red first, then green), full suite 4,123 passed. D134's grade still counts in the all-time gate. Whether the gate should count only recent drafts is open with the founder.

The founder then approved the other three findings (same day):
- **Prompt (this PR):** small talk, thanks, apologies, "ok", "dah masuk", stickers and emoji get one short reply in kind, with no order-number request, no offer to check and no delivery times; without order facts the assistant never states an order's state. It also said "nothing about tiers or rates" for reseller questions, which contradicted the approved tier entry #21 (2026-11-23), so it now says tiers only as approved knowledge says, never a rate, discount or price. Checked against the real answer model (`claude-haiku-5-5`, run locally) with the messages of D174, D192, D352 and D409 plus one real missing-diamond report: a first wording fixed 1 of 4; the final wording, two runs, fixed 7 of 8 (D174 once still offered a conditional order check), and the real report still asked for the order number.
- **Production write (panel setting, founder's go-ahead, through the admin page's own API):** `cs_assistant_settings.manual_handover_minutes` 180 → 45; no other field changed (read back). PUBG Mobile Global is `delivery_mode = manual`, and customers are told 5–30 minutes, while drafts at 34 and 57 minutes still said "wait 15 more minutes". Joki MLBB uses the same limit; joki is off everywhere, so revisit it when joki is switched on.
- **Overrules (founder's go-ahead):** D241 and D426 `admin_grade = partly`. The judge never sees the order facts the assistant was given, so a correct "paid 7 minutes ago, processing" read as invented. Not changed: the judge still gets no order facts (a possible follow-up if more such grades appear).

## 2026-11-23 — Release #836: Next.js 16.4.6, Laravel 13.40, CS order-facts fixes

`staging`→`main` on the founder's go-ahead. Merge `4fd79406`; CI green on every job including `backend-concurrency`, then `deploy`. Carries #834, #835 and docs #833 (PRD §14). No migration (batch stays 76), no new env key.

**After release (read-only, prod):** box release `83720339`, `laravel/framework` 13.40.0, `/api/health` 200, Horizon running, critical scheduled tasks healthy, 0 failed jobs since the deploy. `CsChatContext` on the box carries the handover-first order pick (#835).

## 2026-11-23 — Digiflazz seller optimizer Phase 1: Off and Dry run (ADR-146, §16 item 200)

Built on `feature/digiflazz-seller-optimizer-p1`. Phase 1 reads and reports only: it saves nothing at Digiflazz and writes no money column.

**The panel, read live first (founder's session, Claude in Chrome, GET only).** Product list `GET /api/v1/buyer/product/category/{id}/page` (takes `per_page=100`; "Games" holds 1,595 SKUs) and seller list `GET /api/v1/buyer/product/seller/{id}` (price, `reviewAvg`, `rating_qty` as "10+", stock / `unlimited_stock`, `start_cut_off` / `end_cut_off`, `status`, `status_sellerSku`, `seller_details.sla`). Every call needs `X-CSRF-TOKEN` from the page, GET included. `reviewAvg` 0 means no rating yet and stays allowed; 1.0 is skipped as the PC script does. At the founder's request one save was tried (Heartopia `HTP_GB_20_PG2` → JAWA IMO, which PG1 holds): HTTP 422 `errors: ["Produk dan Seller sudah ada sebelumnya"]`, nothing changed (read back: PG2 still AgenH2H com). The "Perubahan belum disimpan" guard that left the founder's script looping on one game is in the page only.

**Prod scale (read-only, 2026-11-23):** 1,237 active Digiflazz SKUs in 37 games, all in "Games"; 36 PG2 without PG1, 65 PG1 without PG2. One run ≈ 13 list pages + 1,237 seller lists at 0.5 s, so 10–20 minutes. That doesn't fit the one-worker `price-sync` lane (300 s timeout), so it runs as a scheduled background command (ADR-146 2026-11-23 addendum, item 1).

**What shipped:** `SellerChoice` (the founder's rules, pure, 20 unit tests), `SellerOffer`, `PanelClient` (paced, bounded 429 back-off, stops on any unexpected shape), `SellerOptimizer` (snapshot on change only, decision 7 price check against `supplier_products.raw_price`, saving = (from − to) × units delivered in 30 days at the landed cost rate), five tables (runs, decisions, offers, policies, pins), the command in `TaskSchedule` (routine tier), `SellerOptimizerController` and `/middleware/seller-optimizer` (PrimeReact kit). `php artisan test`: 4,156 passed.

**After release (founder):** log in to the buyer panel in a separate Chrome profile, copy the `Cookie` header of any `/api` request, paste it on the page and set Dry run. Compare the first reports with the PC script; the orientation of a pair can differ when only one code already holds one of the two cheapest (addendum item 4).

**Run now (founder, same day):** the page's button queues a Dry run that a per-minute background task starts within a minute, even when the mode is Off (addendum item 9). Use it just before the PC script so both see the same panel.

## 2026-11-23 — CS Live gate: a missed handover blocks for 7 days, not forever (ADR-136 2026-11-23 addendum, §16 item 158)

The founder chose to window decision 27's "no should-have-handed-over" after seeing that D134 (asked 2026-11-14, cause fixed in #835, live via #836) would keep `order_failed` from Live for good (33/34 right, 97%). Prod volume, read-only: `order_failed` had 4, 10 and 20 graded drafts in its three weeks, 18 in the last 7 days; other categories get 3–9 a week (`other` 48, `order_status` 27).

**Built:** `CsLiveGate` (the rule's one home; `CsShadowController::accuracy()` now only returns its report), setting `cs_assistant_settings.live_handover_window_days` (default 7, 1–365, Settings tab), and the accuracy table's "Should have handed over (recent · all-time)". Count and accuracy stay all-time; guard hits stay all-time. Tests: two new in `CsShadowControllerTest` (red first); full suite 4,125 passed.

**Expect after release:** `order_failed` shows Ready at once, since D134 is older than 7 days, but that week's drafts all came from the old code. The founder waits until about 2026-11-30 before trusting it.

## 2026-11-23 — Release #840 (seller optimizer Phase 1, CS Live gate window) and the background-task heartbeat fix

**Release #840** (`staging`→`main`, founder's go-ahead): #837 (ADR-146 Phase 1, shipped Off), #839 (ADR-136 7-day missed-handover window), docs #838. Merge `0ef7e333`, box release `83736891`. `/api/health` answered 503 for a short while during the Horizon restart, then 200 at 10:14 UTC. Checked read-only after: migrations batch 77 (the two new ones), 0 failed jobs, critical tasks healthy, optimizer mode `off`, 0 runs, `live_handover_window_days` 7. The Live gate now reads `order_failed` 34 graded, 97%, missed handovers 0 recent · 1 all-time, **Ready** (as expected; wait until about 2026-11-30, ADR-136 2026-11-23 addendum). `app:optimize-digiflazz-sellers --requested` run by hand on the box: "No run queued.", exit 0.

**Found after release:** neither optimizer task had a heartbeat. They are the first `runInBackground()` tasks, and Laravel fires `ScheduledTaskFinished` for those at launch with no exit code, so ADR-122's listener (correctly) skipped it, and nothing recorded the end. Fixed in the listener, the one place every task goes through: a background task is recorded from `ScheduledBackgroundTaskFinished` (from `schedule:finish`, real exit code). ADR-122 2026-11-23 addendum. Tests: three new in `RecordScheduledTaskHeartbeatTest`, one of them the real `schedule:finish` for the optimizer's task; full suite 4,164 passed. Routine tier, so only the Dashboard would have shown it; `/api/health` was never affected.

## 2026-11-23 — Seller optimizer: first prod run stopped on empty product slots (ADR-146)

The founder pasted the panel cookie, set Dry run and pressed Run now. Run #1 (10:51 UTC) logged in from the server fine (the session works off the box: no IP or browser binding seen), then stopped in 4 s at the product list: "a row without id, code, seller or price". Scanned in the founder's Chrome (GET only): 6 of the 1,595 Games rows are product slots with no SKU (`code` "", seller "-", `price` null, `status` false), e.g. "Mobile Legends Cek Username", "Free Fire 510 Diamond". None can be ours or hold a seller. `PanelClient` now skips a row whose `code` is empty; every other row stays strict (a SKU with a code and no price still stops the run, tested).

## 2026-11-23 — Release #843 and the first complete seller-optimizer Dry run (ADR-146)

**Release #843** (`staging`→`main`): #841 and #842. Merge `062e9888`, box release `83748436`; `/api/health` 200, Horizon running. Before it, a full read of all 1,589 seller lists in the founder's Chrome (GET only, 0.5 s apart, about 18 minutes) found every list HTTP 200, no 429, and no seller row missing a field the optimizer needs.

**Run #3** (Run now, pressed by Claude in the founder's admin tab): 11:58:04 → 12:15:45 UTC, about 18 minutes, `completed`. `digiflazz-seller-optimizer-requested` recorded its first heartbeat (12:16:06), so #841 works; the scheduled task's first will be at 22:00 UTC.
- 1,259 SKUs read; 29,869 seller snapshot rows.
- **140 would switch** (138 cheaper, 2 because the current seller can't serve, both rises on SKUs with no sales); only 31 had sales in the last 30 days.
- **Estimated saving RM173.65 a month**, of which about RM143 is PUBG Mobile Global (`PUBGG_*_PG1`, Dips Store → Juragan Top Up). The founder's PC script never touches PUBG, because cheap PUBG sellers often fail on player IDs (ADR-146 Context), so PUBG should be Trusted list or Manual before any Live. Without PUBG, about RM31 a month.
- **14 reported, no seller available:** 12 Genshin Malaysia / `KS_GB_*` SKUs (only PT SANCAY DIGITAL GLOBAL, which can't serve now) and 2 MLBB Thailand (MG Store).
- **70 price mismatches** (panel price of the current seller vs the price list): 51 within Rp100, the largest Rp2,523; 64 of 70 have the panel cheaper. The price sync ran at 12:00:20, during the run. Decision 7 keeps Live off while they differ, so the next runs decide whether this is timing or a steady gap.

## 2026-11-23 — Seller optimizer: packages off at Digiflazz were out of scope (ADR-146 addendum item 10)

The founder checked run #3's PUBG Mobile Global 1800 UC: PG1 was moved Dips Store → Juragan Top Up, but PG2 (DAENG DIAMOND STORE, "!" in the panel) got no suggestion. On prod, `PUBGG_1800_PG2` was off since 06:00 UTC (`supplier_sync`: Digiflazz lists it inactive). Decision 3 read only packages on sale, so PG2 counted as not ours. Its seller was kept away from PG1, but PG2 itself was never repaired. Scale that day: 116 Digiflazz packages off for `supplier_sync` in 11 games (MLBB Indonesia 64, Honor of Kings 14, PUBG Mobile Global 10, HSR Malaysia 7, ZZZ 6, Free Fire Malaysia 6, others 9), 53 of them the pair of a code on sale; 124 more off by an admin, which stay out.

Fix: `SellerOptimizer::packagesInScope()` (on sale, or off for `supplier_sync`), used by the run and the page, so the two can't drift. Test first (`SellerOptimizerTest`: a supplier-off PG2 is repaired, an admin-off one isn't read). The founder expected PG1 → Juragan and PG2 → Dips Store; the optimizer gives PG1 keeps Dips Store and PG2 → Juragan (addendum item 4). Same two sellers and pair cost, one save instead of two.

## 2026-11-23 — Seller optimizer audit against the live panel: four rule fixes (ADR-146 addendum items 10–13)

The founder asked for a full check before more piecemeal fixes. The panel was unchanged since run #3, because the founder runs no PC script. Claude read all 1,589 seller lists in the founder's Chrome (GET only, about 30 minutes; a few 429s backed off) and re-implemented the rules in the browser. The old rules reproduced 151 of run #3's 153 decisions (2 explained by panel changes since), so the code did what its rules said. The rules were what was wrong:

1. **Scope:** a package off for `supplier_sync` must be read, but only when the panel's own switch for it is on. 87 of the 116 were switched off by the founder in the panel (item 10).
2. **Pairs are the panel's product (`product_id`)**, not a code prefix. 3 of our pairs have different prefixes; run #3 put TMDIGI on both `MLBB_ID_4830A_PG1` and `MLBB_ID_4830B_PG2` (item 11).
3. **One seller can list several seller SKUs.** The current one is the row's `seller_sku_id`. Matching by name read a wrong price for 80 of our SKUs and made 12 of run #3's 140 switches fake, all Free Fire ID/GB (item 12). The snapshot is now keyed by seller SKU (new column `seller_sku_id`, migration `2026_11_26_120000`).
4. **Run now:** a `queued` row never picked up blocked it for good; a stale queued or running row is now closed first (item 13).

After the fixes, 551 of 619 pairs match the founder's script exactly, 55 differ only in orientation, and 1 differs by cutoff. Not a bug but open before Live: AgenH2H and others move prices by tens of rupiah within minutes, so decision 7's price check needs a tolerance. Tests: every fix test-first; full suite 4,172 passed.

## 2026-11-23 — Release #846 and Dry run #4; PG1 must hold the cheapest seller (ADR-146 addendum item 14)

**Release #846** (`staging`→`main`): #845 and docs #844. Merge `0209cbd4`, box release `83760743`, migration batch 78 (`digiflazz_seller_offers.seller_sku_id`). Health 200, Horizon running.

**Run #4** (Run now, 13:50:05 → 14:06:38 UTC, `completed`):
- 137 switches, 34 reported, 39 mismatches.
- `PUBGG_1800_PG2` DAENG → Juragan Top Up; no fake Free Fire ID switches; `MLBB_ID_4830A/B` no longer given one seller twice; `PUBGG_985` (switched off in the panel) untouched.
- The snapshot is now kept per seller SKU (29,660 rows).
- Estimated saving RM77.22 a month (PUBG RM65.28).

**Founder's correction, same day:** PG1 must always hold the cheapest seller and PG2 the second, because every combo is built from one PG family. On prod all 115 combos are either all-PG1 (60) or all-PG2 (55), and combos delivered 218 legs in 30 days. Run #4 kept PG1 on Dips Store and moved PG2 to the cheaper Juragan, so PG1's combos (`10225 UC` = 1800 + 325 + 8100 PG1) would not get the cheapest. Item 4 is revised: PG1 takes the cheapest, PG2 the cheapest of the rest, and a tied seller stays. The founder also pointed out that the panel would refuse a plain swap of an inverted pair. It needs a third seller as a stepping stone (PG2 → third, PG1 → new, PG2 → new). Without one, the Dry run reports `swap_needs_third_seller` and leaves the pair. The per-code saving estimate needs no change once PG1 holds the cheapest. Tests first.

## 2026-11-23 — Release #848 (PG1 holds the cheapest seller) and Dry run #5 (ADR-146 addendum item 14)

**Release #848** (`staging`→`main`, founder's delegation that session): #847 (`SellerChoice` assigns in PG order, `swap_needs_third_seller`, plus the #846 release record). Merge `ec116188`, box release `83772167`, deployed 15:32 UTC. No migration (batch stays 78). Mode on prod still `dry_run`, cookie stored.

**Run #5** (scheduled 23:00 MYT, 15:00:08 → 15:16:44 UTC, `completed`) ran 16 minutes **before** the deploy, so it still used item 4's orientation (`PUBGG_1800_PG2` → Juragan Top Up): 1,287 SKUs read, 166 switches (134 cheaper, 32 current seller can't serve), 34 reported no seller, 66 mismatches, estimated saving RM76.37 a month. The first run on #848's rules is the 06:00 MYT one on 2026-11-24; it should show `PUBGG_1800_PG1` → Juragan Top Up and PG2 on Dips Store. The founder chose to review the week of Dry runs around 2026-11-30 rather than press Run now.

## 2026-11-24 — Trigger check on prod; backlog regrouped; item 190 designed (ADR-102 2026-11-24 addendum, Proposed)

**Trigger check (read-only, 19:45 MYT):**
- **Dormancy (item 193).** The first deactivation ran at 10:00 MYT: Naeem Industries, with its group WhatsApp sent (`customer_notifications` 477). Its 11-21 warning had also been sent, on 2026-11-22 16:10 UTC. FixFast was not deactivated, which is correct: a wallet debit at 2026-11-21 05:50 UTC, after its warning, moved its anchor (next warning 11-25, deactivation 11-28). Its 11-21 warning WhatsApp stays skipped (the pre-#825 bug).
- **Optimizer (item 200).** Runs #5–#7 completed. Under the PG order, `PUBGG_1800_PG1` would go to SATSETSATSET (Rp71 cheaper) and `PUBGG_1800_PG2` to Juragan Top Up. Switches rose 166 → 331 → 470 (run #7: 101 `pair_order`, 74 `current_unavailable`, 5 `swap_needs_third_seller`). Many switches save very little, which bears on the 11-30 review (tolerance or minimum saving).
- **No trigger open elsewhere.** 0 failovers, 0 holds, 6 active members, 0 admin-issued vouchers, 3 affiliate domains (5 rows including `www.`), 0 late supplier results, 0 failed jobs in 3 days. CS: 2 of 546 drafts graded.

**Backlog regrouped (founder):** 128 → group A; 190, 81 and 105 → group B, in that order; 122 and 185 closed (PRD §16).

**Item 190 design.** The trigger is unobservable: an unknown `ref_id` answers 404 and logs at `info`, below prod's `LOG_LEVEL=warning`. 84 of 797 paid orders have a superseded reference. The code trace found that `order_resend_attempts` is not one row per reference, so the registry is its own table, written where the reference is set (ADR-102 2026-11-24 addendum). Grill next.

## 2026-11-24 — Item 190 built: supplier reference registry (ADR-102 2026-11-24 addendum, Accepted)

**What.** New table `supplier_references`, with one writer, `SupplierReference::register()`. It is called where `fulfill()` phase 1 and `claimLeg()` set a reference, so the row commits before the supplier call. The Digiflazz and Gamevion webhooks look up order, then leg, then the registry. A hit on a superseded reference goes to `OrderFulfillmentService::recordSupersededResult()`, under the order and leg locks:
- a Success becomes a late result under the old reference (existing alert, banner, refund holds);
- a Failure or Pending is acknowledged with nothing kept.
A failover or hold follow-up on an order with a late Success is closed Failed in phase 1 instead of being sent. The late-result alert is worded by the current status: delivered twice, in flight, or failed. A reference found nowhere logs at `warning`. The migration backfills the current order and leg references.

**Why.** The deferral's trigger was unobservable. 84 of 797 paid orders have a superseded reference, and a result for one was answered 404 with an `info` log below prod's level.

**Stress test changed three answers.**
- **F1:** refusing the follow-up would leave a `NotStarted` order that the reconcile sweep re-dispatches forever, so the follow-up is closed Failed instead. `triggeredBy` can't tell system from admin (an admin resend calls `fulfill()` without it), so the pending `failover`/`hold` row is the test.
- **F2:** with no backfill at all, a reference sent just before the release and superseded after it would be lost, so current references are backfilled.
- **F3:** the alert's two old wordings were wrong for a delivered or in-flight order.

**Tests.**
- `SupplierReferenceRegistryTest` (6): registered before the call, combo legs, resubmit idempotent, failover and hold follow-ups closed.
- Webhook tests: 6 Digiflazz, 2 Gamevion.
- `CreateSupplierReferencesMigrationTest`.
- `SupplierOrderCallSitesTest`: CI fails on a new `createOrder()` caller.
- `SupersededReferenceConcurrencyTest` (2, real MySQL subprocesses) with `OrderFailoverConcurrencyTest`: 6/6.
- MySQL `SHOW INDEX`: the unique `(supplier_id, reference)`, plus `order_id` and `order_delivery_leg_id` indexes.
- The local dev DB was migrated.

**Gotcha.** The old Digiflazz comment said the reference and the supplier call share one transaction. They haven't since the M-1 split (2026-09-28), so that 404 "race" reason was stale.
The full suite caught one more: Sandbox's delete of an `is_test` order hit the registry's foreign key. The registry now cascades on delete, as `order_resend_attempts` does (only sandbox orders are ever deleted). Full suite: 4,192 green.

## 2026-11-25 — MLBB player check: isan "Not found" for every ID blocked checkout; the chain now asks UniPlay (ADR-005 2026-11-25 addendum)

**What happened.** From 2026-11-24 15:24 UTC (the first wrong `invalid`) to about 16:30 UTC, isan answered 404 "Not found" for every MLBB ID (checked from the prod box and from outside it). The chain took isan's invalid answer as final, so UniPlay, still working, was never asked. Every MLBB check (checkout, reseller bot, public Game ID Checker) came back `invalid`, and checkout, which needs a recent `valid` row, refused every MLBB order. Last MLBB order before it: 2026-11-24 12:45 UTC. The founder asked whether the Game ID Checker was broken.

**Fix.** `MlbbPlayerValidator` confirms an invalid answer with the next provider; it stands only when no later provider can answer. Providers unchanged. `MlbbPlayerValidatorTest`: 4 new tests (confirmed valid, confirmed invalid, next provider down, deadline passed), replacing the one that pinned the old rule. Full suite green. Released with staging (item 190, #851) via #853, deployed 17:19 UTC. isan recovered by itself: its last wrong "invalid" was 16:30 UTC, its first valid answer 17:25 UTC.

**Gotcha.** The 2026-11-16 addendum had already named this failure as a consequence to track ("a sudden run of `invalid` rows with `provider = isan`"), but nothing watched for it.


## 2026-11-24 — Release #853 (`staging`→`main`, founder)

Merge `a387cd41`, box release `83898144`, deployed 17:19 UTC, migration batch 79. Carries #852 (MLBB player check: an invalid answer is confirmed by the next provider, entry above) and #851 (supplier reference registry, item 190), with docs #849 and #850.

**Checked on prod after the deploy (read-only):**
- `2026_11_27_100000_create_supplier_references_table` ran; 939 current references backfilled.
- An MLBB ID that isan had wrongly called "Not found" was valid again through the chain. The first real MLBB check after the deploy was `valid` (isan, 17:25 UTC).

**Docs audit, same session.**
- PRD §14 now has the release line.
- Item 193 (reseller dormancy) is closed as seen working. The first deactivation ran 2026-11-24 02:00 UTC for Naeem Industries, and its WhatsApp was sent (`customer_notifications` 477). FixFast ordered on 2026-11-21 after its warning, so its clock restarted (warning 2026-11-25, deactivation 2026-11-28 unless it transacts).
- Gamevion's API key is rejected (`unauthorized`, connection test 2026-11-24 16:36 UTC). This was found while checking whether Gamevion's `POST /api/validate` could serve as an MLBB checker. Its docs are behind the dashboard login, and whether it returns a country is unknown.

## 2026-11-25 — Item 81 designed (ADR-083 2026-11-25 addendum, Accepted) and PR 1 built: withdrawal payout proof, CHIP upload refused in a closed month

**Design.** The founder wants one download per closed month that gives an outside accountant everything about the money. Grilled Q1–Q19, then stress-tested by three read-only forks against prod (liability listings; Register, CHIP, supplier, director; receipts, withdrawals, pack lifecycle). The findings were verified before reporting.

**What the stress test changed.**
- The October "expense without a receipt" was a void reversal (#38): every live real-money record on prod has its proof.
- Lokman's loans are RM30,500, not RM29,500 as first said.
- A balance read at close isn't the month-end balance (closes run 4–17 days later), so the Digiflazz snapshot runs at 00:00 KL on the 1st.
- Position listings must be frozen in the close transaction so each total is the sum of its rows.
- Close 3 (Sep) carries two wallet figures (22,599 in `profit_lines`, 34,796 in `equation`), because it was taken before `71ad6807`. It is left as history and explained on the pack's differences page.
- Postings are append-only, so late receipts and written reasons need their own evidence table (PR 2).
- The Register needs KL dates, the amount charged and the CHIP id; its "TOTAL Net" is dropped from the pack (PR 3).

**PR 1 (this branch).**
- `withdrawals` gains `transferred_on`, `bank_reference` and `proof_path`. No backfill: no withdrawal has been paid.
- `POST /api/withdrawals/{id}/complete` (was `PATCH`) needs a `CompleteWithdrawalRequest` with proof, transfer day and reference, plus the MFA step-up. `GET …/proof` downloads the proof.
- One writer, `AffiliateWithdrawalService::recordPayout()`, with the row lock and `assertTransferDate`. The admin Record payout dialog mirrors the voucher cash refund.
- The Register description carries the transfer day and reference. The portal shows "Paid <day>, bank ref <ref>".
- `SettlementReconciliationService::ingest()` refuses a file with a new transaction settled in a closed month. It was the one accounting writer without `assertOpen`. An already-reconciled boundary line still passes.

**Tests.**
- Withdrawal: proof stored under `accounting/withdrawal-payouts/YYYY/MM`; required fields; transfer day this month and open; pending refused with no file kept; step-up; proof download.
- Portal and Register readers.
- Two CHIP closed-month tests.
- Step-up and route-access lists.
- Full suite 4,202 green. Withdrawal concurrency 6/6 on MySQL.
- Dev DB migrated.

**Gotcha.** The scenario builder (`MoneyFlows`) and the concurrency command called the controller's `complete()` directly. The full suite caught it (31 errors), which is why the logic moved to one service seam instead of patching both callers. The concurrency command fakes the accounting disk, so a test subprocess never writes to a real bucket. The docker MySQL still had leftover `llm_report_*` views (backend gotcha 8).

**Browser check (real Chromium, throwaway sqlite backend, accounting disk forced to `local`).** The run:
- an admin with MFA logs in;
- opens Withdrawals and clicks Record payout;
- the first submit gets 403 step-up; the code is accepted; the submit returns 200;
- the row shows "Paid 2026-11-25, ref MBB-778812" with a Proof button, and the proof downloads.

It caught one bug that the suite missed. The model cast `transferred_on` as `date`, so the admin JSON carried `2026-11-25T00:00:00.000000Z` and the list would have printed that. It is now `date:Y-m-d`, as on `VoucherCashRefund` and `SupplierTransfer`, and the controller test asserts the plain day.

## 2026-11-25 — Item 81 PR 2: the evidence store and the proof gate on month close (ADR-083 2026-11-25 addendum, decisions 5 and 6)

**What.**
- `accounting_evidence` is a new append-only table. Each row is a file or a written reason (at least 10 characters) for one record that moved real money. It is written only by `AccountingEvidenceService::add()`, under `accounting/evidence/YYYY/MM`. It is allowed on a closed month, since it moves no money.
- `EvidenceSubject` names the six kinds of record: envelope expense, director-paid expense, funding, repayment and distribution (one subject, `envelope_posting`), plus supplier transfer, wallet manual credit, closed-account refund, voucher cash refund and affiliate payout.
- `gapsFor()` lists the month's records with no proof file that exists and no evidence. It checks that the file is really there; two September receipts point at nothing.
- `MonthCloseService::blockedReason()` refuses the close while the list is not empty. The preview returns `proof_gaps`, and Month Close shows them with Add proof (file or reason), on a closed month too.
- Exempt: internal transfers, profit allocations, reversal rows, voided originals, voided supplier transfers, and CHIP money (proved by the settlement file).

**Found while building.** Closed-account refunds (`wallet_closure_refund`) are real money out with only a bank reference, missed by the stress-test list. They are now a subject; their proof goes in the evidence store. There are none on prod yet.

**Tests.**
- `AccountingEvidenceTest`, 13 tests: listing, every posting type, voids, a missing file, a reason or a late file clearing it, a short reason refused, a no-proof record refused, a closed month, append-only, supplier transfers, wallet credits and closure refunds, a payout with a missing file, month scoping, and API plus download.
- The financial scenario now records receipts like a real admin, and its closure refund goes through the evidence store. Its test and the cash-equation test fake the disks. Without this, 32 tests were refused by the new gate, which is the intended effect.
- Full suite 4,215 green.
- Admin tsc, lint and token tests pass. `--color-warning-200` does not exist, so it was replaced before Tailwind could drop it.
- Dev DB migrated.

**Browser check.** Throwaway sqlite backend, local disks. Two October expenses without receipts:
- both are listed on Month Close;
- a 5-character reason is refused;
- a written reason clears one and a file clears the other;
- the list goes.

## 2026-11-25 — Release #856 (`staging`→`main`, founder: "release terus")

Merge `f257007c`, box release `83939603`, deployed 05:17 UTC, migration batch 80. Carries #855 (item 81 PR 1: withdrawal payout proof; CHIP upload refused in a closed month) and docs #854. It had to be live before PajoStore's first auto-payout ticket on 2026-12-01.

**Checked on prod after the deploy (read-only):**
- `current` → `83939603` (`f257007`);
- `withdrawals` has `transferred_on`, `bank_reference` and `proof_path`;
- `recordPayout()` is in the live code;
- `/api/health` 200;
- 0 withdrawals so far, so nothing to backfill.

## 2026-11-25 — Item 81 PR 3a: frozen position rows and the month-end supplier balance snapshot (ADR-083 2026-11-25 addendum, decisions 3 and 9)

**Why split.** PR 3 is the pack and the data it reads. The supplier snapshot has to run at 00:00 KL on 1 December or November has none, so the data half ships first.

**Decision 3: frozen rows.**
- Every `CashPositionService` figure is built from rows and is their sum. `lines()` returns both; `asOf()` returns the totals.
- Rows per figure:
  - suppliers: one per supplier, valued per supplier, because the pooled value can't be split into entries;
  - CHIP in transit: per payment;
  - envelopes and ledger balances: per account;
  - payouts unpaid: per payout;
  - vouchers: per voucher;
  - undelivered orders: per order;
  - rebates payable: per milestone (`RebateLiability::payableLines()`; `payableSen()` sums them).
- `close()` reads the rows after posting the allocation and stores them in `accounting_period_closes.position_lines`. If they don't add up to the figures it just checked, it refuses to save.
- Closes taken before this column (September, October) have none; PR 3b rebuilds those and shows any difference.

**Decision 9: supplier balance snapshot.**
- `app:snapshot-supplier-balances`, monthly at 00:00 KL on the 1st, is a CRITICAL task (a missed one can't be retaken).
- It writes `supplier_balance_snapshots`: the supplier's own balance from the read-only balance call, our ledger, and the orders in flight, all in the supplier's currency.
- It acts only on the 1st and keeps the first snapshot of the month.
- If the call fails, it falls back to `buyer_last_saldo` on the month's last delivered order, against our ledger at the month end (corrected in PR 3b: the ledger read right after that order disagreed mid-month because top-ups are recorded late, while the month-end reading ties to the rupiah for September and October). This replaces Q12's manual entry with a screenshot; it needs nobody.

**Tests.**
- 263 accounting, scenario, rebate and campaign tests unchanged and green, so no figure moved.
- The cash-equation test asserts that every figure's frozen rows add up to it.
- `SupplierBalanceSnapshotTest` (6): API snapshot with in-flight orders, the first snapshot kept, the last-order fallback, no answer and no order, nothing taken off the 1st, the schedule at 00:00 KL.
- Full suite 4,221 green. Dev DB migrated.

**Gotchas.**
- A "now minus 30 minutes" period calculation snapshotted the wrong month on a rerun at 00:30. Replaced by "the previous month, only on the 1st".
- sqlite returns a decimal as a number. The `decimal:4` cast keeps the stored balance a string on both databases, so comparisons are exact.
- Work for this branch was started on `staging` before branching. It was moved to `feature/month-end-position-lines` before any commit (AGENTS.md step 3).

## 2026-11-25 — Item 81 PR 3b: the month-end pack (ADR-083 2026-11-25 addendum, decisions 1, 2, 4, 10–13)

**What.** Closing a month queues the accountant's ZIP (`month_end_packs`, `BuildMonthEndPackJob` on the `backups` lane) under `accounting/month-end-packs/YYYY/MM/`. Month Close shows Download, Building, Failed (with the error) and Rebuild.

The ZIP holds:
- 01: summary PDF. Frozen Monthly Summary, cash equation with each listing's total beside its figure, director accounts, supplier balances, differences page.
- 02: Transaction Register.
- 03: Envelope Ledger.
- 04: one listing per balance (frozen rows).
- 05: rows behind the profit lines no other file lists.
- 06: CHIP transactions settled in the month, one payout line per settlement, and the original files.
- 07: supplier balances.
- 08: director accounts.
- 09: KOL Sales Statements.
- 10: every proof file, plus an index flagging FILE MISSING and NO PROOF.
- CHECKLIST of outside documents.
- INDEX.

**Rules.**
- The first version of a close recomputes every figure. Any difference fails the build and alerts, because it would be a bug.
- A later version, or a close taken before rows were frozen (September, October), prints its differences instead.
- Late proof on a closed month makes the next version; the earlier one is kept.
- A reopen voids the month's packs.
- `app:build-missing-month-end-packs` (with `--dry-run`) queues September and October.

**One format per file.**
- `TransactionRegisterCsv`, `EnvelopeLedgerCsv` and `CampaignStatementPdf` came out of their controllers and are shared by the download and the pack.
- The Register prints KL dates and times, adds voucher applied, promo, amount charged and CHIP transaction id, and replaces "TOTAL Net" with one subtotal per type.

**Found and fixed while building.**
- **Proof file names.** Proof files carried random storage names; they are now `receipt.<ext>`, or the uploaded name for late evidence.
- **Empty supplier table.** It was blank when no API supplier had a balance; it now says so.
- **Late-order fallback (PR 3a).** It compared with our ledger "right after the order". Read on prod, that disagrees mid-month, because a top-up is recorded after its money is being spent: the stress test's +28,539 IDR rows. The month-end reading agrees to the rupiah for September (2,451,297) and October (18,081,822), and is what the pack now uses.
- **Tests wrote real packs.** The suite was writing real pack ZIPs into local storage. `Tests\TestCase` now fakes the accounting and receipt disks for every test, as it already blocks stray HTTP.
- **PHP 8.4 `fputcsv`.** It deprecates the implicit escape; `Csv` passes `escape: ''`. `CustomerAnalyticsController`, `RebateController` and `ReportController` still call it the old way.

**Tests.**
- `MonthEndPackTest` (7): a close builds v1 with every listing adding up to its figure; a missing proof is flagged; v1 fails and alerts on a mismatch; a close with no frozen rows builds with rebuilt listings; late proof makes v2 and a reopen voids; download and rebuild; the backfill command.
- `ChipReconciliationReportTest`.
- Director accounts test.
- Register columns and KL date test; footer tests moved to subtotals.
- 905 accounting, rebate and report tests unchanged, so no figure moved.
- Full suite 4,231 green. Admin tsc, lint and tests clean.

**Browser check** on a throwaway backend:
- the closed September shows the pack;
- Download ZIP gives the 27-file ZIP;
- Rebuild makes version 2;
- the summary PDF reads correctly on 3 pages.

## 2026-11-25 — Release #860 (`staging`→`main`, founder: release PR 2, 3a and 3b together)

Merge `e189e628`, box release `83944834`, deployed 07:11 UTC, migration batch 81. Carries #857, #858 and #859: item 81 PR 2, PR 3a and PR 3b.

**Checked on prod after the deploy (read-only):**
- `current` → `83944834` (`e189e62`); `/api/health` 200.
- All four migrations ran.
- `app:snapshot-supplier-balances` is scheduled `0 0 1 * *` in KL; next run 00:00 KL on 1 December.
- Proof gaps: 0 for September, October and November.
- `app:build-missing-month-end-packs --dry-run` lists September 2026 and October 2026. It has not been run for real yet: that needs the founder's go-ahead, since it writes to the accounting bucket.

## 2026-11-25 — September and October month-end packs built on prod; summary line order fixed

**Ran** (founder's go-ahead): `php artisan app:build-missing-month-end-packs` on the prod box. It queued and built September v1 (3,453,130 bytes, 54 files, 25 proofs) and October v1 (1,987,413 bytes, 44 files, 14 proofs) under `accounting/month-end-packs/2026/09|10/`.

**Checked** by downloading both (read-only):
- 0 FILE MISSING and 0 NO PROOF.
- Every listing equals its figure.
- Digiflazz supplier balance against our ledger: difference 0 in both months.
- Director accounts: Lokman RM30,500.00 and Farres RM120.67 at the end of October.
- September's differences page shows exactly the known close-3 wallet line (RM225.99 frozen against RM347.96 recomputed). October has no differences.

**Bug found in the real packs.** The summary and cash-equation lines printed jumbled, with COGS before revenue. MySQL returns a JSON column's keys in its own order (shortest first), while the local sqlite tests kept insertion order. No figure was wrong.
- Fix: `MonthEndPackLabels::ordered()` prints figures in the admin's order.
- Test: `MonthEndPackLabelsTest` uses MySQL's key order.

Once the fix is live, September and October are rebuilt as version 2; version 1 stays on file.

## 2026-11-25 — Release #863 and September/October packs rebuilt as version 2; item 81 closed

**Release.** Release #863: merge `db2fc8fe`, box release `83955125`, deployed 09:14 UTC, no migration. It carries #862: the pack prints figures in the summary's order.

**Rebuild.** With the founder's go-ahead ("okay boleh a"), September and October were rebuilt through `MonthEndPackService::request()`, the call Month Close's Rebuild makes:
- September v2: 3,453,105 bytes. October v2: 1,987,392 bytes. Both ready.
- Version 1 of each is kept.
- September v2's summary was read page by page: revenue first, operating profit last, the cash equation in the admin's order, and the same figures as v1.

**Item 81 closed** (PRD §16 → Recently closed). The local copies of the prod packs used for checking were deleted.


## 2026-11-25 — Item 105: compensation reads batched, Monthly Summary in one request

**Why.** Measured read-only on prod first: Customer Detail for the biggest customer (51 paid orders) took 70 queries, 49 of them one wallet-refund lookup per order. The Monthly Summary page waited 3.6 s (November) and 2.5 s (October) on `/month-close`, of which 0.2–0.8 s was the database. The rest was one R2 `exists()` per proof file, in sequence. The page also computed `forPeriod()` twice, and the preview recomputed every earlier closed month.

**Built** (branch `fix/item-105-compensation-reads`, ADR-102 and ADR-083 2026-11-25 addenda, grilled and stress-tested with the founder):
- `Order::walletRefunds()` replaces `walletRefundEntriesFor()`. Read models (`cashCompensationSen()`, `compensationAmountSen()`, new `walletRefundSen()`, `walletRefundLedgerEntry()`, `isRealised()`) read eager-loadable relations; a non-wallet order no longer sends `WHERE 1 = 0`. Guards (`isAlreadyCompensated()`, `isAlreadyRefundedToWallet()`, `isVoucherRestored()`) keep fresh queries. New `scopeRealised()`; `settledPartialOrders()` filters `compensated()` in SQL. Customer Detail and `forPeriod()` query counts are pinned flat.
- A proof file found once is remembered (cache, forever); a missing one is asked for on every read. `close()` and the month-end pack always ask R2 and forget a file they miss; Close names each record it refuses for.
- The `/month-close` preview carries the journal lines; `/api/accounting/summary` and `AccountingSummaryController` are removed (the page was the only reader).
- `app:check-closed-months` (03:30 KL, ROUTINE) stores each active close's live operating profit (`live_operating_profit_sen`, `live_checked_at`) and emails through `BackupFailureAlerter` when one moved since the last check: ADR-127 decision 3's promised alert, never built before. The preview reads it and shows when it was checked; `close()` recomputes.

**Found while stress-testing.**
- ADR-127 decision 3 promised an alert for closed-month drift; only a page figure existed. Prod today: September and October live = frozen, drift 0.
- `isRealised()` has no guard caller, so it moved to the read side; its fresh `exists` was the last per-order query in `forPeriod()`.
- The evidence service's docblock recorded two September receipts that once pointed at no file. All 47 September–November records are found today; that history is why a missing file is still checked on every read instead of only at Close.
- The batch helper kept the first refund and the one-order method summed them. Prod: 15 refunds, none doubled, none reasoned, none on another wallet, so no figure changes.

**Verified.** `php artisan test` 4,240 passed; concurrency suite on MySQL; reseller API spec regenerated with no change; admin `tsc` and lint clean.

**Follow-up PR (Monthly Summary restyle, ADR-038/ADR-104).** The page's raw `<input>`/`<select>` and TailAdmin colour classes are replaced: kit `OptionSelect` month and year (from 2026, the first closable year) with previous/next month buttons in the page header, ADR-104 tokens throughout (`text-page-title`, `text-ink`/`ink-muted`, `bg-info-surface`, `border-border`, `bg-danger-surface`). Checked in a real browser (local build against the dev DB): light, dark and 390 px; Previous month loads October; banner contrast 6.11 light / 8.27 dark. The Month close panel below is unchanged.


## 2026-11-26 — Item 128: shared admin loading skeleton

**Why.** Every admin list showed an empty table with a "Loading…" line under it, written page by page; the kit's `DataTableLoading` was unused.

**Built** (branch `feature/admin-table-skeleton`):
- `components/ui/datatable.tsx`: `DataTableTBody` reads PrimeReact's own `loading` state (`useDataTableContext()`) and renders five skeleton rows, one PrimeReact `Skeleton` bar per header cell. The column count is read from the live `<thead>` before paint, so hidden columns (Orders' Columns menu) match. The portal copy is regenerated by `sync-shared-files.mjs`; no portal page uses `DataTable` (the portal already has its own skeletons on Orders and the ledger).
- 31 tables in 29 files pass their existing first-load condition as `loading` and drop the paragraph; each keeps its own condition (`x === null && !error` or `x === null`), so error behaviour is unchanged. Suppliers now renders its table shell while loading.
- `admin/src/lib/table-loading.test.ts` fails when a "Loading…" paragraph follows a `</DataTable>` again. Run against `staging`'s tree it flagged all 31 sites.

**Gotcha.** The first bar colour (`bg-subtle`, `#22211e` on `#1a1917`) was nearly invisible in dark mode; it is `bg-border-strong` now (`#d9d3c9` light, `#3a3833` dark), checked with `getComputedStyle` in both themes.

**Verified.** Admin and portal `tsc`, lint and production build; admin tests 27 passed. Live browser check against a throwaway sqlite backend with the list API held 6 s: Orders, Vouchers and Suppliers in light and dark show 9/8/6 bars matching their headers, no "Loading…" text, and the skeleton leaves when data arrives. The founder signed off on the look.

**Found while building** (founder, 2026-11-26, PRD §16): item 204, the Orders Processing card and pill count different things and unpaid orders fill Today/All Orders; item 205, a refetch keeps old rows with no sign.


## 2026-11-26 — Item 204: Orders filters (one in-progress set, Payment filter, paid cards)

**Why.** The founder asked why the Processing pill was always empty. `processing` lasts seconds (set before the supplier call; Digiflazz answers with `pending`, Delivered or Failed). The Processing card counted processing + pending but its click opened the processing-only pill, so a non-zero card could open an empty list, and the Dashboard "Stuck" link opened that pill too. The partner portal's Processing tab had the same gap. Counts and lists were two definitions (`summary()`'s grouped CASE vs `applyFilters()`). On prod (2026-11-26, read-only) 219 of 1,085 real orders were never paid and filled the Today and All Orders counts.

**Built** (branch `feature/orders-filters`, ADR-092 2026-11-26 addendum, stress-tested with the founder before code):
- `DeliveryStatus::inProgress()` = Processing + Pending. Admin `applyStatus()` (one definition per pill), `Order::scopeDeliveryTab()` for both portals' `delivery_status=processing`.
- `payment` filter (paid/pending/failed) in `applyFilters()`, applied only when sent; Export's scope line names it.
- `summary()` counts each card through `applyStatus()` over paid orders. `OrderFiltersTest::test_every_card_equals_the_list_it_opens` builds every delivery × payment combination and asserts card = list for each card.
- Admin page: Pending (Supplier) and Awaiting Payment pills gone; Payment Select (Paid default, "Waiting for payment", "Payment failed", All) with `?payment=`; a card click sets Paid; "Showing paid orders only · Show all payments" while searching; `?search=` pre-fills (Membership's "View orders" link never did). Dashboard "Pending payments" links to Waiting.

**Checked before building.** Paid orders whose KL creation day differs from their paid day: 0 of 865, so Today stays on `created_at`. `?order=` deep links open by id. Old `?status=pending_delivery`/`awaiting_payment` links fall back to All. Reseller API spec unchanged (`scramble:export`, no diff).

**Verified.** Backend: the new tests went red first (8), then green; admin/portal order controller suites 46 passed; full suite 4,246 passed. Admin `tsc`, lint, tests 27, build; portal `tsc`. Live browser against a throwaway sqlite backend with six orders (3 paid: delivered, pending, processing; 1 waiting; 2 payment failed): default list = 3 paid, cards Processing 2 / Completed 1 / Today 3 / All 3, pills without the two removed; `?payment=failed` = 2; clicking Processing from Failed → the 2 in-progress orders and Payment back to Paid; searching `PG-PAYFAIL` under Paid shows the hint and nothing, "Show all payments" shows both; Dashboard → System details → Pending payments (1) opens Waiting with the one waiting order. The portal's Processing tab is covered by API tests only (its page is unchanged).


## 2026-11-26 — Item 205: every admin list loads through one hook

**Why.** After item 128, a filter change, page change or Refresh kept the old rows on screen with no sign. Tracing all 29 admin `DataTable` lists found four loading patterns (`useLatestRequest`, key + `AbortController`, a `current` flag, nothing) and seven filtered or paginated lists with no stale-response guard (Request Logs, WhatsApp Outbox, Reviews, Applications, CS Knowledge, Backups, Price Sync). Reproduced on `staging`'s Request Logs with the Failure response held 4 s: pick Failure, then Success; the page settled on the failure rows under the Success filter, and stayed there.

**Built** (branch `feature/admin-list-query`, ADR-104 2026-11-26 addendum):
- `admin/src/hooks/useListQuery.ts`: `data`, `loading`, `error`, `updatedAt`, `isCurrent`, `reload()` (shows the dim), `refresh()` (quiet; uses the latest key even when a push listener holds an old closure; resolves to the rows) and `mutate()`. A result lands only if it is the latest request's. `loading` is derived from the key (React 19 lint: no setState in an effect). No cache and no abort; superseded responses are ignored.
- Kit: `<DataTable loading>` shows skeleton rows with no rows yet and the kit's `DataTableLoading` spinner over rows that are there.
- All 29 lists plus Gallery and the image picker moved onto it; `useLatestRequest` deleted (only `build-log-archive.md` still names it, as history). Withdrawals loads its list and the payout worklist in one request. Product Manager and Games use `isCurrent`, so another group's or game's rows never show while the next one loads.
- `table-loading.test.ts`: a `DataTable`'s `loading` must come from `useListQuery` or the component's own `loading` prop (a probe file without it failed the test).

**Found while building.** A push listener holding `refresh()` from its first render would have refetched under an old key and left `loading` stuck: `refresh()` now reads the latest key from a ref. Backups' push listener already had the stale-closure shape (it reloaded the first page and filter it saw).

**Verified.** Admin `tsc`, lint, tests 28, portal `tsc`/lint (kit copy synced). Live browser against a throwaway sqlite backend: Request Logs race fixed (new code settles on Success); all 26 pages load with no page error, no stuck skeleton and no leftover "Loading…" (Seller Optimizer answered 404 without a Digiflazz supplier in that DB: its page-level load, unchanged); Orders filter change dims 2 rows then shows 3; a tab resume refetches without the dim; a Payment Methods toggle patches the row with no list refetch; CS Knowledge tab switching throws nothing; opening Beta after Alpha in Games shows skeletons, never Alpha's packages, then Beta's one package.


## 2026-11-26 — Release #870 (#864–#869)

**Release.** Merge `29f5052e` (founder merged), box release `84020929`, CI `deploy` green, migration batch 82 (`2026_11_28_150000_add_live_figure_to_accounting_period_closes`). Carries #865 (item 105 + nightly closed-month check), #866 (Monthly Summary picker), #867 (item 128), #868 (item 204), #869 (item 205), docs #864.

**Checked on prod (read-only).** Health 200, Horizon running, `app:check-closed-months` scheduled `30 19 * * *` UTC (03:30 KL). Failed jobs: 0 in the last 24 h (the 219 on the table date from 2026-09-30 to 2026-11-20: price-sync during Gamevion's slow pricelists, cs-assistant, whatsapp, backups). Orders cards against their lists (payment=paid): need_action 0/0, needs_review 0/0, processing 0/0, completed 810/810, today 3/3, all 867/867.

**First closed-month check (19:30:12 UTC).** September live 464 = frozen 464, October live 12922 = frozen 12922, so no alert (the service emails only when live ≠ the previous figure). `/month-close` preview for November: 3,220 ms on the first call (proof-file lookups not yet cached), then 1,335 and 1,289 ms (was 3.6 s).

## 2026-11-26 — Docs audit after release #870 (PRD §14, §15, §16, ADR index)

**Why.** The founder asked for an audit of progress, docs and project status, one part at a time, against git and production (read-only `SELECT`s and tinker on the box; nothing written to prod).

**PRD §14.** The "Latest release" paragraph still named #863 though #870 was live (merge `29f5052e`, box release `84020929`, batch 82); now #870, with #863 as previous. KOL campaigns: nine running, not seven ("Smooth", RM200 a month from December, and "CACEIS", RM0, both created 2026-11-25); November still accrues RM1,600, December RM1,800. Dormancy: KZMartMY (2026-11-25) and JA Gaming (2026-11-26) were warned too. The two manual `pay_after` suppliers (Gamevion Manual for Login Top-ups, the joki pool) are named beside "Digiflazz is the only live supplier". Confirmed unchanged on prod: Gamevion API off, `fpx` and `dnqr` on, applications open, CS assistant Shadow, joki global switch off, membership on, storefront facts, optimizer Dry run (13 runs, last 2026-11-25 22:00 UTC), Naeem deactivated 2026-11-24, no failover or hold yet (0 orders with `fulfil_not_before`, 0 orders with references at two suppliers).

**PRD §15.** Every "released/live via #N" is in `main`. Fixed: the Joki row said joki was switched on (the global switch is off, as §14 already said after the 2026-11-22 audit); the MLBB player check was described as Redx → UniPlay in two rows (it is isan → UniPlay since #802, an `invalid` confirmed by the next provider since #853), and the Middleware row said all five validators were on (only the MLBB games validate since 2026-11-17, item 186); the Game ID Checker lists only Mobile Legends, since a family whose stores all have the check off is hidden (`PublicPlayerCheckService::stores()`); Withdrawals said no affiliate had bank details (PajoStore has, first payout due 2026-12-01); Internal Accounting lacked item 81 PR 2–3b (#860, #863); Partner onboarding said "no application yet"; Balance said "Part A live" though Part B is live too.

**PRD §16 and §12.** Re-check date now 2026-11-26. The founder has applied to Fiuu, Xendit and HitPay for a second gateway: Fiuu would be Malaysia-only, Xendit or HitPay would take the founder on to multi-region. Item 189 records it, §12 points there, and the parked "second payment gateway" bullet (cross-border only) is gone. Item 178's 2026-11-25 Search Console check is due and not recorded. The 47 "Recently closed" items from 2026-10-13 to 2026-10-26 moved verbatim to `build-log-archive.md` ("PRD §16 closed items moved 2026-11-26"); the pointer line names them. Triggers checked on prod and still unmet: item 169 (November loss RM1.25 on 2 orders, worst RM1.17), 83 (0 gift vouchers), 85/150 (7 active members), 108 (5 active affiliate domains counting the `www` twins), 202. Item 158: `order_failed` reads Ready (38 graded, 97%), as recorded; the founder waits until about 2026-11-30.

**ADR index.** Reverse links between revising and revised ADRs are complete; every addendum since 2026-11-20 is in its row. ADR-005's and ADR-113's banners now carry their index Standing; ADR-102's Standing was cut from 400 to about 260 characters.

**Left as is.** 86 banners word their Standing differently from the index with the same meaning. The four `2026_11_28_*` migrations carry a future date; they have run on prod (batch 82), so renaming them would only add risk. The 2026-11-25 UniPlay entry above sits before the 2026-11-24 #853 entry; this file is append-only, so it stays.

**Business context.** The founder confirmed the Kedairuncitsoloz partnership is cancelled; PekanGame is the main brand. ADR-027's "re-run against kedairuncitsoloz's real data" note is a dated record and is moot (membership runs on real tier numbers).

## 2026-11-26 — CS knowledge review: 84 suggestions cleared, 4 new entries (data only, ADR-136, §16 item 158)

Reviewed with the founder in Malay (suggestions from chats of 2026-11-12 → 11-25). Claude in Chrome was not available in this session, so the founder's go-ahead covered a production write through `php artisan tinker` that mirrors `CsKnowledgeController` (`review()` under `lockForUpdate`, only a pending row moves; merge appends the suggestion's `ai_question`; a shared entry may not name the primary, as `SharedBrandText`), recorded as admin 1 (the founder), the reviewer of every earlier review. A dry run in a rolled-back transaction first (prod unchanged after it: 84 pending, 23 entries), then the real run in one transaction.

**Facts checked before writing an answer:** the storefront's anonymous member price is the best-value tier (`CatalogController::publicPackage()`), Tier 2 (RM19.90 a month, 70%) against Tier 1 (RM6.90, 50%); a combo is delivered leg by leg (44 combo orders since 2026-11-20); an MLBB account from another server is stopped before payment with "Wrong Region Detected" and a "Go to … Store" link (`Step1AccountInfo`), so no order fails and no voucher is involved.

**New entries:** #32 top-up is done on the website only, this number is for help after buying (how_to_buy, all brands); #33 an amount arrives short or in parts (order_status, all brands); #34 pick the store that matches the account's server, MLBB example (game_id_server, all brands; the founder asked for MLBB, not Free Fire); #35 a PekanGame copy of membership entry #9 (it was OhahaStore only).
**Edited:** #8 says where the order number is (the page after payment, the email receipt, Spam); #9 and #35 explain Tier 1 against Tier 2 with their prices (re-edit both if the plan prices change in the panel).
**Merged phrasings:** into #1, 2, 4, 6, 8, 9, 11, 12, 19 and 23; #1 and #8 are now at the 20-question limit.
**Rejected (49):** one-order threads, small talk, staff's marketing questions ("dari mana tahu pasal kita?"), incidents (a PUBG ID the game could not verify), a confusing in-game time-zone thread, a brand-specific link, and S396, the owner's background (founder: not knowledge).

**Before → after (read back on prod):** suggestions pending 84 → 0, approved 5 → 8, merged 79 → 111, rejected 238 → 287, all reviewed by admin 1; approved entries 23 → 27 (ids 32–35: the dry run's rolled-back inserts used 24–31).

**Gotcha.** The script's review steps skip a non-pending row, but its create steps do not, so a second run would have added duplicate entries. A re-run was attempted as the idempotency check and refused by the session's permission guard; the read-back above is the check instead. A hand-run data script needs every step guarded before it is called idempotent.

## 2026-11-26 — Support links open the CS number; the WhatsApp social icon is the brand's own link (ADR-116 2026-11-26 addendum, PR #874)

**Found.** The founder asked what the mobile bottom nav's "Support" opens. It and the Joki quote link came from ADR-071 PR0's `resolveWhatsappHref()`, which preferred `social_links.whatsapp` over `support_phone`. On prod PekanGame's WhatsApp URL is a WhatsApp Channel, so both opened the Channel, not a support chat (OhahaStore has no URL, so it fell back to its number; PajoStore's URL is a `wa.me` link to the CS number). The track-order card already went to the platform CS number (`OPENWA_CS_PHONE`, ADR-116 decision 6) for every brand, with its headings fixed in code and the brand name from Store Branding.

**Built.** One seam, `storefront/src/lib/whatsapp.ts`: `supportChatHref()` (the CS number, else the brand's `support_phone`, never the social link), `withPrefill()`, and the two general messages ("Salam support {Brand}, saya perlukan bantuan." / "…saya nak quotation joki."), which carry no order number so they opt nobody in. `SiteConfig.supportHref` replaces `whatsappHref` and `orderWhatsappHref`; the bottom nav, the order page and the Joki form read it; `JokiOrderForm` takes it from the context, no longer a prop. The footer's WhatsApp icon shows `social_links.whatsapp` only, hidden when unset; the footer's Support column still shows `support_phone` as text. Every brand, affiliates included (shared code). No backend change: `order_support_phone` keeps its wire name.

**Verified.** `whatsapp.test.ts` written red first (5 tests), then all 48 storefront unit tests, `tsc`, `lint`, `build`. The Vercel preview answers "Store unavailable" (its host is no brand's domain), so the live check ran locally: the e2e boot script's throwaway backend (`e2e.sqlite`, `OPENWA_CS_PHONE` set to a fake number) with PekanGame's prod shape (a Channel URL, a different `support_phone`), the storefront built against it. Home page HTML: "Support" → `wa.me/<CS number>?text=Salam%20support%20PekanGame%2C%20saya%20perlukan%20bantuan.`, the WhatsApp social icon → the Channel, the footer shows the brand's number. The Joki quote link is covered by the unit tests and `tsc` only (joki is off in the e2e data).

**Not built, by decision.** The founder also asked to opt in the checkout number on any order-number message. It reopens ADR-116 decision 5, so it is recorded on PRD §16 item 184 with prod numbers (16 of 107 order-number chats came from another number) for a grill first.

## 2026-11-26 — A message naming an order opts in its checkout number (ADR-116 second 2026-11-26 addendum, PR #875)

**Asked.** The founder: when anyone sends an order number, the number typed at checkout should get that customer's next receipts, until it sends STOP, on every brand. Today the sender is opted in, and a hidden-number (`@lid`) chat is tied to the checkout number only when OpenWA confirms it; 16 of 107 order-number chats on prod came from another number. Grilled in three rounds (decisions 1–8), then stress-tested against the code and OpenWA's contact API before any code.

**Stress test, before code.** (1) `asked_order` was first named `checkout_of_asked_order`, 23 characters for a varchar(20) column: MySQL would refuse it and sqlite would not notice. (2) Sending the asked order's receipt to the checkout number and the asking chat would reach one person twice when both are theirs: recipients are grouped by contact. (3) A checkout number that is not on WhatsApp would fail every receipt (a failed job each), and a STOP its owner sent from a hidden chat would be invisible: the opt-in waits for OpenWA to return the number's `@lid` (`lid: null` leaves it alone, founder accepted) and stores that chat on the row. (4) The existing lookup job already asked OpenWA the same question, so it became the one job (`ResolveCheckoutContactJob`, replacing `VerifyWhatsAppLidJob`) with its burst limits, not a second job.

**Built.** `CustomerWhatsAppInboundService` (the one writer): any message from a contact upgrades its `asked_order` row to `message`; an order-number message queues the lookup only when it can change something; `resolveCheckout()` ties the sender's own hidden chat or opts the checkout number in; the 2026-11-03 `tie()` now also merges an `asked_order` row (STOP on any row wins, a writer's source is kept). `WhatsappContact::knows()` / `receivesReceipts()` (the one read seam) drop `asked_order` rows while the new Settings → Platform switch is off. `CustomerNotificationService`: receipts to the checkout number plus the chats that asked, grouped by contact; the first receipt to an `asked_order` number carries "You're getting this receipt because order PG-… was sent to our support chat. Reply STOP to stop." once (`explained_at`). Migration `2026_11_26_130000`: `whatsapp_contacts.opt_in_order_id`, `explained_at`; `platform_settings.opt_in_checkout_on_order_message` (default true). Admin: the switch under Customer WhatsApp notifications.

**Found while building.** An existing test (`test_an_opted_in_checkout_number_alone_gets_the_receipt_so_nobody_gets_it_twice`) failed against decision 5: a hidden chat that asked, while the checkout number's own chat is still unknown, may be the same person on another device. It is now left out until the lookup tells them apart (recorded in decision 5). The old test passes unchanged; a new one covers both halves.

**Verified.** 17 new tests (`CustomerWhatsAppCheckoutOptInTest`), the lid-tie test updated for the rename and decision 1, the full backend suite (4,263 tests, 0 failures), the three opt-in test files on MySQL (53 passed), Pint; admin `tsc`, `lint`, 28 tests, `build`. Local dev DB migrated (`php artisan migrate`; the migration's first name shared a timestamp with another, so it was rolled back alone and renamed `130000`). The admin switch was checked by `tsc`/`build` and the settings feature test, not in a browser. No prod change until a `staging`→`main` release; the switch is on by default when it lands.

**Deploy note.** A `VerifyWhatsAppLidJob` still queued when the release lands has no class to run and fails once; the next order-number message from that chat queues the new job.

## 2026-11-26 — Purchase Balance Billing tab (ADR-131 and ADR-135 2026-11-26 addenda, PR #876)

**Asked.** The founder: a reseller has to page through the balance history to find a top-up's receipt; other businesses (OpenAI, Anthropic) have a Billing page with every payment, an invoice and a receipt. Checked on prod first: receipts exist for every top-up (`PB-WT-…`, `PB-M-…`) but only inside a history of every movement, 20 to a page, no filter (AyrisShop 60 movements, 4 top-ups); failed or expired attempts were visible nowhere. No invoice is issued by decision (ADR-131 decision 8): that question goes to the founder's accountant (PRD §16 item 206), not into code.

**Grilled (two rounds) and stress-tested before code.** Every path that ends an attempt (webhook, reconcile, portal and bot cancel, gateway failures) already goes through `ResellerWalletService::markEnded()` → `LeavesPendingOnce::leavePending()`, so the cause is written in that one conditional update (`leavePending()` takes extra columns; membership attempts, which share the trait, are unaffected). What counts as a payment, its number, method and fee already lived in `ResellerWalletReceiptService`; the list reuses those definitions (shared `manualCredits()`, `attemptNumber()`, `manualNumber()`, the method labels) so a listed receipt always downloads. Two sources in one list are one `UNION ALL` paged by the database. The ADR-022 guard forbids looking a payment method up by channel outside `PaymentMethod`, so the page's labels come from a new `PaymentMethod::labelsForChannels()`.

**Built.** Migration `2026_11_26_140000` (`wallet_topup_attempts.end_cause`). `GET /api/reseller-portal/wallet/billing` (reseller accounts only): kind, receipt number, date (paid date or start), amount, the fee the reseller bore and total (null when not charged), method, status, end cause, a pending row's expiry; never CHIP's own fee, its ref or the checkout link. Portal: `/balance` (Overview), `/balance/billing`, `/balance/activity` under one layout with the page header and the kit's `Tabs`; `BillingTable` (a table from `md`, cards on a phone); `lib/billing.ts` words the status ("Not charged" with "Cancelled by you", "Declined by bank", "Expired after 30 minutes", "Payment page could not open"); links to `/balance#history` now point at Activity.

**Found while checking in a browser.** The kit's `TabsIndicator` rendered 0 px wide on every `Tabs` (admin Rebate, Joki, Reports, Edit Game included): PrimeReact measures the active tab into CSS variables and nothing drew from them. Fixed in the admin kit source and synced to the portal (`scripts/sync-shared-files.mjs`). The phone cards also dropped an empty "—" action line.

**Verified.** 8 backend tests red first (`WalletBillingTest`), the full backend suite (4,254 passed on this branch), the billing, receipt and ended-attempt tests on MySQL (26 passed; the docker DB's leftover `llm_report_*` views had to be dropped first, backend gotcha 8), Pint; portal `billing.test.ts` red first, 25 tests, `tsc`, `lint`, `build`; admin `tsc`, `lint`, 28 tests, `build`. In a real browser (Playwright, the e2e throwaway backend, a seeded reseller with paid, manual, failed, expired-without-cause and pending payments): every row and label as designed, a receipt downloaded as a PDF, the three tabs switch by URL, no horizontal scroll at 390 px, the indicator 67 px under the active tab. Local dev DB migrated.

## 2026-11-26 — Affiliate portal Reports (ADR-149, §16 item 207)

**Why.** An Affiliate saw only its earnings balance, today's and this month's sales and its order list. The founder asked for a simple version of admin Reports in the partner portal, for every Affiliate (owned brands included), so a brand knows how it sells and who buys from it. Designed, grilled (Q1–Q9) and stress-tested (Q10–Q14) with the founder the same day; ADR-149 is its own docs PR (#877).

**Found in the code trace.** `CustomerAnalyticsService` computed a customer's segment, repeat flag, first order and name from their lifetime orders across every brand, so reused as is a PekanGame VIP would have shown as VIP on PajoStore's page. `ReportService`'s outputs carry `platform_profit`, `margin_pct`, `market_rate_orders`, `reseller_rebates` and `top_reseller`. The portal dashboard counted its sales with its own query (`salesAggregate()`).

**Built.** `GET /api/affiliate/reports?from=&to=&compare=` (FormRequest; dates through `ReportService::dateRangeFromDates()`, the admin's one date gate) behind `AffiliateReportService`, which builds every block field by field from `ReportService` and `CustomerAnalyticsService`; an owned brand's earnings are null everywhere. `CustomerFilters::forBrand()` (a `brandScoped` flag carried by `withoutListFilters()`) scopes the lifetime aggregate, the name lookup and the Source query to the brand's own orders; `segmentSplit()` gives the segment counts and new/returning. The dashboard's Sales today / this month now read `ReportService::summary()`; `salesAggregate()` is deleted. `PeriodComparison::rangeLabel()` is the previous-range label for both the admin Compare and the portal. Portal: `/reports` (sidebar Sales group, More drawer on a phone): five KPI cards with Compare, daily sales and busy hours as CSS bars, best day and biggest order, best-selling games and products, customers (new/returning, segments with their rule, top 10 linking to `/orders?search=<email>`), payment methods, order outcome. `admin/src/lib/date-range.ts` (new **Last month** preset, compared with the month before) and `HorizontalBarList.tsx` are now synced to the portal by `scripts/sync-shared-files.mjs`. Orders reads `?search=` through `use(searchParams)`.

**Found while checking in a browser.** `HorizontalBarList` keyed rows by label, so the same product name in two games ("Weekly Pass") collided; it takes an optional `key` now (admin source, synced). Orders' first `?search=` seed read `window.location` in a lazy `useState`, which still holds the old URL on a client-side navigation; replaced by Next 16's `use(searchParams)`.

**Verified.** 10 backend tests red first (`AffiliateReportsTest`: tenant isolation, a recursive forbidden-key walk over the whole JSON, owned-brand nulls, brand-scoped segments and name for a cross-brand customer, new/returning, Compare, the 422 date gate, dashboard = Reports for this month); full backend suite 4,281 passed; Pint; OpenAPI spec unchanged. Admin `date-range.test.ts` Last month case (KL month boundary), admin `tsc`, `lint`, 29 tests; portal `tsc`, `lint`, 25 tests, `build`. In a real browser (Playwright, a throwaway sqlite backend with 160 seeded orders for one affiliate): every section renders in light and dark, no console error, no horizontal scroll at 390 px, a top customer opens Orders with the email searched. The owned-brand view is covered by the backend test only.

## 2026-11-26 — Release #879 (#871–#878)

**Release.** Founder asked. Merge `872d0911`, box release `84096732`, CI `deploy` green, migration batch 83 (`2026_11_26_130000_add_asked_order_opt_in_to_whatsapp_contacts`: two nullable columns and an FK on `whatsapp_contacts`, `platform_settings.opt_in_checkout_on_order_message` default true; `2026_11_26_140000_add_end_cause_to_wallet_topup_attempts`: one nullable column). Carries #874 (support links, ADR-116 addendum), #875 (checkout-number opt-in, ADR-116 second addendum; the Settings → Platform switch is on), #876 (Purchase Balance Billing tab, ADR-131/135 addenda), #878 (affiliate portal Reports, ADR-149, item 207) and docs #871, #872, #873, #877. The founder's cosmetic fixes were not ready and go in a later release.

**Checked on prod (read-only).** Health 200, Horizon running, both migrations ran in batch 83. `AffiliateReportService::report()` for This month, run in tinker for all four affiliates: Sales and Orders equal the dashboard's this-month figures (PekanGame RM7,278.83 / 186, OhahaStore RM6,359.74 / 181, PajoStore RM22,046.73 / 421, FixFast Demo 0); earnings null for the two owned brands, PajoStore RM1,195.96; no forbidden key in any JSON. Every customer reads as segment New: each store's first paid order is under 30 days old and New wins over the other segments by rule (ADR-049), so the split only becomes informative after a month. Time per report in tinker: 257–836 ms, PekanGame the slowest; at the ADR-149 ceiling (cache per affiliate past 500 ms on Pulse), to watch rather than act on yet.

## 2026-11-26 — Item 178: first Search Console check (+2 weeks, due 25 Nov)

Read-only, in the founder's Chrome (Search Console for `pekangame.com`). Against the 2026-11-11 baseline:

| Metric | 2026-11-11 | 2026-11-26 |
| --- | --- | --- |
| Indexed (report last updated 23 Nov) | 10 | 10 |
| Discovered – currently not indexed | 41 | 39 |
| Crawled – currently not indexed | — | 2 (`/icon?…` and a font file, not pages) |
| A game page crawled | none | Mobile Legends Malaysia: crawled 25 Nov 2026, **indexed** ("URL is on Google", canonical accepted, Product snippets + Breadcrumbs valid) |
| Crawl Stats: Discovery / HTML | 2% / 9% | 7% / 11% |
| External links | 0 | 5 (fixfastapp.com, ohahastore.com, pajostore.com, threads.com, tiktok.com; to `/` and `/refund-policy`, none to a game page) |
| Web search clicks (3-month view) | 177 | 1,479 |

The other four pages requested for indexing on 11 Nov: Free Fire Malaysia is "Discovered – currently not indexed" (referring page `http://pekangame.com/`, never crawled); PUBG Mobile Global and Genshin Impact Malaysia first showed "URL is unknown to Google" and, after a live test, "Discovered – currently not indexed" (the sitemap, 45 URLs, all discovered, was last read on 26 Nov). Honor of Kings was not inspected. **Request Indexing** sent again for Free Fire Malaysia, PUBG Mobile Global and Genshin Impact Malaysia the same day (each "added to a priority crawl queue").

**Read.** All four signals moved the right way, but only one game page is in. External links still point at no game page, so the founder's backlinks from the brand's social profiles to game pages (item 178 (1)) stay the main lever. Next checks: 9 Dec (+4 weeks) and 6 Jan 2027 (+8 weeks).

## 2026-11-27 — Item 187 PR 1: bottom bar, Menu grid drawer, Membership tab, Quick Top-Up (ADR-123 and ADR-141 2026-11-27 addenda) — PR #884

**Why.** Customers missed the unlabelled centre button, and Quick Top-Up on mobile repeated the first six Popular Picks directly below it (ADR-141 decisions 30–33). This is the storefront part of item 187 that does not need Night Market.

**Built.** The bar and drawer are now data: `storefront/src/lib/bottom-nav.ts` (`bottomNavModel`, `isEntryActive`, `isDrawerActive`, `isCheckoutPath`) decides which entries show for a brand and which is active; `BottomNav.tsx` only draws it, with icons mapped by entry id. Bar: [Home, Membership where the brand has it] · a raised centre **Menu** with its label inside the button · [Support]. Track Order left the bar (the header button stays) and heads the drawer's Menu group; an order's status page still counts as Track Order and lights the Menu button. With no support number set, the right pill shows Track Order rather than being empty (recorded in the ADR-123 addendum). The drawer is a three-column grid of boxes (Phosphor icon in `primary-on-surface` above the label, ink border, `neo-sm`); the drawer title "Menu" heads the first group, so only Info has its own heading. Membership: a `primary` chip around the crown, ringed in `on-nav` (founder asked whether other presets were considered: `primary` on the pill's `nav` is only 2.57:1 on PekanGame's `default` preset and 1.25–2.10 on Red Giants, Emerald and Cobalt dark, while `on-nav` on `nav` is every preset's label pair, 4.33:1 or more), a small sparkle badge, label always `on-nav`, and `.nav-shine` (one 900 ms highlight sweep 700 ms after load, off under `prefers-reduced-motion`). Quick Top-Up and its skeleton card are `hidden lg:flex` / `lg:block`. The desktop header is unchanged until PR 4.

**Verified.** `bottom-nav.test.ts` (8 cases: owned vs no-membership bar, Track Order only in the drawer, the no-support fallback, drawer groups following their switches, status-page active state, checkout hiding); storefront `npm test` 56/56, `tsc`, `eslint`, `build`. In a real browser through the e2e harness (temporary spec, deleted): bar at 390 and 360 px, the drawer, the Track Order active state, Quick Top-Up hidden on mobile and shown on desktop. Computed colours: Menu button and chip white on #6B38D4 (about 6.5:1), bar labels cream on #19192F. All five presets in light and dark (nine sets; `default` has no dark) were screenshotted with their tokens applied: the ringed chip separates from the pill in every one. Seen there, not changed (preset tokens, not this PR): Emerald dark's `on-primary` (white) on its `primary` is 1.91:1, which also affects its Menu button and every primary button; in Red Giants, Emerald and Cobalt dark the pill is the light `ink` (no `nav` override) and its labels are 4.33–4.55:1. No brand with Membership uses those (prod, 2026-11-27: PekanGame `default` light, OhahaStore `bumblebee`). The e2e seed has no support number, so the Support pill itself was checked by the unit test only.

## 2026-11-27 — Item 187 PR 2: recent-purchases ticker (ADR-141 2026-11-27 build addendum) — PR #885

**Why.** ADR-141 decision 34: honest social proof under the mobile banner. The founder chose the shape from a local prototype of three versions (one at a time; one at a time on two lines; a marquee): one at a time cut long package names, two lines looked too heavy, so a one-line marquee. The founder also dropped decision 34's "hide after some hours without an order": the latest orders stay, with their real age. Both recorded in the ADR-141 build addendum.

**Production scale (read-only, 7 days to 2026-11-27, Delivered, non-wallet, non-test).** PekanGame 109, PajoStore 130, OhahaStore 33, FixFast Demo 0 (its ticker stays hidden). Median gap between orders 25–47 minutes.

**Built.** Backend: `GET /api/catalog/recent-purchases` (`RecentPurchasesController`, `storefront.brand`): the brand's 10 latest Delivered orders via `forStorefrontBrand`, `wallet_reseller_id IS NULL`, `is_test = false`, `delivered_at` not null, newest first, as `game_name`, `package_name`, `delivered_at` only; cached per brand 60 s; the switch `platform_settings.recent_purchases_ticker_enabled` (migration, default true, also in `PlatformSettings::current()`'s defaults) is read before the cache, and a change purges the storefront Data Cache (`SettingsController::updatePlatform`). `RouteAccessTest` lists the new public route. Admin: the switch row in Settings → Platform → Storefront facts. Storefront: `lib/recent-purchases.ts` (Zod, `scheduledCatalogCache`, `safeRead` → []), `lib/time-ago.ts` (pure, tested), `RecentPurchasesTicker` (reuses `.animate-marquee` and Testimonials' repeat-until-wide-enough rule, edge fades, ages filled in after hydration through a minute `useSyncExternalStore` clock so no server/client mismatch), placed under the hero on mobile only. `globals.css` `[data-ticker]`: a held finger pauses it; under reduced motion only the latest item shows, cut to one line.

**Verified.** `RecentPurchasesControllerTest` (6, red first: fields only and newest first with no age cut-off, no customer data in the body, undelivered/partial/test/wallet left out, brand scoping, at most 10, the switch off at once even when cached, the switch saved from Settings); full backend suite (4,287 passed); Pint. Storefront `time-ago.test.ts`, `npm test`, `tsc`, `eslint`, `build`; admin `tsc`, `eslint`. In a real browser through the e2e harness (temporary spec, deleted; orders seeded into the throwaway e2e DB): the API returns 4 items with no customer string; the ticker scrolls at 390 px with full names and ages, no horizontal page scroll; reduced motion shows one item; desktop shows none; in the admin, turning the switch off and saving makes the endpoint return `[]`.

## 2026-11-27 — Item 187 PR 3a: Night Market pricing core and checkout (ADR-141 2026-11-27 build addendum) — PR #886

**Why.** ADR-141 (Accepted 2026-11-27) is money-critical, so its build is split: 3a is the price and the checkout instrument; 3b deals the cards and opens the gate; 3c is the admin view, reports and alerts (founder, 2026-11-27). Nothing is customer-visible: the global switch is off by default and no card can be dealt until 3b.

**Code trace before building** (AGENTS.md lifecycle step 2 for money): every reader of `pricing_basis` (a string column, no DB enum; no exhaustive `match` anywhere, so a new case breaks nothing; `CampaignService::priced` refuses any basis but Standard, so a promo can never stack); every path that fails a pending order (CHIP webhook, reconciliation and the test command all go through `OrderPaymentOutcomeService::applyFailed`; `CheckoutService`'s own lost reservations restore their instruments); every instrument call site (`reserveAll`, `applyFailed`, `settle`, `commitInstruments`). The card sits beside the voucher, quota and promo at exactly those four sites, with no new call site.

**Built.** Migration: seven `platform_settings` columns (switch off; cut 600–900‰, combo 800‰, floor 150 bps of cost, minimum saving 50 sen, alert 10,000 sen), `affiliates.night_market_enabled`, `night_market_cards`, and `orders.night_market_card_id` (plain indexed column, no foreign key: gotcha 10). `NightMarketPrice` (pure integer formula), `NightMarketTerms`, `NightMarketWeek` (Friday 20:00 to Sunday 23:59 Malaysia, keyed by the Friday), `PricingBasis::NightMarket` (`night-market`), `PricingResolution::nightMarketCardId`, and a card branch in `OrderPricingResolver::resolveStorefront` (the lower of member/Standard and card wins; refused with a tier or a brand markup). `NightMarketCheckout` judges a card at order creation (gate, window, verified email token, owner, week, status, package, not joki or login); `NightMarketCardService` reserves (locking every card of the brand, week and package in id order, then refusing a second card for the same `PromoCustomer`), commits and restores. Checkout overwrites the email with the verified one, refuses a card with a promo code (422 on `promo_code`), adds the card to the idempotency hash, and the total preview returns `night_market_saving_sen`. `Affiliate::nightMarketEnabledEffective()` copies Joki's gate. `PUT /api/settings/night-market-policy` (step-up) and the admin Settings → Night Market tab. Docs corrected: `PricingBasis` (resend never re-prices), `PricingResolution` (`normal_selling_price` is the Standard counterfactual for Member and Night Market), the export's and the report assistant's basis lists.

**Verified.** Unit: `NightMarketPriceTest` (formula, rounding in our favour, floor, combo cap, clamping, minimum saving, and the invariant `cost + floor ≤ price < standard` over a grid of 1,008 cases), `NightMarketWeekTest` (window edges in Malaysia time). Feature: `OrderPricingResolverNightMarketTest` (card beats Standard and a dearer member price with no quota debit; a cheaper member price wins; refused with a tier or a markup), `NightMarketCheckoutTest` (12: basis, price, profit, `normal_selling_price`, verified email, preview saving, promo refused, wrong email/closed window/switch off/other package refused, a used card refused, a second email on the same account fails closed, a failed payment and a full delivery failure give the card back, delivery through `markDeliveredManually` spends it, the basis itself refuses a promo), `NightMarketPolicyTest`, step-up and route lists. Concurrency (real MySQL, two processes): `NightMarketCardReserveConcurrencyTest` (one card reserved once; one account through two emails gets one card), with the existing promo and voucher races; the full concurrency suite passed except `BackupRestoreMysqlTest` (5), which needs `mysqldump`, not installed on this machine (CI has it). Full fast suite 4,318 passed. Four preview tests updated for the new `night_market_saving_sen` field. Admin `tsc`, `eslint`, tests. Local dev DB migrated. Gotcha 8 hit on the concurrency DB (stale `llm_report_*` views), cleared with its documented DROP.

## 2026-11-27 — Item 187 PR 3b: Night Market card dealing, gate and endpoints (ADR-141 2026-11-27 PR 3b addendum)

**Why.** 3a priced a card and made it a checkout instrument, but nothing dealt one. 3b deals, stores and shows the cards, opens email OTP to Night Market, and gives the admin the brand switch. Still nothing customer-visible: the global switch is off and the page is PR 4.

**Built.** `NightMarketDealer` (history by email on every owned brand over 90 days; share by game, one card per game first; own products, then best sellers, then cheapest; one upsize card; only the catalog's listed package per product; joki, login, hidden, inactive and below-minimum-saving packages never dealt; cut in 5% steps, shallow half without a Delivered order). `NightMarketCards` (deal on first open under a per-email lock, `pick_game` without history, one reroll recorded by the replaced rows, reveal once, Redis cache 120 s per brand/email/week). `NightMarketCardService` forgets that cache after commit on reserve, commit and restore. `NightMarketController` + `DealNightMarketCardsRequest`: `GET`/`POST /api/night-market/cards`, `POST /api/night-market/cards/reroll` (403 when off, `closed` + `opens_at` outside the window, 401 without this brand's OTP token). `NightMarketWeek::opensAt`. `EnsureBrandVerifiedEmailEnabled` (`verified-email.enabled`: Membership OR Night Market) on OTP send/verify. `BrandCapabilities.night_market`; storefront `nightMarketEnabled` in `SiteConfigContext` (no UI yet). Admin brand form: "Run Night Market on this storefront" (owned brands only; a change purges the storefront Data Cache). **Variety (founder, after the first build):** a "try this" card (random from the top game's four best sellers never bought) when the top game has room, and a newcomer's four drawn at random from the game's top eight, so customers with the same history or the same picked game rarely share a set.

**Gotcha.** Pinning the new OTP gate first "before the throttle" and then pinning `ResolveStorefrontBrand` before it moved the resolver behind `EnsureBrandMembershipEnabled`: `prependToPriorityList` moves a class already in the list. `MembershipSubscriptionControllerTest::test_the_gate_judges_the_affiliate_domain_the_request_came_from` caught it (an affiliate domain judged as the primary). Fixed by pinning the OTP gate before the membership gate and the resolver once, last; a matching OTP-on-affiliate-domain test was added.

**Verified.** `NightMarketCardsTest` (8: share 3:1 with the upsize above the most-bought pack and no cost field in the answer; flip once, stored not re-dealt after a cache flush; no history → pick a game → its best sellers from the shallow half, no second deal; owned-brand history counts, a third-party brand's doesn't; listed-only and eligibility exclusions; one reroll keeps a reserved card and 422s the second; a reservation drops the cached answer; closed, 401, other brand's token, switch off, not owned), run five times for the random cut; plus two variety tests (twelve newcomers don't all share one set and never get an unsold pack outside the top eight; the try-this card is never a pack the customer bought); `NightMarketWeekTest` (`opensAt`); `MembershipOtpControllerTest` (Night Market alone opens OTP, global off keeps 403, the owned-brand domain is judged); `BrandCapabilitiesTest` (flag equals the endpoint on every brand); `RouteAccessTest`. Full fast suite 4,330 passed; Pint. Admin and storefront `tsc`, `eslint`; storefront `npm test`. No migration in 3b. Not run: the concurrency suite (no lock changed) and a live curl (no page or switch on yet; the endpoints are exercised over HTTP by the feature tests).

## 2026-11-27 — Item 187 PR 3c: Night Market admin view, reports and alerts (ADR-141 2026-11-27 PR 3c addendum)

**Why.** The last backend slice before the page: the founder must see a Night Market order for what it is, see its cost in the reports, and hear about a big weekend without a budget stopping sales (decisions 18, 19, 21, 27).

**Built.** Admin: `PricingBasis` type and `PRICING_BASIS_TAGS` in `lib/orders.ts` (one tag per basis; Joki was falling through to "Standard" too), the Night Market block in `OrderDetailCards` (normal price, saving, cut of markup given vs the card's dealt cut, "Price set by the profit floor", card id, week, upsize), `night_market_card` on the order type; the Membership tab's Night Market bar and saving row. Backend: `Order::nightMarketCard()` eager-loaded on the admin order detail; `PricingBasisLabelsTest` (every enum case is in the admin type); `ReportService::membershipBreakdown()` Night Market sales, count and saving; `app:night-market-weekly-alert` (Monday 00:00 UTC, routine tier); `app:alert-order-losses` totals Night Market losses apart and keeps them out of item 169's trigger (null-safe basis filter: a `!=` alone drops rows whose basis is NULL).

**Gotcha.** A test fixture's `created_at` given as a Kuala Lumpur Carbon was stored as its wall-clock string and read back as UTC (Eloquent does not convert), so the window looked 8 hours off; fixtures now pass `->utc()`, as production writes.

**Verified.** `PricingBasisLabelsTest`; `ReportMembershipBreakdownTest` (Night Market bucket apart from member and standard); `NightMarketWeeklyAlertCommandTest` (window edges, unpaid/test/other basis left out, emails merged case-insensitively, nothing under the threshold); `AlertOrderLossesCommandTest` (Night Market loss listed, totalled apart, never names `max_price`); `NightMarketCardsTest` (the admin order detail carries the card); `TaskScheduleTest`. Full fast suite 4,338 passed; Pint. Admin `tsc`, `eslint`, `npm test`. No migration. Not done: a screenshot of the admin Night Market block (no Night Market order exists anywhere yet; it reuses the member block's layout with the success tokens).

## 2026-11-28 — Item 187 PR 4a: the Night Market page (ADR-141 2026-11-28 addendum)

**Why.** The customer-facing half of Night Market. The founder chose the 2×2 grid from a local prototype of three layouts, then saw it drawn on both owned brands' presets, and chose English copy ("Swap cards", "Bigger pack"). PR 4 is split: 4b is the Friday notifications.

**Built.** Backend: `night_market_cards.kind` (upsize, try, usual, popular; migration), written by `NightMarketDealer`, returned by the cards endpoint. Storefront: `lib/night-market.ts` (Zod, client fetches with the token, `no-store`), `lib/night-market-display.ts` (reason, badge, window, banner, countdown; unit-tested), `/night-market` (static shell, `noindex`, 404 without the capability) with `NightMarketClient` (closed countdown, email + code with the existing OTP, pick a game, the grid, flip once, swap with a confirm, share) and `NightMarketCardTile` (preset tokens only); `bottom-nav.ts` centre Night Market with Menu in the right pill (tested), `BottomNav` and `SiteHeader` (link with an open dot, Friday 16:00–20:00 strip); `OrderForm` reads `?nm_card=&package=` (preselect, note, card in the preview key, preview and checkout, no promo field, no membership upsell), `ReviewModal` card row and promo note, `checkout.ts` fields.

**Gotchas.** The storefront's `node --test` can't resolve `@/`, so the pure helpers live in their own file. The React lint rule bans a synchronous `setState` in an effect: the countdown clock is a `useSyncExternalStore` like the ticker's, fetches set state in their callback, and a new card set remounts the grid (its key) to flip again. CI's `check-loading-boundaries` requires a `loading.tsx` per route: `NightMarketSkeleton` (hero and four card blocks). The local storefront dev server kept the old branding after a preset change (the recipe's known issue), so the Bumblebee check applied the preset's tokens in the page from `theme-presets.ts`.

**Verified.** In a real browser against a throwaway backend (scratch sqlite, `E2ESeeder`, Night Market on, ten Delivered orders for one email, a minted session token; dev DB and Plunk untouched; servers stopped and the file deleted afterwards), at 390 px: the email check; the cards flipping with "Bigger pack" and "Try this", reasons, struck prices and "Save RM"; Swap → confirm → a new set flipping and "Swap used this week"; Buy → the order page with the card's package preselected and its note; through to Order Review with "Night Market card −RM2.70", the promo note, no membership upsell, and `night_market_card_id` in the preview request. On Cyber Bumblebee's tokens the card price is `#8a6500` on white (about 5.5:1). Storefront `npm test` (64), `tsc`, `eslint`, `build`; full backend suite (4,338) with the `kind` assertions; Pint. Local dev DB migrated.

## 2026-11-28 — Item 187 PR 4b: the Friday Night Market notifications (ADR-141 2026-11-28 PR 4b addendum)

**Why.** Decision 26: one "it's open" message on Friday at 20:00 to customers who asked for it. The founder chose a WhatsApp opt-in the customer sends first over a phone field, so the unofficial CS session never messages a number that did not write to us.

**Built.** `night_market_alerts` (brand, channel, address, source, opted in/out, `last_sent_week`) and `NightMarketAlert`; `NightMarketAlerts` (email switch, the "NIGHT MARKET ON <host>" keyword with brand resolution by primary host or active custom domain, STOP, `notifyOpen`); `CustomerWhatsAppInboundService` handles the keyword (remembers the sender, replies) and makes STOP end Night Market messages; `CustomerNotificationService::nightMarketOptInReply` / `nightMarketOpen` (events `nm_opt_in`, `nm_open`, dedupe per brand, address and week); `SendNightMarketOpenEmailJob` (claims the week, then sends; a failure releases the claim) with `emails.night-market-open`; the signed unsubscribe route and page; `GET`/`PUT /api/night-market/alerts`; `app:night-market-open-notify` (Friday 12:00 UTC, routine). Storefront: `NightMarketAlertsOptIn` (email checkbox for a verified email, the WhatsApp button built from the brand's support number and canonical host, "Reply STOP any time to stop.") on the closed and open views.

**Verified.** `NightMarketAlertsTest` (9: the email switch on and off while closed, lower-cased; token, validation and gate; the keyword opts in for the named brand and replies, and names an owned custom domain even with a scheme, port or path; an unknown host or a brand without Night Market records nothing; STOP ends it and START doesn't restart it; Friday 20:00 queues the email and one WhatsApp, and a rerun adds nothing; the email goes once a week with a working signed unsubscribe link, and an unsigned one is refused; nothing outside the window); `RouteAccessTest`, `TaskScheduleTest`. In a real browser against a throwaway backend (scratch sqlite, deleted afterwards): the checkbox saves and survives a reload, and the WhatsApp button opens `wa.me/<support number>?text=NIGHT MARKET ON <host>`. Full fast suite 4,347 passed; Pint. Storefront `npm test`, `tsc`, `build`, `eslint`, loading-boundary check. Local dev DB migrated.

## 2026-11-28 — Release #891: Night Market and the storefront engagement changes (item 187)

**What.** `staging`→`main` (PR #891, founder asked: "kita buat 4b dulu then kita release night market ke main"). Merge `b1c234d1`; CI green on `main` with `deploy`; box release `84238069`, migration batch 84 (four migrations, all additive). Carries #884–#890 and docs #880–#883.

**Checked on prod after deploy (read-only).** `/api/health` 200; Horizon running; the three Night Market migrations in batch 84; `schedule:list` has `app:night-market-open-notify` (Friday 12:00 UTC, first due 2026-12-04) and `app:night-market-weekly-alert` (Monday 00:00 UTC); branding capabilities `night_market: false` on PekanGame; `pekangame.com/night-market` renders the not-found page; `GET /api/night-market/cards` 403; the recent-purchases ticker renders on the homepage. Prerequisites read before release: `services.storefront.primary_hosts` includes `pekangame.com` (the primary's canonical host), `ohahastore.com` is an active domain, both owned brands have a support number, Plunk and the CS session are configured, WhatsApp notifications are on, the API host for the signed unsubscribe link is `api.pekangame.space`.

**Gotcha.** A `horizon:status` over SSH without a remote `timeout` hung the check for 50 minutes; rerun with `timeout` on each artisan call. A watch loop that counted Vercel status rows as "pending" never ended; the checks themselves had all passed.

**Next.** The founder turns Night Market on (Settings → Night Market, step-up; then "Run Night Market on this storefront" on PekanGame and OhahaStore); Claude verifies the page, the centre button and the closed countdown on both brands before the first window, Friday 2026-12-04 20:00 MYT.

## 2026-11-28 — Night Market switched on; newcomer swap fix, step scroll, iOS field zoom

**Switched on.** The founder turned Night Market on (global switch, then PekanGame and OhahaStore) on Saturday 28 Nov, inside the open window (Friday 20:00 to Sunday 23:59), so the first live weekend is this one, not 4 Dec. The founder's click-through matched the test list: the centre button, OTP, cards, a real card purchase on PekanGame (card bought, Delivered), swap, the email and WhatsApp opt-in, the admin order block and the Membership report.

**Bug (prod, read-only evidence).** On OhahaStore, a new email with no history picked a game and got four cards (ids 5–8), then swapped: all four were marked `replaced` and none dealt. The next open asked for a game again; the re-pick dealt ids 13–16 at 12:13 MYT with the swap already spent. Cause: `NightMarketCards::reroll()` called the dealer without the picked game, so a newcomer's deal returned nothing, and the reroll replaced the cards anyway. A customer with history (PekanGame, ids 1–4 → 9–12) was unaffected. No money effect.

**Fix.** The reroll passes the game of the cards it replaces (ignored when there is history), and refuses (422 "No swap available for your cards right now.", cards and swap kept) when it cannot deal a full set. The founder's test email keeps "swap used" this week (test data, no patch).

**UX.** The page kept Safari's scroll offset when a step swapped its content (verify → pick → cards → swap), landing on the footer: `NightMarketClient` scrolls to the top on each step change. iOS zoomed in on every storefront field under 16px (most are `text-sm`): one unlayered rule in `globals.css` sets text fields to at least 16px on touch screens (not `maximum-scale=1`, which blocks pinch-zoom).

**Bottom nav (founder, same PR).** The two pills floated 12px above the bottom, which on iOS 26 Safari left a band of page between them and the floating toolbar (Barbar's bar sits flush). Padding cut to 4px; the two-pill design is unchanged. Seen in the iOS 26.4 Simulator against a local production build (Safari upgrades `http://localhost` assets under the CSP's `upgrade-insecure-requests`, so that line was removed for the local build only, not committed): the pills sit on the toolbar and Safari tints the strip under them in the nav colour. Pixel 7 (Chromium emulation): pills 4px above the screen edge.

**Verified.** Two new `NightMarketCardsTest` cases, red first (0 cards after a newcomer swap; a 200 where nothing could be dealt), then green; full backend suite 4,349 passed; Pint. Storefront `tsc`, `eslint`, `npm test`, `build`. In a browser at iPhone 13 size against a throwaway backend (scratch sqlite, E2ESeeder, deleted afterwards): email field 16px under `pointer: coarse`; a newcomer picks a game, swaps, gets a new set (the seed has two packages, so two cards) that survives a reload with no game picker, and the page sits at the top after each step.

## 2026-11-28 — Release #893: Night Market newcomer swap fix and storefront polish (#892)

The founder asked (the Night Market window is open until Sunday 23:59 and the newcomer-swap bug was live). `staging` → `main`, merge `ca2b97d0`, CI green including `deploy`; box release `84254600`. No migration.

**Checked on prod after deploy (read-only).** `/api/health` 200; Horizon running; `migrate:status` has nothing pending; the box's `NightMarketCards::reroll()` passes the picked game; `/night-market` 200 on pekangame.com and ohahastore.com; the live HTML carries the bottom nav's `pb-[calc(0.25rem+env(safe-area-inset-bottom))]` and the live CSS the `pointer: coarse` 16px field rule. Remaining: the founder retests a newcomer swap on an iPhone.

## 2026-11-28 — ADR-150 storefront theme token system (design)

The founder likes every light preset but not the dark modes, and asked for a theme setup that is maintainable and free of patches, and whether daisyUI or tweakcn should be adopted. Audit: the component layer already swaps root tokens (75 files on roles, 3 `dark:` classes); the patches are in the token layer (sparse presets falling back to Digital Architect light, roles added per complaint, navy shadows, dark tied to its preset, hand-kept id list and preview fallbacks, no contrast check). Grilled (Q1–Q16) and stress-tested on the real values: a shadcn rename would merge almost nothing under "no visual change", so the Material 3 names stay. ADR-150 Accepted; partly supersedes ADR-090 and ADR-113. PRD §16 item 208.

## 2026-11-28 — Item 208 PR 1: storefront theme token system, structure (ADR-150 2026-11-28 build addendum)

**Why.** The founder likes every light preset but not the dark modes, and wants the theme setup free of patches (ADR-150). PR 1 rebuilds the structure with no visual change on the live themes; PR 2 brings the new dark themes.

**Built.** `storefront/src/lib/theme-presets.ts`: `THEME_ROLES` (41 Material 3 roles plus ours, each with what it colours; `tertiary-container` and `success-text` removed, never used; `shadow` added), six complete themes (`default`, `bumblebee`, `bumblebee-dark`, `redgiants`, `emerald`, `cobalt`) generated from the values each page really showed, `getTheme`, `themeCss`, `affiliateThemes`, `themeFromLegacy`. `globals.css` keeps no colour value: `theme-roles.generated.css` (from `default`) declares the roles, and the layout writes the brand's full theme on `:root`. `neo`/`neo-sm`/`neo-lg` and the placeholder stripes read `shadow`; the payment badges lost their `dark:` variants (they followed the visitor's phone, not the brand). Tests: `theme-presets.test.ts`, `theme-contrast.test.ts` (23 text pairs incl. the feature ones, 2 stroke pairs), `color-tokens.test.ts` (a colour class must name a role; no `dark:` colour), `dark-scrim.test.ts` on themes. `sync-shared-files.mjs` generates the `@theme` roles and `backend/config/storefront-themes.json`; `theme-preset-drift` checks both. Backend: `affiliate_branding.theme` (migration with backfill), `StorefrontThemes` (list, owned-only, the old-pair mapping both ways, the payload), `UpdateBrandingRequest` validates `theme` against the generated list and still takes the old pair, the portal controller writes `theme` and keeps the old columns in step, both branding payloads carry `theme` plus the old pair, `PartnerReadinessService` reads `theme`. Storefront reads `theme`, falling back to the old pair. Portal `ThemeTab`: one list with a Light/Dark label, a preview read straight from the theme, saves `theme`. `DESIGN.md` Themes and Dark Mode Rules rewritten.

**Verified.** A capture script in the session scratchpad recorded every element's computed colours (normalised through a canvas) and a screenshot on 9 pages × 6 themes, against a throwaway backend (scratch sqlite, E2ESeeder, Night Market and Joki on, cards dealt; deleted afterwards), with the clock frozen and motion reduced. Two baseline runs: 0 differences. Before vs after: Digital Architect, Cyber Bumblebee and `bumblebee-dark` 0 colour changes; the only changes are the six approved contrast fixes on Red Giants, Emerald and Cobalt. Each new test was seen red (a mistyped `text-on-tertary`, Cobalt's old white on orange at 2.61:1, a theme missing `scrim`) and green again. Portal in a browser: the list, the dark preview, Save sends `{"theme":"bumblebee-dark"}` and the row holds `bumblebee-dark` with `bumblebee` + `dark`. Full backend suite 4,353 passed; Pint. Storefront `npm test` (73), `tsc`, `eslint`, `build`; portal `npm test`, `tsc`, `eslint`, `build`. Local dev DB migrated.

**Gotchas.** zsh's `GID` is read-only, so a shell variable of that name fails with "failed to change group ID". The first theme captured after a server start can render a skeleton (element count differs); a 1.2 s settle and comparing a second run settled it.

**Next.** Release; then release B (drop `theme_preset`/`theme_mode` and the fallbacks); then PR 2 (dark themes, Black Gold for PajoStore).

## 2026-11-28 — Item 208 PR 2: the dark themes (ADR-150 PR 2 addendum)

**Why.** The founder didn't like the dark modes; PR 1 made themes complete and standalone, PR 2 replaces Cyber Bumblebee dark with dark themes of their own.

**Chosen.** Seven candidates, each passing every contrast pair, were shown to the founder on local comparison pages (home, order, Membership, Night Market with cards, Joki, Menu drawer, Track Order, desktop) with PajoStore's logo: Black Gold (built from the logo), Cosmic Night and Darkmatter (adapted from tweakcn, Apache-2.0), then Midnight Cobalt, Crimson Night, Neon Arcade and Vintage Paper. The founder took Black Gold for PajoStore plus Midnight Cobalt and Crimson Night; more when an Affiliate asks.

**Built.** The three themes in `theme-presets.ts` (light themes listed first, then dark); `bumblebee-dark` removed; `2026_11_30_110000_move_bumblebee_dark_to_black_gold` moves its brands (production: PajoStore, FixFast Demo). One release with PR 1 (founder): every dark theme reads as the old `bumblebee` + `dark` pair and an old dark pair maps to Black Gold, so a storefront that predates `theme` keeps PajoStore on Bumblebee dark until it updates. Payment badges on `success`/`warning-text`; the colour-class test now refuses Tailwind palette colours; contrast adds `warning-text` on a card.

**Verified.** Light themes' values identical to PR 1 (compared programmatically) and the only component change is the two badge lines. Black Gold server-rendered from the database (no injected CSS) matches the chosen candidate on all 9 pages element by element, apart from the badges. The palette ban seen red (`text-emerald-600`) and green. `StorefrontThemesTest` runs the backfill and the move in order on five old pairs. Full backend suite 4,353 passed; Pint. Storefront `npm test` (73), `tsc`, `eslint`, `build`; portal `tsc`, `npm test`. Local dev DB migrated.

**Next.** One release for PR 1 + PR 2 when the founder asks (two migrations); the founder tells PajoStore. Then release B.

## 2026-11-28 — Release #897: storefront theme token system and dark themes (item 208)

The founder asked (and had told PajoStore). `staging` → `main`, merge `eb1b22f4`, CI green including `deploy`; box release `84262470`, migration batch 85 (the `theme` column with backfill, then `bumblebee-dark` → Black Gold). Carries #894, #895, #896.

**Checked on prod after deploy (read-only).** `/api/health` 200; Horizon running; both migrations ran. `affiliate_branding`: PekanGame `default`, FixFast Demo `cobalt` (changed by hand earlier the same day, 12:37 MYT, from Bumblebee dark), OhahaStore `bumblebee`, PajoStore `black-gold` with the old pair `bumblebee` + `dark` kept in step. The branding payload carries `theme` plus the old pair for all four hosts. The live HTML of pajostore.com, fixfastapp.com, pekangame.com and ohahastore.com carries each brand's full theme (PajoStore primary `#d4a82a`, black shadow; FixFast navy `on-secondary`). pajostore.com at phone size shows Black Gold.

**Next.** Release B: drop `theme_preset`/`theme_mode`, the old-pair mappings (`themeFromLegacy`, `fromLegacy`/`toLegacy`, `LEGACY_DARK`) and the payload's old fields.

## 2026-11-28 — Item 208 release B: the old theme pair dropped (ADR-150 decision 10, contract)

**Why.** Release #897 moved every reader and writer to `affiliate_branding.theme` and kept `theme_preset` + `theme_mode` in step only for the deploy window. That window is over (the storefront and portal on `main` read `theme`; the 300 s caches have turned over), so the old pair goes.

**Built.** Migration `2026_11_30_120000_drop_theme_preset_and_mode_from_affiliate_branding` (its `down()` re-adds the pair from `theme`, a dark theme as `bumblebee` + `dark`). `StorefrontThemes` loses `fromLegacy`, `toLegacy`, `LEGACY_DARK`, `legacyAffiliatePresets` and `mode`; the payload carries `theme` only. `UpdateBrandingRequest` drops the old rules; the portal controller keeps the current theme when a save names none. Storefront: `themeFromLegacy` and `LEGACY_DARK_THEME_ID` removed; `branding.ts` reads `theme`, defaulting to Digital Architect.

**Verified.** Full backend suite 4,351 passed; Pint. Migration up, rollback and up again on a scratch sqlite: rollback restores `black-gold` as `bumblebee` + `dark`. Storefront `npm test` (72), `tsc`, `eslint`, `build`; portal `tsc`. No remaining reader of `theme_preset`/`theme_mode` outside history and the two tests that assert their absence. Local dev DB migrated.
## 2026-11-28 — CI: the concurrency suite from 24 minutes to a few (founder asked)

**Why it was slow.** CI's `backend-concurrency` (60 tests, 39 files) took 1,439 s on release #897: about 23 s per test, while each test's own work is under a second. Every test used `DatabaseMigrations`, which runs all 281 migrations on MySQL before the test (`migrate:fresh`) and all 281 `down()` after it (`migrate:rollback`). Local timing agreed: 3 tests in 57.5 s.

**Why it was never caught.** `DatabaseMigrations` was the right call for correctness (2026-07, archive: `RefreshDatabase`'s transaction hides rows from the spawned process) when the suite had 4 tests and few migrations, so it cost seconds. The cost is tests × migrations and both grew on purpose: every new lock gets a concurrency proof (backend/AGENTS.md), and migrations reached 281. It crept up rather than jumped; local sessions mostly skip the suite when no lock changes ("not run: no locking changed"), so only CI paid it, inside a parallel run that just looked slow. The one incident (2026-11-10, a lost runner at 50 min) was fixed at the symptom, `timeout-minutes: 40`, recording "normally 14–26 min" without asking why each test took 20 s. No per-test timing was ever read until now.

**Built.** `tests/Concerns/FreshMigratedDatabase` replaces `DatabaseMigrations` in all 39 files: `migrate:fresh --drop-views` before each test and no rollback after (the rollback's only job for the next test was removing the `llm_report_*` views, which `--drop-views` does). CI's job runs every migration, every `down()`, then every migration once (so the `down()` methods stay proven; the per-test rollback once caught a broken `down()`, archive), then `mysqldump`s the migrated database, data included, to `database/schema/mysql-schema.sql`, which `migrate:fresh` loads instead of running migrations (Laravel's `MigrateCommand::loadSchemaState`). Not `schema:dump`: it keeps structure only, and eight tables get rows from migrations (budget envelopes, cash accounts, CS assistant settings, FAQs, Joki settings and tiers, membership plans, suppliers). The snapshot is generated on every run and gitignored, so nothing drifts; without it (a local run) the trait still works, just slower. `ConcurrencySuiteSetupTest` (fast suite) fails if a concurrency test uses anything else. `timeout-minutes` 40 → 15. backend/AGENTS.md updated.

**Verified.** Local MySQL (docker): the same 3 tests 57.5 s → 33.2 s with the trait alone; the full suite with the snapshot in 2 min 18 s, 55 of 60 passing, the 5 being `BackupRestoreMysqlTest`, which can't run here (no local `mysqldump`, the known gap; a docker shim for `mysql`/`mysqldump` in the session scratchpad stood in for the client). Migrate → rollback all → migrate on MySQL: clean. No migration depends on `APP_ENV`. The guard test seen red with one file switched back. CI on this PR is the real measure.

## 2026-11-28 — Docs: stale "on staging" labels, and a check for them

The founder asked whether the docs needed a full update. A scan of the living docs (AGENTS, PRD, ADR index, DESIGN.md) for terms today's work made stale found only history (dated sentences followed by their revision) plus three wrong lines: PRD §15 still said "on staging" for item 187 PRs #884, #885 and #886, released via #891 (the #891 release record missed them), and §6.15 THM-3 still said four affiliate-selectable presets (seven themes since ADR-150). All three fixed. `scripts/check-docs.mjs` now fails on a PRD "on staging" label whose PR number is below the latest release in §14 (self-tested; run against the old PRD it names #884, #885, #886). No full docs rewrite: the last full audit was #872 two days earlier and every change since updated its docs.

## 2026-11-28 — Seller optimizer: the panel session no longer runs out every 48 hours (ADR-146 2026-11-28 addendum)

**Symptom (founder).** The Digiflazz panel cookie had to be pasted again about every two days, although decision 8 said three runs a day keep the sliding session alive. Prod runs: #10, #11 (2026-11-25) and #19 (2026-11-27) ended `session_expired` with HTTP 401, each about 48 hours after a paste, with runs every 4 to 13 hours between.

**Cause.** The panel renews `laravel_token`, the session and `XSRF-TOKEN` on every page (`Max-Age=172800`; one GET of the product page from prod, names and attributes only, 2026-11-28). `PanelClient` sent the pasted cookie unchanged and dropped the renewals, so its `laravel_token` expired 48 hours after login. Dry run had nothing to do with it: Live reads the same way.

**Fix.** `PanelClient` keeps renewed cookies for later calls and drops expired ones; `SellerOptimizer` stores the renewed cookie after a run (not after `session_expired`), compare-and-set under a row lock so a cookie pasted during a run wins. Three new tests (renewal used and stored, paste during a run kept, expired run stores nothing); backend suite 4,355 green.

**Also settled with the founder.** S4: Digiflazz allows automated panel use if it is not called too fast (pace unchanged). PUBG starts on Auto. Data from runs #3–#21: estimate RM−16 to RM271 a month, about RM30 outside PUBG; run #21 had 118 SKUs on an unavailable seller. The 9 large price mismatches are all `MCGG_MY_*_PG1` on AgenH2H com (round panel prices about 10% over the price list, every run, no sales), left for the Phase 2 grill. Omegatronik as a player-ID checker was tried and parked the same day (Free Fire Indonesia only; MLBB answers carry no region), so §16 item 186 keeps its trigger.

## 2026-11-28 — Release #903: theme release B, CI speed, seller-optimizer cookie fix

**What.** `staging`→`main` (founder asked): #899 (item 208 release B, ADR-150 contract), #900 (CI concurrency suite), #902 (seller optimizer keeps the panel's renewed cookie) and docs #898, #901. Merge `a0d94943`; CI green, deploy job success; box release `84276361`; migration batch 86 (`2026_11_30_120000_drop_theme_preset_and_mode_from_affiliate_branding`).

**Checked on prod.** `affiliate_branding` keeps only `theme`; `SellerOptimizer::keepRenewedCookie` is in the running code; `/api/health` 200; pekangame.space and pajostore.com 200. Item 208 closed. Still to see: the stored panel cookie changing after the next scheduled optimizer run (06:00 MYT, 2026-11-29).

## 2026-11-29 — Seller optimizer Phase 2 (Live) built (ADR-146 2026-11-29 addendum, item 200)

**Grill and stress test.** Q1–Q14 with the founder (Malay), S1–S7 against the code, money code trace; all in the addendum. Facts read first from prod (read-only): the panel price is what Digiflazz charges (2 of 2 orders near a mismatch); the AgenH2H `MCGG_MY_*_PG1` gap was a real rise (Rp36,4xx → Rp40,000 on 2026-11-28, price list followed); the save payload from the panel's public bundle (`selectSeller`); `max_price` empty on all 1,589 rows.

**Built.** Mode Live; `SellerSaver` (one code per call, held seller freed first, inverted pair through a third seller, fresh seller read before each save, read-back, 45-minute save budget); `PanelClient::save()` / `sellerRows()` on one paced GET/POST path; the default policy is Manual through `SellerChoice::DEFAULT_POLICY` / `policyFor()`; a Manual game is read and reported as Auto would decide; after a Live run that saved anything, the ordinary `SyncSupplierPricesJob` (no cost written by the optimizer, ADR-138 exemption withdrawn); `SellerOptimizerAlerts` (session, stopped, rises, refused, out of time; once per Malaysia day each); migration `2026_12_01_100000` (two nullable columns); Run now in the current mode. Admin page: Live option with a warning, Saved / All suggestions columns, an Outcome column in the drill-down, Manual wording.

**Verified.** Backend suite 4,365 green (10 new Live tests on a stateful fake panel that enforces the 422 rule; 4 Phase 1 tests changed with the decisions); admin `tsc`, lint, tests 29, build. Browser (throwaway sqlite backend, admin on :3000, light and dark): the page, the Live warning (6.45:1 light, 10.2:1 dark) and the outcome tags (≥5.7:1 light, ≥7.66:1 dark); the Manual text in Per-game Policy was stale and fixed. Not verifiable before Live: the real save, the read-back on the real panel, the price list following the new seller.

## 2026-11-29 — Release #906 and the first Live seller-optimizer run (ADR-146 Phase 2)

**Release.** `staging`→`main` (founder asked): #905 and docs #904. Merge `b9623c85`; CI green, deploy success; box release `84281513`; migration batch 87. `/api/health` answered 503 once right after the deploy (Horizon restarting) and 200 twenty seconds later with every check true.

**First Live run.** The founder set MLBB Malaysia, MLBB Indonesia and PUBG Mobile Global to Auto, switched Live on and pressed Run now (run #23, 18:18–18:35 UTC). 1,263 SKUs read; 330 switches, 51 of them on the three Auto games, **all 51 `accepted`** by the read-back (0 rejected, stale, not applied or deferred); the other 279 reported `dry_run` for the Manual games. Saved estimate RM204.98 a month (all suggestions RM209.31). The stored panel cookie changed during the run (the #902 renewal works on prod). The price sync the run queued (#4428, `triggered_by = seller-optimizer`, success in 3 s) left the price list at the chosen seller's price for **51 of 51** codes; 17 packages changed cost and 57 price change logs were written (the rest moved by less than a sen). So Q2's open point is settled: the price list follows a seller change at once.

## 2026-11-29 — Item 85 designed: WhatsApp membership reminder by message opt-in (ADR-068 2026-11-29 addendum; ADR-141, ADR-116 addenda)

**Facts read first from prod (read-only).** 12 active members, all paid (11 PekanGame, 1 OhahaStore), so decision 15's trigger fired; nobody has renewed; member #3 got the H-3 email on 27 Nov and ends 30 Nov; ten more end 10–28 Dec. Each member has one checkout phone; 4 of 12 are already opted in for receipts. Receipt STOP rate 15 of 118 contacts. 5 Night Market opt-ins (3 email, 2 WhatsApp). `pekangame.com` is a primary host and the OpenWA CS number is set.

**Grill.** Q1–Q19 with the founder (Malay). The phone field of decisions 17–18 conflicted with ADR-141's 2026-11-28 rule (never message a number that has not written to us), so the member opts in by message with a brand host and a member code. One opt-in per purpose, one STOP for all, receipts follow any opt-in one way. The founder asked whether one opt-in could switch on every purpose to promote Membership and Night Market; set aside (marketing consent, wrong-person reminders, brand ambiguity) and promotion moved to item 150 (status-page banner, then a receipt line after asking the lawyer).

**Stress test (three forks: inbound and consent; sending; membership and brand).** Findings accepted by the founder and folded into the addendum: MySQL NULL-unique trap (→ `subject_id`), STOP missing a person seen by phone once and `@lid` once (→ rows reference `whatsapp_contacts`), expand–contract keeping ids for signed unsubscribe links, `brandForHost` a drifted copy of the storefront resolver without the active-brand guard (→ one resolver), opt-in link could fall back to a number OpenWA does not read (→ one helper), `prepare()` re-checked only joki (→ send-time re-check for Night Market and membership), `kindDue()` could never return an H-1 kind (→ per channel), WhatsApp status kept only in `customer_notifications` (Q10 (b)), code rotation on opt-in, one invalid-opt-in reply per sender per day.

**Docs.** ADR-068, ADR-141 and ADR-116 addenda with index rows; PRD §16: item 85 to group A, item 150 to group B (widened).

## 2026-11-29 — Item 85 built: one subscription store and the WhatsApp membership reminder (PRs #909, #910)

**PR 1 (#909).** `message_subscriptions` replaces `night_market_alerts` (expand–contract: rows copied with ids kept, WhatsApp rows pointed at `whatsapp_contacts`; the old table stays for a later release). STOP is one update over every purpose; `tie()` moves subscriptions before deleting merged contacts (FK restrict). `StorefrontHost` is the one host→brand rule (middleware, reserved-domain check, opt-ins); it also treats the `STOREFRONT_URL` host as primary and rejects a deactivated brand, which the Night Market copy did not. Opt-in keywords are matched before the order-number regex; an invalid opt-in gets one reply per sender per Malaysia day. One STOP footer (not on vouchers). `prepare()` re-checks a message sent for an opt-in against `customer_notifications.message_subscription_id`. Storefront `optInHref()` uses the OpenWA number only.

**PR 2 (#910).** Member code (create path, migration backfill, rotated per opt-in), `MEMBER REMIND ON <host> <code>`, one WhatsApp reminder from the day before the end through `app:send-membership-reminders`, buttons on `/membership`, the receipt and the H-3 email, admin column/state/merged history, Settings switch (default off).

**Verified.** Backend suite 4,385 green (sqlite); the new migration and Night Market tests also on MySQL 8.4 with `SHOW INDEX`. Storefront tests 74, admin tests 29, `tsc` and eslint on both. Not browser-checked locally: the dev DB has no active member. Prod check after release: switch off first (nothing visible changes), then the founder switches on and opts in from a real member.

**Gotchas.** A `cat >` overwrote the existing `storefront/src/lib/whatsapp.test.ts`; caught by `git diff --stat` and restored before commit. Running the migration test and a `RefreshDatabase` class in one MySQL run breaks the second (DDL ends the transaction); run them apart. Built at review: decision 16's link is `message_subscription_id`, not `membership_id` (ADR-068 addendum updated).

## 2026-11-29 — Release #911 (item 85) and GA4 on PekanGame

**Release.** `staging`→`main` (founder asked): item 85 PRs #909 and #910, docs #908. Merge `475f607b`; CI green, deploy success; box release `84308539`; migration batch 88 (both item 85 migrations). Checked read-only on prod after deploy: `/api/health` every check true; `message_subscriptions` 5 rows, `night_market_alerts` 5 rows (copied, old table kept); all 14 memberships have a `whatsapp_opt_in_code`; `platform_settings.membership_whatsapp_reminders_enabled` false, so no reminder goes out until the founder switches it on. The `gh run watch` used to follow the run died on a network error; the run itself (`46253693146`) finished success with `deploy` success.

**GA4 on PekanGame (production config write, founder asked).** Before this, every brand's GA, Facebook and TikTok IDs were empty (checked read-only on prod), so no tracking had ever run. A new Google Analytics account **LWF Group** with property **PekanGame** (Malaysia time, MYR) and web stream `https://pekangame.com` was created under the founder's Google login (the founder accepted Google's terms). Measurement ID `G-90CM7L6VQB` was saved in Admin → Global SEO Settings: before, `affiliate_seo_settings` row for affiliate 1 had `ga_measurement_id` null; after, `G-90CM7L6VQB` (FB and TikTok still null). Verified: the ID is in pekangame.com's HTML, `gtag/js` loads, `page_view` goes to `www.google-analytics.com` with no CSP error in the console, and GA Realtime showed the visit. Facebook Pixel, TikTok Pixel and Microsoft Clarity are not set up yet; the founder asked for a review of the whole pixel feature first (next entry when it is written up).
## 2026-11-29 — Storefront tracking redesign designed (ADR-151, PRD §16 item 209)

**Review first (read-only).** No brand had tracking IDs before today. Meta and TikTok send one page view per load (the storefront navigates client-side); the admin and the portal validate pixel IDs differently, and `@next/third-parties` puts the GA ID straight into an inline script; no funnel events and no tests; CSP has no `www.facebook.com` image/connect host and no Clarity; `seo_scripts` is dead since ADR-101.

**Grill.** Q1–Q25 with the founder (Malay): four vendors, a seven-step funnel in the real checkout order, server purchase for owned brands, browser only for Affiliates, Clarity on owned brands, no banner.

**Stress test (three forks: browser, server, vendor facts and privacy), verified before reporting.** Changes the founder accepted (S1–S9):
- **S1:** CHIP returns to `/order/status/{order}`, not `/track-order`, and that page is also opened from receipts, so the browser purchase is tied to a marker set at Confirm Pay.
- **S2:** GA4 browser-to-Measurement-Protocol de-duplication is undocumented, so owned brands send GA4 purchase from the server only.
- **S3:** no refund event, because a voucher compensation stays in Reports sales.
- **S4:** checkout is a cross-site fetch, so the browser sends its cookie IDs (including `ga_session_id`) as body fields.
- **S5:** Clarity Balanced, not Strict (Strict blanks all text).
- **S6:** never send voucher codes.
- **S7:** secrets under `/middleware`.
- **S8:** `player_check` to GA4 only.
- **S9:** the privacy text needs vendor and transfer-abroad wording (PDPA Act A1727, Guideline 3/2025); lawyer questions go with item 150.

The founder also asked about a Codashop-style region popup; it is recorded under item 117 (multi-region), not here.

## 2026-11-29 — Item 209 PR 1 built: one tracking module and the browser funnel (ADR-151)

**What.**
- **Storefront module.** `storefront/src/lib/tracking/` holds `vendors.ts` (the registry), `adapters.ts` (events → GA4/Meta/TikTok calls), `markers.ts` (checkout-browser purchase markers) and `track.ts` (vendor loaders, queue, once-per-visit guard). `<Tracking>` in the root layout loads the brand's vendors and owns Meta/TikTok page views on every route change.
- **Funnel wiring.** `OrderForm` sends `view_item`, `player_check`, `add_to_cart`, `begin_checkout` and `add_payment_info`, the last only after the order exists, with a 300 ms wait before the CHIP redirect when Meta/TikTok are on. `OrderStatusTracker` sends `purchase` only with this browser's Confirm Pay marker, valued from the server's `final_amount`. Joki and Membership leave markers. Membership sends on activation.
- **CSP.** `next.config.ts` builds the policy from `lib/csp.ts`, which reads the registry. Meta's `www.facebook.com` is allowed now (it was blocked).
- **Validation.** `@next/third-parties` is removed. The `PixelId` rule is shared by the admin and the portal, and the storefront re-checks IDs.
- **Clean-up and copy.** The `seo_scripts` table (0 rows on prod) and the `SeoScript` model are dropped. The portal's Branding tab names the events a pixel receives.

**Verified.**
- Backend: 4,386 tests green (sqlite), including the new admin pixel-rule test; pint passes. The drop migration runs up, down and up again on the dev DB.
- Storefront: 94 tests (20 new: adapters, markers, CSP registry, module boundary); `tsc`, eslint and `next build` pass. The built server's CSP header lists every vendor host.
- Portal: `tsc` and eslint pass.
- E2E `storefront-checkout.spec` passes locally. Its first run caught a wrong expectation, not a code bug: the E2E game has no validator, so no `player_check` is sent.

**Gotchas.**
- The React compiler lint (`react-hooks/immutability`) refuses a ref that a `useCallback` captured before its declaration. The checkout snapshot ref moved above `openReview`.
- `php artisan test --parallel` needs ParaTest, which is not installed; the suite runs serially.

## 2026-11-29 — Item 209 PR 2 built: server-side purchase for owned brands (ADR-151)

**What.**
- **Tables.** `tracking_credentials` (encrypted, per owned brand), `tracking_contexts` (cookie IDs, page path, IP, user agent; 30 days) and `tracking_deliveries` (unique per subject, vendor and event).
- **Senders.** `TrackingDispatcher` with three `TrackingVendor` clients: GA4 Measurement Protocol, Meta Conversions API, TikTok Events API.
- **Triggers.** `DispatchTrackingPurchase` on `OrderStatusUpdated`, and `completePaidAttempt()` for membership. `DeliverTrackingEvent` runs on its own `tracking` Horizon lane.
- **Checkout.** Checkout and membership subscribe take an optional `tracking` object; bad values are dropped, never a 422. The storefront reads the vendor cookies (`lib/tracking/context.ts`) and remembers `ttclid` from the landing URL.
- **Settings and storefront.** `/api/catalog/seo/settings` gains `ga4_server_purchase`, and the storefront then skips its own GA4 purchase.
- **Admin.** Middleware → Tracking (step-up on save).
- **Scheduled tasks.** `app:prune-tracking-contexts` and `app:alert-tracking-failures`, daily.

**Verified.**
- Backend: 4,406 tests green, 20 new.
  - Each vendor's payload: paid amount, order number, promo code, context, and no cost, contact or Player ID.
  - Brand, test, wallet and unpaid guards; the listener firing twice; a vendor failure retried then failed; a secret removed after queueing; membership completed twice.
  - Context capture; bad values dropped; tracking kept out of the idempotency hash.
  - Encrypted secrets that are never returned; the affiliate refusal; prune and alert.
- Storefront: 98 tests, 4 new for cookie parsing.
- Admin: the Middleware → Tracking screen was checked in a real browser against a throwaway backend (light and dark, dialog open). The PUT body keeps an untouched secret, sends a new one and clears a removed one; the save stops at the expected step-up 403 for a throwaway admin.

**Gotchas.**
- The admin kit's `Button` has no `loading` prop; it reached the DOM as a React warning. The screen uses `disabled` and a "Saving…" label.
- A Playwright screenshot taken right after a dialog's input appears catches the open animation, so the first shot looked closed. Wait about 800 ms.
- `lib/membership.ts` is also imported by Server Components, so once it imported `lib/tracking/track.ts` (which held the `useOncePerVisit` hook) `next build` failed: a React hook in a server module. `tsc` and the unit tests didn't catch it. The hook moved to `lib/tracking/useOncePerVisit.ts` (`"use client"`), so `track.ts` has no React import. The e2e specs (checkout, membership subscribe, joki) pass after the fix.

## 2026-11-29 — Item 209 PR 3 built: Microsoft Clarity on owned brands (ADR-151)

**What.**
- **Storage.** `affiliate_seo_settings.clarity_project_id`, edited per owned brand under Middleware → Tracking.
- **Who gets it.** `/api/catalog/seo/settings` returns the ID only for an owned brand.
- **Storefront.** The registry, CSP and loader cover Clarity (`*.clarity.ms`, `c.bing.com`). Clarity gets only the `player_check` tag.
- **Masking.** `data-clarity-mask` on the Player ID, server ID, nickname and masked contact text (Order Summary, Review Modal, order status).

**Verified.**
- Backend: 4,407 tests green, including Clarity served only for an owned brand, a malformed ID refused, and an ID no longer served once a brand stops being owned.
- Storefront: 99 tests; `next build` passes.
- E2E checkout passes: Clarity loads on an owned brand and the status page's Player ID carries the mask.
- Admin: the Tracking screen and dialog with the Clarity field checked in a real browser.
## 2026-11-29 — Symfony security patches (composer audit)

CI's `composer audit` job (not a required check) began failing on every PR from new Symfony advisories reported 2026-11-25. The advisories affect versions below 8.1.12 and are all host-related: `UrlGenerator` can build URLs to another host (routing CVE-2026-133746 and CVE-2026-133754), plus http-kernel CVE-2026-133743 and mailer CVE-2026-133751 and CVE-2026-133755. Production ran the affected versions.

Updated within 8.1.x only: routing 8.1.12, http-kernel 8.1.13, http-foundation 8.1.13, mailer 8.1.12, mime 8.1.12, var-dumper 8.1.12. `--with-all-dependencies` would have pulled four packages up to 8.2.0, so each was pinned with `--with ~8.1.x`. `composer audit` is clean; the backend suite has 4,385 tests green.

## 2026-11-29 — Release #918 (item 209 tracking redesign, Symfony patches)

**Release.** `staging`→`main` (founder asked): #914, #916, #917 (item 209, ADR-151), #915 (Symfony patches), docs #912, #913. Merge `c6e41ecb`; CI green, deploy success; box release `84315973`; migration batch 89 (three migrations).

**Checked on prod after deploy.**
- `/api/health`: every check true. Horizon's `supervisor-tracking` is running.
- The storefront's live CSP lists `www.facebook.com`, `*.clarity.ms` and `c.bing.com`.
- `/api/catalog/seo/settings` for PekanGame: `ga_measurement_id` `G-90CM7L6VQB`, `clarity_project_id` null, `ga4_server_purchase` false.
- In Chrome on pekangame.com, the new loader defined `gtag`, the home page sent `page_view` and an order page sent `view_item` (item `mobile-legends-malaysia`, `topup`, MYR), with no CSP error. GA4 Realtime showed both (9 active users in 30 minutes, real traffic).
- Clarity and Meta did not load: no IDs yet.

**Privacy text updated (production content write, founder approved the wording, 2026-11-29 14:14 UTC).** ADR-151 decision 17. Admin → Settings → Footer Settings → Privacy Policy, through the editor:
- **Section 3 (Marketing & Measurement Services):** now names analytics, advertising and site-experience providers "such as Google, Meta, TikTok and Microsoft", what is never shared, and that the data may be processed outside Malaysia.
- **Section 8:** now "Cookies, Analytics & Advertising Tools". It covers the server-side purchase record and its contents, what it never contains, the 30-day limit, session recordings with typed and personal text hidden, and processing outside Malaysia.

The founder chose general terms with "such as" over a fixed vendor list, so adding a vendor needs no rewrite. Before: 6,165 characters. After: 7,378, byte-identical to the prepared text; no other section changed. Live on pekangame.com/privacy with `{store_name}` substituted. The wording still goes to the lawyer with item 150's questions.

**Tracking set up for PekanGame (production config, guided with the founder, 2026-11-29 15:20–16:30 UTC).** ADR-151 decisions 8–15. The founder created every account, accepted every term and pasted every secret; Claude entered only the public IDs.
- **Meta.**
  - Business Portfolio "LWF Group Sdn Bhd" (business email `business@pekangame.com`).
  - Dataset "PekanGame Web", Pixel ID `1189588713729839`. Meta's automatic "Conversions API with Meta" was left off: we run our own CAPI.
  - Pixel ID saved in Admin → SEO at 15:22. CAPI token saved by the founder under Middleware → Tracking at 15:46.
- **TikTok.**
  - Ad account "LWF GROUP SDN BHD" (MYR, Kuala Lumpur time).
  - Pixel "PekanGame Web", ID `DC650FRC77UE3V3A8S20`, saved in Admin → SEO at 16:18. Events API token saved by the founder at 16:21.
- **Clarity.** Project "PekanGame" (under the founder's Google login), Project ID `zlb8ljoe8t`, saved under Middleware → Tracking. Masking mode confirmed Balanced.
- **GA4.** Measurement Protocol API secret saved by the founder at 16:28. `/api/catalog/seo/settings` now answers `ga4_server_purchase: true`, so the browser no longer sends GA4 `purchase` for PekanGame.

**Verified on pekangame.com (headless Chromium with the automation flag hidden; Meta's pixel drops events when `navigator.webdriver` is true).**
- Meta: `PageView` and `ViewContent` (`content_ids ["mobile-legends-malaysia"]`) POSTed to `www.facebook.com/tr`.
- TikTok: `Pageview`, `LandingPageView` and `ViewContent` reached `analytics.tiktok.com`, plus the IPv6 enrich call to `analytics-ipv6.tiktokw.us`.
- Clarity: its tag loaded and `l.clarity.ms/collect` uploaded.
- No CSP error for any vendor.

The founder's own Chrome runs AdBlock, which blocks the Meta script for their own visits; the pixel itself works. Server-side deliveries are pending the first paid order after the secrets were saved (none yet at 16:30).

## 2026-11-30 — CS assistant: knowledge review, then one text check, takeover in Shadow, knowledge gaps (ADR-136 2026-11-30 addendum)

**Knowledge review on prod (production content write, founder approved each decision in Malay, 2026-11-30).** The 42 pending suggestions were settled through the same steps the admin page runs (`CsKnowledgeController` approve, merge, reject), as reviewer id 1, after a dry run in a rolled-back transaction: 5 approved as new entries (E41 the Weekly Pass limit of 10, counting down to 0/10, then burnt; E42 membership needs no account, only email and OTP; E43 no refund after a successful top-up to the ID given; E44 how long an order takes; E45 no saved ID, profile or app yet), 16 merged (E10's hours now 11:00–01:00, the founder's answer; E11 says PUBG is manual; E17 also "we don't buy accounts"), 21 rejected, and E35 (a duplicate of E9) archived. Before: 42 pending, 27 approved entries. After: 0 pending, 31 approved. S444 was rejected rather than merged because E1 already had the form's 20-question cap.

**Then a review of the whole setup, and a stress test with the founder.** Found against prod data (read-only): E19 tripped the reply guard (5 of 6 `partner` guard hits), 171 of 700 drafts had no brand and were answered as PekanGame (17 opened with a PajoStore, OhahaStore or PekanGame Contact Support prefill), the FAQ fed the model `{store_name}` and a 10-minute delay rule that contradicts knowledge, 201 of 266 graded drafts (75%) were asked within 12 hours of a staff message, the judge counted 19 correct `no_knowledge` handovers as wrong, and the conversation split lived in three places. The AI spend recorded for the assistant was about USD 4.40 for 3–29 November; the founder's higher Console figure is not from this feature.

**What shipped on `feature/cs-knowledge-hygiene`.**
- `CsTextCheck` (was `CsReplyGuard`) checks a reply, an entry on save (entry form and merge) and every entry when the prompt is built; a failing entry is left out and its problems are shown on the entries table. The API docs host is allowed.
- The model reads approved knowledge only (`CsKnowledgeBook`), not the FAQ.
- The brand: order, our last send, then the Contact Support prefill when it names exactly one active brand; else unknown, where the prompt names no store, gives no link, has no `game_info`, and reads only entries for every brand.
- `CsTakeover` (setting `takeover_hours`, default 12): no Shadow draft while staff have a chat; the Live gate leaves out drafts asked then.
- The judge grades a `no_knowledge` handover against the knowledge the assistant had: `should_have_answered` (wrong) or `knowledge_gap` (not counted, shown per category). Guard hits block only inside the 7-day window.
- `CsConversation` is the one split for the drafter, judge and suggester; the suggester reads only chats active in the last 7 days.
- Merge keeps the 20-question cap and skips a repeated question. `use_count` (never written) is dropped.

**Gotchas.** A model test case with no brand means the primary, so `RunCsEvalCaseJob` now passes the primary's id; only a real chat can have an unknown brand. On prod only E19 fails the new check, for the word "markup" (it is scoped to PekanGame, so its `pekangame.com` price-list link is allowed); it is left out of the prompt until it is edited in the panel.

**Verified.** Backend suite 4,421 tests green; admin `tsc`, lint and build clean; the nightly commands ran against the local dev DB without error. The admin screens were not checked in a browser in this session.

## 2026-12-01 — Affiliate Commission Statement (ADR-152, PRD §16 item 210)

**Ask (founder).** A Reseller downloads a Payment Receipt for each Add Balance; an Affiliate had nothing for its commission. The founder asked for a monthly statement (orders, commission rate, total) that PajoStore downloads in the portal and the admin keeps from the Withdrawals page. Prod, read-only: PajoStore's December payout ticket #1 opened at 00:10 MYT for RM 1,683.26 (Pending); its November was 507 orders, RM 30,419.40 sales, at two markups (122 at 5%, 385 at 6%).

**Decided.** Grilled Q1–Q15 with the founder, then three read-only forks stress-tested it (ledger and tally; surfaces and privacy; month-end pack). Findings that changed the design: the bank in the header comes from the ticket's snapshot (a later bank change would rewrite old statements and pack versions); owned brands are excluded (561 zero rows on prod); the ticket note never calls the remainder a fee reserve; the CSV carries the delivery status (a partial delivery prorates commission); a pack check ties each statement to the frozen earnings line.

**Built.**
- `AffiliateStatementService`: one `figures()` per affiliate and ended MYT month from its own ledger rows (`created_at`), tally asserted against `LedgerService::balance()`; PDF (`statements/affiliate-month`), CSV (BOM, masked email/phone/player, unmasked name), one `download()` for both routes. `CS-0005-202611` numbering.
- Routes: `GET /api/affiliate/statements`, `/statements/{month}/{pdf|csv}`; `GET /api/withdrawals/{withdrawal}/statement/{pdf|csv}` (the month the ticket pays). Throttled `document-pdf`, as is the reseller receipt now.
- Month-end pack: `11-affiliate-commission-statements/`, and a version 1 fails if a statement's closing differs from `position_lines.affiliate_earnings_sen`.
- Folded in (Q12–Q14): `creditOrderProfit()` stamps `recognised_at` and both rows with one `now` (a delivery at 23:59:59 MYT could file the two in different months; reproduced in a test first); `Csv::put()` neutralises `= + - @` tab/CR cells, and the Customer Analytics, Reports and Rebate exports moved onto it; `pdf/letterhead` and `pdf/seller` partials and `PlatformSettings::sellerBlock()` (the KOL statement now prints the address); `ContactMask::accountNo()` replaces a private helper; the receipt uses `MalaysiaTime`; the kit gains `DownloadMenu`; one portal `downloadFile()`; both apps revoke the object URL after a delay (Safari could cancel the download).
- e-Invoice for commission (self-billed) added to the accountant's questions, item 206.

**Verified.** Backend suite 4,443 green; admin and portal `tsc`, lint, portal `npm test`. A realistic PajoStore-shaped PDF rendered and checked by eye (a heading alignment fix followed). Browser check on a throwaway sqlite backend (deleted afterwards): the portal Withdrawal page lists November and October with Download, both files download (PDF and CSV), the mobile layout holds; the admin Withdrawals row's Statement menu downloads the PDF.

**Gotchas.** In a test, `Order::factory()->create([...] + $extra)` keeps the left-hand keys, so the override never applied. A portal request test kept the previous request's bearer token, so a guest check needs its own test.

## 2026-12-01 — Docs audit before the release

Three read-only forks audited `prd.md`, the ADR log, and every AGENTS.md plus `foundation-security.md` against code, git and prod (read-only); the top findings were re-checked by hand. Fixed:
- §14: SabiqMarket added (own brand, payments approved, founder); ten KOL campaigns with Syuki (RM200 from December, `SYUKI`; its fee row has no end month although the founder's terms are December and January, so the founder sets the end in the panel); December KOL fees RM2,000; dormancy outcome (KZMartMY deactivated 2026-11-28, FixFast and JA Gaming active); the rebate ladder in effect; the first payout ticket (#1, PajoStore, RM 1,683.26) recorded and its "waiting" bullet removed.
- §15 Night Market: four "on staging" labels to "released via #891", and the stale switch sentence dropped. §16: items 187 and 200 moved to D, 209 to C (all released; only checks or founder actions are open); item 105's PR label; a typo in item 206.
- `AGENTS.md`: the deploy gate also excludes `docs-check`. `backend/AGENTS.md`: the removed `wholesaleTierMarkupPct()` no longer named. `foundation-security.md`: Digiflazz's `PanelClient` named beside the two adapters; a CSV-injection line (ADR-152 decision 8).
- ADR-132 and ADR-138: build-name addenda (no `AffiliatePayoutService`, no `PriceSwingPolicy`). Index rows for ADR-116, 141 and 150 shortened, and ADR-150's build status taken out.
- Left as is: the §14 snapshot line (dated 2026-11-22, so history).
- Recorded here (it was waiting for a docs PR): the first server-side purchase deliveries (ADR-151). Order 1374 on 2026-11-29 16:58 UTC went to GA4, Meta and TikTok, each `sent` on attempt 1. By 2026-12-01, 11 orders had gone to each of the three vendors, all `sent`, none failed (`tracking_deliveries`, prod read-only).

## 2026-12-01 — Release #923 (item 210 Commission Statement, CS knowledge hygiene)

**Released** `staging`→`main` via PR #923 (the founder asked): merge `faff3db8`; every CI job green, then the deploy job; box release `84430614`; migration batch 90 (`2026_11_30_120000_cs_knowledge_hygiene`). Vercel production deploys for admin, portal, storefront and docs succeeded. Carries #921 (ADR-152), #920 (ADR-136 2026-11-30 addendum) and docs #919, #922.

**Checked on prod (read-only).** `/api/health` 200; the admin and portal log-in pages answer 200; `cs_knowledge_entries.use_count` is gone. PajoStore's statement list is `2026-11` only. Its November figures: `CS-0005-202611`, opening 0, 122 orders at 5% (RM 186.14) and 385 at 6% (RM 1,497.12), commission RM 1,683.26, no fees, payouts or adjustments, closing RM 1,683.26, note = payout ticket #1 for RM 1,683.26 with nothing left, bank from the ticket's snapshot.

**Founder actions after release.** Edit CS knowledge entry E19 (it stays out of the prompt until then, #920); approve and record PajoStore's payout ticket #1; set Syuki's fee row to end in January 2027 if the terms are December–January.

## 2026-12-01 — MLBB player check: Synostore is the third provider (ADR-005 2026-12-01 addendum)

**What happened (read-only prod).** From 02:39 to 04:02 UTC isan and UniPlay both timed out on every MLBB check: 14 `region_unknown` rows with no provider, no MLBB order in the window. isan timed out from the box and from outside (still down at 04:18 UTC); UniPlay's checker page loaded (200, 0.1 s) but a real lookup hung for 5 s. An unauthenticated POST to its ajax endpoint answered at once, so the lookup behind it hung, not a block of our server. isan answered twice at 04:03–04:04 and one MLBB order followed at 04:05.

**Stores tried for a third source** (isan's README sample ID and a made-up one only, no customer ID sent): OuraStore 403s every non-browser request (BJKREATIF WAF page), dropped. Gamevion `/api/b2c/check` (`game: mlbb_sgmy`) works from the box but calls a non-Malaysian ID `invalid`. SynoStore `POST /api/mlbb-region` works from the box while isan is down.

**Built** on `fix/mlbb-synostore-validator`: `SynostoreMlbbValidator` (invalid only on 200 + `ok: false` + not `unavailable` + "tidak dijumpai"; everything else unavailable), last in the MLBB chain for checkout, the reseller bot and the public checker. `MlbbPlayerValidator` stops at a confirmed invalid, so typos never reach Synostore. Timeouts isan 3 s, UniPlay 3 s (were 5 s), Synostore 6 s; the 8 s deadline is unchanged. Prod `.env` sets none of these keys, so the config defaults apply.

**Verified.** `SynostoreMlbbValidatorTest` (6) and two new chain tests, red first; backend suite 4,451 green. The real class against synostore.com from local tinker: the sample ID → valid, "Outrageous Dominance", `ID`; a made-up ID → invalid.

**After release, check:** the first `player_validations.provider = 'synostore'` row, and no `SynostoreMlbbValidator` warnings while isan and UniPlay answer.
## 2026-12-01 — PekanClip PR 1: clipper accounts (ADR-148 2026-12-01 addendum)

**Built** on `feature/pekanclip-accounts`: `AccountOwnerType::Clipper` and `LedgerOwnerType::Clipper`; `clippers` (profile, `phone_normalized` unique, status, `email_verified_at`, cross-border consent time) and `clipper_terms_acceptances`; `platform_settings.clipper_signups_open` (default off). `ClipperAccountService` is the one writer: register, set password, password link, suspend, reactivate. `/api/clipper/{register,login,set-password,forgot-password,me,logout}` in `routes/clipper.php`, included from `routes/api.php`. `EnsureAccountType` denies a suspended clipper; the partner login, `/api/affiliate/me` and the partner forgot-password refuse or ignore clipper rows; `AffiliateUser::ownerBusinessName()` has a Clipper arm (T12). `CLIPPERS_URL` in services and CORS. Set-password email in the clipper's language (`ClipperMailCopy`, ms/id/en, no i18n library).

**Changed from the addendum while building.** S2 said "email verified before a password account can sign in". Reading the code showed that a sign-up that takes a password still lets an attacker register a victim's email with the attacker's password and wait for the victim to click "verify". So sign-up takes no password: the emailed link (the `affiliate_users` broker, 24 hours, single use, as a partner invite) sets the password, and that is what verifies the email. A second sign-up for a pending email only resends the link and never changes the profile.

**Verified.** `ClipperAccountTest` (16), red first; `RouteAccessTest`'s public-route list gains the four clipper routes. Backend suite 4,459 green. Local dev DB migrated (`2026_12_01_140000_create_clippers_tables`).

**Gotcha.** The sign-up throttle (3 a minute per IP) returned 429 in a test that made four sign-ups in a row; the test travels a minute.

**Open:** the admin switch for `clipper_signups_open` and an admin clipper list (with suspend) come with the admin PRs; Google sign-in (S1) with PR 7.

## 2026-12-01 — PekanClip PR 2: the public site on `clippers.` (ADR-148 build plan PR 2)

**Built** on `feature/pekanclip-site` (on top of PR 1): the PekanClip pages under `reseller/src/app/clip/*` (front page, sign-up, sign-in, set password, forgot password, signed-in home, Terms, Privacy), served only on the `clippers.` host. `proxy.ts` rewrites `/x` there to `/clip/x` (the portal already owns `/login`, `/set-password` and `/forgot-password`), 404s `/clip` on every other host, sends `X-Robots-Tag: noindex` and gates `/home` on the `pekanclip_session` presence cookie. Own session, API client and route handlers (`/api/clip-login`, `/api/clip-logout`). S8: typed dictionaries ms/id/en with a key-parity test, the language from the `pekanclip_lang` cookie, the profile language after sign-in, and a `lang` parameter on set-password links. Terms and Privacy drafted from ADR-148 in three languages, with the YouTube clauses (§III.A.1–2: bound by the YouTube Terms; YouTube API Services named; Google Privacy Policy linked) and TikTok's answers (our count final; TikTok data deleted on disconnect); the footer shows all four links on every page. Backend: public `GET /api/clipper/status` (sign-ups open, Terms version).

**Verified.** Backend `ClipperAccountTest` (17) and `RouteAccessTest`; portal `tsc`, `eslint`, `npm test` (27, with `i18n.test.ts`), `next build`. In Chrome on `http://clippers.localhost:3002`, against `php artisan serve` with Cloudflare's always-pass Turnstile test keys and Plunk pointed at a local catcher (no real email sent): front page closed and open; sign-up form (Malay); the sign-up itself sent through the API, since this Chrome profile got a 503 for `challenges.cloudflare.com` and the Herd site; the caught Indonesian email; set password, sign in (the site switches to the profile language), home, Terms in Indonesian, sign out (back to `/login`, `/home` then redirects), forgot password (Indonesian email, link opens the page in Indonesian). Host routing by `curl`: `/terms` 200 on `clippers.`, `/clip` 404 on the portal host, `/dashboard` 404 on `clippers.`. Two layout faults found by eye and fixed: the profile panel had no padding (`Facts` is built to sit under a balance hero), and the header kept "Sign in" while signed in.

**Not verified:** the Turnstile widget rendering on the sign-up page (blocked in this Chrome profile); check it on the Vercel preview. The Terms and Privacy text needs the founder's review before merge.

**Then, on the founder's review of the local site (same day):** the front page rebuilt as a marketing page on the structure of the reference's (hero with labelled example previews, a facts strip, three steps with previews, four reasons, an earnings calculator using the crediting rule `floor(views × rate ÷ 1000)`, questions, a call to action), with no audience numbers, testimonials or leaderboard (YouTube's policies forbid ranking channels by views). The signed-in area got its full side menu now (founder): Dashboard, Campaigns, My clips, Earnings & payouts, Connected accounts, Profile, with "coming soon" pages that say what each will hold; a menu toggle below `lg`. Dictionaries split per language (`lib/clip/dict/{en,ms,id}.ts`). Checked in Chrome: the front page in English and Indonesian, the dashboard, a coming-soon page, the side menu (a wrapped badge fixed). Not checked by eye at phone width (the window would not resize).

**Open:** `clippers.pekangame.com` needs a Vercel domain on the portal project and `CLIPPERS_URL` on the backend before the site is public; the Turnstile widget's hostname list needs `clippers.pekangame.com`.

## 2026-12-01 — First late supplier failure: PG-SO3JQ5UW9W9V, refund recorded (production write); the delivered order has no exit (PRD §16 item 211)

**What happened (read-only prod).** Order 1468, PG-SO3JQ5UW9W9V (PUBG Mobile Global 1800 UC, affiliate 6), paid 06:07 UTC. Two attempts failed (sellers PG1, rc 02 and rc 55); the resend on seller PG2 (REF-01M8RBTN06EGV7JFS9MYKJB4TT, trx 6b0e867c9c0fe73b0922e3e7) answered Sukses at 09:05 UTC with `sn` "N/A", so the order went Delivered, `order_profit` platform RM12.89 and affiliate RM0 were credited, and the supplier ledger drew down -408,625 IDR. At 09:42 UTC Digiflazz sent Gagal (rc 02) for the same reference: `late_supplier_results` row 1 and the CRITICAL "Supplier reported failure after the order was delivered" alert, as the 2026-11-15 addendum designed. The first late result ever recorded.

**Refund confirmed.** The founder saw the refund in Digiflazz's Mutasi Saldo. With nothing in flight (10:10 UTC), the live balance read through the adapter was 64,175,201 IDR against a ledger of 63,766,576: a gap of exactly +408,625.

**Production write (founder's go-ahead in chat).** Through the admin (Accounting → Suppliers → DigiFlazz → Correct… → Adjust on the 2026-11-27 transfer, #12): MANUAL_ADJUSTMENT +408,625 IDR, ledger entry 1356, by admin 1 at 10:12:23 UTC, with the order, trx, reference and the confirmation in the reason. After: the ledger showed 64,175,201 IDR, equal to the live balance read just before; the next read (10:13 UTC) differed by -160,700 IDR, the one order then pending at Digiflazz (PG-RR4I3K7XPNJU), which the ledger records only when it finishes.

**The gap.** The customer confirmed the UC did not arrive, but the order stays Delivered: `delivered` is terminal, and Resend, Retry and Issue Voucher show only for failed, needs_review and partially_delivered. Founder: build a proper exit in a new session (grill and money code trace first), PRD §16 item 211.

## 2026-12-01 — Reopen a delivered order after a late supplier failure (PRD §16 item 211, single orders)

**Why.** PG-SO3JQ5UW9W9V (entry above) was delivered, then failed late, and the order had no exit. Grilled with the founder in two rounds (Q1–Q16), then stress-tested by three read-only forks (fulfillment and state; ledger and compensation; downstream readers). Decisions: [ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md) and [ADR-127](./adr/ADR-127-financial-truth-dated-facts.md) 2026-12-01 addenda.

**What the stress test changed.** Four findings reshaped the first plan.
- The resend's supplier charge would have been skipped as a duplicate: `recordOrderDrawdown()` and `drawdown_key` allowed one drawdown per order. Drawdowns are now keyed per supplier reference.
- A manual refund adjustment leaves the refunded drawdown in cost of sales. The reopen now writes the `REFUND` itself (the enum existed with no writer), and `FundedCostOfSales` nets it per unit.
- The reversal must negate the ledger sums, not the order's profit columns. `delivered_at` must be cleared (Seller Optimizer, Reseller API).
- Clearing `recognised_at` would have broken the Transaction Register and the Monthly Summary, which date the first credit by it, so it stays.

**What shipped (branch `fix/reopen-after-late-failure`).**
- `OrderStatusService::reopenAfterLateFailure()` (Delivered → Failed) and `LateFailureReopenService` (gate and one transaction).
- `LedgerService::reverseOrderProfit()`, and `creditOrderProfit()` writes a reasoned re-credit only when earlier rows net to zero, else it throws.
- A `reopen()` beside each instrument's `commit()` (voucher, promo, Night Market card).
- `SupplierFundingService::recordOrderRefund()`, and the migration adding `supplier_ledger_entries.supplier_reference`, with a backfill and the per-reference `drawdown_key`.
- The receipt dedupe key gains `:reopen:{n}`, and the late-failure alert wording points to Reopen.
- Route `POST /api/orders/{order}/reopen-after-late-failure` (super admin group) and the `reopenable_after_late_failure` flag.
- Admin: a Reopen button on the late-result banner (super admin), `ReopenLateFailureModal`, and a Delivery Logs label.

**Verified.**
- `LateFailureReopenTest` (8) drives the real Digiflazz webhook: Sukses, late Gagal, reopen, resend Sukses. Ledger nets 892 → 0 → 888 sen. The supplier rows are drawdown, refund and drawdown. December's cost of sales is 112 sen, the delivering charge only. The test also covers the voucher held again, an admin refused, no late failure, a late failure on an earlier reference, a second reopen, a closed month, and a double credit that still throws.
- The full backend suite is green (4,476; `RouteAccessTest` caught the first route placement under the admin group).
- The migration ran up, down and up on MySQL 8.4 (docker) and on the local dev DB.
- Admin `tsc`, `eslint` and unit tests pass.
- Prod read-only: 1,346 drawdowns, all of which resolve to a reference for the backfill; no `REFUND` row yet.

**Gotcha.** `RouteAccessTest` reads only the first `admin.role` middleware on a route. A route-level `admin.role:super_admin` stacked on the admin group's `super_admin,admin` is effectively super-admin only, but it reads as open to admins. Give such a route its own `super_admin` group.

**Left.** Combo legs (item 211 stays open for them). For order 1468, after release: offset manual entry 1356 with −408,625 IDR (founder's go-ahead), then Reopen and Resend.

## 2026-12-01 — Release #932, and PG-SO3JQ5UW9W9V reopened and resent (production write)

**Release #932** (merge `7084c163`; main CI and the Forge `deploy` job green) carries:
- #931: reopen a delivered order after a late supplier failure;
- #925: Synostore as the third MLBB provider;
- #927 and #928: PekanClip PR 1 and 2 (sign-ups closed);
- docs #924, #926, #929 and #930.

Both migrations ran on prod. `/api/health` answered 503 once during the deploy, then 200 three times in a row with every check true. Read-only checks after the deploy:
- every one of the 1,346 drawdowns has a `supplier_reference`; order 1468's drawdown (#1346) carries `REF-01M8RBTN06EGV7JFS9MYKJB4TT`;
- order 1468 was reopenable (late result #1, December open).

**Production writes (founder's go-ahead in chat).** Through the same service methods the admin buttons call, as admin 1, in one tinker run:
1. MANUAL_ADJUSTMENT −408,625 IDR on transfer #12 (entry 1368), offsetting the morning's manual entry 1356, because the reopen records the refund itself.
2. `LateFailureReopenService::reopen()` on order 1468.

Before and after, the Digiflazz ledger total was 62,103,970 IDR, unchanged. After the run:
- the order is `failed`, with `delivered_at` and `real_cost_price_sen` cleared;
- `order_profit` +1,289 and −1,289 (entry 2456), so it nets to 0; there is no affiliate row, because the affiliate's share was 0;
- the supplier rows for the order are ORDER_DRAWDOWN −408,625 and REFUND +408,625 (#1369), both on the old reference;
- the audit row is attempt 1589 (`late_failure_reopen`).

The founder resent it at 12:08 UTC on package 96 (`PUBGG_1800_PG1`), under the new reference `REF-01M8RR3HRDNWF0HDHJDFDW228M`. Digiflazz answered Pending (rc 03), then Sukses at 13:28 UTC (SN `MPTX-20261201-OY54RF5FZ3`, price 407,254 IDR). Checked read-only on prod right after:
- the order is `delivered`, with a real cost of 9,211 sen, so platform profit is 10,531 − 9,211 = 1,320 sen;
- `order_profit` rows: +1,289, −1,289 and +1,320 (entry 2473, reason "delivered again after a reopen"), so the earned profit is 1,320 sen platform and 0 affiliate;
- supplier rows: ORDER_DRAWDOWN −408,625 and REFUND +408,625 on the old reference, then ORDER_DRAWDOWN −407,254 (#1380) on the new one, the second charge the old per-order key would have dropped;
- the new receipt `delivered_receipt:order:1468:reopen:1` was sent to the checkout number, and its `@lid` copy was queued.

## 2026-12-01 — Reopen a combo leg after a late supplier failure; the month close waits for reopens (PRD §16 item 211 closed)

**Why.** Decision 7 of the single-order addendum left combo legs open. Grilled C1–C6 with the founder ([ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md) 2026-12-01 combo addendum). The trace showed the existing seams already carry a reopened leg: Retry from Failed, the per-reference drawdown key, and settlement's `creditOrderProfit()`. It also found that a reopened order resent after its month was closed would move that closed month, single orders included (C6).

**What shipped (branch `fix/reopen-combo-leg`).**
- `LateFailureReopenService::reopenLeg()`, which shares the undo step with `reopen()`.
- `OrderStatusService::reopenComboAfterLateLegFailure()`: Delivered or unsettled PartiallyDelivered → PartiallyDelivered or Failed.
- `recordOrderRefund()` takes the leg.
- `reopenable_leg_ids` and `leg_id` on the Order Detail payload, and the same endpoint with `leg_id`.
- `MonthCloseService::blockedReason()` refuses while `unresolvedRecognisedBefore()` lists an order.
- Admin: a "Reopen Leg n" button on the banner, and the modal wording per leg.

**Verified.** `LateFailureReopenTest` has 13 tests, and the combo ones drive the real Digiflazz leg webhooks:
- Two legs delivered, so profit is 1,020 sen. A late Gagal on leg 1, then a reopen, leaves the order Partially Delivered with the profit netted to 0 and a leg REFUND.
- Retry under a new reference, then Sukses: profit 1,018 sen, credited once, and a second drawdown on the new reference.
- Settle instead: a voucher of 700 sen, and the delivered leg's profit of 428 sen.
- Refusals: a leg with no late failure, and a combo reopened as a whole.
- The close blocker lists the reopened order until it is compensated.

Admin `tsc`, `eslint` and unit tests (29) pass.

## 2026-12-02 — PekanClip PR 3: campaign clip terms in the admin ([ADR-148](./adr/ADR-148-campaign-clippers.md) decisions 24, 25, 27; S22; B5; F7)

**Why.** Build plan step 3. The clip terms are the campaign's third part, next to its KOL fee and promo codes, and the KOL's written OK has to be on file before any campaign takes clips. The 2026-12-02 frontend addendum (F7) added the fields the clipper site shows: a clipper-facing title, the KOL's display name and a cover image.

**What shipped (branch `feature/clip-terms`).**
- Two tables:
  - `campaign_clip_terms`: one row per campaign. It holds the title, KOL name, cover image URL (a Gallery URL, as for games and hero slides), brief, must-include, source links, hashtag, platforms, `budget_sen`, `rate_per_1k_sen` and `is_open`.
  - `campaign_clip_kol_oks`: append-only. The newest file is the one in force, and replacing it keeps the old one (S22).
- `ClipTermsService` is the one writer.
  - It locks the campaign row, then the terms row. Credits in PR 5 will lock only the terms row (S10), so this order never inverts against them.
  - The rate is limited to RM1–RM5 on the server. The hashtag is one word: letters in any script, digits and `_`.
  - Opening is refused without a KOL OK file, on an ended campaign, or with no budget left. Closing always works.
  - "Taking clips" reads `Campaign::hasEnded()` live (B5), so un-ending a campaign reopens it without a write.
  - The KOL OK file goes through `AccountingFileStore` to the accounting disk (T17) and is downloaded through a streamed, super-admin-only route.
- `usedSen()` returns 0 until PR 5. No clip credit can exist before then. PR 5 replaces the body, and the budget floor (decision 25) then applies through the existing check.
- Admin: a PekanClip card on the campaign page (`ClipTermsCard`, PrimeReact kit). It has the KOL OK list and upload, the terms form with defaults from the API (RM200 and RM2, `#PekanGame`, both platforms), and a status tag (Taking clips / Budget full / Open but ended / Closed / Not set up). The card has its own controller and component, so `CampaignController` and the page stay as they were (S22, T18).

**Verified.**
- `ClipTermsAdminTest`: 12 tests. They cover the defaults, create then update with who changed it, the rate edges (99 and 501 refused, 100 and 500 accepted), field validation, the opening rules, the live end, closing, the replaced OK kept, file type and date, the other campaign's file returning 404, and the super-admin gate.
- The full backend suite passes: 4,493 tests.
- Admin `tsc`, `eslint` and unit tests pass.
- Browser check, on a throwaway sqlite backend with the admin dev server:
  - Opening without the OK shows "Upload the KOL's written OK before opening for clips."
  - After uploading a PNG, saving with "Open for clips" shows "Taking clips".
- **Gotcha:** the first build reloaded the whole form after an upload and wiped unsaved edits. It now refreshes only the file list.

## 2026-12-02 — Release #937; first combo leg reopened on prod (PG-NZI0D6W6ILQE)

**Why.** Combo PG-NZI0D6W6ILQE (order 1594, affiliate 5) had leg 2 (PUBG 1800 UC, `PUBGG_1800_PG1`) confirmed Sukses at 21:08 UTC on 1 Dec. Digiflazz then sent Gagal at 05:32 UTC on 2 Dec (late result #3). The combo-leg reopen (#933) was on staging only, so the order had no exit on prod. The founder asked for the release.

**Released.** #937 (merge `0acf7357`) carried:
- #933, the combo-leg reopen and the month-close guard;
- #936, PekanClip PR 3;
- #934 and #935, docs.

The CI `deploy` job passed. The box runs release 84597940. The migration `2026_12_02_100000_create_campaign_clip_terms_tables` ran in batch 92. `/api/health` returned 200.

**The reopen (founder, admin panel).** Reopen Leg 2 ran at 07:48:28 UTC. Two retries followed:
- `…F11` at 07:48: Pending, then failed. Digiflazz charged 411,257 IDR and refunded it. The balance chain shows it: 147,970,091 after the charge, then 147,965,137 after the next attempt's 416,211 charge, which is 147,970,091 + 411,257 − 416,211. We correctly recorded no drawdown for it.
- `…4P` at 07:53: delivered at 07:55:54. It went to a different seller than the one that failed late.

**Money checked on prod (read-only).**
- **Profit** (`ledger_entries`, reference order 1594):
  - +2,294 platform and +1,785 affiliate (04:18);
  - reversed −2,294 and −1,785 (07:48, "reopened");
  - re-credited +2,083 platform and +1,785 affiliate (07:55, "delivered again after a reopen").
  
  The net matches the order's `platform_profit` 2,083 and `affiliate_profit` 1,785. The platform earns 211 sen less: the new seller cost 7,586 IDR more. The affiliate's share does not depend on cost, so it is unchanged.
- **Supplier ledger for leg 2:**
  - ORDER_DRAWDOWN −408,625 (#1430) on the original reference;
  - REFUND +408,625 (#1491) at the reopen;
  - ORDER_DRAWDOWN −416,211 (#1492) on `…4P`.
  
  The net is one charge for one delivery. Leg 1's drawdown of −805,025 (#1465) is untouched.
- **Customer:** the new receipt `delivered_receipt:order:1594:reopen:1` was sent at 07:55:59, and its `@lid` copy at 07:56:12.

**Note.** This is the second late failure on `PUBGG_1800_PG1` in two days. Both came from the seller `@csrapidreloads` at 408,625 IDR; the first was PG-SO3JQ5UW9W9V. It should be considered at the seller-optimizer review.

## 2026-12-02 — PekanClip: TikTok's written consent applied to the Terms, Privacy Policy and sign-up (ADR-148 consent addendum)

**Why.** TikTok granted written consent for PekanClip on 2026-12-02. It covers clippers in Malaysia and Indonesia only, reading only `view_count` and the caption, for 30 days from submission. It also allows keeping each paid clip's counted views in its payout record. The live Terms and Privacy Policy (PR 2) said "30 days from when the clip starts earning", listed the caption as kept data, and left paid promotion and the payout record's view figure unstated. Sign-up also took any country (ADR-148 2026-12-02 consent addendum, C3, C4, C7–C9; docs PR #939).

**What changed.**
- **Terms (ms/id/en):**
  - §2: you must live in Malaysia or Indonesia.
  - §4: no paid ads or TikTok Promote on a clip.
  - §6: 30 days from submission.
- **Privacy Policy (ms/id/en):**
  - §2: keeps whether the caption had the hashtag, not the caption.
  - §4: names the basic profile and the two fields read, says the caption is not kept, and says a paid clip's payout record keeps its counted views while an unpaid clip keeps its earnings without the view figure.
- **Terms version:** `ClipperTerms::VERSION` is 2.
- **Sign-up:** `ClipperRegisterRequest` takes `country` MY or ID only (upper-cased first), and the portal's country list has those two.

**Checked.**
- Production had 0 clippers and 0 Terms acceptances (read-only tinker), so the version bump strands no one.
- `php artisan test --filter=Clipper`: 18 passed, including a new test (SG refused, `my` accepted as MY, acceptance at v2).
- Portal: `npm test` 27 passed, `tsc` and `lint` clean.
- The new Privacy text was seen rendered on `clippers.localhost:3002/privacy`.

## 2026-12-02 — PekanClip PR 4: clip submission and the admin review queue ([ADR-148](./adr/ADR-148-campaign-clippers.md) decision 30, F4, F5; 2026-12-02 PR 4 addendum P1–P10)

**What shipped.**
- **Connected platform accounts** (`clipper_platform_accounts`):
  - one writer, `ClipperPlatformAccountService::connect()`;
  - unique by an HMAC of the platform ID (S7);
  - three per platform; an account is never shared between clippers.
  - The real connect flows come later (TikTok Login Kit in PR 7; YouTube after its audit).
- **Submission** (`POST /api/clipper/clips`, `ClipSubmissionService`):
  - the three ticks, the link (TikTok share links resolved from their redirect), platform allowed, never submitted before, the clipper's own connected account, public, posted after the first opening, the hashtag as a whole tag;
  - each refusal has its own code (P8);
  - the rate is frozen on the clip, and tracking ends 30 days after submission.
  - A clipper's first N clips, then a random sample, open a review.
- **Platform seam:** `ClipPlatform::findVideo()`, resolved per platform from `config/clip.php`. `FakeClipPlatform` serves tests and local development and is refused in production. `php artisan clip:fake-video` tries it locally.
- **Review queue:**
  - `/admin/clips`, any admin, the Manual Queue's card list;
  - approve needs the disclosure label seen; reject needs a reason, ends the clip, and the video can never return;
  - an optional screenshot is kept on the accounting disk;
  - the clipper is emailed in ms/id/en after commit, best-effort.
- **Panel settings:** first clips reviewed (default 3) and the sample percent (default 10), on the Campaigns page, super admin.
- `GET /api/clipper/clips` lists a clipper's own clips with the F4 status.

**No money moves yet.** Credits, the budget and reversals come with PR 5.

**Gotchas.**
- `RouteAccessTest` pins every route a regular admin can reach; the three review routes were added on purpose.
- Running the Clip tests on MySQL first failed on the stale `llm_report_*` views (backend/AGENTS.md gotcha 8); dropping them fixed it.

**Checked.**
- Backend:
  - full suite: 4,529 passed, after pinning the review routes;
  - Clip tests: 30 feature, 17 unit, all passing on sqlite and on real MySQL.
- Admin: `tsc`, lint and `npm test` (29) clean.
- Browser, on a throwaway sqlite backend with two fake clips:
  - the queue listed both;
  - Reject with a reason removed the clip from the queue and stored the decision;
  - the clip became `rejected`;
  - the email failed gracefully with no Plunk key;
  - the settings card showed 3 and 10.
- Local dev DB migrated (plain `migrate`).

## 2026-12-02 — PekanClip PR 5: view tracking, credits, reversals and the budget lock ([ADR-148](./adr/ADR-148-campaign-clippers.md) decisions 32–37, S9–S12, C3–C5; 2026-12-02 PR 5 addendum K1–K8)

**What shipped.**
- **The check.** `clip:track` runs hourly (CRITICAL, `clip-tracking`) and checks each tracking clip every 12 hours, batched per connected account. There is no check after day 30; the clip turns Final. `clip:prune-snapshots` (daily) deletes checks older than 30 days.
- **Credits.**
  - `ClipCreditService` is the one writer.
  - A credit is a target from the highest view count, capped by the budget left. A lower count never takes money back.
  - "Budget used" is now the real net of clip credits and reversals.
- **Flags and holds.**
  - drop over 10%;
  - gone or hashtag missing once → review; twice in a row → Unavailable and everything reversed;
  - past RM10 → review once;
  - one check owing over RM20 → held until an admin approves, which credits the catch-up.
  - The two amounts are panel settings on the Campaigns page.
- **Reversals.**
  - Reject reverses everything the clip earned, through `LedgerService::clawback()`. A clipper's balance can go negative after a payout (decision 37).
  - Restore credits again at once and is refused when the budget is short.
  - "Send to review" handles a spot check.
- **Admin.**
  - a "PekanClip clips" card on the campaign page (views counted, earned, status, Restore, Send to review);
  - new review reasons in Clip Review;
  - two more settings.
- **Ledger.** A clipper's ledger account opens at sign-up. `ledger_entries` gets an index on (owner_type, reference_type, reference_id).

**Found by the concurrency proof.** `ClipCreditConcurrencyTest` first failed:
- 1,600 sen credited on a 1,000 sen budget;
- a reject that raced a check left 1,400 sen unreversed.

The cause was a plain read of the clip's campaign inside the transaction, before the locks. Under REPEATABLE READ it fixed the snapshot, so "budget used" and "net credited" missed the other process's committed credit. This is the 2026-11-16 gotcha. The fix reads the campaign before the transaction, so the lock is the first statement. Both proofs then passed three runs in a row.

**Not yet.** The accounting lines (Monthly Summary, month close) and the payout come in PR 6, which must ship before PR 7 connects a real platform. PR 5 is inert on prod: the platform drivers are empty, so nothing can be credited. It may be released before PR 6 (corrected by the hardening entry below).

**Checked.**
- Backend:
  - full suite (4,539) passed before the spot check was added, and 4,540 after it;
  - Clip tests and the two concurrency proofs passed on MySQL.
- Admin: `tsc` and lint clean.
- Browser, on a throwaway backend:
  - the campaign page showed "Used RM 6.00" from the ledger;
  - an unavailable clip showed RM 0.00 and was restored to RM 10.00.

## 2026-12-02 — PekanClip hardening after a review of PR 1–5 ([ADR-148](./adr/ADR-148-campaign-clippers.md) hardening addendum H1–H6)

**Why.** The founder asked to stop before PR 6 and review all the PekanClip work for maintainability, reliability and patching.

**Fixed.**
- **H1, money.** A spike is now this check's view growth, not the owed backlog. Before, a clip capped by a full budget was held as a "spike".
- **H2.** One last check in the final hour of day 30.
- **H3.** A suspended clipper's clips pause.
- **H4.** The review queue shows Held, Unavailable or Rejected, and the views counted.
- **H5.** Only a super admin approves a held clip (founder).
- **H6.** `RebateTable` is renamed `CardTable`.

New tests:
- a budget-capped clip is not held;
- the final-hour check counts;
- a suspended clipper pauses;
- an admin is refused on a held clip.

The H1 and H2 tests fail on the old logic.

**Production, read-only.**
- 0 clippers, 0 clip terms, sign-ups closed.
- `CLIP_*_DRIVER` empty.
- `clippers.pekangame.com` has no DNS record.
- `CLIPPERS_URL` is unset, so it defaults to `clippers.localhost`.
- The launch checklist went into PRD §16 item 203.

**Checked.**
- Backend: the Clip tests pass, and the full suite.
- Admin: `tsc`, lint and test clean.

## 2026-12-03 — PekanClip PR 6: clipper payouts and PekanClip in the books, and a PekanClip panel of its own ([ADR-148](./adr/ADR-148-campaign-clippers.md) decisions 36–41, S13–S21; 2026-12-03 PR 6 addendum W1–W12)

**Why.** PR 6 had to ship before PR 7 connects a real platform: credits could be written, but nothing paid them out and no report saw them. The founder asked for a code-trace and stress test first ("tidak tampal menampal").

**Pre-build trace.**
- Three read-only forks, one per layer: payout; accounting readers; admin and downstream. Claude re-checked the key findings in code.
- What held: S13's reserve in six worked cases; no lock cycle; S20's roll-forward exact over three months; T9.
- What was missing or wrong:
  - clippers had no bank fields at all;
  - `MonthClosePanel` summed its own expense total;
  - CashPosition's payable helpers were affiliate-only;
  - S14 needed the ticket's own cut-off, a lock before computing, and a committed (not thrown) reject;
  - `recordPayout()` had no admin, which `post()` needs.
- Production scale (read-only): one withdrawal ever (an affiliate, Completed); 0 clippers.

**Founder decisions (in Malay):**
- the payout envelope is a panel setting;
- a suspended clipper gets no ticket;
- the clipper gives a legal name with the bank details;
- PekanClip gets its own panel in the admin app, and the books stay one set with a PekanClip section.

Claude corrected one reading: PekanClip is a marketing cost, not a revenue stream.

**Built.**
- **Bank details (W3, W4).** Encrypted columns on `clippers`, one writer `ClipperBankDetailsService` (audited in `clipper_bank_changes`, change email to the clipper, alert to the admins), `PUT /api/clipper/bank`, `GET /api/clipper/payouts`.
- **The opener (decision 38, S13, W1, W2, W5).** `ClipperPayoutService`: `max(0, min(B_cutoff − R_cutoff, B_now − R_now))`, where R is the net credits of clips with an open review. The minimum and TT fee follow the bank's country. Skip reasons `already_opened`, `open_ticket`, `suspended`, `no_bank`, `below_min`. `clip:open-payouts` runs daily at 00:10 MYT, CRITICAL.
- **One payout seam (S14–S16, W7, W8).** `WithdrawalPayoutService` now owns approve, reject and record payout for every owner. It replaces the controller's methods and `AffiliateWithdrawalService::recordPayout()`; the controller, both Testing commands and the scenario seeder call it.
  - A clipper ticket is re-planned at approve: it shrinks (audited in `withdrawal_changes`) or is rejected below the minimum.
  - At completion it records the TT fee actually charged (audited) and posts one Advertising expense of the gross, linked by `budget_envelope_postings.withdrawal_id` (unique). `void()` refuses that posting.
- **Accounting (T8–T11, S17–S20, W9).**
  - The clip lines: accrued, paid, payable.
  - `envelopeExpensesByCategory()` and the evidence check skip payout postings.
  - Month close `net_sen` subtracts the clip accrual, and `preview()` returns `expenses_after_profit_sen` for the panel.
  - CashPosition's two helpers take an owner type.
  - The Register names the clipper. The evidence label is "Payout".
  - The month-end pack fails v1 if the PekanClip payable does not roll forward.
- **PekanClip panel (W10).** `/pekanclip` with Review (moved from `/admin/clips`), Clips, Clippers (Suspend/Reactivate), Payouts (worklist, approve, Record payout with the TT fee and the amount to send, first-payout and name-mismatch flags) and Settings (review, payout, sign-ups switch). The API is under `/api/pekanclip/*`.
  - The campaign page keeps only Clip terms, with a link into the panel.
  - The clip settings left the Campaigns page.
  - `/admin/withdrawals` lists affiliates only.
  - The withdrawals payload has `owner{type,id,name}` from one presenter.

**Verified.**
- Backend fast suite green. New tests:
  - `ClipperPayoutPlanTest` (11, S13 cases with real numbers through the tracking seam);
  - `ClipperPayoutCompletionTest` (6);
  - `ClipAccountingTest` (4: three-month roll-forward, no double count, net, the roll-forward catching a missing posting);
  - `PekanClipAdminTest` (5);
  - `ClipperBankDetailsTest` (3);
  - `FinancialScenarioTest` gains a PekanClip payout that moves no cash gap.
- Concurrency suite on MySQL: `ClipperPayoutConcurrencyTest` (reversal vs opener, reversal vs approve, two openers, two completions) and the existing withdrawal and clip credit proofs, all green.
- Admin `tsc`, lint, 29 tests and `next build` clean.
- A real browser on a throwaway sqlite backend with five seeded clippers: Payouts showed the worklist (no bank, below minimum), the flags and an Indonesian ticket's TT fee; Record payout read "RM150.00 earned − RM16.00 TT fee, send RM134.00". Clippers, Settings, Clips and the Monthly Summary's PekanClip lines rendered. Throwaway servers and DB removed.

**Gotchas.**
- `git mv` stages immediately, so a later `git add backend && git commit` carried three admin renames into a backend commit; re-split before pushing.
- `Clipper::create()` leaves `status` null in memory (the DB default is not read back); re-read the row before planning.
- A "Marketing Budget" envelope is seeded by a migration, so tests use `firstOrCreate`.

**Not done, by design.** The clipper's bank and payout pages are PR 8's; the accountant's answers (decision 15, S21) still gate the first payout.

## 2026-12-03 — Release #945: PekanClip PR 4–6 (submission, tracking, payouts, books, panel)

The founder asked for it, before starting the Fiuu gateway, so the gateway's checkout changes ship alone. `staging` → `main`, merge `46ef79f8` at 07:29 UTC, carrying #938–#944.

**Pre-release checks (production, read-only):** three additive migrations; none pending otherwise; `ledger_entries` 2,811 rows (the new index is instant), `withdrawals` 1, `budget_envelope_postings` 67, `clippers` 0; `/api/health` 200; box release `84597940`.

**CI and deploy:** the release PR green; the `main` run `47058328764` green in every job including `deploy`; the four Vercel deployments succeeded.

**Checked after release (read-only):**
- Box release `84710837` (commit `46ef79f`); the three migrations ran in batch 93; the new columns and tables exist; `/api/health` 200.
- The one affiliate withdrawal (#1, PajoStore, RM1,683.26, Completed) reads through the new presenter with `owner {affiliate, 5, PajoStore}`.
- PekanClip stays inert: sign-ups closed, both `CLIP_*` drivers null, payout envelope unset, the clipper worklist empty, November's clip lines 0.
- Scheduler lists `clip:track` (hourly), `clip:prune-snapshots` and `clip:open-payouts` (16:10 UTC = 00:10 MYT).

**Gotcha:** the first post-release check ran while Forge was still switching `current`, so a new class was "not found"; re-run after `readlink` showed the new release.

**For the founder:** before the first clipper payout, choose the envelope in PekanClip → Settings; the accountant's answers (decision 15, S21) still gate it.

## 2026-12-03 — Curlec approved as the second gateway; live checks; `method_key` is the real method ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-03 addendum)

**What happened.** The founder's approved gateway is **Curlec** (Razorpay Malaysia), not Fiuu.
- **Read-only checks.** Claude read Curlec's API docs and pricing and the dashboard. The dashboard's Payment methods page lists Cards only.
- **The founder ran the live checks** from the terminal, because the auto-mode classifier blocks Claude from sending a `.env` secret to an outside API.
  - `GET /v1/methods` (live key ID): cards, FPX, Touch 'n Go, Boost and GrabPay are on; DuitNow, ShopeePay and Atome are off.
  - The server-to-server call `POST /v1/payments/create/json` answered "URL not found".
  - A wallet-only Payment Link (RM1, unpaid, expired) still offered FPX and took four steps to reach Touch 'n Go's login.
- **Founder decisions:**
  - CHIP keeps FPX and DuitNow QR; Curlec takes the wallets and domestic cards.
  - The customer pays the fee.
  - Storefront and Membership get every method; reseller top-up stays FPX.
  - Each button goes straight to its method.
- **Waiting on Curlec support** to enable server-to-server payments; the founder sent the question.

**Built.** A data migration renames `method_key` to the real method (`fpx`, `fpx_b2b1`, `duitnow_qr`), with the seeder and the tests updated. `channel_code` stays globally unique after a code trace: every lookup and every stored payment uses it alone. The full backend suite passes (4,575). Production gets the migration at the next release (three rows).

**Gotchas.**
- The first terminal check printed part of the API secret in a shell error, because the `.env` line had a space after `=`. The founder is to regenerate the key.
- Curlec's FPX is its own method, not `netbanking`, so `netbanking: false` does not hide it.

## 2026-12-03 — PekanClip PR 7: TikTok Login Kit (Sandbox) and Google sign-in ([ADR-148](./adr/ADR-148-campaign-clippers.md) PR 7 addendum)

**Why.** The first real platform behind the clip seam (TikTok, Sandbox only until App Review, C1) and Google sign-in for clippers (decision 17). The founder asked for a stress test and code trace first, against the code from PR 1–6. It found two silent-wrong-money paths where PR 4–5 meet a real provider (M1, M2), plus the rules M3–M11.

**Setup with the founder (browser, 2026-12-03).**
- **TikTok.** A Sandbox "PekanClip Sandbox" on the PekanGame Clippers app (`7711415671317415957`), with Login Kit (Web), `user.info.basic` and `video.list` only, and the PekanGame icon. The redirect URI is `https://kedairuncit-backend.test/api/clipper/oauth/tiktok/callback`. Production stays Draft, with no product or scope.
- **Google.** The Cloud project "PekanGame Clippers" (`pekangame-clippers`), owned by the founder's Gmail. PekanGame needs no Google Workspace.
  - Consent screen "PekanClip", External, Testing mode; developer contact `business@pekangame.com`. The founder ticked the API services user data policy in the browser.
  - Web client "PekanClip web" with the redirect `http://localhost:8000/api/clipper/oauth/google/callback`.
  - The project is also the one the YouTube audit needs (B2). It used the account's last free project slot.

**Built.**
- **Backend.**
  - **TikTok provider.** `TikTokClipPlatform` sits behind `ClipPlatform` and reads `/v2/video/query/` with `fields=id,view_count,video_description`, 20 IDs per call. `TikTokApi` is a thin HTTP client (no Socialite, T16).
  - **Tokens.** `TikTokTokenStore` holds the tokens, encrypted on `clipper_platform_accounts`. A refresh runs under a per-account cache lock and re-reads the row after taking it. A refused refresh sets `reauth_required_at`: the account's clips pause, and a submission is refused with `reconnect_required`.
  - **Connect.** Connecting needs both scopes (`scope_missing`), and a refused connect revokes its grant.
  - **Disconnect.** `ClipperPlatformAccountService::disconnect()` ends the account's tracking clips (Final) and deletes the tokens, profile, snapshots and video IDs. Only a paid clip (M9) keeps its link and counted views. `clips.counted_views` is now nullable.
  - **Google sign-in.** `GoogleSignIn` uses PKCE and the ID token's verified email. `ClipperOAuthService` keeps single-use states and ties the one-time code to the browser's nonce. A partner email gets the generic refusal (S1). A new email gets a sign-up ticket, and `register` with the ticket creates a verified, signed-in clipper (M7).
  - **Routes.** `/api/clipper/oauth/{google/start,google/callback,google/exchange,tiktok/callback}` and `/api/clipper/accounts` (list, TikTok connect, disconnect).
- **Portal (`clippers.` host).**
  - "Continue with Google" on sign-in and sign-up.
  - `/auth/google` exchanges the code. The `/api/clip-google` route handler sets the presence cookie.
  - The sign-up form carries the Google ticket.
  - The Connected accounts page: connect, reconnect, and disconnect with the warning, and "What we can see".
  - ms/id/en copy, and one Privacy line on what Google sign-in shares.

**Verified.**
- Backend: 23 new tests (TikTok provider and connect, disconnect, Google sign-in). The full suite passes, 4,598 tests.
- The M1 test fails with the fix removed and passes with it.
- Portal: `tsc`, `lint`, `npm test` (27) and `npm run build` pass.
- Local dev DB migrated (backup first; the `llm_report_*` views are intact).
- **Live round trip, 2026-12-03, local, with the founder's credentials:**
  - **Google, a new email while sign-ups are closed:** Google's account chooser, then the consent screen (name, picture, email), then `/login?error=signups_closed`. The code exchange, PKCE and ID-token check all work against Google.
  - **Google, a pending clipper:** signed in to the Malay dashboard. `email_verified_at` was set and the password stayed null.
  - **TikTok connect:** TikTok's screen asked only for profile and public videos. The PekanGame account (a Sandbox target user, B4) was connected with both scopes.
  - **Reading videos:** `/v2/video/query/` read 5 of 5 PekanGame videos (views and the hashtag result). The posting times from the video IDs are plausible.
  - **Submission:** a PekanGame video was accepted (In review, first clips), and another account's video was refused (`not_your_video`).
  - **`clip:track`:** 5,158 views, 1,031 sen credited (RM2 per 1,000, floored), with a snapshot of the views and hashtag only.
  - **Disconnect from the page:** the warning showed. Tokens and profile were nulled and the HMAC kept. The clip went Final with no video ID, link or views (unpaid), its snapshots were deleted, and the 1,031 sen stayed. The revoke at TikTok raised no error.
- **Two bugs the live run found, both fixed in #948:**
  - **The browser hit the TikTok callback twice.** The second hit found its state spent and showed "link expired" over a connection that had worked. A callback is now answered once per state: a repeat within 2 minutes gets the first answer, and a lock serialises hits that arrive together. There is a test.
  - **The portal's CSP `img-src` blocked TikTok's CDN**, so the avatar always fell back to the initial. `*.tiktokcdn.com` and `*.tiktokcdn-us.com` are now allowed.

**Gotchas.**
- **Chrome's Secure DNS (set to Cloudflare 1.1.1.1) could not resolve `.test`** (`DNS_PROBE_FINISHED_NXDOMAIN`), while the Terminal reached Herd fine. Setting the founder's Chrome to "OS default" fixed it. Until then the portal ran against `http://localhost:8000`. A Cloudflare quick tunnel was tried first: the first one's name was cached as missing by the Mac's resolver, and the second was refused.
- **A Herd PHP worker kept the old `config/services.php`** after the edit, so it answered 503 for Google start; `herd restart php` fixed it.
- **Google refuses `.test` redirect hosts** ("must end with a public top-level domain"), so local Google uses `http://localhost:8000`. TikTok needs https, so it uses the Herd site. Both URIs are env settings.
- **The Herd site is `kedairuncit-backend.test`, not `backend.test`** (backend `AGENTS.md`, gotcha 6). The first TikTok redirect URI used the wrong host and was corrected.
- **TikTok's token, refresh and revoke doc pages answer HTTP 403** to fetchers. Their shapes follow the OAuth v2 pattern TikTok documents elsewhere and are confirmed in the Sandbox round trip.
- **`Http::fake()` appends stubs and the first match wins.** A test that changes TikTok's answer mid-test swaps in a fresh client factory.
- **`php artisan test` crashed with "Premature end of PHP process"** on a gallery test that passes alone. `vendor/bin/phpunit` runs the whole suite cleanly.

**Still to do.**
- Not yet run live: Google sign-up of a new email (it needs local Turnstile keys; the tests cover it).
- Then PR 8 (the rest of the clipper site).

## 2026-12-03 — PekanClip PR 8: the clipper site from FigCraft v2, and several hashtags per campaign ([ADR-148](./adr/ADR-148-campaign-clippers.md) PR 8 addendum)

**Why.** The last PekanClip build PR: the rest of the clipper site, built from the founder's FigCraft v2 handoff (outside the repo; it already applies F1–F11). The handoff's nine open questions were answered from the ADR.

**Founder decisions (2026-12-03).**
- The support email is `business@pekangame.com`.
- A campaign may require **several hashtags**, up to three, all checked (G5).
- My clips is built as designed, with tabs, search, platform and sort. These are part of v2, not extras; F7 removed them only from the marketplace.
- "Verified views · 30 days" counts the views of clips submitted in the last 30 days.

**Built.**
- **Backend.**
  - The clipper campaign API (G1), with the marketplace, the campaign page and up to four public open campaigns for the landing. It carries clip terms only (T19).
  - `/overview`, which computes F3's money ladder, earned this month, the next payout and "Your campaigns" (G2).
  - The `rules` object on `/status` (F8, G3).
  - `PUT /profile`, through one writer in `ClipperAccountService` (G4).
  - My clips filters with a count per tab (G6), "gone on day N" (G7), and a masked method on payout history.
  - `campaign_clip_terms.hashtags` (a JSON list of 1–3) replaces `hashtag`, at submit, in the 12-hour check, in the admin card and in review (G5).
- **Portal (`clippers.` host).**
  - The clip theme is generated from the storefront `default` theme (`clip-theme.generated.css`, `--color-pc-*`), and its three fonts are copied by `sync-shared-files.mjs` (F1).
  - A clip kit and shell (G10).
  - Landing, Overview, Campaigns, the campaign page with the inline submit form, My clips, Earnings, Connected accounts and Profile, on desktop and mobile.
  - The public form and legal pages moved off the portal kit.
  - `/home` → `/dashboard`, and `?next=` through `safeNext` with no open redirect (G8).
  - 217 new strings in ms/id/en. The landing copy was fixed to the ADR: MY/ID only (C8), no Join (F2), and rule numbers as placeholders (F8).

**Verified.**
- Backend: the full suite passes, 4,598 tests (the gallery test was run on its own; see the gotcha).
  - New: `ClipperSiteApiTest` (8), which includes F3's worked example through a ticket being opened and approved.
  - Hashtag-list tests at submit, in the check and in the admin.
- Portal: `tsc`, `eslint`, `npm test` (29, including `safeNext` and `fill`) and `npm run build` pass. The sync script leaves no drift.
- Admin: `tsc`, `eslint` and `npm test` pass.
- Visual check against the v2 PNGs in Chrome, on desktop at 1470 px and on mobile at 390 px (Playwright), with the local test clipper. It found and fixed these:
  - The fonts were not applied. `@theme` resolved the next/font variables on `:root`; it is now `@theme inline`.
  - Clip rows in the 352 px "Your clips here" column used the desktop grid. They are now a container query.
  - `/clips` lost its active menu item. The `^/clip` strip also cut "/clips".
  - `<select>` matched `:read-only` styling.
  - A failed rules fetch was cached for the page.
  - The campaign art was too tall on mobile.

**Gotchas.**
- **Chrome's window could not be resized while it was full screen**, so the mobile check ran in headless Playwright from `e2e/` (390×844), with the session injected.
- **`php artisan test` crashes on `GalleryImageControllerTest`** through memory in the full run. `vendor/bin/phpunit` without that class, plus that class on its own, both pass.

**Still to do.** #949 into staging. Then the launch checklist (PRD §16 item 203): DNS, `CLIPPERS_URL`, the Turnstile host, TikTok App Review with a Sandbox demo, the YouTube audit, and the accountant's answers.

## 2026-12-03 — PekanClip landing brought up to FigCraft v2 (PR 8 follow-up)

**Why.** The founder found the landing too plain. Compared side by side with the v2 PNG (frame 496), it was missing most of v2's design. This was Claude's miss: #949 did no side-by-side check of the landing.

**Built.**
- **Hero:** the mascot holding a phone in a violet clip frame, with crop marks, the rate badge and a timer, over a tilted cyan frame; the yellow eyebrow chip; the mono "free to sign up" line.
- **Rules strip:** an ink band with big cyan mono values (`RM1–RM5`, `RM0`, `TikTok + Shorts`, `1–7`), all from `/status`.
- **Open campaigns:** "Pick a creator. Start cutting." with See all. With no campaign open, it shows empty dashed frames.
- **How it works:** `01`–`03` with a small mock per step, each tagged "Example".
- **Calculator:** a third slider, clips per month, and the formula line.
- **Why:** icon tiles.
- **FAQ:** an open item turns violet.
- **CTA:** an ink panel with violet and cyan diagonal stripes and the mascot.
- **Header:** section links on the front page.
- **Assets:** the mascot images are WebP copies from the PekanGame brand kit (31 KB and 22 KB) in `reseller/public/images/clip/`.
- New ms/id/en strings. Rule figures use `rmShort` (`RM50`, not `RM50.00`).

**Verified.**
- Playwright captures at 1440 and 390 compared with the v2 PNGs. On mobile the hero first overflowed the screen; it was resized, and the page is now exactly 390 px wide.
- Portal `tsc`, `eslint` and `npm test` (29) pass.

**Floating pill top bar (founder, 2026-12-04, from a reference video).**
- The public header is now a sticky floating pill: rounded-full, ink border, hard shadow.
- It tightens once the page scrolls (6xl to 4xl wide, smaller logo).
- It is kept in the brand, with solid paper and no blur, because the design system has no blur or glass.
- On phones and tablets a menu button (☰) in the pill opens a panel with the section links, Sign in and the language switch. It closes on a tap or on Escape (founder: nothing in the bar may be out of reach on mobile).

**Next.** A redesign beyond v2 waits for the founder's reference screenshots. A change of colours reopens F1.

## 2026-12-04 — PekanClip visual refine after a design review ([ADR-148](./adr/ADR-148-campaign-clippers.md) 2026-12-04 addendum)

**Why.** The founder found the site plain and its colours competing. An outside review (ChatGPT, pasted by the founder) named the causes; the founder chose the fixes. The PekanGame palette is kept, the rate badge becomes ink, and the scope is the landing and Overview.

**Built.**
- **Kit.**
  - Hard shadows only on the primary CTA and `raised` cards; ordinary cards have a light border.
  - Outline buttons have no shadow. Buttons use sentence case.
  - The rate badge is ink. `MetricTile` gains a `featured` (violet) variant.
  - Clip rows sit in one divided container (`ClipList`), not a shadowed card per row.
- **Landing.**
  - Hero: "Get paid" in violet, a short lead, one dominant clip preview (a labelled placeholder) with a small mascot, and "See open campaigns" as the main action while sign-ups are closed, with a small chip.
  - Campaigns: one is featured, several form a grid, none is a compact empty state.
  - How it works is one connected sequence.
  - Why is folded in beside the calculator.
  - The FAQ is a divided list with a yellow-edged house-rules note; the closing CTA is compact.
  - The page is 25% shorter on desktop (4,413 to 3,313 px).
- **Overview.** Ready for payout is the featured metric; the ladder's inner box and the checklist are lighter.

**Verified.** Before and after Playwright captures at 1440 and 390 px (landing and Overview). Portal `tsc`, `eslint` and `npm test` (29) pass.

**Still needed from the founder.** Creator or gameplay art the KOL has cleared, for the hero and the campaign covers.

## 2026-12-04 — HitPay approved; Touch 'n Go straight to the wallet, grilled and stress-tested ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-04 addendum)

**What happened.** HitPay approved the live account beside Curlec. The founder asked whether HitPay can do what CHIP does: send the customer straight to the method with no gateway page, which Curlec cannot do yet. Design only; no code.

**Live tests (no customer involved; the founder ran the API calls from a script reading `backend/.env`, so the key never reached the chat).**
- The HitPay sandbox could not test Malaysian wallets (its docs list `touch_n_go`, `duitnow`, `fpx` and `card` as live-only). Two attempts failed first with "Invalid business api key." because the dashboard field shows the key masked; copying the field copies asterisks.
- Three live RM1.00 payment requests: Touch 'n Go `generate_direct_link` gave a `m.tngdigital.com.my` cashier link; Touch 'n Go and DuitNow `generate_qr` gave QR payloads. The link opened Touch 'n Go's Confirm Payment on the founder's phone and Touch 'n Go's own QR page on a desktop browser. No HitPay page either way.
- `GET` on a request has no `direct_link`. `DELETE` answers 200 and `GET` then answers 404. The deleted request's wallet link still showed Pay; the founder paid it (RM1, 57 minutes after creation): charge `a360ab6e-f07f-…` Succeeded, fee MYR 0.01, payment request ID blank, order ID = our `reference_number`. This is the one RM1 test charge on the account (ADR-022 2026-12-04 decision 22).

**Grill and stress test.** Q1–Q35 with the founder in Malay, then three reviewers in parallel (checkout and payment lifecycle; ledger, settlement and accounting; downstream readers). Their top findings were checked in code before they shaped the design: the checkout response is rebuilt from `getPayment()` (`CheckoutController::buildCheckoutResponse`); the bot's `.topupbaki` default is `offered()->first()`; `PaymentGatewayController::SECRET_KEYS` masks only `secret_key`; the portal top-up reads the storefront catalog; Membership creates a payment without a row lock. The ledger reviewer found that the books need no payout lag (a payment stays "paid, not settled" until its settlement row exists) and that a HitPay charge id cannot be the settlement match key.

**Outcome.** ADR-022 2026-12-04 addendum (Accepted, 29 decisions, five-PR build order); PRD §16 item 212 (build) and item 213 (customer cancel / change method, its own grill); item 189 updated.

**Still open.** Ask HitPay support whether `expires_after` reaches Touch 'n Go's own order timeout, whether a charge on an expired request keeps its `payment_request_id`, and which fee field is authoritative. The live HitPay API key and the salt sit in the founder's local `backend/.env` only (no code reads them yet).

## 2026-12-04 — Curlec's reply on server-to-server ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) second 2026-12-04 addendum)

Curlec support answered the founder's 2026-12-03 questions: S2S for wallets, cards and FPX is enabled on request; card S2S needs PCI DSS; fees exclude SST; settlement T+2; no per-transaction limits. The page they linked covers cards only; wallets and FPX are on the S2S Redirect API, whose response is an HTML page that forwards to the bank or wallet. The founder sends a reply asking to enable `fpx` and `wallet` only, for the wallet and bank codes, and the open reconciliation and SST questions. Touch 'n Go's gateway is then decided by a live RM1 test; PR 1a and 1b of item 212 go ahead either way. Cards through a hosted card form became PRD §16 item 214.

## 2026-12-05 — The supplier's balance read at one instant, beside our ledger ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-04 addendum, §16 item 215)

**Why.** At the November close the "API-polled" Digiflazz balance was IDR 160,700 off our ledger, and the ledger was right. `Supplier.balance` had several writers. Each webhook's `buyer_last_saldo` was written last-wins with no time of its own, and order 1430's two legs answered out of order. The Dashboard chip then compared that stale figure with the live ledger. No money figure was wrong: the close, COGS and the pool read the ledger, and the month-end snapshot made its own call.

**What shipped (PR #954).**
- `SupplierBalanceReader` is the one writer of the polled balance. Each call stores a `supplier_balance_readings` row: the supplier's figure, our ledger's COUNT and SUM before and after the call, and the orders and legs in flight. Its outcome is `compared`, `in_flight`, `moved` or `failed`. Rows are pruned after 13 months.
- The webhook stops writing `Supplier.balance`. `buyer_last_saldo` stays on the order as evidence.
- `app:refresh-supplier-balances` runs every five minutes. It reads each supplier whose `balance_reading_minutes` has passed (default 60, minimum 5).
- A recorded, adjusted or voided transfer queues a reading after commit (`ReadSupplierBalanceJob`).
- Drift is decided only at a compared reading. The previous compared reading must show the same difference. The email goes once per Malaysia day (`drift_alerted_at`).
- Balance calls never move the order circuit breaker, whether they fail or succeed.
- The month-end snapshot copies a reading taken from 00:00 to 00:05 on the 1st, or takes its own. The pack lists in-flight orders and any month-dated top-up recorded after the snapshot.
- Dashboard: the chip reads the last stored reading, and there is a new "No recent check" item. Accounting → Suppliers shows the last reading, with a Readings page (`/api/accounting/...balance-readings`, super_admin). The Supplier Funding modal shows the dated reading instead of the bare polled figure.

**Gotchas.**
- `value('taken_at')` returns a raw string, not a Carbon.
- A supplier with an unknown driver had counted as configured, because `missingKeys()` is empty for a driver with no schema. `Supplier::balanceReadable()` now also requires a known driver.
- Locally, `php artisan test` still dies on the gallery 6000×6000 image test (memory). The rest of the suite (`vendor/bin/phpunit --exclude-filter test_store_rejects_a_file_over_the_dimension_limit`) gives 4,620 tests, all passing.

**Verified.** Backend suite as above. Admin `tsc`, `eslint`, `npm test` (29) and `next build` pass. Dev DB migrated with plain `migrate`. Not yet checked against prod. After the release, read the first hourly readings and the Accounting page on prod, then close item 215 and TECH-05 in the accounting log.

## 2026-12-04 — Release #955: supplier balance readings (item 215), Curlec prerequisites, PekanClip PR 7–8 and landing

The founder asked for it after item 215 merged. `staging` → `main`, merge `ce0ac9af`, carrying #947–#954.

**CI and deploy:** the release PR green; the `main` run `47409088814` green in every job including `deploy`. Forge switched `current` to release `84891291` at 19:40:54 UTC; the four migrations ran in batch 94.

**Checked after release (read-only):**
- `/api/health` answered 503 (`scheduler: false`) from 19:40 to 19:45 UTC. `supplier-balance-refresh` is now judged against its new five-minute cron, and its last run was the old daily one (00:00 UTC). It ran at 19:45 and health went back to ok. Expect this once whenever a CRITICAL task's cron is shortened.
- The first reading (19:45:08 UTC, scheduled): Digiflazz 87,075,740 IDR = our ledger 87,075,740 (1,735 entries), nothing in flight, `compared`, difference 0. `balance_checked_at` set, `last_test_result` success.
- `payment_methods`: `fpx` (active), `fpx_b2b1` (inactive since 2026-10-29, unchanged), `duitnow_qr` (active); `/api/catalog/payment-methods` lists DuitNow QR and FPX.
- Admin Accounting → Suppliers shows DigiFlazz's last reading, and its Readings page lists the 19:45 row (Chrome, founder's session).

**After release:** item 215 closed. The Readings page moved to `useListQuery` (the ADR-104 list hook) in the docs PR for this release, so a slow filter response can't land on a newer one.

## 2026-12-05 — Item 212 PR 1a: gateway-neutral payment seams (ADR-022 2026-12-04 addendum, decisions 8, 13, 14, 16, 18)

**What shipped (branch `feature/payment-seams`, five commits).** No CHIP behaviour change.
- **`PaymentEventRouter`.** One place routes a verified webhook event to an order, a membership attempt or a top-up attempt by `(gateway, our reference)`. `ChipWebhookController` now only verifies, parses and calls it. The gateway check means one gateway never pays another's record. Orders keep the strict match: `payment_ref` must exist and equal the event's id when the event carries one. A blank id (HitPay test 5) matches on our reference.
- **One payable window.** `services.payment.payable_minutes` (30) replaces CHIP's hardcoded `due`, the top-up `EXPIRY_MINUTES` and the order and membership sweeps' `pending_after_minutes`. Production read 30/30 for those, the defaults, so nothing moves.
- **Surfaces per method.** `payment_methods.offered_storefront/_membership/_reseller_topup`, default on. Every lookup names its surface. The bot's `.topupbaki` default, the portal list (`?surface=reseller_topup`) and Membership (`?surface=membership`) each read their own. Middleware → Payment Methods has an "Offered on" column. Settings → Purchase Balance marks a bot method that is not offered for top-ups.
- **Membership lock.** `requestPayment()` locks the attempt row and re-checks `checkout_url` before asking the gateway, as orders do (M-7). A new two-process test (`MembershipCheckoutResumeConcurrencyTest`) calls the gateway twice without the lock and once with it.
- **Credentials per adapter.** `PaymentGatewayCredentials` (`gatewayKey`, `fields`, `probe`), tagged; `ChipCredentialResolver` is CHIP's. The Middleware controller stores only declared fields, masks secrets and answers 404 for an undeclared key. The admin Payment Gateways screen reads the fields from the API.

**HitPay replies.** Recorded in ADR-022's 2026-12-05 addendum: fee = `all_inclusive_fee`, no SST, expiry never stops a Touch 'n Go payment, refunds and a Reserve lower payouts. The founder sent follow-up questions the same day.

**Gotchas.**
- The FinancialScenario seeder sent `orders.reference_number` (the supplier reference) as CHIP's `reference`. Real CHIP echoes `order_number`, which is what CheckoutService sends. The old `payment_ref`-only match hid it; the router's reference match exposed it. Fixed in the seeder.
- A first draft also checked the payment id on attempts. That would have dropped a real payment after decision 16's race (two creates, the stored id naming the other purchase), so attempts stay matched on reference alone.
- A first draft of the Membership lock re-checked `payment_ref` too. A CHIP attempt with an id but no URL could then no longer ask for its link again, so the re-check is `checkout_url` only, as `ensureCheckoutUrl()` already read.

**Verified.** Backend suite 4,633 passing (`vendor/bin/phpunit --exclude-filter test_store_rejects_a_file_over_the_dimension_limit`; the gallery test still runs out of memory in a full local run). Concurrency `Membership|Checkout` 9 passing on MySQL. Admin, storefront and portal `tsc` clean; admin `eslint` clean on the touched files. Dev DB migrated with plain `migrate`. Throwaway backend + admin dev server with Playwright: the "Offered on" switch sent `PATCH …/surfaces` with the three flags and the row updated; Payment Gateways built CHIP's card and edit form from the API's fields.

## 2026-12-05 — Item 212 PR 1b: per-gateway accounting (ADR-022 2026-12-04 addendum, decision 24 and the CHIP half of 25)

**What shipped (branch `feature/per-gateway-accounting`, three code commits).** With CHIP alone, every figure is the same as before. The rules and their reasons are in ADR-022's second 2026-12-05 addendum.
- **Settlements carry their gateway.** `payment_settlements.gateway`; `chip_settled_transactions.gateway` and `payment_ref` (backfilled `chip` and `transaction_id`), unique `(gateway, transaction_id)`. The table keeps its name. Matching, "paid, not settled" and the unsettled list filter orders, memberships and top-ups by gateway. Re-check asks the record's own gateway.
- **Cash position:** one `{gateway}_unsettled_net_sen` asset per declared gateway, CHIP's key unchanged, plus `unsettled_counts`. The month-close payload carries `asset_labels`; the Cash Equation table renders whatever assets the payload has.
- **Gain/loss** gets `payment_processing_gain_loss_<gateway>_sen` beside the unchanged total. **Register and orders workbook** label an order's funding source by `Order::fundingSource()` (wallet, voucher, or its gateway). Every register row has `gateway_transaction_id`. **Month-end pack:** one `06-<gateway>/` folder each.
- **Guard:** `NoChipLiteralOutsideItsAdapterTest` fails on a quoted `'chip'` outside CHIP's adapter, smoke and testing commands.
- **Late-settlement alert (CHIP):** `payment_gateways.settlement_alert_days` (empty = 3) on the Payment Gateways screen, a Dashboard "Not settled" item, and a daily 09:00 KL email (`app:check-late-settlements`).

**Prod facts that shaped it (read-only, 2026-12-05).**
- Settlement uploads were 1 to 15 days apart (11 files, 2026-09-19 to 2026-12-02). 156 payments were more than 3 days old and unsettled. Counting from the last day the files cover, 0 are overdue. So the alert counts from that day, not from today.
- Every real paid non-wallet order is `chip`: 1,352 charged and 25 covered by a voucher. Those 25 now read `voucher` in the register. The one order with a null gateway is a test order.
- The "before" proof for the post-release check: November's `chip_unsettled_net_sen` 406,175 (49 rows) and `supplier_prepaid_sen` 1,890,914; settlement rows 1,133 (fee 71,590, amount 6,239,655); settlements 11.

**Gotchas.**
- Saving the alert days for a gateway with no row hit `api_config NOT NULL`. The row is now created with an empty config. CHIP's resolver falls back to `.env` field by field, so an empty row changes no credential.
- A first draft summed gain/loss only over declared gateways, which would have dropped a row whose gateway was later removed. The breakdown now also lists any gateway the rows carry.
- The month-close Cash Equation table could not be reached in a throwaway database, because November was blocked behind an unclosed October. Its payload (`asset_labels`) is covered by `MonthCloseControllerTest` instead.

**HitPay's third reply** is recorded in the same addendum: the Reserve is readable by `GET /v1/balances`; charges carry `refunded_amount`/`refunded_at`; refund rights follow the staff role; `charge.created` has no `reference_number`.

**Verified.**
- Backend suite: 4,643 passing (`vendor/bin/phpunit --exclude-filter test_store_rejects_a_file_over_the_dimension_limit`).
- Both migrations on MySQL (concurrency run): the unique and the index exist, and `settlement_alert_days` is `smallint unsigned NULL`.
- Dev DB migrated with plain `migrate`. Admin `tsc` and `eslint` clean.
- Browser check (throwaway backend, admin dev server, Playwright): the Dashboard showed "Not settled — 1 payment past the gateway's settlement days". On Payment Gateways, the days field sent `PATCH …/settlement-alert {"settlement_alert_days":5}` and kept 5 after a reload.
- **After release:** re-run the read-only proof. November's lines must match the figures above, and the settlement-row COUNT and SUM must be unchanged.

## 2026-12-05 — Item 212 PR 2: `HitPayGateway` for Touch 'n Go (ADR-022 2026-12-04 addendum, decisions 3, 6, 9–12, 15, 17–20)

**Why now.** The founder chose to go live on HitPay without waiting one to two weeks for Curlec's server-to-server answer (ADR-022's third 2026-12-05 addendum). PR 1b (#958) was merged first.

**What shipped (branch `feature/hitpay-gateway`).**
- `HitPayGateway`. Each payment is one direct-link request for Touch 'n Go (`tng_a` → `touch_n_go`). The decoded link is kept in `hitpay_direct_links`, because HitPay's GET has none. Status is mapped per decision 11. Cancel never deletes. Amounts are read to sen without floats, MYR only.
- `POST /api/webhooks/hitpay`. The HMAC is checked, then a completed payment request or a succeeded charge goes through `PaymentEventRouter`.
- `HitPayCredentials`: API key, webhook salt, API URL. The probe is `GET /v1/balances`.
- `PaymentRequest::customerReference` (`{brand} {reference}`) is what the wallet shows the customer.
- The Touch 'n Go row: 1.9%, storefront and Membership, **off**.
- Storefront: Touch 'n Go's own mark, and a neutral note in place of "Powered by CHIP" in the picker.

**Found on the way (read-only and probe).**
- `GET /v1/charges/a360ab6e…` (the 2026-12-04 test charge) carries our reference as `order_reference_number`; its `reference_number` is null and `payment_request_id` is filled.
- `GET /v1/balances`: available 0, pending 0.99, reserve 0.
- `GET /v1/payouts` is empty: HitPay pays out only from RM5 (founder, from HitPay).
- A live probe through the adapter (create, then delete) answered 201 with a direct link on `m.tngdigital.com.my`; the DELETE answered 200.

**Gotchas.**
- `HITPAY_API_URL` is the host without `/v1`; the first read-only GET 404ed until the paths carried `/v1`.
- A data migration that inserts a payment method changed every test that counts methods. It now inserts only where methods already exist (production).
- Declaring HitPay adds `hitpay_unsettled_net_sen` (0) and a HitPay gain/loss breakdown beside CHIP's. CHIP's frozen keys are unchanged.
- The `'chip'` guard matched the display name `'CHIP'`; it now matches the key exactly.
- `phpunit.xml`, `phpunit.concurrency.xml` and the e2e boot blank `HITPAY_API_KEY`/`HITPAY_SALT`, so no test reads the live key.

**Verified.** Backend suite: 4,662 passing. Storefront `tsc` and `eslint` clean. Dev DB migrated with plain `migrate`.

**Before switching on (founder):**
1. Register the webhook `https://api.pekangame.space/api/webhooks/hitpay` in HitPay (Developers → Webhook Endpoints, payment request and charge events).
2. Enter the API key and that webhook's salt in Middleware → Payment Gateways.
3. Press Test on the Touch 'n Go row.
4. Make one real RM1 payment.

## 2026-12-05 — Release #960: item 212 PR 1a, 1b and 2 (payment seams, per-gateway accounting, HitPay Touch 'n Go)

`staging`→`main` on the founder's go-ahead, merge `b8283c63`. CI was green on every job, including `backend-concurrency`, then `deploy` succeeded. It carries #956, #957, #958 and #959.

**Prod checks after deploy (read-only).**
- No migration is pending.
- An unsigned `POST /api/webhooks/hitpay` answers 401.
- The Touch 'n Go row exists: `tng_a`, gateway hitpay, 1.90%, storefront and Membership, **off**. The active methods are still `fpx` and `dnqr` on CHIP.
- There is no `payment_gateways` row for HitPay yet; the founder's first save in Middleware creates it.
- PR 1b's figures match the pre-release proof exactly:
  - settlements: 11, all chip
  - settlement rows: 1,133, fee 71,590, amount 6,239,655
  - November `supplier_prepaid_sen`: 1,890,914
  - November `chip_unsettled_net_sen`: 406,175
  - November `hitpay_unsettled_net_sen`: 0

**Switched on (founder, 16:13 MYT).** The HitPay webhook is registered for payment request Completed and charge Created. Credentials were saved in Middleware, and the Touch 'n Go row is active.
- **First RM1 test, PG-TQ5NCD1RT9R7.** Paid in 24 s and delivered; fee 2 sen. But every webhook was rejected (invalid signature, including HitPay's retries), because the saved salt was the API Keys salt. The order was paid by the lookup on the customer's return.
- **Fix.** The founder saved the webhook endpoint's own salt (08:27:41 UTC; 80 characters, not 64).
- **Second test, PG-AYUKHL3M6MCX.** Paid 12 s after it was placed and delivered (supplier ref 40977AB2…), with no rejection logged.
- See ADR-022's addendum "Touch 'n Go switched on; the webhook salt proven".

## 2026-12-05 — Item 212 PR 4: neutral payment surfaces, Membership return, gateway names (ADR-022 multi-gateway review addendum)

**Why.** Touch 'n Go went live on HitPay, but every storefront surface still said "Powered by CHIP". The homepage promised "Touch 'n Go, GrabPay, ShopeePay & more" and a card method still "Activating". HitPay's single return sent a Membership customer who abandoned to `?checkout=success`. The review addendum's decisions 7, 8 and 11–14 settle these.

**What shipped (branch `feature/neutral-payment-surfaces`).**
- **Storefront payment marks come from one module** (`components/payment/PaymentMarks`, `lib/payment-groups`), which groups the catalog's active channels:
  - FPX shows our own bank logos;
  - DuitNow shows PayNet's mark;
  - each wallet shows its own mark;
  - a kind with nothing active shows no tile, so the card tile is gone.
  The picker, the homepage and the footer use it.
- **`SecurePaymentNote` replaces every CHIP mark:**
  - the picker, the review modal, the homepage and the footer;
  - the Membership landing's "Secured by CHIP";
  - the Affiliate storefront preview's "CHIP Secured".
  `/images/chip/*` is deleted. The partner portal's own top-up mark stays, because top-ups stay on CHIP (decision 14).
- **`PaymentRequest::returnUrl`.** CHIP uses it for both of its redirects, HitPay for its one. Checkout passes the order status page; Membership passes `/membership?checkout=return`.
- **`MembershipSubscriptionService::reconcileAttempt()`**, shared by the daily sweep and the new `GET /api/membership/checkout-status`.
  - The return is an early check: a failure is applied only when final.
  - The Membership page shows the failed note, or waits for activation.
  - Links made before this, still carrying `success` or `failed`, keep working.
- **`PaymentGatewayCredentials::displayName()`** and `PaymentGatewayFactory::displayName()` are the one map from key to name, read by `MonthEndPackLabels`.
- **Admin order detail** shows Gateway and "Payment Ref ({name})".

**Verified.**
- Backend: 4,667 passing.
- Storefront: 101 tests; tsc and eslint clean.
- Admin: 29 tests; tsc clean.
- Portal: tsc clean.
- A production build of the storefront against the live catalog (read-only GETs, brand passed as `X-Forwarded-Host`) showed:
  - the homepage with three tiles (FPX with banks, DuitNow, Touch 'n Go);
  - the footer marks;
  - the order-page picker;
  - no `chip` image on the page.

**Found, not code.** Production `games.content_faq` (36 games, admin-edited content) answers "Apa kaedah bayaran…" with DuitNow QR and FPX only. It now needs Touch 'n Go; the founder decides how to edit it.

**Gotcha.** `next dev` refuses assets for a host other than `localhost`. To screenshot a brand locally, serve a production build and send `X-Forwarded-Host`, which `resolveStorefrontHost()` reads first.

## 2026-12-05 — Release #964: item 212 PR 4 (neutral payment surfaces, Membership return, gateway names)

`staging`→`main` on the founder's go-ahead, merge `e9fd9efc`. CI was green on every job, then `deploy` succeeded. It carries #961, #962 and #963. No migration.

**One CI fix before merge.** `theme-preset-drift` failed: `scripts/sync-shared-files.mjs` copied `storefront/public/images/chip/powered-by-chip-long.svg` to the portal, and PR 4 had deleted it. The portal keeps its own copy now (its top-ups stay on CHIP), and the file is out of the sync list.

**Checks after deploy (read-only).**
- An unauthenticated `GET /api/membership/checkout-status` answers 401.
- The live `pekangame.space` homepage HTML carries the new Touch 'n Go mark (`payments/tng.webp`) and "Secure payment", and no `images/chip` or "Powered by CHIP".

**Production data patch (founder's go-ahead, 2026-12-05).** All 36 games' FAQ answered "Anda boleh bayar guna DuitNow QR atau Perbankan Dalam Talian (FPX)." The answer now reads "…DuitNow QR, Perbankan Dalam Talian (FPX) atau Touch 'n Go eWallet."
- The patch ran through the `Game` model with tinker, the same way the admin saves content:
  - `content_published_at` moved for published games (ADR-140 lastmod);
  - `CatalogController::forgetPackagesCache()` ran per game, and `GameController::forgetIndexCache()` once.
- Before: 36 rows with the old sentence, 0 with the new. Run 1 changed 36; run 2 changed 0. After: 0 old, 36 new.
- The live `/order/mobile-legends-malaysia` shows the new answer.
- The sentence names methods, so it needs editing again when another method goes live.

**Privacy and Terms checked (read-only).** Only PekanGame has its own legal texts. They name no processor: "authorized payment gateways", "certified external payment gateways", "a secure partner payment portal". So HitPay makes nothing in them untrue. The founder chose to keep them general.

**HitPay asked (founder, 2026-12-05):**
- whether a payout carries a fee;
- whether a payout can hold other deductions;
- payout timing on weekends and public holidays;
- official logo files.
The answers feed PR 3.

## 2026-12-05 — CS knowledge: entries checked against production, stale ones fixed in the panel; long rows fold

**Checked first.** The founder asked whether the CS assistant can go Live. It can't yet: PR 4 (Live) isn't built (the settings request accepts only `off` and `shadow`), and only `order_failed` meets decision 27's gate (38 counted, 97%). `order_status` and `other` stand at 27 counted and 81% each, the rest have fewer than 20. 840 drafts, 2 graded by an admin; 208 suggestions pending.

**Production data, edited with the founder's go-ahead** through the admin API (same requests as the panel's Save and New entry), from the founder's own logged-in admin session:
- Touch 'n Go eWallet (live on HitPay) added to #5, #2 and #13; #19 gets "FPX atau DuitNow QR" for adding balance (both are `offered_reseller_topup`, TNG isn't) plus a missing space.
- #8 loses the question that #33 also had ("Kenapa diamond atau UC yang masuk kurang…").
- Membership entries are per brand: #47 (how to buy membership) moved from all brands to PekanGame, copied to OhahaStore (#51) and SabiqMarket (#52); #9 (membership price, OhahaStore) copied to PekanGame (#53) and SabiqMarket (#54). PajoStore and FixFast Demo have membership off and no longer get these answers.
- Before: 31 approved entries. After: 35 approved; all 11 touched rows read back from the DB with `CsTextCheck::entryProblems` empty.
- Checked right against production while doing it: unpaid orders expire after 30 minutes (#14), no `customer_cash` voucher has an expiry (0 of 47, #13), Tier 1 RM6.90 and Tier 2 RM19.90 (#9), reseller dormancy 7 days (#19).

**Code.** The Knowledge table showed every question of an entry, so an entry with 20 questions filled the page. A row now shows its first 3 questions and 4 lines of the answer, with "Show all N questions" / "Show less" (`aria-expanded`). Pagination (25 per page) was already there. Checked in a browser on a throwaway sqlite backend with a 20-question entry.

## 2026-12-05 — Item 212 PR 3a: one settlement core, a tab per gateway (ADR-022)

**Why split.** Before building PR 3, a read-only look at HitPay's API on production: no payout yet (available RM0, pending RM342.72, reserve RM0), and a real charge has no `payout_id`, `all_inclusive_fee` or `refunded_amount`, fields the design assumed. The founder chose to build what doesn't depend on a payout's shape now (3a) and the sync after the first real payout (3b). Recorded in ADR-022's last 2026-12-05 addendum.

**What shipped (branch `feature/settlement-core-hitpay-payouts`).**
- `SettlementReconciliationService::record(gateway, parsed, evidence, admin)`: the one core. The duplicate check, the closed-month refusal, matching on `ParsedSettlementTransaction::paymentRef`, the inserts and the status run in one transaction. CHIP's upload stores the file, then calls it; a refusal deletes the file, as before.
- New rule: a settlement whose net is not gross less fee is `variance`. On production all 11 CHIP settlements add up, so no CHIP upload changes status.
- Renames, table untouched: `SettledTransaction` (on `chip_settled_transactions`), `SettlementMatchType`, `SettlementReconciliationReport`.
- `PaymentGatewayCredentials::settlementSource()` (CHIP `upload`, HitPay `sync`); `GET /api/accounting/settlements` takes `gateway` and lists the gateways; the detail endpoint returns `gateway_name`.
- Admin: "Payment Settlements" with a tab per gateway (the upload only on CHIP's), the detail page names its gateway and links back to its tab.

**Verified.** Full backend suite 4672 passed; three new core tests (another gateway matched on its payment ref, net short of gross less fee is variance, the same payout refused); admin `tsc` and `eslint` clean; browser check on a throwaway sqlite backend (CHIP tab with upload, HitPay tab with the sync note, HitPay detail page and its back link).

**Gotcha.** The renames had to run with `xargs`: a zsh `for f in $files` doesn't split words, so the first pass edited nothing.

## 2026-12-05 — Item 212 PR 5: one payment webhook controller (ADR-022 multi-gateway review, decision 10)

**What shipped.**
- `PaymentWebhookController` on `POST /api/webhooks/{gateway}`, limited by `whereIn` to the gateways the factory declares (`chip`, `hitpay`); `ChipWebhookController` and `HitPayWebhookController` are gone. Both URLs are the same, so nothing is registered again at CHIP or HitPay. The throttle is a named limiter, `payment-webhook`, 600 a minute per gateway and IP, as the two routes had.
- HitPay's rule that its webhook acts only on a paid event (failures come from the poll) moved to the gateway's declaration, `PaymentGatewayCredentials::webhookActsOnPaidOnly()` (CHIP false, HitPay true), beside `displayName()` and `settlementSource()`. Not on `PaymentGateway`: that interface has nine anonymous test implementations, and the rule is a declared fact, not a call.
- The payload is read with `$request->json()->all()` for every gateway, as HitPay's controller did; CHIP's posts JSON, so the parsed event is the same.
- Admin labels that meant every gateway stop saying CHIP: the summary's payment-processing definition, the accounting bridge line, the envelopes note and the month-end pack panel. Labels that really are CHIP's (reseller top-up, custom-domain approval, combo FPX fee) stay.
- Tests: a real-shape HitPay charge (no `all_inclusive_fee`, read on prod) takes fixed + discount as its fee; a paid HitPay request pays a Membership attempt; an undeclared gateway's webhook is 404.

**Verified.** Backend suite 4675 passed; `route:cache` keeps the route; `curl` on a local server: `chip` 401 and `hitpay` 401 on a bad signature, `xendit` 404; admin `tsc` and `eslint` clean.


## 2026-12-05 — CS knowledge: the 208 pending suggestions reviewed (production data, founder's go-ahead)

Done in the admin panel's own requests (approve, merge, reject, entry edit) from the founder's logged-in session, after the founder approved the plan.

- **Approved as new entries (all brands):** #55 no account needed to buy, #56 support speaks Malay and English only, #57 no cryptocurrency (FPX, DuitNow QR, Touch 'n Go eWallet), #58 prices on the website's Price List page, in RM only.
- **Merged as questions only (answers unchanged):** four membership questions into #9, copied to #53 and #54 (each now 8 questions); six reseller questions into #19 (17); one into #8 (now 20, the cap: three more near-duplicates of #8's own questions were rejected instead); one into #3.
- **Rejected:** 185 (greetings, duplicates, conversation fragments, joki, which is not on sale, and "purchase history", which does not exist under guest checkout).
- **Left pending for the founder (facts not verified):** 453 (PajoStore's PUBG account link), 458 (membership auto-renew), 464, 468, 469, 470 (reseller tier review rules), 477 ("a registered Sdn Bhd").
- **Founder confirmed:** support hours stay 11 am to 1 am (#10); some staff replies had said 12 pm to 2 am or 11 to 2 am.
- **After, on prod:** 4 approved, 12 merged, 185 rejected, 7 pending of the 208; 39 approved entries, every one touched clean under `CsTextCheck::entryProblems`.
- **The 7, decided by the founder the same day:** membership does not auto-renew (458 approved for PekanGame as #59, copied to OhahaStore #60 and SabiqMarket #61); "a company or a person?" is a question about whether the shop is legit, so 477 merged into #2 with #2's answer unchanged; 453 rejected (#17 stands: no game accounts sold); 464, 468, 469, 470 rejected, the reseller tiers stay as #21 and the price list say (A, S, SS). Prod also holds Tier SSS and Supreme for existing resellers; customers are not told about them.
- **Final, on prod:** 0 pending, 42 approved entries.

## 2026-12-05 — Release #970: CS knowledge rows, item 212 PR 3a and PR 5

**Released** `staging` → `main` (merge `4ce386ad`, founder's request): #965, #966, #967 (PR 3a), #968 (PR 5), #969. No migration. CI and the deploy job passed; prod `current` is `4ce386a` (release `84931229`, 13:48 UTC).

**Checked on prod after deploy.** `route:list` shows the one `POST api/webhooks/{gateway}`; `curl` with no signature: `/api/webhooks/chip` 401, `/api/webhooks/hitpay` 401, `/api/webhooks/xendit` 404; `/up` 200. Two HitPay orders were paid in the 40 minutes around the deploy, and no order created then is still pending.

**Found, not caused by this release.** Since at least 11:46 UTC (before the deploy, so since PR 2), HitPay's `charge` events with no `reference_number` get 404 "no record found": `PaymentEventRouter::matchOrder()` returns nothing when the reference is empty, even though the event carries a `payment_request_id` that an order holds as its `payment_ref`. HitPay then retries them. Money is not affected: the same payment's `payment_request.completed` event carries the reference and pays the order (example: PG-NZQNA3MPIEVW, paid and delivered at 13:49 UTC while its charge event got 404). A fix is proposed to the founder, not built.

## 2026-12-05 — Fix: a payment event with no reference matches on its payment id

**Why.** After release #970, prod logs showed HitPay `charge` events answered 404 "no record found" and retried. For every successful payment HitPay sends both `payment_request.completed` (with our reference) and `charge.created` (only the `payment_request_id`). The router matched on our reference alone, so the charge event always missed. Money was safe (the request event pays the order), but every payment left a 404 and retries, and a late charge for a request already gone would never pay.

**Fix.** `PaymentEventRouter::matchByKey()`: our reference first; with none, the record whose stored payment ref is exactly the event's payment id (`orders.payment_ref`, `membership_checkout_attempts.payment_ref`, `wallet_topup_attempts.chip_payment_ref`); with neither, nothing. That id is the purchase we created, so the match is never wider than the reference's; the order's payment-id consistency check and every outcome rule in `OrderPaymentOutcomeService` are unchanged.

**Tests.** A charge with no reference pays its order, and its twin answers "already processed"; another payment id, or none, still 404s; a membership attempt is paid the same way. Backend suite 4678 passed.

## 2026-12-05 — Fix: the homepage "View All ›" did nothing

**Found in Clarity** (a sample of the 272 sessions with a dead click in 7 days): customers tapped "View All ›" beside Popular Picks, sometimes twice, then went to the menu. The link pointed at `#popular-picks`, the section it sits in, and that section already lists every game, so a tap changed nothing.

**Fix.** The link is gone; `SectionHeading` loses its `link` prop, which nothing else used. Header "Products" and the Quick Counter's "View All Games" still go to `/#popular-picks` from elsewhere on the page.

**Other dead clicks seen, not fixed here (UX choices for the founder):** the rows of the pre-payment Review modal (product, payment method, promo code), prices on `/price-list`, and the text of the "Rate Your Order" card. Clarity's heatmaps don't render our pages (blank screenshot), so these come from recording event lists.

## 2026-12-06 — Docs audit, step 1: money and security facts (HitPay, failover, cash refund)

**Why.** A read-only audit of all docs (four parallel passes: PRD §1–15, PRD §16 + build-log, the 152 ADRs, the AGENTS files + security checklist + memory) found that the structure passes `check-docs` but the content had drifted. The biggest cause: HitPay going live on 2026-12-05 never reached most docs. The founder agreed a six-step clean-up; this is step 1, the money and security path.

**Changed.**
- PRD §5, §6 PAY-1/3/4, CAMP-4, §7.1, §8 Order row, §10 (new HitPay row), §12, §13 glossary: gateway-neutral, CHIP and HitPay per method. §4.2 and §11 cite ADR-147 instead of the superseded ADR-100. OpenWA version corrected to v0.30.3.
- PRD §14: payment methods re-checked on prod (read-only, 2026-12-06: `fpx`, `duitnow_qr` and `tng` on, `fpx_b2b1` off); latest release is #970, not #955.
- PRD §15: the Payment Gateway row rewritten as current state; the Seller Optimizer row said Dry run, but prod mode is `live` (checked 2026-12-06, live since release #906).
- `foundation-security.md`: the cash payout of a `customer_cash` voucher (ADR-004 2026-11-12 addendum) replaces "no cash-refund action exists"; `PaymentWebhookController` and `throttle:payment-webhook` replace the deleted CHIP-only names; a HitPay signature check; PekanClip added as a not-yet-reviewed item.
- ADR-031 is now Partly superseded (its "no auto-failover" decision 2 was replaced by ADR-147 decisions 9–13); ADR-001 and ADR-022 standings and ADR-022's title name both gateways.
- `backend/AGENTS.md`, `reseller/AGENTS.md`, root `AGENTS.md` (PekanClip on the `clippers.` host).

**Still open (next steps of the audit).** §15 rows rewritten as a status map; §16 regrouped and old closed items archived; ADR title/banner hygiene; three new `check-docs` checks; memory trimmed. PekanClip still needs a real review against the security checklist.

## 2026-12-06 — Docs audit, step 2: PRD §15 is a status map again; §14 refreshed from prod

**Why.** §15 had grown into a second build-log: rows up to 7,500 characters, each PR's "released via #N on date" appended, and stale facts hidden inside (the SEO row still said Meta, TikTok and Clarity were not set up, though item 209 records them set up for PekanGame; PekanClip said "Building" though all eight PRs are on `main`). §14 mixed current state with diaries (dormancy, KOL fee history) and missed November's close.

**Changed.**
- §15 rewritten: one row per area, the current state in a few lines, status 🟢 / 🟡 / 🚧, switch and count facts pointing to §14, open work to §16. About 85 KB → 17 KB. The removed history is already in this log and its archive.
- §14 refreshed, read-only on prod 2026-12-06: snapshot (1,407 paid retail orders from 713 emails, 125 wallet orders, 19 active members, CHIP 1,397 / HitPay 10), Membership, WhatsApp notifications and Night Market switches on, PekanClip sign-ups closed, 11 KOL campaigns running (CIWING new), Naeem Industries and KZMartMY deactivated as dormant, **November closed on 2026-12-04** (operating profit RM4,205.27; §14 still said only September and October).
- `AGENTS.md` step 7: a §15 row is rewritten as current truth, never appended to; §14 likewise.
