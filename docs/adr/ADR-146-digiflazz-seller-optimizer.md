# ADR-146: Digiflazz seller optimizer — the backend picks each SKU's seller in the Digiflazz buyer panel, cheapest first, on a schedule

> **Standing (2027-01-01):** In force (Accepted after a grill and a money code trace, both 2026-11-21); reads cutoff through [ADR-147](./ADR-147-supplier-cutoff-and-price-sync-revamp.md). The 2026-11-23 addendum settles Phase 1 (a background command, not the price-sync lane). The 2026-11-28 addendum keeps the session cookie the panel renews (revises decision 8) and records that Digiflazz allows automated use (S4). The 2026-11-29 addendum accepts Phase 2 (Live): it revises decisions 2, 7, 11, 14 and 17, and withdraws the ADR-138 exemption (cost follows through the ordinary price sync). The 2026-12-10 addendum sends the panel calls through a Chrome extension in the founder's browser, since Cloudflare blocks the server; it revises decision 8 and the 2026-11-28 addendum (no stored cookie). The 2026-12-11 addendum keeps a relayed call until it is answered, so a call Chrome lost mid-way is sent again. The 2026-12-12 addendum makes the relay read an answer before deleting it, so an answer stored mid-wait is no longer wiped. The 2026-12-18 addendum reads a SKU whose seller is gone (seller `-`, no price) as one needing a new seller, the rise cap measured from the last synced price, instead of stopping the run. The 2027-01-01 addendum reads every SKU switched on in the panel, sold here or not, and makes Auto the default policy (revises decision 3 and Q13). A second one that day lets Run now cover one category or game.

**Status:** Accepted, 2026-11-21. PRD §16 item 200. Discussed with the founder in Malay, grilled the same day (three rounds, questions S1–S11), then stress-tested at the founder's request. The founder agreed every decision below. Decisions 15–24 come from the grill. The stress test revised decisions 5, 7 and 19 and added 25. The money code trace is recorded under its own heading.

## Context

**What the founder does today.** In the Digiflazz buyer panel (`member.digiflazz.com/buyer-area/product`), each of our SKUs (`buyer_sku_code`, our `packages.supplier_package_ref`) is bound to one Digiflazz seller. Most denominations come as a pair, `…_PG1` and `…_PG2`, and Digiflazz refuses the same seller on both codes of a pair. The founder picks sellers with a Playwright script driving Chrome over CDP on a Windows PC (`digiflazz-seller-optimizer`, outside the repo). It sets PG1 to the cheapest seller and PG2 to the second cheapest, with distinct names. When both current sellers are already the two cheapest, it leaves them in place, even inverted. It skips sellers rated 1.0. It confirms row by row at 1.5 s per row, against the panel's 429 limit. It handles the "Produk dan Seller sudah ada sebelumnya" conflict with a second pass. It never touches PUBG Mobile. The PC has to be on, so it runs only when the founder is there.

**How our system uses PG1 and PG2 (prod, 2026-11-21).** They are separate packages: 776 `…PG1` and 722 `…PG2` Digiflazz packages, 612 and 602 active. `Package::cheapestInGroup()` shows customers the cheaper active package per denomination (or `catalog_code`), by `cost_price`. There is no automatic PG1→PG2 failover. PG2 sells when it is cheaper (132 of 693 Digiflazz orders in the last 30 days), or when an admin picks it on a resend. So "keep both if both are in the top 2, even inverted" matches how we already sell.

**What the panel is (read from its public JS bundle, `js/chunks/41.*.js`, 2026-11-21).**
- A Laravel app. It authenticates with the session cookie plus `X-CSRF-TOKEN` from the page's `<meta name="csrf-token">`. Login asks for a Google Authenticator code. The founder reports a sliding 48-hour session.
- Product list: `GET /api/v1/buyer/product/category/{id}/page?brand_id=…&type_id=…`.
- One SKU's sellers: `GET /api/v1/buyer/product/seller/{id}`. It returns what the "Pilih Seller" dialog shows: price, Nilai (rating out of 5) and rating count, stock or unlimited stock, multi, `start_cut_off` / `end_cut_off`, CS hours, SLA, the seller SKU's status and its description.
- Save: `POST /api/v1/buyer/product/update/multiple` with `{products: [...]}`. Each item carries the chosen seller's `seller_sku_id`, `seller_sku_id_int`, `seller_sku_code`, `seller_connection_type`, `price`, `stock`, `unlimited_stock`, `start_cut_off`, `end_cut_off`, `faktur`, `multi` and more. The per-row ✓ and "Simpan Semua Perubahan" both call it, so one call can save many SKUs.
- The official buyer API (`api.digiflazz.com/v1`, ADR-030) has no call that changes a seller. Its price list only reports the seller already chosen.

**What it touches in money.** A seller change changes what Digiflazz charges us at once. Our `packages.cost_price` follows only at the next price sync, hourly (`PRICE_SYNC_INTERVAL_MINUTES`, default 60). The sync applies ADR-138's swing policy, with Digiflazz's values left at their defaults:
- A move of 30% or more (`price_drop_hold_pct`) on one package: a rise applies at once, a drop is held for 24 hours (`price_hold_hours`).
- More than 10 packages swinging in one sync (`mass_swing_limit`): the run is treated as bad data. Nothing applies, a rise included, and "prices moved together" is emailed.

An optimizer run that moves many SKUs at once would trip the mass limit. A rise caught in that hold sells below cost until an admin approves it.

## Decision

1. **Cheapest available seller first; reliability is recorded, not yet scored (founder).** The choice is by price. Sellers that can't serve are excluded:
   - the seller SKU's status is inactive;
   - stock is zero, unless unlimited;
   - we are inside its cut-off window;
   - Nilai is exactly 1.0, as the founder's script does.

   Every run stores a full snapshot of every seller offered for every SKU it reads (decision 9), so a later reliability score has history to learn from.
2. **A per-game policy, set in `/middleware` (founder).** **Auto** is the default: cheapest available. **Trusted list**: the cheapest available seller among the sellers the founder has marked as trusted for that game, because PUBG Mobile's cheap sellers often fail on its player IDs; an empty list behaves as Manual. **Manual**: the optimizer never touches the game.
3. **Scope: every active Digiflazz package in our catalog (founder).** A panel SKU is matched by `buyer_sku_code` = `packages.supplier_package_ref`. Panel SKUs we don't sell are not touched.
4. **When the current seller can't serve and the cheapest replacement costs more, switch (founder).** Staying means failed orders. The SKU's cost is brought up right away (decision 7), and the rise is listed in the run's summary email. A rise happens only in this case. Otherwise the optimizer moves a SKU only to a cheaper seller.
5. **Schedule: 06:00, 19:00 and 23:00 MYT (founder), fixed in `TaskSchedule` (ADR-122).** One task, `digiflazz-seller-optimizer`, routine tier. It is not editable in `/middleware`: Laravel's schedule lives in code, and a panel-set time would need a tick every few minutes to check for a due slot, which is code for a value that rarely changes. A new time ships as a one-line change (stress test, 2026-11-21).
6. **The PG1/PG2 rule is the founder's script's rule.**
   - For a pair, take the two cheapest available sellers with distinct names. If both current sellers are already those two, in either order, leave the pair as it is.
   - Otherwise PG1 takes the cheapest and PG2 the second.
   - If only one distinct seller is available, PG1 takes it and PG2 is left as it is.
   - For a single SKU, take the cheapest.
   - Because the panel refuses a seller already held by the pair's other code, the save frees it first, in the order the script uses: move the holder away, then assign.
7. **The optimizer applies the new cost itself, through the price sync's own per-package path (ADR-138 extension, revised by the stress test).** The optimizer knows the chosen seller's price when the panel accepts the save, so it doesn't wait for a sync or have a sync guess what happened.
   - **One cost path for both callers.** The per-package body of `PackagePriceSyncService::apply()`'s loop is extracted into one method: apply through `PackageCostService::apply()`, recompute the combos over it (`ComboPricingService::recomputeForComponentChange()`) and flush the affected games' catalog cache. The sync and the optimizer both call it. An invariant test proves that they produce the same package, combo and log rows for the same price.
   - **One IDR → sen conversion.** The panel price is in rupiah. It is converted with the landed cost rate (ADR-134) through the same function `ProductSyncService` uses, extracted so the rounding is identical.
   - **ADR-138 exemption, explicit.** A change made at the moment of a switch is exempt from the 24-hour drop hold and from the mass breaker, because its cause is known. The non-positive price floor still rejects it. Nothing else in ADR-138 changes. The next scheduled sync then finds the cost equal to the price-list price and changes nothing. If the two differ, that difference is an ordinary sync change under ADR-138.
   - **Never a partial sync.** `PackagePriceSyncService::apply()` runs per supplier and deactivates every package the run did not see, so it must never be called for a subset of SKUs.
   - **Panel price vs price-list price is checked before Live.** Every Dry run compares the panel price of each SKU's current seller with that SKU's price-list price from the last sync, and reports any difference. Live is not turned on while they differ.
   - Each switch row (decision 9) records the IDR price, the sen cost applied and the `price_change_logs` row it wrote.
8. **Session: the founder pastes the panel session cookie into `/middleware`; the TOTP secret is never stored.** It is kept in the Digiflazz supplier's encrypted `api_config` (SUPP-5). Three runs a day keep the sliding 48-hour session alive. When a run finds the session expired, or the panel answers 401/419, the optimizer changes nothing and emails the admins to log in again and paste a new cookie. The founder logs in from a separate Chrome profile, so logging out of their own browser doesn't end the optimizer's session.
9. **Two new tables.**
   - `digiflazz_seller_offers`: one row per run × SKU × offered seller, holding price, Nilai, rating count, stock, unlimited, multi, cut-off, SLA and status. This is the snapshot, pruned after a set number of days.
   - `digiflazz_seller_switches`: one row per change, holding the run, the package, the from and to seller, the from and to price, the reason (`cheaper` / `current_unavailable`) and whether the panel accepted it. It is append-only, written only by the optimizer service.
10. **Dry run first.** A `/middleware` switch with three positions: Off, Dry run (read, decide, record and report what would change, save nothing at Digiflazz and change no cost), Live. It starts at Off. Live is turned on by the founder after comparing dry runs with the PC script.
11. **Stop on anything unexpected.** A response missing a field the decision needs, a seller list that isn't a list, an HTTP error other than 429, or a save answering anything but success stops the run. Every SKU not yet saved is left as it is, and an admin email names the step. A 429 backs off and retries a bounded number of times, as the script does. Calls are paced. The save sends a batch per game, not one call per row.
12. **Behind the `SupplierAdapter` seam, not inside it.** Seller choice is a panel action, not an order or catalog call. It lives in its own service (`App\Services\Supplier\Digiflazz\SellerOptimizer`) with its own small panel client. The supplier adapter interface is unchanged (AGENTS.md: extend an implementation behind a seam, don't reshape the seam).
13. **Runs on the `price-sync` queue lane,** never the order lanes. It is long and paced, and must never delay a money-touching order job (ADR-020 decision 5).
14. **Summary email after each Live run that changed something.** It lists counts, every rise with its old and new price, every SKU skipped and why, and any stop. Sent through `BackupFailureAlerter`'s admin email path.

15. **SKU pins (S1).** In `/middleware`, a list of SKUs the optimizer never touches, each with a note, alongside the per-game policy. A pin is how the founder keeps a hand-picked seller on an Auto game.
16. **Seller snapshots are stored on change only, kept 180 days (S2).** A new `digiflazz_seller_offers` row is written for a SKU and seller only when its price, stock, rating, rating count, cut-off or status differs from that pair's last row. A daily prune drops rows older than 180 days. This revises decision 9's "one row per run × SKU × seller": the production database is 1 GiB on purpose (ADR-144), and a full copy each run would be about 29,000 rows a day.
17. **Live goes game by game (S3).** At first switch-on every game is Manual. The founder turns two or three small games to Auto, watches them, then the rest. This needs nothing beyond decision 2.
18. **Terms are asked in parallel (S4).** The founder asks Digiflazz whether automated use of the buyer panel is allowed while this is built. Dry run only reads, as a person would. If Digiflazz says no, Live is never turned on.
19. **Phase gate (stress test).** Phase 1 builds Off and Dry run only: panel client, selection, snapshots, the price check in decision 7, and the `/middleware` report. The report adds an estimate of the monthly saving: for each SKU it would switch, (current price − chosen price) × the units sold in the last 30 days. Phase 2 builds Live, and decision 7's cost path, only if the founder decides the estimate, plus the time the PC script takes, justify it. (S5's ±2% / 24-hour match was dropped when decision 7 was revised.)
20. **Trusted list with no trusted seller available: leave the current seller, report it (S6).** The optimizer never falls back to an untrusted seller on a Trusted-list game.
21. **A pinned SKU whose seller can't serve is left alone and reported (S7).**
22. **Rise cap (S8).** Under decision 4, a replacement costing more than 30% above the current price (a `/middleware` setting, the same figure as ADR-138's swing limit) is not switched to. The current seller stays, and the SKU is reported. Price sync deactivates a package only when Digiflazz reports the product inactive (`seller_product_status` false, ADR-067 decision 3). Out-of-stock and cut-off are not deactivated, so a capped SKU can keep selling into a seller that fails. The report is how the founder learns of it.
23. **The PC script and hand changes stop per game at Live (S9).** During Dry run the founder keeps using the PC script or the panel, and the dry-run report is compared with them. Once a game is Auto, the founder no longer changes its sellers by script or by hand, and pins a SKU instead. The PC script is retired when every game is Auto.
24. **No email during Dry run (S10); the report is on the `/middleware` page (S11).** Decision 14's emails start with Live. The page shows:
    - **Status:** mode, schedule, session state, and the field to paste a new cookie.
    - **Per-game policy:** each game with its trusted sellers.
    - **SKU pins.**
    - **Recent runs:** each with a per-SKU drill-down (from and to seller, from and to price, reason).

    It is built with the `components/ui` PrimeReact kit, in the style of admin `/orders` (ADR-038, ADR-104).

25. **What this is expected to be worth (stress test).** In the last 30 days Digiflazz carried 701 orders: RM 14,799 sold, RM 13,277 cost, RM 1,135 platform profit, a 7.7% margin. So 1% of cost is about RM 133 a month, about 12% of that profit. The founder already runs the PC script twice a day, at about 10:00 and 02:00, so the price gap it leaves is likely small. Of 32 failed orders, 3 were plainly the seller (`43 Produk sedang Gangguan`). The main value is the founder's time and independence from the PC and their sleep schedule, consistency, and the seller history. Decision 19's estimate settles the money part with real numbers.

## Money code trace (2026-11-21)

- **One writer stays one writer.** `packages.cost_price` and `standard_selling_price` keep their one writer, `PackageCostService::apply()`. In Phase 2 the optimizer becomes a second caller of the per-package method extracted from `PackagePriceSyncService` (decision 7), the same one the sync calls. That method already carries the combo recompute and the cache flush, so a combo over a switched component is repriced at the switch. Phase 1 writes no money column at all.
- **Every pricing basis follows.** Standard, Member, Affiliate tier and Reseller wallet prices are computed at order time from the package's stored cost and standard price (`PricingService`, ORD-9). Once `apply()` runs, every basis sells at the new cost. Decision 7 applies the new cost at the switch, so no order is priced at the old cost after the panel accepts the save.
- **An order in flight across a switch reconciles.** We never send a price to Digiflazz. The transaction response's `price` is stored as `real_cost_price_sen`, and profit is recomputed from it (ADR-111), for plain orders and combo legs alike. The only exposure is an order placed between the panel accepting the save and the cost applying, a gap of seconds that `real_cost_price_sen` corrects.
- **Decision 6's conflict order is verified on the first Live game, not assumed.** The panel's "Produk dan Seller sudah ada sebelumnya" rule can't be checked without a real save. The first Auto game's run shows whether one batch per pair works or the holder must be saved first. The PC script's two-pass retry is the fallback.

## Rationale

- **In the backend rather than a cloud box running Chrome.** The panel is a JSON API behind a Laravel session. Calling it directly needs no browser, no VNC and no second server, and the PC script's 1.5 s per row becomes one batch per game. It sits next to the data that makes it safer: the packages it maps to, the price sync it must coordinate with (decision 7), and our own order outcomes for the later reliability score.
- **Not storing the TOTP secret.** Storing it would turn the 2FA into a password. The sliding session plus three runs a day means a login is needed only after an outage longer than 48 hours.
- **The risk of the session is the risk we already carry.** The Digiflazz API key in the same encrypted `api_config` can already spend the deposit, about Rp 39.9 million on 2026-11-21.
- **Unofficial API.** Digiflazz can change the panel without notice. Decision 11 makes a change fail closed, with nothing saved. Decision 10 lets the founder see the decisions before any is saved.

## Consequence to track

- A seller list or save shape change at Digiflazz stops the optimizer (decision 11). The founder falls back to the panel by hand until it is fixed.
- The snapshot table is the base for a later reliability score. Joined with our orders and `digiflazz_seller_switches`, it gives each seller's real failure rate on our traffic.
- If Digiflazz ever ships an official seller API or a built-in "cheapest seller" mode, this ADR is superseded by it.

### 2026-11-22 addendum — cutoff through ADR-147's seam

Decision 1's "we are inside its cut-off window" reads [ADR-147](./ADR-147-supplier-cutoff-and-price-sync-revamp.md)'s `PackageAvailability` and its WIB parser, not a copy. On a switch, the optimizer writes the chosen seller's cutoff and price into the same `supplier_products` row through that normaliser, and its cost goes through `PackageCostService::apply` and the combo recompute. ADR-147 is built before this ADR.

### 2026-11-23 addendum — Phase 1 as built: where it runs, what the panel needs, and four refinements

Built on `feature/digiflazz-seller-optimizer-p1` (PRD §16 item 200). The panel was read live with the founder's session on 2026-11-23 (GET only), and one save was tried at the founder's request to see the conflict answer (it was refused, so nothing changed at Digiflazz).

1. **Revises decision 13: a scheduled background command, not the `price-sync` lane.** A run reads about 1,240 seller lists (prod 2026-11-23: 1,237 active Digiflazz SKUs, 37 games, all in the panel's "Games" category), paced at 0.5 s, so 10–20 minutes. The `price-sync` lane has one worker and a 300 s timeout; a run there would be killed and would hold up the hourly price sync. `app:optimize-digiflazz-sellers` runs from `TaskSchedule` with `runInBackground()` at 22:00, 11:00 and 15:00 UTC (06:00, 19:00, 23:00 MYT), off every queue lane, so it still never delays an order job.
2. **The panel needs its CSRF token on every call, GET included.** Without `X-CSRF-TOKEN` the API returns no data. `PanelClient` reads the token from the product page's `<meta name="csrf-token">` once per run, with the pasted cookie. A 401, a 419 or a redirect means the session expired.
3. **Revises decision 9: runs and decisions.** `digiflazz_seller_runs` holds each run (mode, status `completed` / `stopped` / `session_expired`, counts, the saving estimate). `digiflazz_seller_decisions` replaces the planned `digiflazz_seller_switches`. It holds switches, the SKUs the optimizer reports (decisions 4, 20–22) and the decision 7 price mismatches, so the page's drill-down has one source. Its `outcome` is `dry_run` in Phase 1; Phase 2 adds `accepted` / `rejected`. `digiflazz_seller_offers` is the decision 16 snapshot. Rows older than 180 days are pruned at the start of each run, not by a separate task.
4. **Refines decision 6: a code already on one of the two cheapest keeps it.** The targets are still the two cheapest available sellers with distinct names. A code that already holds a target keeps it, and the other code takes what is left (PG1 first). With neither or both codes on a target, the result is the founder's script's. With exactly one, only the other code moves. The script would also move the first one, and when PG2 holds the cheapest, that raises PG2, which decision 4 forbids while its seller serves. Same pair cost, fewer saves, no conflict. A Dry run report can therefore differ from the script in orientation only.
5. **Trusted list: an untrusted current seller counts as one that can't serve.** On a Trusted-list game, a current seller not on the list is replaced by the cheapest trusted one even when it costs more (reason `current_untrusted`), within the decision 22 rise cap.
6. **Phase 1 defaults every game to Auto.** Decision 17's "every game Manual at first switch-on" applies when Live is switched on, so the Dry run reports on every game.
7. **Settings live in the Digiflazz supplier's encrypted `api_config`:** `panel_session_cookie` (write-only: the page only shows whether one is stored), `seller_optimizer_mode` (`off` / `dry_run`) and `seller_optimizer_rise_cap_pct` (default 30). They are set only on `/middleware/seller-optimizer`. The supplier form merges `api_config`, so saving it keeps them. During Dry run an expired session is shown on the page, not emailed (S10).
8. **The conflict answer, for Phase 2.** A save that gives a code the seller its pair holds is refused with HTTP 422 `{"message":"The given data was invalid.","errors":["Produk dan Seller sudah ada sebelumnya"]}`. The "Konfirmasi Perubahan" dialog and the "Perubahan belum disimpan" guard are in the page only; calling the API directly meets neither. The founder's script got stuck on that guard after a refused save. Whether a two-item batch is refused whole or in part is still to be seen on the first Live game.
9. **Run now (founder, 2026-11-23),** so a Dry run can be compared with the PC script on the same panel state. The button queues a run row (`status = queued`, `trigger = admin`); a per-minute background task (`app:optimize-digiflazz-sellers --requested`) starts it, so it stays off every queue lane too. A Run now is a Dry run whatever the mode: Off only stops the scheduled runs. One cache lock (60 minutes) keeps a scheduled run and a Run now from overlapping; a run left `running` past 60 minutes no longer blocks the button.

10. **Revises decision 3: scope is "on sale or off at Digiflazz, and switched on in the panel" (founder's check and Claude's audit, 2026-11-23).** Decision 3 read only packages on sale, so a package price sync had switched off because Digiflazz lists it inactive (`deactivated_reason = supplier_sync`) was never read. The founder found it on `PUBGG_1800_PG2`: seller DAENG DIAMOND STORE dead, PG2 off since 06:00 UTC, and run #3 moved only PG1. On prod that day 116 packages were off for `supplier_sync`. The audit then showed that **87 of them were off because the founder had switched the product off in the panel** (the row's `status`), not because of their seller. A new seller changes nothing for those. So a SKU is the optimizer's when its package is in `SellerOptimizer::packagesInScope()` (on sale, or off for `supplier_sync`; the run and the page share this one query) **and** the panel's switch for it is on (`PanelClient` now carries the row's `status`). That left 29 packages off for their seller, 10 of them with a seller to move to. A SKU switched off in the panel, or off by an admin (124 that day), is left alone like one we don't sell, and its seller still blocks its pair. After a switch, ADR-147 puts the package back on sale at the first sync that sees it active.
11. **Revises decision 6: a pair is the panel's product, not a code prefix.** The panel refuses one seller on two codes of the same product (`product_id`). Three of our pairs have codes that don't share a prefix: `MLBB_ID_2010A_PG1` / `MLBB_ID_2010B_PG2`, `MLBB_ID_4830A_PG1` / `MLBB_ID_4830B_PG2`, and `MLBB_GB_14820_PG1` / `MLBB_GB_1420_PG2`. Grouped by prefix they were two singles each; run #3 suggested TMDIGI for both 4830 codes, which the panel would refuse. Groups are now keyed by `product_id`, and PG1 comes first by its `_PG` suffix, so `1420_PG2` no longer sorts before `14820_PG1`.
12. **Revises decision 1: a seller can offer several seller SKUs, and the one chosen is the row's `seller_sku_id`.** In the "Pilih Seller" list one seller can appear several times, one row per seller SKU, at different prices. For `FF_ID_70` KATYUSA PAYMENT appears at Rp7,990, Rp7,980 and Rp7,000; the founder uses the Rp7,000 one (`KFREE70`), and the product row names it in `seller_sku_id`. Matching the current seller by name took the first row, so the optimizer read a wrong current price for 80 of our SKUs. 12 of run #3's 140 switches were fake "cheaper" moves, all Free Fire Indonesia and Global. Now the current offer is the row's `seller_sku_id` (`SkuState::currentOffer()`). A seller's candidate is its cheapest seller SKU that can serve. A code holding a dearer SKU of a target seller moves to that seller's cheaper SKU. "Distinct sellers" stays by name: in the live data every name has one `seller_id`. The snapshot is keyed by seller SKU (`digiflazz_seller_offers.seller_sku_id`, a new column), or a seller with three SKUs would write a row every run.
13. **Run now cannot get stuck.** A run left `queued` or `running` past 60 minutes is closed as `stopped` ("Did not finish within 60 minutes.") before a new one is queued, in `SellerOptimizer::queueRun()`, the one place a run is queued. Before, a `queued` row that was never picked up blocked the button for good.

14. **Revises item 4 (founder, 2026-11-23): PG1 holds the cheapest seller, PG2 the cheapest of the rest, always.** Every combo is built from one PG family: on prod all 115 combos are either all-PG1 (60) or all-PG2 (55), and combos delivered 218 legs in 30 days. Item 4 let a code keep any seller among the two cheapest, which scattered the cheapest sellers across PG1 and PG2 by denomination, so neither family's combos came out cheapest. Now assignment runs in PG order: PG1 takes the cheapest seller that can serve, then PG2 the cheapest of the rest. A seller tied on price with the best stays, so ties don't churn. An inverted pair is swapped: PG1 `cheaper`, PG2 `pair_order`, a deliberate move to the second seller. Item 4's reasoning about a single code no longer applies. With PG1 on the cheapest, the per-code saving estimate (decision 19) counts the sales where they happen; no per-pair formula is needed.
    **Saving a swap (for Phase 2).** An inverted pair is a cycle: PG1 wants PG2's seller and PG2 wants PG1's, and the panel refuses one seller on both codes (HTTP 422, item 8). It is saved in three steps: PG2 → a third seller (the cheapest other one that can serve, since orders can reach PG2 in those seconds), PG1 → its new seller, PG2 → its new seller. Run #4 found this was not handled. With no third seller PG2 can stand on, the swap can't be saved: the Dry run reports PG1 as `swap_needs_third_seller` and leaves the pair as it is. The founder's PC script left inverted pairs alone, which also avoided this.
    **A pair where PG1 would take the only seller PG2 holds, and PG2 has nowhere else to go,** is left as it is too, since the panel would refuse it.

**How this was checked.** With the panel unchanged since run #3 (the founder runs no PC script), Claude read all 1,589 seller lists again in the founder's Chrome (GET only) and re-implemented the rules independently in the browser. The old rules gave 151 of run #3's 153 decisions exactly; the other two came from panel changes since. Under the revised rules, 551 of the 619 pairs where both codes are ours match the founder's script exactly, 55 differ only in which code holds which of the two sellers (item 4), and one differs because its seller is in its cutoff (decision 1). The panel answers an invalid session with 302 to `/login` on a page and 401 on the API, which the client already reports as an expired session.

**Open, for the founder before Live (decision 7).** Prices move by tens of rupiah between reads: AgenH2H changed several prices within the 30 minutes of the browser read. So the panel price and the hourly price list rarely match exactly. Run #3 had 70 mismatches, 51 of them within Rp100. Decision 7's "Live is not turned on while they differ" needs a tolerance before it can ever pass. To be set from a week of Dry runs.

### 2026-11-28 addendum — the session renews itself; Digiflazz allows automated use

**What went wrong.** Decision 8 said three runs a day keep the sliding 48-hour session alive. On prod it ran out about 48 hours after each paste anyway (runs #10–#11 on 2026-11-25 and #19 on 2026-11-27, all HTTP 401 from the API), although runs had read the panel every 4 to 13 hours. The panel does slide: every page answers with fresh `laravel_token`, session and `XSRF-TOKEN` cookies, each `Max-Age=172800` (read live from prod, GET only, 2026-11-28). `PanelClient` sent the pasted cookie unchanged and dropped those renewals, so the encrypted `laravel_token` it carried expired 48 hours after the founder's login.

**Decision.**
1. `PanelClient` keeps the cookies the panel sets, as a browser does: a renewed cookie replaces the old one for every later call in the run, and a cookie set to expire is dropped. One host and path `/`, so a name-to-value map is the whole jar.
2. After a run, the optimizer stores the renewed cookie in `api_config` (encrypted, still write-only on the page). A stopped run stores it too, since its pages renewed the session; a `session_expired` run stores nothing.
3. The store is compare-and-set under a row lock: it writes only while the stored cookie is still the one the run started with, so a cookie the founder pastes during a run is never overwritten.

**Rationale.** The fix sits in the one client every run goes through (scheduled, Run now, and Phase 2's saves later), so no caller needs its own refresh. A separate keep-alive task was rejected: the three runs already read the panel, they only had to keep what it sends. A re-paste is now needed only when no run reaches the panel for 48 hours, or Digiflazz ends the session. Whether the `remember_web_…` cookie would also log a dead session back in is not proven, so nothing relies on it.

**S4 answered (founder, 2026-11-28).** Digiflazz allows automated use of the buyer panel as long as it does not call too fast. The client's pace (one call per 500 ms or more, backing off 5, 15 and 45 s on a 429; a run is about 1,263 calls in 17 minutes, three runs a day) stays as it is, and is not raised without asking Digiflazz.

**Founder, 2026-11-28, for Phase 2.** The optimizer's purpose is a routine that keeps every SKU on an available seller, cheapest first, and takes the PC script off the founder's hands. PUBG Mobile starts on Auto; the founder sets a Trusted list on `/middleware/seller-optimizer` (built in Phase 1) if cheap PUBG sellers fail. Before Live, decision 7's tolerance still has to be set. Run #21's 54 mismatches: 37 within Rp100 (sellers moving prices between the hourly sync and the read), and 9 over Rp2,000 that are not price moves: every `MCGG_MY_*_PG1` on AgenH2H com shows a round panel price (Rp40,000 … Rp2,000,000) about 10% over the price list, in all 15 runs, with no sales. The Phase 2 grill explains that one before it trusts panel prices.

**Consequence to track.** After release, the stored cookie should change after every run and no run should end `session_expired` past 48 hours from the last paste. If one does, the session is not renewed the way it was read on 2026-11-28.

### 2026-11-29 addendum — Phase 2 (Live): grilled, stress-tested, code-traced, built

**Status:** Accepted, 2026-11-29. The founder asked to go on to Live (2026-11-28 addendum). Grilled with the founder in Malay (Q1–Q14), then stress-tested against the code (S1–S7) and code-traced (money path). Built on `feature/seller-optimizer-live`.

**Facts found first (prod, read-only, 2026-11-29).**
- The panel price is what Digiflazz charges. Both orders placed near a recorded mismatch (`MLBB_MY_345_PG1`, panel Rp100,735, price list Rp100,706) were charged Rp100,735.
- The 9 large mismatches of 2026-11-28 (`MCGG_MY_*_PG1`, AgenH2H com) were a real price rise: the snapshot shows Rp36,4xx until 04:33 UTC, Rp40,000 from 11:05, and the price list followed at the 16:00 sync.
- The save payload, from the panel's public bundle (`selectSeller` in chunk 41): the product row as listed, its seller fields replaced by the chosen seller SKU's row (`seller`, `seller_sku_id` = `id`, `seller_sku_id_int` = `id_int`, `seller_connection_type` = `connectionType`, `seller_sku_code`, `seller_sku_desc` = `deskripsi`, `price`, `stock`, `unlimited_stock`, `seller_details`, `status_sellerSku`, `faktur`, `start_cut_off`, `end_cut_off`, `multi` (false for a jabber seller), `multi_counter`), `change: true`, POSTed as `{products: [row]}` to `update/multiple`.
- `max_price` ("Harga Max") is empty on all 1,589 rows, so it limits nothing; the payload passes it through untouched.
- Volume: MLBB Malaysia, PUBG Mobile Global and MLBB Indonesia carried 683 of 810 Digiflazz orders in 30 days (84%), with 51 switches in run #22.

**Decisions (founder).**
1. **Q1, revises decision 7's gate.** "Live is not turned on while the prices differ" is dropped: it could never pass, and the panel price is the true one. Mismatches stay a report on the page.
2. **Q2, revises decision 7's cost path.** The optimizer writes no cost. After a Live run that saved anything, it queues the ordinary full price sync (`SyncSupplierPricesJob`, the same dispatch as the hourly schedule and the Sync now button). Package cost keeps one writer and ADR-138 applies unchanged: a rise at once, a drop of 30% or more held 24 hours (selling at the old, higher cost), the mass breaker as is. ADR-138's exemption for the optimizer is withdrawn. Gap: the minutes until the sync runs, for rises only (run #21's rises: −RM2.21 a month); every order's profit is recomputed from its real cost anyway (ADR-111).
3. **Q3.** Live starts with MLBB Malaysia, MLBB Indonesia and PUBG Mobile Global on Auto.
4. **Q4, revises decision 11.** One code per save call. A 422 marks that code `rejected` and the run goes on; any other unexpected answer still stops the run.
5. **Q5.** After its saves, the run reads the product list again; a save counts (`accepted`) only when the code is on the chosen seller SKU, otherwise `not_applied`.
6. **Q6, revises decision 14.** Email only when the founder has something to do: session expired, run stopped, a cost rise, a save refused or not applied, the time budget hit. Normal runs are on the page.
7. **Q7.** No seller failure report yet; the founder moves a game to a Trusted list if its cheap sellers fail. The reliability score stays a later step.
8. **Q8, Q14.** The first Live run is a Run now in daytime with the founder watching, after the cookie renewal has proven itself on prod.
9. **Q9.** Run now runs in the current mode (a Dry run when Off). It saves only when queued in Live and the mode is still Live when it starts.
10. **Q10, revises decision 2's "Manual: never touched".** A Manual game, and a Trusted list with no seller, is still read and reported as Auto would decide it (outcome `dry_run`), never saved. The read count is what Dry run reads today.
11. **Q11.** For an Auto game the founder stops the PC script and hand changes (decision 23) and pins a SKU to keep a hand-picked seller.
12. **Q12.** No undo; the run's drill-down shows each code's old seller.
13. **Q13, revises decision 17 and addendum item 6.** A game with no policy row is Manual (`SellerChoice::DEFAULT_POLICY`, read through `policyFor()` by the optimizer and the page; choosing the default deletes the row).

**Stress test (S1–S7), each built.**
- S1: each save reads that code's seller list again and sends that fresh row; a seller SKU that is gone, can't serve or now costs more than decided is `stale`, not saved.
- S2: a run stops saving 45 minutes after it started (`SAVE_BUDGET_MINUTES`), inside the 60-minute lock, so two runs never save at once; the rest is `deferred`.
- S3: the default policy has one source (decision 13 above).
- S4: each alert kind goes out at most once per Malaysia day (an atomic cache claim).
- S5: a failed step in a swap leaves the pair for the next run to finish; the codes are reported.
- S6: GET and POST share one paced, backed-off request path.
- S7: a run records `estimated_monthly_saving_sen` (every suggestion) and `saved_monthly_saving_sen` (accepted saves, Live only); the page shows both.

**How a product is saved (`SellerSaver`).** A code is saved once no other code of the product holds its target. A target held by a code that won't move (failed, pinned, not ours) can't be freed: `stale`. When every pending target is held by another pending code (an inverted pair), the last code stands on a third seller (cheapest that can serve and that no code holds or wants), then the others move. Outcomes: `dry_run`, `saved` (taken, not yet read back), `accepted`, `rejected`, `stale`, `not_applied`, `deferred`. Two new nullable columns: `digiflazz_seller_decisions.to_seller_sku_id`, `digiflazz_seller_runs.saved_monthly_saving_sen`.

**Money code trace.** Package cost: one writer, `PackageCostService` through the price sync; the optimizer only queues the sync, on the one-worker `price-sync` lane, so syncs never overlap. Every pricing basis (Standard, Member, Affiliate tier, Reseller wallet) reads the stored cost at order time and follows after the sync. An order in flight across a switch is reconciled by `real_cost_price_sen` (ADR-111), and a Pending order re-sent with the same reference replays Digiflazz's stored result. No combo, voucher, ledger or wallet path is touched.

**Consequence to track.**
- The first Live run: the read-back marks the saves `accepted`, and the sync after it brings the price list (and so package cost) to the new seller's price. If the price list lags the seller change, Q2 is revisited.
- Whether a refused save leaves any trace in the panel's "Perubahan belum disimpan" state for the founder's own browser (the script's old problem).

### 2026-12-10 addendum — the panel calls go through Chrome in the founder's browser (Chrome relay)

**Status:** Accepted, 2026-12-10. Grilled with the founder in Malay (Q1–Q16), then stress-tested (S1–S12). PRD §16 item 219.

**What changed.** Since 2026-12-09 `member.digiflazz.com` sits behind a Cloudflare challenge (`cf-mitigated: challenge`, HTTP 403). Runs 61–63 stopped at the product page with 0 SKUs read. The official API (`api.digiflazz.com`) is unaffected. Digiflazz support (2026-12-10) has no API for seller choice and cannot whitelist our server IP for the panel; they suggested using Chrome. A test the same day ran Google's `chrome-headless-shell` (v160) on the prod box, with no session and no disguise: the page was "Just a moment..." with a Turnstile widget. A real Chrome on the founder's home connection passes. Getting past the check by any other means (a solved Turnstile, a borrowed `cf_clearance`, a browser-imitating HTTP client) is not done.

**Decision.**
1. **Q1: the server still drives the run; a Chrome extension relays its panel calls.** `SellerOptimizer`, `SellerChoice` and `SellerSaver` are unchanged. `PanelClient` sends each call through `PanelRelay`; the extension (`seller-relay-extension/`, Manifest V3, plain JavaScript, no build step and no dependency, S5) fetches it inside a pinned `member.digiflazz.com` tab of the founder's own Chrome and posts the answer back. Pace and back-off stay in `PanelClient` (S4 of 2026-11-28 is unchanged).
2. **Q2: the extension allows only the optimizer's calls**, written in its own code, never sent by the server: `GET /buyer-area/product`, `GET /api/v1/buyer/product/…` and `POST /api/v1/buyer/product/update/multiple`. Anything else is refused there. A test fails CI when a path `PanelClient` calls is missing from that list (S3).
3. **Q3: Chrome runs on the founder's home PC, woken by Windows Task Scheduler for each run, and a laptop can stand in.** One extension per computer; a run is served by one Chrome only (the run records `relay_device_id`). If the PC misses runs, a small always-on machine at home replaces it.
4. **Q6, Q12, S2: one path for every run.** The schedule (06:00, 19:00, 23:00 MYT, Q14) and Run now both only queue a run (`SellerOptimizer::queueRun()`). The per-minute task starts the oldest queued run when a Chrome is online and ready. A run still queued after 3 hours is closed (`stopped`, "No Chrome came online within 3 hours") and alerts. A running run past 60 minutes is closed as before. Revises the 2026-11-23 addendum's items 1 and 9: no long PHP process waits for Chrome.
5. **Q7: each computer has its own token**, made on `/middleware/seller-optimizer`, shown once, stored as a SHA-256 hash (`digiflazz_relay_devices`), deletable there. The relay endpoint is rate-limited per IP.
6. **Q8, S7: the tab, the session and Cloudflare.** The extension keeps its own pinned panel tab and reports its state (`ready`, `login`, `challenge`). Fetches use `redirect: 'manual'`, so a redirect to `/login` is still an expired session. A 403 with `cf-mitigated` reloads the tab once; if it is still challenged, the run stops as `session_expired` and the founder is told to open Chrome and pass the check by hand. The extension never solves a Turnstile.
7. **Q9: the pasted cookie is removed.** The session lives in the founder's Chrome only. `panel_session_cookie`, the cookie field on the page, `PanelClient`'s cookie jar and the 2026-11-28 renewal store are deleted. There is no server-direct fallback: Cloudflare closed it. This revises decision 8 and the 2026-11-28 addendum's decisions 1–3.
8. **Q11: Chrome gone mid-run.** The server waits up to 2 minutes for each answer, then stops the run ("Chrome stopped answering"). A half-finished swap is finished by the next run (Phase 2 S5).
9. **Q13: a separate Chrome profile** ("PekanGame Bot") holds the extension and the panel login, as decision 8 always had it.
10. **Q15, S4: status and alerts.** The page lists each Chrome: name, last seen, state and extension version, with "outdated" when the version is not the one the server expects. New alert kinds, each at most once per Malaysia day: no Chrome online (a queued run expired), Chrome needs a login or a click, Chrome disconnected. "Session expired" now says to log in inside Chrome.
11. **Q16: rollout.** Install, then a Run now in Dry run with the founder watching, compared with run #60 (the last good run, 2026-12-08). Then Live, first run in daytime.

**Stress test (S1–S12), recorded.**
- S1: one seam: `PanelClient` takes the relay; tests swap in an HTTP-backed relay, so the existing `Http::fake` panel fakes keep working.
- S6: a Manifest V3 service worker sleeps after 30 s idle. `chrome.alarms` polls every 30 s between runs; during a run the traffic keeps it awake; if it dies anyway, decision 8 catches it.
- S8: the relay adds about 0.2–0.4 s per call, so the longest run (29 min) becomes about 37 min: inside the 45-minute save budget and the 60-minute lock. Measured on the first Dry run.
- S9: Windows wake timers can be off; checked at setup and over the first days.
- S10: no long poll holds a PHP-FPM worker between runs (one short request every 30 s); during a run at most one of the 20 workers waits a few seconds at a time.
- S11: requests and answers live in the cache (Redis on prod) for minutes; devices in one small table, `last_seen_at` written at most once a minute.
- S12: the Digiflazz session cookie is no longer stored on the server at all.

**Money.** No money path changes: the relay changes how a call reaches the panel, not what is decided or saved. Package cost still has one writer, the price sync queued after a Live run (Phase 2 Q2).

**Consequence to track.**
- The first Dry run through Chrome reads as many SKUs as run #60 (1,261) and takes under 45 minutes.
- Runs missed for "No Chrome came online" over the first two weeks: if more than a few, the always-on machine (decision 3).
- Whether Cloudflare challenges the founder's Chrome during runs; if it does often, the relay is not workable and the optimizer is retired.

### 2026-12-11 addendum — a relayed call is kept until it is answered

**Status:** Accepted, 2026-12-11. Agreed with the founder in Malay after the first Dry runs through Chrome. PRD §16 item 219.

**What happened.** The founder installed the extension on a MacBook (device 1, v1.0.0). Dry runs 65, 66 and 67 each stopped with "Chrome stopped answering for 120 seconds" after 150, 87 and 15 SKUs. Run 67 ran with DevTools open on the service worker, which keeps it alive, so a worker stopped by Chrome is not the only cause. The extension kept polling and reported `ready` throughout; prod logs had no error. The extension's status line was rewritten by every poll, so the error that broke its loop was lost.

**Cause.** The server handed a call out once (`Cache::pull`). If anything ended the extension's loop between taking a call and posting its answer (the panel tab reloading, a failed `executeScript`, a network blip on the answer's post, the worker stopped), the call was gone. The loop came back within 30 s on its alarm and polled with no answer, and the run waited 120 s for an answer that could not come. The 2026-12-10 addendum's decision 8 also said "the next run carries on". In fact a stopped run's successor reads every SKU again from the first, so a run broken every few minutes would never reach the end of the 1,261 SKUs.

**Decision.**
1. **A call stays until its answer arrives.** The poll reads the call (`Cache::get`) instead of taking it. A poll carrying the answer to the current call withdraws it before storing the answer; `PanelRelay` queues the next call only after reading that answer, so the call withdrawn is always the one answered. An answer whose id is not the current call (a repeat) withdraws nothing. There is no timer: the extension works one call at a time, so a poll without an answer means it is not working on one, and the same call is handed out again.
2. **The extension never runs an answered call twice.** Its last answer is kept in `chrome.storage.session` (it outlives a stopped worker). It is re-sent first when the loop restarts, and a call whose id it has already answered gets that stored answer, not a second fetch. The one write, a seller save, is therefore not repeated, except when the worker stops during the save's fetch itself, before its answer is stored. That case is rare. The re-run then saves the same seller onto the same code; if the panel answers 422, the switch is recorded REJECTED although it was applied, and the next run reads it as already on that seller. Money is unaffected: package cost follows the price sync, not the decision row.
3. **The extension recovers at once.** A failed post of a poll is retried after 1, 2, 4 and 8 s. A loop that breaks mid-run starts again after 3 s, not at the next 30 s alarm.
4. **Every panel call has a 60 s limit**, and the panel tab is made not discardable (Memory Saver). A call that times out answers status 0 with the reason. `PanelRelay` turns any status-0 answer, a timeout or a call off the allowlist, into a `PanelException` carrying Chrome's reason. Before this, a status-0 answer would have failed to build a response.
5. **The error stays readable.** The extension keeps `lastError` (message and time) apart from the status every poll rewrites, shows it on its options page and logs it to the console.
6. **Only the headers the server reads are relayed** (`content-type`, `cf-mitigated`, `location`), so a long header cannot get an answer refused by the poll's 2,000-character limit.
7. **The stop message says what happens next:** "The next run reads every SKU again from the first; switches already saved stay." This revises decision 8 of the 2026-12-10 addendum.
8. Extension 1.0.1; the server expects it, so a Chrome still on 1.0.0 shows as outdated until **Reload** is pressed in `chrome://extensions`.

**Consequence to track.** The first Dry run on 1.0.1 reaches the end of the SKU list. If runs still stop, `lastError` on the extension's options page names the cause.

### 2026-12-12 addendum — the relay reads an answer before deleting it

**Status:** Accepted, 2026-12-12. Agreed with the founder in Malay after a live trace and a stress test. PRD §16 item 219.

**What happened.** On extension 1.0.1, Dry runs 70–73 still stopped with "Chrome stopped answering for 120 seconds", after 0 to 216 SKUs. The extension's own status log showed it polling every 5 s with no call to take, so Chrome was awake and waiting. A capture of prod Redis during run 73 showed the cause: the poll stored the answer (`SETEX answer:7f343817…` at .399), and 3 ms later the run's wait loop deleted it (`DEL` at .402). The loop used `Cache::pull`, which is a read then a delete, and it deletes after a miss too. An answer stored between the two was wiped, and the run waited for it until the 120 s limit. The same answer reached Redis again after the run had stopped, re-sent by the extension.

**Decision.**
1. **`PanelRelay` deletes an answer only after it has read it** (`Cache::get`, then `Cache::forget` on a hit). Each answer key has one reader, the run waiting on that call's id, so nothing else can be lost between the read and the delete: the only other writer is a repeat of the same answer.
2. **No atomic delete (`GETDEL`) and no new queue.** Either would bypass the Cache layer or reshape the relay for a race that the one-reader rule already closes.
3. **The poll still stores every answer it is sent**, also a repeat of one already read. Storing only the answer to the current call would drop the retry of an answer whose first post died between withdrawing the call and storing the answer, and the run would stop. The cost is one stale answer key, refreshed by the extension's idle re-send of its last answer, about 30 KB.
4. **A stopped run still reads every SKU again from the first** (2026-12-11 addendum, decision 7). Whether a stopped run should be retried at once or resume is decided only if runs still stop after this fix.

**Evidence.** A stress test against Redis, 1,000 calls per version, Chrome answering in 0–250 ms with 10% of answers sent twice: `pull` lost 9 answers, read-then-delete lost none and paired none wrongly. A feature test stores the answer inside the read and fails on `pull`.

**Consequence to track.** A full Dry run through Chrome reaches the end of the SKU list (run #60 read 1,261 SKUs).

### 2026-12-18 addendum — a SKU whose seller is gone gets a new seller

**Status:** Accepted, 2026-12-18. Agreed with the founder in Malay after runs #103–#105 stopped, and stress-tested against the code. PRD §16 item 219.

**What happened.** From 2026-12-18 every run stopped within a minute at the product list: "a row without id, code, product_id, seller, price or status". Read in the founder's Chrome (GET only): four Free Fire Indonesia codes (`FF_ID_3640_PG2`, `FF_ID_4000_PG1`, `FF_ID_7290_PG2`, `FF_ID_9800_PG2`) had a code but seller `-` and price `null`, after their seller withdrew the seller SKU the optimizer had saved (run #97). One such row stopped all 1,260 SKUs.

**Decision.**
1. **`PanelClient` reads that one shape** (seller `-` and price `null`, every other field present) as a SKU with no current seller. Any other incomplete row still stops the run (decision 11).
2. **The choice treats it as `current_unavailable`** and moves it to a seller under the usual rules (Auto and Trusted list save; Manual reports only).
3. **The rise cap is measured from the last price sync's price for the SKU** (`supplier_products.raw_price`), since the panel has none. With no such price the SKU is skipped as `no_reference_price`: no seller is bought at a rise we can't measure. Found by the stress test: a missing price read as 0 would refuse every seller through the cap.
4. **No panel price check for it**: there is no panel price to compare.
5. **No minimum saving for a switch** (founder): a switch costs one panel call, and runs happen three times a day.

**Consequence to track.** A run reaches the end when a seller withdraws a SKU, and that SKU's switch shows reason `current_unavailable` from seller `-`.

### 2026-12-19 addendum — a passing panel 5xx on a read is retried

**Context.** Run #109 (prod, 2026-12-19) stopped 450 SKUs in because the panel answered HTTP 500 for one seller list (`/api/v1/buyer/product/seller/pVmM1X`). The same read answered 200 three times in a row minutes later (checked through the founder's Chrome), so the panel had a passing fault and the run lost the remaining SKUs for it.

**Decision.** A read (`GET`) that answers 5xx gets the same back-off as a 429 (S4: 5, 15 and 45 s), then stops the run as before if it still fails. A save (`POST`) is never repeated on a 5xx, because the panel may already have taken it; it still stops the run.

**Consequence to track.** A panel outage now holds a run up to about a minute per read before it stops; the stop reason is unchanged.

### 2027-01-01 addendum — every SKU switched on in the panel is optimized

**Status:** Accepted, 2027-01-01. The founder's rule, in Malay: as long as a SKU's **Status** switch is ON in the Digiflazz buyer panel, the optimizer checks it and moves it to the two cheapest sellers.

**What happened.** The founder saw `MLBB_MY_TP_PG1` (Twilight Pass) ON in the panel and still on a seller in trouble. We have no package for it, so decision 3 left it out. On prod that day 185 SKUs were ON in the panel and never read: SKUs with no package (Twilight Pass among them) and SKUs whose package an admin switched off. Run #164 read 1,139.

**Decision.**
1. **Revises decision 3 and the 2026-11-23 addendum (scope).** The panel's own switch is the only condition. Whether a package exists, and whether it is on sale, no longer matters. A SKU switched off in the panel is still not touched.
2. **Revises Q13: a game with no policy row is Auto.** Otherwise a game with no row, or a SKU with no game, would be read and never saved. Manual and Trusted list are still the founder's choice per game, now stored as a row. All 37 games with a policy on prod were already Auto.
3. **Within a pair, a code we sell chooses first**, then PG1 before PG2 (item 14). Without this, a PG1 that is not on sale would take the cheapest seller and make the PG2 we do sell dearer. Six pairs on prod mix the two.
4. **Unchanged:** a seller that can't serve is never chosen (decision 1), the rise cap (decision 22), pins (decision 15), one seller per pair code, no minimum saving.

**Money.** The optimizer still writes no money column. A SKU with no package has no cost to change; an admin-off package keeps its state, since only `supplier_sync` packages are resold (ADR-147).

**Consequence to track.** A run reads about 1,320 SKUs instead of 1,139. Runs on prod take about 1 s per SKU read and 1.7 s per save (30 minutes at most so far), so the heaviest expected run is about 38 minutes, inside the 45-minute save budget. If the panel list keeps growing, read one seller list per pair instead of one per code: on 2027-01-01 both codes of 600 of 615 pairs had the same stored list. The first Live run after release saves more than usual.

### 2027-01-01 addendum (run scope) — Run now for one category or one game

**Status:** Accepted, 2027-01-01. Asked for by the founder, who chose Digiflazz's grouping over our catalog's: a package off here today may be on tomorrow, and a SKU may have no package at all.

**Decision.**
1. **Run now takes an optional scope:** nothing (every SKU), a category ("MOBILE LEGENDS") or one game in it ("MOBILE LEGENDS — Malaysia"). The scope is the Digiflazz group label the price sync already stores (`supplier_products.group_label`), kept on the run (`digiflazz_seller_runs.scope`).
2. **The scope only filters which products a run reads.** The seller rules, the save, the read-back and the price sync are the same code. A PG1/PG2 pair is taken or left whole.
3. **The schedule always covers every SKU.** It queues behind a narrowed run instead of being dropped for it; runs still go one at a time.
4. A SKU added in the panel since the last price sync has no label yet: only a full run reads it.
