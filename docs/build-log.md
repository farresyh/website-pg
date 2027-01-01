# PekanGame — Build Log

> The running chronological record of what shipped, when, and why — every
> session, the bugs hit along the way, and the live-verification notes.
> Moved out of `prd.md` §14 on 2026-09-11 once it outgrew the spec doc.
>
> **This file is append-only history.** Current per-feature status lives in
> `prd.md` §15; the live backlog is `prd.md` §16; decision rationale is the
> ADR log (`adr.md` index → `adr/`). **Everything before 2026-11-20** lives verbatim in
> [`build-log-archive.md`](./build-log-archive.md): the foundation build, the
> old §14 table and PrimeReact tracker, and the production-era entries
> 2026-09-01 → 11-19 (moved in twelve passes, the last on 2026-12-06) to keep
> this file quick to read at session start.

---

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

## 2026-12-06 — Docs audit, step 3: PRD §16 regrouped, contradictions fixed, old entries archived

**Why.** The audit found §16's "Next up" and its Details out of step: group A ("buildable now") held only items waiting on a trigger or the founder; item 189's trigger had fired and its decision was made; items 209, 187, 186, 212 and 203 said one thing in Next up and another in Details; 31 "Recently closed" items were over 30 days old; `build-log.md` was 4,000 lines.

**Changed.**
- §16 Next up rewritten, one or two sentences per item, regrouped by what each actually waits on. Group A is empty and says so. 203, 85, 158, 206 and 11 are founder actions; 212 (PR 3b, first HitPay payout), 202, 195, 178, 187 and the rest wait on triggers. Item 189 closed (HitPay chosen and live; Curlec's leftover goes with item 214).
- Details: 187, 212 and 203 cut to current state plus what is open (203's launch checklist as a tick list, now including the PekanClip security review); 186 records the founder's 2026-11-17 decision and the Synostore chain; 11 is about Sentry, not the uptime monitor; 150 loses its old trigger; 158 says the post-#836 gate check is unrecorded; 162 gains step −1 (a new Gamevion key); 209 records the 2026-12-05 vendor checks; parked 117 no longer says CHIP is the one gateway.
- Moved verbatim to `build-log-archive.md`: this file's 2026-11-05 → 11-19 entries ("Twelfth archive move") and §16's Recently closed items from 2026-10-27 to 2026-11-05. Headers and pointers in both files, `prd.md` and `AGENTS.md` updated.

**Flagged, not done here.** Two trigger checks are due with no result recorded: item 195's Pulse check (2026-12-03) and item 202's flap-churn review (2026-12-06). Item 108's trigger needs the founder to restate or act on it.

## 2026-12-06 — Docs audit, step 4: ADR log hygiene

**Why.** The audit's ADR pass found the index mechanically sound but its meaning drifted: in-force ADRs that later ADRs had replaced or narrowed, build status in about 30 titles and three banners, ten Standing rows over the 250-character rule, and banners behind their own latest addendum.

**Changed.**
- Standings: ADR-012 Partly superseded (ADR-038, ADR-104); ADR-011 narrowed (ADR-027 member OTP, reused by ADR-068 and ADR-141); ADR-010 names the Redis container (ADR-048); ADR-085 reserved number subsumed by ADR-133; ADR-024 says "the gateway", not CHIP; ADR-037 and ADR-084 banners caught up with their addenda (no staging server; one `Order` schema).
- Build status removed from 30 ADR titles ("(built …)", "BUILT + LIVE", "design only") and from the ADR-146/147/148 banners; the index rule already forbade it.
- Ten index Standing rows cut to ≤250 characters (015, 061, 072, 083, 102, 104, 137, 140, 141, 148).
- ADR-083 gets a "Current decisions" list under its banner, compiled from the addenda (its banner had become a 2,000-character run-on).
- `adr.md` rules: build notes go to the build-log, an addendum only when a decision changes; the old `**Addendum, …**` form counts the same; before ADR-072 "Reseller" means today's Affiliate.

**Not done.** ADR-139 keeps its numbered decisions as they are (they are already readable). Code comments still naming Xendit (`PaymentStatus.php`, `OrderFulfillmentService.php`) are code, outside this docs pass.

## 2026-12-06 — Docs audit, steps 5 and 6: three new `check-docs` checks; memory trimmed

**Why.** Every drift the audit found passed `check-docs`, because it checked structure only. Three cheap checks would have caught most of it: a stale §14 release line (it said #955 three releases after), a deleted class still named in the security checklist (`ChipWebhookController`), and a new gateway missing from `backend/AGENTS.md` (HitPay).

**Built** (`scripts/check-docs.mjs`, each with a self-test; a deliberate break of each was caught, then reverted):
- §14's "Latest release … PR #N" must equal origin/main's last `…/staging` merge. The `docs-check` job now fetches `main` (depth 30).
- Every backticked `…Controller` / `Service` / `Gateway` / `Adapter` / `Test` name in `AGENTS.md`, `backend/AGENTS.md`, `reseller/AGENTS.md` and `foundation-security.md` must exist as a `.php` file under `backend/`.
- Every `Services/Payment/<Name>/<Name>Gateway.php` (not the fake) must be named in `backend/AGENTS.md`.
- `AGENTS.md` step 7 lists them and says plainly that no check reads meaning; an audit still does.
- `ci.yml`: the Playwright comment no longer says "3 golden-path tests" or `build-and-push`.

**Memory (outside the repo).** `project_current_state` (32 KB of LATEST-N entries) and the PekanClip memory (19 KB build diary, still saying "NOT released") rewritten as short pointers; three stale descriptions fixed. Two facts found only in memory moved into PRD §16: HitPay confirmed no Reserve is held (2026-12-05), and the founder ticks Payout Created on the HitPay webhook before item 212 PR 3b; item 200 gains the review of PG1 seller @csrapidreloads (two late failures, 2026-12-01 and 12-02).

**Seen during the audit.** On 2026-12-06 GitHub refused to start CI jobs ("recent account payments have failed"); the founder fixed billing and the re-runs passed.

## 2026-12-06 — Trigger checks: item 195 fired (resize MySQL), item 202 reviewed (no change); 8 automatic failovers found

**Why.** Both checks were overdue (195 due 2026-12-03, 202 due 2026-12-06). All read-only on prod.

**Item 195 (ADR-144).** MySQL uptime 34 days (no restart). Pulse's 7-day window holds 11 queries over 1 s on tables under 100 rows (7 since 2026-12-03): primary-key or tiny-table reads of `affiliates`, `affiliate_domains`, `suppliers`, `sessions` and `games` at 1.0–2.6 s, often several in the same second, which is a database-wide pause rather than one bad query. Only one sits inside a nightly backup run. Trigger (c) has fired, so per ADR-144 the cluster goes to 2 GiB with no further grill. The resize is the founder's, in the DigitalOcean console, at a quiet hour (04:00–06:00 MYT). The same check: Pulse's weekly entries 31,304 (−86% from 217k, as ADR-144 expected); backup #144 restored every table, `excluded_tables_absent` empty.

**Item 202 (ADR-147).** In the 14 days since release: 3,313 switch-offs, 101 packages off 10+ times (mostly MLBB Malaysia, PUBG Mobile Global, MLBB Philippines, Where Winds Meet). No on-span under 15 minutes (median on 8 h, median off 2.5 h), so they are real supplier outages, not flicker; 1 of 438 paid orders on those packages failed. Daily `supplier_sync` switch-offs fell from ~200 to under 75 from 2026-12-03. Decision recorded: `resale_min_wait_minutes` stays 0.

**Found.** PRD §14 still listed "the first automatic failover" as not yet seen. Prod has 8 (2026-11-25 to 12-03, all storefront, PG1 → PG2): 6 delivered, 1 delivered after an admin resend, 1 (PG-FXCBXLJY95IB) failed and was compensated with a customer-cash voucher. §14, §15 and §16 corrected; only the first rc 58 hold is still unseen.

## 2026-12-06 — Managed MySQL resized to 2 GiB (item 195 closed, ADR-144 2026-12-06 addendum)

**What ran (founder, DigitalOcean console).** `topup-prod-mysql` resized from Basic Regular 1 vCPU / 1 GB ($15.15 a month) to 1 vCPU / 2 GB (30 GiB storage minimum, about $30.45 a month). The first Save did not take effect (a read-only check right after still showed the old node: uptime 34 days, buffer pool 32 MB); after the console showed green again, the switch had happened.

**Before / after (read-only).**
- Before: host `topup-prod-mysql-2`, uptime 2,943,834 s, `innodb_buffer_pool_size` 32 MB.
- After (18:39 UTC 2026-12-05 = 02:39 MYT 2026-12-06): host `topup-prod-mysql-3`, uptime 55 s, buffer pool 256 MB; `/api/health` ok on every check.
- The switch: 30 `SQLSTATE[HY000] [2002] Connection refused` errors in `laravel.log` between 18:38:32 and 18:38:39 UTC (about 8 s). No order was created in that window, no failed job in the hour, no paid order stuck in processing or pending.

**Follow-up.** Pulse should show no query over 1 s on a tiny table from now on; if one appears, it is worth a look (trigger (a) and (b) still stand for the 2 GiB node).

## 2026-12-06 — ADR-116 addendum: order payment receipt by email at Paid (design; PRD §16 item 217)

**Why.** The founder found that CHIP emails every payer through a portal toggle, while a HitPay (Touch 'n Go) buyer gets nothing, and wanted one receipt for every gateway in the buyer's brand. While checking, a brand audit of every `PlunkMailer` email found the content of the four customer emails correct per brand, but the sender name fixed at "PekanGame" for every brand (OhahaStore and SabiqMarket customers received 28 OTPs in 30 days from "PekanGame").

**Decided.** Grill Q1–Q30, then a three-layer stress test (trigger, content, operations) before writing the addendum. The test changed four decisions: the receipt gets its own table instead of the WhatsApp outbox; the product name comes from the `product_name` snapshot; the payment method from `payment_methods.label`; savings shown as labels only. It also found the Plunk free tier (1,000 emails a month for every kind) would be exceeded and block OTP, and that `pekangame.com` has no DMARC record; both are now switch-on prerequisites. Design only; nothing built.

## 2026-12-06 — Item 217 PR 1: customer emails in the brand's name, one retry model, one order-status link builder (ADR-116 second addendum)

**Why.** The order payment receipt (item 217) needs these first; the founder asked for a second stress test before any code and chose one PR for the addendum and PR 1.

**Stress test (read-only prod, Plunk docs).** Confirmed the two storefront Paid writers (`applyPaid`, `settleWithVoucher`) are the only ones, `OrderFactory` is the only writer of the receipt's money columns, and `final_amount = selling_price − voucher_discount + transaction_fee` holds on all 1,430 Paid storefront orders (0 exceptions, 25 voucher full covers, 62 with a promo). Found five gaps, recorded as ADR-116's 2026-12-06 second addendum: Plunk answers a reused `Idempotency-Key` with 409 even after its own 5xx (A); a lost dispatch lost the receipt silently (B); the retry model was copied per job and decision 14 misstated which jobs dropped failures (C); the affiliate-edited sender name was unsanitised (D); the checkout redirect must keep the request origin, not the canonical one (E). Also: the WhatsApp order card read the live package name (F).

**Built (`feature/item-217-pr1-email-seam`).**
- `PlunkMailer::send()`/`sendView()` take an optional sender name, cleaned to one line of at most 64 characters; OTP, membership receipt, reminder and Night Market pass the brand's name. Partner and admin email stay "PekanGame".
- `App\Jobs\Concerns\RetriesCustomerEmail`: 4 tries at 60/300/900 s, `markEmailFailed()` hook, one Email alert per job class per hour. The membership receipt no longer swallows a failure; the reminder's `failed()` became its hook; Night Market alerts.
- `BrandIdentity::orderStatusUrl()` / `orderStatusUrlAt()`: the WhatsApp joki progress line, the order card's review link and the checkout return URL use it (checkout with the request's origin).
- `Order::publicProductName()`: the snapshot `product_name`, live package name only as a fallback; read by `TrackOrderController::customerSafePayload()` and `OrderStatusCard`.

**Verified.** New tests: `RetriesCustomerEmailTest` (schedule on all three jobs, receipt failure thrown, alert once per hour), the sender name default and cleaning, the track-order snapshot after a package rename, the link builder. Receipt preview rendered with the real mail theme and production brand logos for review (outside the repo).

**Gotcha.** The membership receipt's old log-and-drop hid that two concurrency tests (`MembershipFeeRecordConcurrencyTest`, `MembershipCheckoutWebhookReconcileConcurrencyTest`) ran the receipt inline in their subprocesses (inherited `QUEUE_CONNECTION=sync`) and called the real Plunk API with a blank key on every CI run (401). Once the job rethrew, CI's `backend-concurrency` failed. Their subprocesses now queue to `database` like the other race tests, so no subprocess reaches Plunk. Two fast-suite tests that ran it inline now fake the job.

**Production write (founder's go-ahead in chat, 2026-12-06).** Added the DMARC record for `pekangame.com` in Cloudflare (DNS → Records, through the founder's browser): `TXT _dmarc` = `v=DMARC1; p=none; rua=mailto:business@pekangame.com`, TTL Auto. Before: no `_dmarc.pekangame.com` record (`dig @1.1.1.1` empty; `pekangame.space` already had its own, `p=quarantine`). After: `dig @1.1.1.1` and `@8.8.8.8` both return the record. `p=none` only reports: it changes nothing for Plunk (SES DKIM on `pekangame.com`) or Zoho mail. Raise to `quarantine` once a few weeks of reports show both pass. The founder also told the resellers and moved Plunk off the free tier, so every item-217 pre-switch step is done.

## 2026-12-06 — Item 217 PR 2: the order payment receipt email (ADR-116 2026-12-06 addenda), switched off

**Built (`feature/item-217-pr2-order-payment-receipt`).**
- Migration `2026_12_06_100000`: `order_payment_receipts` (one per order, `order_id` unique; email, `after_failure`, status, attempts, error, sent_at) and `platform_settings.payment_receipt_email_enabled` (default off).
- `CustomerNotificationService::orderPaymentReceipt()`: called with the locked order inside both Paid transactions (`applyPaid` on Fulfilling and FlaggedForReview, `settleWithVoucher`); scope = `inScope()` + an email + the switch; `insertOrIgnore` the `queued` row, then `DB::afterCommit` dispatch inside a try/catch that only logs.
- `SendOrderPaymentReceiptJob` (`RetriesCustomerEmail`, unique per receipt, `default` lane): sends in the brand's name with `Idempotency-Key: order-payment-receipt:<order number>`; `PlunkMailer` treats 409 as accepted when a key was sent.
- `OrderPaymentReceiptMessage`: subject, lines (`amountLines()`, the sum test), snapshot product (joki ranks), masked player label with Markdown escaped, `payment_methods.label` or "Voucher", the shared order-status link, the CS WhatsApp prefill the order page uses, seller block or collector line. Template `emails.order-payment-receipt`.
- `app:redispatch-order-payment-receipts`, every 10 minutes (ROUTINE `order-payment-receipt-sweep`): re-queues a `queued` row untouched for 30 minutes (ADR-116 third addendum: 10 was shorter than the retries).
- Admin: the order page's Payment Receipt card (status, email, sent time or error); Settings → Platform "Order payment receipt email" switch.

**Verified.** `OrderPaymentReceiptTest` (11) and a voucher full-cover test in `CheckoutServiceTest`: one row and one job per order (a repeat answer adds none), amount-only after a failure, nothing out of scope or with the switch off, the sum test on four price shapes, the sent request (subject, brand sender, idempotency key, MYT time, method label, member label, promo line, track link, CS link, seller block), 409 = sent, give-up = failed, third-party collector line and the voucher full-cover wording, Markdown in a player id staying text, the sweep, the admin payload and the switch. Backend 4697/4697; the Paid-path concurrency tests on MySQL; admin `tsc`, lint, tests. A receipt rendered from a real dev-DB order through the real template and screenshotted; it showed the trailing-two-space line breaks had been stripped (Order and Paid on one line), fixed with Markdown backslash breaks.

**Gotcha.** Locally the full backend suite now exhausts `phpunit.xml`'s 512 MB at `GalleryImageControllerTest` on `staging` too (checked on a clean worktree), so it is the suite's size, not this change; with a 2 GB limit everything passes. CI is the gate.

## 2026-12-06 — Release #985 (`staging` → `main`): order payment receipt (off), HitPay charge-event fix, docs audit

**Released (founder asked).** Merge `9b18fd04`; CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR); the `deploy` job ran; box release `84963644`. Contents: #972 (HitPay `charge` event matched by payment id), #974 (Popular Picks "View All" removed), #983 and #984 (item 217 PR 1 and PR 2), docs #971, #973, #975–#982.

**Prod checks (read-only).** Migration `2026_12_06_100000_create_order_payment_receipts_table` ran (batch 96); `order_payment_receipts` is empty and `payment_receipt_email_enabled` is false; `schedule:list` shows `app:redispatch-order-payment-receipts` every 10 minutes; `/api/health` 200.

**Next (founder).** Turn on Settings → Platform → "Order payment receipt email", check one real receipt in the database and an inbox, then turn off CHIP's "Notify customers about successful payments".

## 2026-12-06 — Customer emails: brand logo on a white circle, receipt preview line (ADR-116 fourth addendum)

**Why.** The founder switched the receipt on and checked real receipts (SabiqMarket, 2026-12-06: `PG-DGGIBE6AAB9C`, `PG-MAOF8CIBL10F` sent on the first attempt within 4 s of Paid). Gmail showed the logo in a white square with jagged edges (light and dark mode), and the inbox preview read "SabiqMarket Logo Payment received…". Every brand logo on the CDN is transparent (all four corners alpha 0); the cause is WebP in email, and the logo's `alt` being the first text.

**Built (`fix/email-logo-and-preheader`).** Migration `2026_12_06_200000` (`affiliate_branding.email_logo_path`); `ImageIngestService::emailBadge()`; `AffiliateBranding::replaceImage()` makes the rendition on every logo upload; `email_logo_url` accessor and `BrandIdentity::$emailLogoUrl`, used by `PlunkMailer::brandingFor()`; `app:generate-email-logos` for existing logos; the mail header's `alt` is the brand name and the logo shows at 72 px; the layout's optional preheader, set by the receipt.

**Verified.** `EmailLogoAndPreviewTest` (4): the badge's size, transparent corners, white circle and centred logo; an admin upload makes the rendition and a removed logo drops it; the command fills only missing renditions and keeps the storefront logo's `?v=`; the receipt's text starts with the preheader and the `alt` is the brand alone. Badges made by the real `emailBadge()` from the five production logos and rendered in the real template, light and a simulated dark mode.

**After release (prod write, founder's go-ahead first).** `php artisan app:generate-email-logos` on the box, for the five logos uploaded before this change.

**Prod write (founder's go-ahead, 2026-12-06).** After release #988: `php artisan app:generate-email-logos` made `affiliate-logos/{1,2,3,5,6}-email.png` (PekanGame, FixFast, OhahaStore, PajoStore, SabiqMarket), "5 logo(s) processed, 0 failed"; a second run processed 0. `PlunkMailer::brandingFor()` on prod returns the `-email.png` URL for all five, and each serves 200 `image/png` from the CDN.

## 2026-12-06 — Release #988 (`staging` → `main`): email logo on a white circle, receipt preview line

**Released (founder asked).** Merge `efd5af1b`; CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR); the `deploy` job ran; box release `84967165`; migration `2026_12_06_200000_add_email_logo_path_to_affiliate_branding` ran (batch 97). Contents: #987, docs #986. Then the prod write above.

## 2026-12-06 — PekanClip: TikTok's like/comment grant (C6), the §5a security review, `clippers.pekangame.com` public (ADR-148 2026-12-06 addendum)

**Why.** TikTok granted C6 (like and comment counts as review signals, with conditions). The founder asked for the launch items Claude could do: DNS, the security review, App Review prep.

**Infra (founder's go-ahead in chat).** Vercel: `clippers.pekangame.com` added to `pekangame-reseller` (Production). Cloudflare `pekangame.com`: CNAME `clippers` → `5d4ba8c74733f321.vercel-dns-016.com`, DNS only. Turnstile unchanged (its widget lists `pekangame.com`, which covers subdomains). The founder set `CLIPPERS_URL=https://clippers.pekangame.com` in the box `.env`; read back via tinker (`config('services.clippers.url')`). The site answers 200 with the PekanClip landing. Prod reads: payout envelope Marketing Budget, sign-ups off, 0 clippers, 0 clips.

**Security review.** Three read-only forks in worktrees (auth/OAuth, money, platform data and consent); Claude verified the top findings in the code. Money: no finding above low. Fixed in PR A (`feature/pekanclip-like-count`), the rest is PR B (ADR addendum "Still open").

**Built (PR A).** Migration `2026_12_06_300000_add_clip_like_counts` (`clip_snapshots.likes`/`comments`, `platform_settings.clip_spike_like_pass_bp` = 300, backfill `clips.last_checked_at` from `submitted_at`); `VideoStats` and `TikTokApi::queryVideos` read `like_count,comment_count`; `ClipCreditService` credits a spike whose like rate reaches the line; `ClipTrackingService` checks only clips 12 hours past their last query (no slack, no final-hour check) and the submit sets that time; `clip:prune-snapshots` hourly; review queue `latest_check`; `ClipperStatus::Closed`, `ClipperAccountService::close()`, `POST /api/pekanclip/clippers/{id}/close`; `disconnect()` locks the account row and deletes review screenshots after commit; `TikTokTokenStore` stores a refresh under that lock or revokes it; admin: Close account button, like-rate setting, last-check counts in the queue; reseller: Privacy (ms/id/en) and "What we can see".

**Verified.** New tests: never queried twice within 12 hours; a spike at 3.0% credited, at 2.99% held with counts shown to an admin and absent from the clipper API, with no like count held; the granted fields read; a refresh finishing after a disconnect is revoked and not stored; disconnect deletes review screenshots and keeps the review; closing deletes platform data, ends sessions, is idempotent, refuses reactivate and suspend, and still opens a payout. Backend 4707/4707 (2 GB limit, the known local gallery-test memory ceiling); admin and reseller `tsc` + lint clean.

**Gotcha.** Most clip tests and the payout fixture relied on the first check running at once after submit (the very behaviour TikTok's rule forbids); the fixture now sets `last_checked_at` 12 hours back instead of moving the clock, since the payout tests pin cut-off times.

## 2026-12-06 — PekanClip security review, part 2 (PR B): real client IPs, TikTok connect CSRF, stale sign-ups, TT fee (ADR-148 second 2026-12-06 addendum)

**Why.** The auth and payout findings left by PR A; the founder approved the approach after a plain-language walkthrough.

**Built (`fix/pekanclip-security-pr-b`, stacked on PR A).**
- Reseller: `lib/clip/api.ts` signs in (`/login`, `/oauth/google/exchange`, Google `/register`) straight to Laravel; `/api/clip-login` and the portal's `/api/login` only set the presence cookie (the admin's ADR-121 pattern); `/api/clip-google` deleted; the portal login page calls `/api/affiliate/login` itself.
- TikTok connect: `ClipperTikTokStartRequest` (tab nonce), callback → `/accounts?tiktok=<one-time code>`, `POST /api/clipper/accounts/tiktok/finish` (`ClipperTikTokFinishRequest`), `ClipperOAuthService::finishTikTok()` throws `ClipRefused` reasons the page already maps; the accounts page finishes once, signed in.
- `ClipperAccountService::discardPending()` / `discardExpiredPending()`, `clipper:discard-unverified` (hourly, ROUTINE); Google sign-in discards a pending profile instead of adopting it (revises S2).
- `WithdrawalPayoutService::assertFeeBelowPayout()`, used by the fee edit and by the shrink at approval.

**Verified.** New tests: a connect link sent to another clipper connects nothing and calls TikTok not at all; a finish with another tab's nonce is refused; a repeated callback still gets the same code, and the code works once; an unverified sign-up survives 23 hours and is discarded at 25 with its terms row, ledger account and user, then the email and phone sign up again; a verified clipper is never discarded; Google discards a pending profile and starts a sign-up; an approval that would shrink a ticket below its fee is refused and changes nothing. Production CORS preflight 204 for `/api/clipper/login`, `/api/clipper/oauth/google/exchange` (origin `clippers.pekangame.com`) and `/api/affiliate/login` (origin `reseller.pekangame.space`). Backend 4713/4713 with PR A (2 GB limit); reseller `tsc` + lint clean.

**Gotcha.** The branch was first cut from `staging` and rebased onto PR A: both touch the same ADR addendum, PRD item and `TaskSchedule` block. `TaskScheduleTest` requires every named task in CRITICAL or ROUTINE.

**After release (check with the founder).** Sign in on `reseller.pekangame.space` and on `clippers.pekangame.com` (Google) once each, since the login path moved from the server to the browser.

## 2026-12-06 — PekanClip SEO/GEO (ADR-148 SEO/GEO addendum)

**Why.** Before releasing PR A and PR B, the founder asked how PekanClip handles SEO and GEO and whether `pekanclip.com` would beat the subdomain. Grilled in three rounds, then stress-tested against the code and the live hosts; the stress test changed one decision (index from the launch, not the sign-up switch) and set seven build conditions (cached server fetch, the proxy's `noindex` header, host-aware robots, woff2/webp in `next/og`, FAQ rich results, `BrandCapabilities`, Search Console).

**Built (`feature/pekanclip-seo-geo`).** See the addendum's "Built". Fonts for the share card: static TTF instances of the synced Space Grotesk (700) and Inter (500) woff2 made with fontTools in a scratch venv; the mascot PNG from the brand kit, resized to 440 px.

**Verified.** Backend: `ClipperAccountTest` (the launch is the first opening and never cleared; `/status` `launched`), `BrandCapabilitiesTest` (`pekanclip` primary-only, after launch, kept when sign-ups close). Reseller: `locale-path.test.ts` (every page round-trips in every language; other paths are not language pages), `i18n.test.ts` (new keys in all three languages); `tsc`, lint. Live against a local backend and dev server on `clippers.localhost`: before launch every page `noindex`, `/robots.txt` `Allow: /` with no sitemap, sitemap empty, `llms.txt` 404; `/id` renders `<html lang="id">`, the Indonesian title and description with "RM1–RM5", canonical and four `hreflang` links, the `og:image` URL, no `{min}` in the HTML, and sets `pekanclip_lang=id`; after setting `clipper_launched_at` in the dev DB (restored after) the public pages are `index, follow`, `/signup` stays `noindex`, robots names the sitemap, the sitemap has 9 URLs with alternates, `llms.txt` lists the figures, the portal host's sitemap is empty, and the landing says sign-ups are paused. The 5-minute cache held the old status until the dev server restarted, as designed. The share card rendered in three languages and was checked by eye (spacing fixed once). In Chrome: `/id` → EN switches to `/en`, and `/signup` then renders in English. Not verified locally: the sign-up page's paused text (the local CORS list allows port 3002 only).

**Interim favicon.** The clippers host showed the partner portal's favicon. A "PC" mark (32, 180, 512 px) drawn once with `next/og` and the share card's font, in `public/images/clip/`, declared in the PekanClip layout's `icons`. A file-convention `app/favicon.ico` is added to every page of the app, so it moved to `public/` and the root layout declares it; checked on both hosts' `<head>` (clippers: the PC icons only; portal: `/favicon.ico`, served 200).

**Gotcha.** The name `ClipStatus` already meant a clip's status; the site status type is `ClipSiteStatus`.

## 2026-12-07 — Release #993 (`staging` → `main`): the PekanClip set

**Released (founder asked).** Merge `80fba996`; CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR); the `deploy` job ran; box release `84985001`. Contents: #990, #991, #992; docs #989.

**Prod checks (read-only).** Migrations `2026_12_06_300000_add_clip_like_counts` and `2026_12_06_400000_add_clipper_launched_at` ran (batch 98); `schedule:list` shows `clip:track`, `clipper:discard-unverified` and `clip:prune-snapshots` hourly; `clip_spike_like_pass_bp` 300, sign-ups closed, `clipper_launched_at` null; `/api/health` 200; `/api/clipper/status` returns `launched: false`. `clippers.pekangame.com`: `/`, `/id`, `/en/terms` 200, `/id` renders `lang="id"`, "RM1–RM5" with no `{min}`, `noindex`, canonical `/id`; `robots.txt` `Allow: /` with no sitemap; `llms.txt` 404; the share card (`/api/clip-og?lang=id`) and the PC favicon serve PNG. `reseller.pekangame.space/robots.txt` now answers `Allow: /` (was a 307 to `/login`).

**Next (founder).** Sign in once on `reseller.pekangame.space` and on `clippers.pekangame.com` (the sign-in moved to the browser). Then TikTok App Review.

## 2026-12-07 — PekanClip official logo kit (ADR-148 2026-12-07 addendum)

**Why.** The founder delivered `pekanclip-logo-kit-v1.0`; it replaces the interim "PC" favicon, the typed header mark and the share card's layout.

**Built (`feature/pekanclip-logo`).** Kit web files in `reseller/public/images/clip/` (favicon `.ico`/`.svg`/16/32, apple-touch 180, 192/512/maskable, `site.webmanifest` with `/images/clip/` paths and `start_url`), declared in the PekanClip layout; `ClipLogo` renders `pekanclip-horizontal.svg`; `/api/clip-og` redrawn in the kit's default-card layout with three new dictionary keys (`ogAccent`, `ogKicker`, `ogLine`; `ogFooter` removed); JetBrains Mono 700 TTF instance added for the kicker and domain pill; the mascot PNG and interim icons removed.

**Verified.** Share card rendered in ms/id/en and compared by eye with the kit PNG (the English headline shortened to "Clip our creators. Get paid per view." to avoid a one-word last line). In Chrome on `clippers.localhost:3002`: header logo 152×48 inside the pill on desktop, fits at 375 px; `<head>` lists the kit icons and manifest (all 200); the portal host still serves its own `/favicon.ico`. Reseller tests 31/31, `tsc`, lint.

**Gotcha.** Pillow sits in the user site-packages, so `python3 -I` cannot import it; the `.ico` was built from the kit's 16/32/48 PNGs with `append_images` so each size keeps its own drawing.

## 2026-12-07 — TikTok App Review preparation on production; a clipper stays signed in for 30 days (ADR-148 2026-12-07 addendum)

**Production writes (each approved by the founder in chat).**
- Cloudflare, `pekangame.com` zone: TXT `tiktok-developers-site-verification=…` added; TikTok's URL properties show `pekangame.com` verified (Domain property).
- TikTok developer portal, "PekanClip Sandbox": redirect URI `https://api.pekangame.space/api/clipper/oauth/tiktok/callback` added beside the `.test` one.
- `.env` at the site root (the founder pasted the keys): `CLIP_TIKTOK_DRIVER=tiktok`, the Sandbox `TIKTOK_CLIENT_KEY` / `TIKTOK_CLIENT_SECRET`, `TIKTOK_REDIRECT_URI`. Forge's save rebuilt the config cache (03:57 UTC); `php artisan horizon:terminate` at 04:02 UTC so the workers read it.
- A test clipper through `ClipperAccountService::register()` (clipper 1, affiliate user 13, "PekanClip Demo", a `+pekanclip` alias of the founder's mailbox, verified, one empty ledger account); the founder set the password from the emailed link.
- Admin: campaign 13 "PekanGame (Demo)", RM 0 fee, December 2026 only; the founder uploaded the written OK; clip terms TikTok only, `#PekanGame`, budget RM 5, RM 1 per 1,000 views. Opened 05:44 UTC, closed again the same hour; `opened_at` stays, so a video posted after it still qualifies.

**Bug found while recording the demo.** Closing the tab signed the clipper out: the token was in `sessionStorage` (cleared with the tab) while the presence cookie lived on, so a new tab went to the dashboard and was sent back to sign in. Recording stopped until the fix is released.

**Built (`fix/pekanclip-persistent-signin`).** Clipper tokens are created with a 30-day `expires_at`; Sanctum's blanket `expiration` is `null` and the existing token callback applies the 12-hour default only to tokens without their own expiry (`sanctum.default_token_minutes`, same env var). The clipper session moved to `localStorage`, the presence cookie got a 30-day `maxAge`, and the app shell re-checks the session when another tab signs out.

**Verified.** `ClipperAccountTest::test_a_clipper_session_lasts_thirty_days_and_a_partner_session_twelve_hours` (red first: the clipper token died at 13 hours); clipper, Google sign-in, partner auth and impersonation suites 57/57; reseller tsc, lint, 31 unit tests. Local browser (`clippers.localhost:3002`): signed in, closed the tab, a new tab opened the dashboard signed in; signing out in a second tab sent the first to `/login` and deleted the token.

**Gotcha.** Sanctum's `expiration` is checked against `created_at` before any callback and before a token's own `expires_at` can matter, so a per-token 30 days alone still died at 12 hours.

## 2026-12-07 — Release #997 (`staging` → `main`): PekanClip logo kit and 30-day clipper sign-in

**Released (founder asked).** Merge `40c8e409`; box release `85018226`. CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR). Contents: #994 (the #993 release record), #995 (logo kit), #996 (30-day clipper sign-in).

**Prod checks (read-only).** `config('sanctum.expiration')` is `null` and `sanctum.default_token_minutes` 720. On `clippers.pekangame.com`: `/images/clip/favicon.ico`, `site.webmanifest`, `pekanclip-horizontal.svg` and `/api/clip-og?lang=en` answer 200 with the right types; the page head declares the kit icons. Clipper tokens created before this release still end at 12 hours (no `expires_at`); the test clipper signs in again for a 30-day one.

## 2026-12-07 — Marketing vouchers charged to an envelope (ADR-153, closes PRD §16 item 83)

**Why.** The founder gave three RM43 vouchers for a KOL's room tour and asked why they did not come out of the Marketing Budget the way a KOL fee or a PekanClip payout does. Grilled (S1–S7) and stress-tested into ADR-153 (#999).

**Built (`feature/adr-153-marketing-vouchers`).** One seam, `MarketingVoucherCost`, writes the envelope (new `marketing_voucher` posting type, system-only, never voided) and the platform ledger together: the face at issue, the unspent part back on revoke, on expiry (balance at `expires_at`, dated that day) and on a restore after expiry, each once under its own key. Revoke refuses an expired voucher (fixes double-counted breakage). Operating profit no longer subtracts admin-issued vouchers and their breakage; the Monthly Summary shows "Marketing vouchers (Envelope), net" as information. The month close sweeps first, outside its lock, and refuses while a marketing voucher is uncharged or an expired one has not returned its balance. An envelope a voucher can still return to cannot be archived. Create form: owned brands only, expiry required (default today + the panel's months), an optional campaign of the same brand; a Super Admin card on the Vouchers page sets the envelope and the months. Campaigns: what a marketing voucher paid is not a KOL's sales (revenue share, statement lines, qualified customers, median first order, return test); the scorecard gains "Voucher cost", counted in CAC and net. Commands: `app:return-expired-marketing-vouchers` (daily, ROUTINE) and `app:charge-marketing-vouchers` (one-off, `--dry-run`).

**Verified.** Backend 4740/4740 (run with a 4 GB limit: the suite's own 512 MB in `phpunit.xml` ran out locally in an upload test; CI runs the stock config); `MarketingVoucherCostTest` 15, `MarketingVoucherAccountingTest` 7, a scorecard test; concurrency on MySQL: two real sweeps of one expired voucher return once (plus the existing voucher concurrency tests, 6/6). Dev DB migrated with plain `migrate` after checking no `llm_report_*` view reads the altered tables (gotcha 10). Admin `tsc`, lint, tests, build. In a browser against a throwaway seeded backend: the settings card saved the envelope, the create form defaulted to 3 months ahead (2027-03-07), and the voucher's charge posting was −RM43 to Marketing Budget with key `marketing-voucher:1:charge`.

**Gotchas.** Nine test fixtures built `new VoucherService(new LedgerService)`; they now resolve it from the container. `balanceAsOf(now)` misses a redemption made in the same second, so a revoke returns `remaining` (revoke refuses an open redemption) and only an expiry uses the balance at `expires_at`.

**After release (founder).** In Vouchers → Marketing voucher settings choose Marketing Budget (expiry 3 months). Then on the box run `php artisan app:charge-marketing-vouchers --dry-run`, then without `--dry-run` (vouchers 46, 47 and 50, −RM43 each, dated their issue day), before closing December. Tell the accountant with the December pack: the statutory figures are unchanged, only the internal allocation moved.

## 2026-12-07 — Member discount stops at the remaining quota (ADR-027 2026-12-07 addendum)

**Why.** A customer subscribed to buy a RM700 package, then learnt no order above the quota (RM605) gets a member price. The catalog had shown every package's full member saving, including 89 of 1,215 member-priced packages above the top quota, while `OrderPricingResolver::resolveMember()` dropped such an order to the standard price.

**Built (`feature/membership-partial-quota`).**
- `MembershipPricingService::priceWithinQuota()`: the one function; short quota saves `floor((S − M) × Q ÷ M)` and debits all of `Q`. Used by the resolver (checkout, voucher and promo preview) and the catalog.
- `orders.member_quota_sen` stores the debit; `CheckoutService::reserveAll()` reserves it instead of `selling_price`. The migration backfills member orders with `selling_price` (what they debited). Restore paths read the debit row, unchanged.
- Catalog: the full member price stays cached; the quota (visitor: best tier's full quota; member: their remaining one) is applied per request. No saving left drops `member_price_sen`.
- `/api/membership/me` returns `quota_resets_at`. Storefront: the card's red "exceeds quota" note is gone; a member with no quota left sees "used up · resets {date}" under the quota strip; the review modal says where a partial discount stops.
- Pre-existing bug fixed: the payment receipt said "Member price (70% off)", printing the tier's cut of the markup; it now shows "you saved RMx". The admin order card's row is relabelled "Tier discount on markup" (its "Margin Given Up" row already showed the RM).

**Verified.** Red first (unit, checkout, catalog, `/me`, receipt), then `php artisan test` 4746/4746, MySQL `CheckoutReservationRace` + `MembershipQuota` concurrency 3/3, storefront and admin `tsc` + `lint`, dev DB migrated (backup taken first).

**Deviation from the agreed card states.** The "quota used up · resets" note sits once under the quota strip, not on each card: with no quota left the catalog sends no member price, so a card can't tell a game with member pricing from one without.

## 2026-12-07 — Signed-out `/membership` rebuilt to the v3.1 design (English)

**Why.** Visitors did not understand membership: too much text, the fee hidden in a sentence, a calculator that asked them to think. The founder's v3.1 handoff (FigCraft, 2026-12-07) explains it in one look.

**Built (`feature/membership-page-v3-1`, stacked on the partial-quota branch).** `MembershipLanding` follows the handoff's section order: hero ("Under N sen a day", from the cheapest pass's fee; three tiles), the comparison (RM100 / RM300 / RM600 chips plus "Work it out yourself" for any amount; a column per pass beside "No pass"; best column = cheapest month, else "No pass"), 3 steps, 3 fact cards, the FAQ folded behind its link, the final call to action and the mobile sticky bar. Every number comes from `/api/membership/offer`; pass names are the plans' own names. `MembershipCalculator.tsx`, the price table and the hero sample receipt are gone; `lib/membership-calculator.ts` keeps the existing quota-aware estimate (it already matched ADR-027's 2026-12-07 partial rule), now with `lib/membership-calculator.test.ts`. Each pass column states its quota ("Member price on up to RM605 of top-ups"), the fix for the customer who learnt of it only after paying.

**Deviations from the handoff, on purpose.**
- The designer's formula caps the regular-price spend at the quota; the page uses the system's (quota in member-price RM, ADR-027 decision 7), so RM600 on the cheaper pass reads a few ringgit differently from the PNG.
- "≈ N free diamonds" is counted in a **reference game** set in `/admin/membership` ("Savings shown as free items from", `platform_settings.membership_reward_game_id`; the migration sets Mobile Legends Malaysia by slug, the founder's choice). `/api/membership/offer` sends that game's plain "{N} {unit}" packages (passes, bundles and first-top-up offers left out), one per amount at the lowest regular price; the page fills the saving greedily, dearest first. None set, or the game is hidden on the brand: the line reads "on top of the pass".
- The fact cards' cyan heading fails contrast on `nav` in four themes (1.0–1.4:1), so the tick uses `warning` (an already-tested pair) and the heading `on-nav`.
- The pale-yellow box's small text is `on-surface`: `on-surface-variant` on 25% warning fell to 4.23–4.30:1 in three dark themes.
- No new hero art: the existing mascot, on PekanGame only.

**Verified.** `php artisan test` 4749/4749 (three new offer/setting tests); admin and storefront `tsc` + `lint`; storefront `npm test` (106 pass); Playwright on the dev server at 1440 and 390 wide: RM100 / RM300 / RM600 states against the PNGs, the custom amount, the sticky bar over the steps, "Choose" opening the subscribe step with that pass; no page errors.

## 2026-12-07 — Release #1003 (`staging` → `main`): marketing vouchers, partial member quota, membership page v3.1

**Released (founder asked).** Merge `4f38fded`; box release `85044260`. CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR). Contents: #998 (the #997 release record), #999/#1000 (ADR-153), #1001 (partial member quota), #1002 (membership page v3.1).

**Prod checks (read-only).** The three migrations ran (`add_marketing_voucher_cost`, `add_member_quota_sen_to_orders`, `add_membership_reward_game_to_platform_settings`). All 42 member orders have `member_quota_sen` backfilled. `membership_reward_game_id` = 1 (Mobile Legends Malaysia). Three marketing vouchers issued before ADR-153 are uncharged (46, 47, 50, RM43 each), for `app:charge-marketing-vouchers` once the envelope is set. Plans are still named Tier 1 / Tier 2.

**Prod write, founder's go-ahead (founder ran it).** The founder set the envelope to Marketing Budget (2), expiry 3 months. `app:charge-marketing-vouchers --dry-run` listed vouchers 46, 47, 50 (RM43 each); the real run charged 3, a second run charged 0. After: postings `marketing-voucher:{46,47}:charge` dated 2026-12-03 (issued 20:20 UTC on 2 Dec, the 3rd in Malaysia) and `marketing-voucher:50:charge` dated 2026-12-04, each −4300 on envelope 2; Marketing Budget balance RM19,145.05; `closeBlocker(2026, 12)` null. The founder renamed the plans to Pass Santai / Pass Sultan.

## 2026-12-07 — Final check of release #1003: quota reset date, dead offer examples

**Why.** The founder asked for a last pass over everything #1003 put on production, for maintainability and no patching.

**Checked, no change needed.** Production, read-only: a signed-out visitor's MLBB Malaysia catalog caps the member saving at RM60.79 on every package above Pass Sultan's quota (10209 and 12024 Diamonds), and a package inside it keeps its full saving; the offer sends the plans as Pass Santai / Pass Sultan and the reward packages; `/membership` serves the v3.1 page. Code: `CheckoutService::reserveAll()` is the one quota debit writer, and both callers run in the checkout request that wrote `member_quota_sen`; combos price as ordinary packages through the same resolver; every reader of a member saving (reports, admin membership stats, Night Market alert, report assistant, receipt) uses `normal_selling_price − selling_price`.

**Fixed (`fix/membership-quota-reset-date`).**
- `quota_resets_at` gave `cycle_started_at + 30 days`, but the refill is the daily reset at 00:00 UTC (08:00 MYT) on or after that, and 20 of 22 active members started a cycle after 08:00 MYT, so the card said a day early. It is now the first reset run after 30 days, and null when the pass ends before it (it never refills).
- The offer's best-selling `examples` (and `MembershipPricingService::examplePackages()`, a 90-day sales query on every cache miss) had no reader after v3.1; removed with their tests and the storefront type.
- Two code comments still described the all-or-nothing rule.
- ADR-055 2026-12-07 addendum records the v3.1 decisions (decision 5 retired, decision 10 revised by the founder's design).

**Verified.** `php artisan test` 4746/4746 (4 example tests removed, 1 reset-date test added, red first); storefront `tsc`, `lint`, `npm test` 106.

## 2026-12-07 — Campaigns table: Active / Ended pill

**Why.** The founder wanted to see the running campaigns without the ended ones.

**What.** The Campaigns table header has the Reports `SegmentedControl` (Active, default / Ended, each with a count); ended = `ended_at` has arrived, the rule of `Campaign::hasEnded()`. The KPI cards still sum every campaign in the range. The row's "· Ended" mark follows the same rule (a future end date used to show it). Checked in a local browser with one campaign of each kind.

## 2026-12-07 — Settings in four tabs; one support WhatsApp number

**Why.** The founder asked whether Settings' seven tabs could be combined, and confirmed the two WhatsApp numbers (Store's support number, Reseller inactivity's reactivation number) are the same.

**What.**
- Four tabs (ADR-028 2026-12-07 addendum): Store, Customers & orders, Resellers, Pricing, on the kit's `Tabs` and the page header on design tokens. Bulk markup and Company details became their own section components; every section keeps its endpoint and Save. `?tab=` opens a tab; the Resellers page's dormancy link and the dashboard's "Customer WhatsApp" alert now use it.
- The reactivation number reads the primary brand's support number (ADR-142 2026-12-07 addendum); `platform_settings.reseller_support_whatsapp` dropped by migration. Production, read-only, before: both `+601143013150`.

**Not done.** The sections' own cards still use the older TailAdmin classes (`gray-*`, `brand-*`); a restyle onto the ADR-104 tokens is separate work.

**Verified.** Tests first (red: the reactivation message lacked the number), then `php artisan test` 4746/4746; admin `tsc`, `lint`, `npm test`; local browser: every tab's sections, `?tab=resellers`, no page errors; local dev DB migrated.

## 2026-12-07 — Accounting Overview, the Monthly Summary in sections, the month close as steps (ADR-083 2026-12-07 addendum)

**Why.** The founder found Accounting hard to read and wants a fellow director to understand each page. The Summary was one flat table of 29 lines mixing profit and loss with capital movements and balances, and Accounting had no landing page. Decisions (founder, then a stress test against the code) are in the ADR addendum.

**What shipped.**
- `MonthlyAccountingSummaryService::PROFIT_TERMS`, `SECTIONS`, `DETAIL_OF` and `revenueSen()`. `operatingProfit()` now sums `PROFIT_TERMS`, so the sections a page draws and the profit the close allocates are one list. The month close preview returns them, plus `revenue_sen` and `warnings`.
- The preview catches the marketing-voucher sweep's `ValidationException` and returns it as a warning; the close still sweeps and refuses (`closeBlocker()`). Before, one uncharged voucher (dev DB: VC-WP4CMA18) turned the whole Summary into an error. Production had none (read-only, 2026-12-07).
- `GET /api/accounting/overview` (`AccountingOverviewService`, Super Admin): the month from the preview; a six-month trend from closes' stored `profit_lines` and `operating_profit_sen`; the money position from the latest close's stored equation (labels from `MonthEndPackLabels::position()`); envelopes with the month's change; director loans (`BudgetEnvelopeService::loanBalanceRows()`, now shared with the Envelope Ledger); settlement counts by gateway and status. A comparison only between two closed months.
- Admin: `/admin/accounting` (new Overview, first in the menu); the Monthly Summary rebuilt (KPI cards, "Explained" sections with a note under each line and lines at RM 0.00 folded, a "Bukku lines" view with Copy all); the month close as five numbered `<details>` steps (proof, bank balances, profit shared out, do the records agree, the accountant's pack), the proof list showing five at a time. The month is in the URL (`?year=&month=`). `CashEquationTable`, `ProofGapsList` and `MonthEndPackPanel` moved onto the ADR-104 tokens.

**Verified.** Tests first (red: missing constants, 404 on the route, 422 on the preview), then `MonthlySummarySectionsTest` and `AccountingOverviewControllerTest`; admin `tsc`, `lint`, `npm test`. Local browser against the dev DB: Overview for December (open, the voucher warning) and September (closed), the Summary for September (closed) and October (open, blocked by the voucher; the open-month form checked with the blocker removed from the response in the browser, no DB write), dark mode, 390 px with no horizontal scroll, no page errors.

**Not done.** Supplier Funding, Payment Settlements, the Transaction Register, their detail pages and the Envelope Ledger still use TailAdmin classes; the next PR restyles them and adds the Accounting folders to the admin's colour-class test.

## 2026-12-08 — The rest of Accounting off TailAdmin; Payment Settlements gets a summary and a "With a difference" filter (ADR-083 2026-12-07 addendum, decision 12)

**Why.** The second PR of the Accounting redesign: Supplier Funding (with its funding history and balance readings pages and the Funding Ledger modal), Payment Settlements and its detail page, the Transaction Register and the Envelope Ledger still used TailAdmin colours (543 classes), native `<select>`s and their own copies of the table classes and the pager.

**What shipped.**
- `GET /api/accounting/settlements` returns `status_counts` (pending, matched, variance) and `latest_to` for the whole gateway, and takes `status` to narrow the list only; an unknown status is a 422. Payment Settlements shows them as four cards and an All / With a difference filter; the "With a difference" card opens that filter.
- `components/accounting/kit.tsx`: the table cell classes (money right-aligned, figures in columns), `TableCard`, `PageHeader` (with the back link), `ErrorNote` and `Pager`, used by every Accounting page. Every native `<select>` is `OptionSelect`; the transfer correction modes are a `SegmentedControl`; the gateway tabs are the kit's `Tabs`. Every Accounting amount uses one format, `rmAccounting()` (thousands separators, a negative in brackets). `SOURCE_CHANNELS` is shared by the Record Transfer form and Edit Details.
- The admin's `color-tokens.test.ts` fails on any numbered palette shade or `dark:` colour override under `app/admin/accounting` and `components/accounting` (red with 543 hits before the restyle).
- The sidebar marks the most specific link whose path is the page or a parent of it (the panel's home only on itself), so a detail page such as a supplier's funding history now marks its list. Before, only an exact path was marked, in all three panels.

**Verified.** Tests first (red: no `status_counts`); backend suite; admin `tsc`, `lint`, `npm test`, `next build`. Local browser against the dev DB: the seven pages in light, dark and 390 px (no horizontal scroll, no page errors), the "With a difference" filter (1 row), the Funding Ledger modal, the posting form's selects and the correction modes.

**Gotcha.** PrimeReact's Select shows nothing for an option whose value is `""`; such a select needs a `placeholder` naming that option (All, Not specified).

## 2026-12-08 — Settings, the small admin pages, header and sidebar off TailAdmin (ADR-104)

**Why.** The first of the remaining TailAdmin restyle PRs, by area (Accounting went first, #1008/#1009). Settings (all four tabs), Admin Users, Image Gallery, Hero Banner, Blacklist, Reviews, Partner Applications, the header, the user menu and the panel sidebar still carried 682 TailAdmin colour classes, native form controls and `bg-white` cards.

**What shipped.**
- Every colour in those folders is an ADR-104 token (`ink`, `ink-muted`, `surface`, `border`, `*-surface` / `*-ink`, `cyan-ink`); cards are `rounded-lg … bg-surface shadow-xs`; the mobile backdrop and the gallery's delete dialog use the kit's `bg-black/50`.
- Native textareas and text, number and date inputs in Settings and the Hero Slide modal are the kit's `Textarea` / `Input`; the gallery search is `Input`; the Reviews filters are `OptionSelect` (with a `placeholder` for the "All …" option, the `""` gotcha). Checkboxes use `accent-cyan-600`.
- The "Add Admin" and "Add Entry" buttons no longer wrap onto two lines.
- The admin's `color-tokens.test.ts` covers the new folders (red with 682 hits before) and now also fails on `bg-white`: once a card's `dark:` pair is removed, `bg-white` stays white in dark mode.

**Verified.** Guard red then green; admin `tsc`, `lint`, `npm test`. Local browser on a throwaway sqlite backend: the seven pages in light and dark, at 1280 and 390 px (no horizontal scroll, no white card in dark), and the Add Hero Slide modal.

**Next.** Vouchers, Withdrawals, Affiliates, Resellers and their modals; then Games and Membership; Customer Analytics and SEO; CS knowledge, Joki and the middleware panel, after which the guard covers the whole admin.

## 2026-12-08 — Vouchers, Withdrawals, Affiliates, Resellers off TailAdmin (ADR-104)

**Why.** The second remaining TailAdmin restyle PR: Vouchers, Withdrawals, Affiliates, Resellers (with the rebate page), their modals and the WhatsApp group linker still carried 797 TailAdmin colour classes, `bg-white` cards and native textareas.

**What shipped.** Every colour in those folders is an ADR-104 token; cards are `rounded-lg … bg-surface shadow-xs`; the notes and allowed-IP textareas are the kit's `Textarea`; checkboxes use `accent-cyan-600`. The admin's `color-tokens.test.ts` covers the new folders (red before the restyle). Purely visual: no logic, request or money change.

**Verified.** Guard red then green; admin `tsc`, `lint`, `npm test`. Local browser on a throwaway sqlite backend: the five pages in light and dark at 1280 and 390 px (no horizontal scroll) and the Affiliate Manage modal in dark (no white surface).

**Next.** Games and Membership; Customer Analytics and SEO; CS knowledge, Joki and the middleware panel.

## 2026-12-08 — Games and Membership off TailAdmin (ADR-104)

**Why.** The third remaining TailAdmin restyle PR: Games & Packages (with its edit, combo, reorder, login-game and manual-package modals) and Membership (the list, a member's page, tiers, members, Record Payment) still carried 527 TailAdmin colour classes, a native `<select>`, hand-made toggle buttons and `bg-white` cards.

**What shipped.** Every colour in those folders is an ADR-104 token; the game status filter and the combo pricing mode are the Reports `SegmentedControl`; the games search is the kit's `Input`; a combo component is picked with `OptionSelect`; the small inline inputs in the packages table (markup %, denomination, catalog code) and the combo quantity keep their compact size on the token surface and focus ring; checkboxes and radios use `accent-cyan-600`. The admin's `color-tokens.test.ts` covers the new folders (red before). Purely visual: no logic, request or money change.

**Verified.** Guard red then green; admin `tsc`, `lint`, `npm test`. Local browser on a throwaway sqlite backend (E2E seed plus one membership): Games, a game's packages, Membership and a member's page in light and dark at 1280 and 390 px (no horizontal scroll, no white surface in dark); Edit Game and Create Combo modals in dark. The combo component select was not seen: the seed has no eligible package.

**Next.** Customer Analytics and SEO; CS knowledge, Joki and the middleware panel.

## 2026-12-08 — Customer Analytics and SEO off TailAdmin (ADR-104)

**Why.** The fourth remaining TailAdmin restyle PR: Customer Analytics (the list and a customer's page) and the SEO section (overview, crawler, FAQ, games and a game's SEO page, redirects, settings, templates, and their modals) still carried 605 TailAdmin colour classes, native form fields and `bg-white` cards.

**What shipped.** Every colour in those folders is an ADR-104 token; the customer page's three profit tiles drop their blue, green and purple fills for `bg-subtle`, and its monthly spending bars use `bg-chart-1`; the SEO textareas and number inputs are the kit's `Textarea` / `Input` (robots paths keep `font-mono`); checkboxes use `accent-cyan-600`. The admin's `color-tokens.test.ts` covers the new folders (red before). Purely visual: no logic, request or money change.

**Verified.** Guard red then green; admin `tsc`, `lint`, `npm test`. Local browser on a throwaway sqlite backend (E2E seed plus one paid order): the ten pages in light and dark at 1280 and 390 px (no horizontal scroll, no white surface in dark), the customer page with real data.

**Next.** CS knowledge, Joki and the middleware panel, then the guard covers the whole admin.

## 2026-12-08 — The rest of the admin off TailAdmin; the colour test covers the whole admin (ADR-104 2026-12-08 addendum)

**Why.** This is the last TailAdmin restyle PR. After #1008–#1013, 510 TailAdmin colour classes were left in CS knowledge, Joki, the middleware panel, Orders, the Manual Queue, the Reports assistant, the Dashboard, PekanClip, the login page and a few shared components (`RichTextEditor`, `CardTable`, `ThemeToggleButton`).

**What shipped.**
- Every colour in `admin/src` is now an ADR-104 token. A few spots needed hand fixes:
  - The login page moved off `border-black/10` onto the tokens. The MFA QR code keeps its white background so it still scans in dark mode.
  - Resend Delivery's Success / Failure simulate toggles use the success and danger surface pairs. White on the light status inks would be unreadable in dark mode.
  - The Reports assistant's active chip uses `text-on-cyan`.
- `color-tokens.test.ts`: the per-folder list is replaced by all of `admin/src` (red with 556 hits before). The test allows only ADR-104's own numbered tokens, plus the switch thumb and the QR code as white surfaces.
- `node scripts/sync-shared-files.mjs` also brought the portal's generated `lib/date-range.ts` up to date. The admin copy had gained `addMonthsToDateString` without a re-sync.

**Verified.** Guard red then green. Admin `tsc`, `lint` and `npm test`; portal `tsc` and `npm test`. Local browser on a throwaway sqlite backend: Dashboard, Orders, Manual Queue, Reports assistant, CS knowledge, Joki, Suppliers, Product Manager, middleware Suppliers, Validators, Sandbox, PekanClip and Clips in light and dark (no horizontal scroll, no white surface in dark), and the login page in light and dark.

**Next.** The legacy palette tokens in `tokens.css` have no admin user left; removing them waits on a check of the portal (ADR-104 2026-12-08 addendum).

## 2026-12-08 — Release #1015 (`staging` → `main`): Accounting Overview, Settings tabs, the admin off TailAdmin

**Released (founder asked).** Merge `59c1ea31`; box release `85094199`. Contents: #1004 (the #1003 release record), #1005 (quota reset date), #1006 (campaigns pill), #1007 (Settings tabs, reactivation number), #1008/#1009 (Accounting Overview and restyle), #1010–#1014 (rest of the admin restyle, whole-admin colour test). The release PR's CI was green.

**Deploy gap.** GitHub created no `push` workflow run (and recorded no push event) for the merge into `main`, although Actions was enabled and reported operational, so the CI `deploy` job never ran. The four Vercel frontends deployed on their own, so for a few minutes the new admin talked to the old backend (Accounting Overview's endpoint did not exist yet). The founder ran Deploy Now in Forge. Same tree as the release PR's green run. If a merge into `main` shows no CI run within a few minutes, check `gh api repos/farresyh/website-pg/actions/runs?head_sha=<sha>`; a hand deploy from Forge is the fallback.

**Prod checks (read-only, after the deploy).** `current` → `releases/85094199` at `59c1ea3`. The migration `drop_reseller_support_whatsapp_from_platform_settings` ran, and the column is gone. Its value before the release was `+601143013150`, the same as the primary brand's `support_phone`, which the reactivation message now reads, so nothing was lost. `/api/health` 200, `/api/accounting/overview` 401 when signed out (the route exists), Horizon running, no new errors in `laravel.log`.

**Not checked.** `main`'s own CI has not run on this release, so `docs-check` on `main` has not rerun since the §14 update. The next push to `main` runs it.

## 2026-12-08 — TikTok App Review submitted (PRD §16 item 203)

**Demo recorded on production.** Clipper 1 signed in on `clippers.pekangame.com`, connected TikTok (Sandbox app, account PekanGamecom; TikTok's consent screen showed both scopes) and submitted `7716435311592606997` to demo campaign #13, which the founder reopened for the recording. Database after: `clipper_platform_accounts` #1 (tiktok, 03:37 UTC), `clips` #1 (status `tracking`, first-clip review open, 0 counted views at submit). The video was recorded with `ffmpeg` (avfoundation screen capture) and trimmed to 2 min 12 s to cut the terminal at both ends.

**Submitted (founder clicked Submit, Claude filled the draft in the founder's browser).** Production draft: app icon (PekanClip "PC" mark, 1024 px from `reseller/public/images/clip/favicon.svg`), category Business, web URL `https://clippers.pekangame.com`, `/en/terms`, `/en/privacy`, Login Kit with redirect URI `https://api.pekangame.space/api/clipper/oauth/tiktok/callback`, scopes `user.info.basic` and `video.list`, the review text (scopes as used in `TikTokApi`, including like/comment counts as review signals), the demo video. Status: In review.

**Gotchas.**
- TikTok's "Verify it's really you" step after Continue hit "Maximum number of attempts reached" on the first code (email and phone) on two tries; it is TikTok account security, not our integration (the consent screen had already rendered). Logging in to TikTok with the QR code from the phone avoided it.
- `screencapture -v` discards the recording when stopped early; `ffmpeg -f avfoundation` keeps it.

**Next.** Wait for TikTok. Then set the production client key and secret on the box (`CLIP_TIKTOK_DRIVER` stays `tiktok`), and clear the demo data (reject clip 1, end campaign 13, close clipper 1).
## 2026-12-08 — PekanClip campaign covers are 4:3 everywhere; clip rows show the cover

**Why.** The founder asked why the campaign boxes were empty and what size a cover should be. The demo campaign had no `cover_image_url`, and the admin field gave no size. The boxes also disagreed: the card was 4:3, the landing 16:10 (and stretched on desktop), the brief page 9:16 on desktop, so one image was cropped hard in at least one place. The clip row's box never showed an image.

**Built (`feature/pekanclip-cover-4x3`).** Every cover box is 4:3 (card, landing featured campaign, brief page; the brief page's column is 360 px). `ClipRow::present()` (the one clip-row shape) adds `campaign.cover_image_url`; the row shows it in a small 4:3 box, purple when there is none. The admin Clip terms field now says: landscape 4:3, 1200 × 900 px, keep faces and text off the edges, and use a Gallery link (`cdn.pekangame.space`), since the portal's CSP `img-src` blocks other hosts.

**Verified.** `ClipSubmissionTest::test_a_clip_row_carries_its_campaign_cover` (red first); clip suites 21/21. Portal and admin `tsc`, lint, unit tests (31 each). Local browser, landing: the cover box measured 456 × 344 (4:3) with a cover in place. The signed-in pages (brief page, clip rows) were not opened in a browser.

## 2026-12-08 — Multi-region designed: ADR-154 (PRD §16 item 117 reopened)

**What.** The founder reopened item 117 (parked 2026-11-01). Design only, no code: [ADR-154](./adr/ADR-154-multi-region-storefront.md), Singapore (SGD, PayNow) and the Philippines (PHP, QR Ph, GCash) through HitPay, priced from MYR through one daily quote, books in MYR with a named FX line. Item 117 moves from Parked to §16 group E; the build waits for item 212.

**How it was decided.** Seven grill rounds in Malay (Q1–Q31), then a stress test and code trace by four read-only forks (checkout and pricing; ledger, vouchers, membership and settlement; downstream readers; architecture and abuse). The stress test changed the plan in three places: the conversion point moved before quota, voucher and fee; an order keeps a second money set in the charge currency; the FX difference is a named term in the month-close cash equation, not only a display line.

**Facts gathered (read-only).**
- Production: `payment_methods` has 4 rows, all MYR (FPX and DuitNow QR on CHIP, Touch 'n Go on HitPay); `orders` has no currency column; the HitPay balance is one MYR wallet, and its two payouts carry `source_currency` / `source_amount`.
- Curlec `/v1/methods` (run by the founder): cards Visa and Mastercard, FPX all banks, Touch 'n Go, Boost, GrabPay; no DuitNow, PayNow, Amex. The Curlec dashboard locks Payment Links to MYR, and International payments offers only PayPal (no international-card switch). Viewed only; the Payment Link form was cancelled.
- HitPay's email reply to the founder (2026-12-08): SGD and PHP payment requests allowed on our Malaysian account; mid-market + 1% to MYR, daily 06:00 SGT, fixed on the charge (`exchange_rate`, `home_currency_amount`); no foreign balance; fees per method; QRIS not for Malaysian accounts. A standalone test charge was rejected (it would sit unmatched in the books); the first real SGD payment by a trusted payer verifies the rate.
- open.er-api against the ECB reference: SGD, PHP and USD within 0.02% (it is the mid rate). Landed IDR rate +0.14% over market.
- 51 of 1,291 active packages sell below S$0.50, PayNow's minimum. Median paid retail order RM26.48.

**Gotcha found.** `PhoneNumber::normalize()` is Malaysia-only: an 8-digit Singapore number reads as India (+91) and a Philippine or Indonesian `0…` number becomes `60…`. It already affects PekanClip's Indonesian sign-up (no clipper yet, sign-ups closed). ADR-154 decision 24 fixes it at one seam.

## 2026-12-08 — Backlog triggers checked: HitPay payouts read, items 217, 200 and 108 closed

**Checked (read-only, production).** Item 202: no rc 58 hold yet (`order_resend_attempts` type `hold` = 0). Item 169: no delivered order at a loss in December. Item 111: no "Account locked" in `laravel.log`.

**Item 212, HitPay payouts (GET `/v1/payouts`, `/v1/payouts/{id}/charges`, `/v1/balances` from the box).** Two payouts to Maybank, both `request_pending`: RM424.51 (arrival 2026-12-08; 10 orders and the 2026-12-04 RM1 probe) and RM1,697.15 (arrival 2026-12-09; 25 orders, equal to the charges' net). Reserve 0, pending RM1,873.12. Every charge matched an order by `order_reference_number`; each fee (`discount_fee`, `fixed_fee` 0) equals our `gateway_fee_sen`. Charges carry no `payout_id`, `all_inclusive_fee` or `refunded_amount`, which ADR-022's PR 3b design reads; the list pages at 25. The first payout is RM0.85 above its charges' net: HitPay waived the fee on the first five transactions (the founder; those five fees sum to exactly RM0.85), so the stored fees of PG-TQ5NCD1RT9R7, PG-AYUKHL3M6MCX, PG-ZB5G7MZRZTBB and PG-I0LWGW8BV95A are high by RM0.84 in total. Next: see the arrived status on 2026-12-09, then an ADR-022 addendum and a grill before PR 3b.

**Item 217 closed.** The founder turned CHIP's "Notify customers about successful payments" off.

**Item 200 closed.** The founder no longer runs the PC script. Live optimizer runs switch 217–423 of 1,261 SKUs each; Rapid Reloads (@csrapidreloads) was picked twice, last on 2026-12-01, and holds no SKU now; PUBG in December: 339 delivered, 1 failed. All 12 games with a policy are on Auto; 25 Digiflazz games have no policy yet, and the founder is switching them on.

**Item 108 closed, not built (founder).** New affiliate domains stay a manual step in Cloudflare's Turnstile widget.

## 2026-12-08 — Membership and Night Market shown to buyers (PRD §16 item 150)

**Why.** The founder's rule is to clear the backlog first, and item 150 was the only group B item; its trigger (12 active members) had fired on 2026-11-29. Production, 30 days to 2026-12-08: 641 Standard orders on owned brands for games with member pricing, from 351 customers (128 bought more than once). As a Pass Sultan member they would have saved RM1.94 per order at the median and RM9.70 at p90 (Pass Santai: RM1.38 / RM6.90). Night Market had 11 opt-ins, and 21 people had opened cards.

**Decided.** Grill Q1–Q8 and Q1a–c, then a stress test against the code (S1–S7): [ADR-055](./adr/ADR-055-membership-upsell-promo-card.md) 2026-12-08 addendum, with a pointer in ADR-141. The founder's lawyer confirmed on 2026-12-08 that a promotional line in a transactional receipt is allowed without a separate opt-in. The founder approved a mockup of the status-page card first, injected into their own delivered order on production in a local browser only.

**Built (`feature/buyer-promo`).**
- **`BuyerPromo`** decides eligibility and the saving: member price from the order's cost and the package markup, capped by the plan's quota, compared with what was paid after a promo.
- **Readers:** `customerSafePayload()` (`buyer_promo`), the payment receipt email (a panel: title, sentence, and a link naming the brand's domain, chosen by the founder over a linked sentence and a second button), and the WhatsApp delivered receipt (`queueReceipt` only).
- **Settings:** three `platform_settings` columns, `buyer_promo_enabled`, `buyer_promo_whatsapp_enabled` and `buyer_promo_min_saving_sen`, set in admin Settings → Customers & orders.
- **Storefront:** a `BuyerPromoCard` on the status page once delivered.

**Gotchas.**
- **Partial eager loads.** The receipt builder loads `affiliate:id,is_owned`, `game:id,name` and `package:id,name`. Read through the order, the brand's switches and the markup look like "off" and "none", and the email silently loses the line. `BuyerPromo` reads all three itself, and `test_the_payment_receipt_email_links_the_line` covers it.
- **The markup snapshot is Member-only.** `orders.markup_percent` is filled only on the Member basis, so a Standard order uses the package's markup, as checkout does.
- **Shared renderer.** `OrderStatusCard::render()` also answers a customer's own order question, so the line lives in the receipt only.

**Verified.**
- `BuyerPromoTest` covers the saving, the threshold fallback, a promo, the quota cap, the Night Market window, the gates, third-party brands, the receipt-line order, the payload, the email, the WhatsApp receipt versus the status-card reply, and the WhatsApp switch: 13 tests, 30 assertions.
- Storefront and admin `tsc` and lint are clean.
- **Real browser:** a local storefront against the production API, with the track-order response given a `buyer_promo`. It was checked at 390 px and 1440 px in three variants (saving, typical + open, Night Market only). The card's computed background is `rgb(87, 223, 254)` (secondary-container), the same as the ADR-055 promo card. Console errors were local-only (SSR brand not recognised on `localhost`, CSP for the Vercel script and websocket).
- **Locally, outside the suite:** `GalleryImageControllerTest::test_store_rejects_a_file_over_the_dimension_limit` runs out of its 512 MB process limit (`phpunit.xml`), so it was excluded from the local run. It is unrelated to this change.

**Next.** Release with the next batch. The switches default on, so the card and the email line go live on release, and the WhatsApp line goes live once the master WhatsApp switch is on, as it is now. Four weeks after release, compare the 30-day join and opt-in rate of Standard buyers, by email, with the rate before.
## 2026-12-08 — Customer emails in solid black, for every brand

**Why.** The founder saw the receipt's promo panel (item 150) in teal and asked whether the colour follows the brand. It does not. The mail theme's links, header name, primary button and panel border were all `#17879a`, a cyan set when the theme was first published (build-log-archive). Every brand's email carried it, and PekanGame's storefront is purple. The founder chose one solid black for every brand as more formal, over a per-brand colour.

**Built (`fix/email-theme-black`).** `resources/views/vendor/mail/html/themes/default.css`: the eight `#17879a` uses are now `#18181b`, the theme's own heading colour. Links stay underlined, so they still read as links. This covers every customer email: order payment receipt, Membership OTP, receipt and reminder, and the Night Market opening email. Brand name, logo and domain still differ per brand.

**Verified.** Mail and notification suites pass. A render of the payment receipt shows the button, links and panel border in black.

## 2026-12-09 — e-Invoicing: the accountant's answer recorded (PRD §16 item 206)

The founder brought back the accountant's answer to item 206's questions: LWF is exempt from e-Invoicing below RM3M annual turnover (LHDN raised the threshold from RM1M, General Guideline v4.8, from about 1 September 2026; checked against several third-party sources, which differ on the exact date). Item 206 moves from founder actions (C) to waiting on a trigger (D): turnover nearing RM3M, or the first reseller asking for an invoice. The accountant's suggested receipt line "an invoice is issued when orders are placed" was not adopted, because the system issues no per-order invoice (ADR-131). Docs only.


## 2026-12-09 — Production data: RM1,000 reclassified from Lokman loan to share capital (ADR-083 2026-12-09 addendum, decision 31)

**Why.** Envelope posting #35 (19 Oct 2026, Maybank ref 688755896M, RM1,000) was recorded as a Lokman director loan. The founder confirmed it was LWF's share capital: Lokman 400, Wheng 400, Farres 200 as in the SSM register, paid in one transfer by Lokman for all three, the settlement between directors being outside the company's books. Funding posted in a closed month can only change by reopening, so October and November were reopened and re-closed with the same figures. Founder go-ahead given in session before any write.

**What ran (admin panel, founder's Chrome, Super Admin).**
1. Reopened November (close #5 voided; allocation reversal posting #74), then October (close #4 voided; reversal #75).
2. Voided #35 (reversal #76, dated 19 Oct).
3. Recorded three share-capital fundings into Capital Rolling, dated 19 Oct, ref 688755896M: #77 Lokman RM400, #78 Wheng RM400, #79 Farres RM200. Each got a written-reason proof pointing to the receipt on #35.
4. Re-closed October (close #6, allocation #80: Company Savings RM129.22) and November (close #7, allocation #81: 1,261.58 / 841.05 / 1,261.58 / 841.06) with the original cash balances and gap notes, plus one sentence on the reclass.

**Before → after (read from production).**

| | Before | After |
| --- | --- | --- |
| October close | #4: profit 12,922 sen, gap −1,095 | #6: 12,922, −1,095 |
| November close | #5: profit 420,527 sen, gap −1,094 | #7: 420,527, −1,094 |
| Envelopes | Capital Rolling 51,007.45 · Marketing 19,145.05 · Maintenance 1,653.19 · Savings 974.92 | the same |
| Owed to Lokman | RM70,500.00 | RM69,500.00 |
| Share capital | none | Lokman 400 · Wheng 400 · Farres 200 |
| November KOL statements | 9 rows on close #5 | 9 rows on close #7, same payable each |
| Month-end packs | #4, #5 (voided with their closes) | #6 (Oct) and #7 (Nov) ready |

The Capital Rolling total is unchanged because the same RM1,000 moved from loan to share capital within it. Not touched: the RM10.94 September CHIP cutover gap (the founder settles it by transfer, no posting).

## 2026-12-09 — The accountant's journal: the seam (PRD §16 item 218, ADR-083 2026-12-09 addendum)

**Built (`feature/accountant-journal`).** The first part of PR 3: the journal every later statement reads.
- `ChartOfAccounts`: the decision 9 accounts with their type and default name, fixed in code. `bank.{cash_account_id}` and `director_loan.{director}` are one account per instance. Codes and the panel tab are still to come.
- `CloseJournal`: reads only the close's frozen `profit_lines`, `equation`, `cash_balances` and `position_lines`, plus figures a closed month can no longer change (`envelopeExpensesByCategory()`, `directorAccounts()`, `CampaignFeeSchedule::balanceSen()`, the clipper balances, share capital and dividends to the month end). A balance-sheet account posts its balance at the close minus the sum of every earlier journal's lines for it. A profit-and-loss account posts the month's figure. A prior-period adjustment goes to retained earnings. What is left goes to the reconciliation difference.
- A row is `account, ref, memo, debit_sen, credit_sen`. `ref` is one field more than decision 5 lists: it tracks the movement per supplier, KOL campaign, clipper and gateway inside one account, so a KOL campaign that goes from prepaid to owed moves between the two accounts (decision 18).
- Migration `2026_12_09_120000`: `accounting_period_closes.journal` (JSON, nullable). `MonthCloseService::close()` calls `CloseJournal::freeze()` in the close's transaction. It refuses the close, with no override, when the residual is not this close's gap minus the previous close's gap (decision 28).
- A close made before the column existed is built on read and marked retro, with a warning instead of a refusal (decision 7). A close whose `equation` has no assets or claims reads them as none. September 2026 has no `position_lines`, so its supplier prepaid is one total line rather than one per supplier.

**Verified.**
- `CloseJournalMapTest` (decision 29): every `profit_lines` key the summary stores, and every `SECTIONS` and `PROFIT_TERMS` key, is posted or information-only exactly once. Every position asset and claim, every `ExpenseCategory` and every `EnvelopePostingType` has a rule. Every account the maps name exists.
- `FinancialScenarioTest`, two new tests:
  - Three closes with a director loan, a plain expense, a director-paid expense, two KOL campaigns (one prepaid that turns into owed), a repayment and a dividend. Each journal balances. Its profit and loss equals the month's net result. Its reconciliation difference equals the change in the gap. Summed from September, the Bank, director loans, share capital, dividends, KOL accounts per campaign, supplier prepaid and customer vouchers equal what they stand for. A retro build of October gives the frozen lines.
  - A Software expense backdated into closed September behind the guard: the October close is refused ("out by RM30.00"), and nothing is closed.
- Backend: 4775/4775 with a 1 GB memory limit. With `phpunit.xml`'s 512M, the local full run dies in `GalleryImageControllerTest` from memory exhaustion. It does the same on clean `staging`; the file passes on its own.
- **Production (read-only):** the seam was evaluated in tinker against the live closes.

| | Rows | Debits = credits | Net profit | Reconciliation difference | Warning |
| --- | --- | --- | --- | --- | --- |
| Sep | 15 | RM1,026.79 | −RM187.66 | Dr RM10.94 | none |
| Oct | 18 | RM32,647.89 | −RM128.67 | Dr RM0.01 | none |
| Nov | 27 | RM95,007.82 | RM2,374.00 | Cr RM0.01 | none |

  At 30 November: Bank Maybank RM53,395.46, retained earnings RM2,057.67. These match the dry run. November's debit total is higher than the dry run's RM94,918.08 because the journal posts KOL and supplier lines per counterparty rather than netted. Lokman's loan in the journal is RM68,700 at 30 November. The RM69,500 in the share-capital entry above includes the RM800 loan dated 1 December (posting #61).

## 2026-12-09 — The Chart of accounts tab (PRD §16 item 218, ADR-083 2026-12-09 addendum, decisions 8 and 25)

The journal seam (#1026) was merged to `staging`.

**Built (`feature/accountant-chart-of-accounts`).**
- `ChartOfAccounts::ACCOUNTS` now carries a default code for each account. The codes are plain numbers by type: 1xxx assets, 2xxx liabilities, 3xxx equity, 4xxx income, 5xxx cost of sales, 6xxx expenses. The accountant replaces them with their SQL Account codes.
- The instance accounts get derived defaults:
  - a Bank per cash account, inactive ones included because an earlier journal may hold them: `1000-{id}`, "Bank – {name}";
  - a loan per director: `2900-LOK`, `2900-FAR`, `2900-WHE`.
- `accounts()` lists each account with its code and name now and its defaults. `save()` checks every code: 1 to 10 characters, non-empty, and unique across all accounts ignoring case. Two accounts may swap codes in one save. It locks the overrides. An account set back to its defaults loses its override.
- Migration `2026_12_09_140000`:
  - new table `account_code_overrides` (`account_key` unique, `code`, `name`, `updated_by`);
  - `platform_settings.financial_year_end_month`, default 12, until the company secretary answers.
- `GET` / `PUT /api/accounting/chart-of-accounts` (Super Admin) with `UpdateChartOfAccountsRequest`. Each save is logged.
- Admin page Accounting → Chart of accounts, in the sidebar and on the Overview. It has a year-end picker and one table per account type with code and name inputs, plus a "Use {default}" button on a changed row. Save sends only the changed rows.

**Verified.**
- `ChartOfAccountsControllerTest` (6 tests):
  - a regular admin gets 403;
  - the listing and defaults;
  - a save, and a revert dropping its override;
  - a duplicate code refused against another account's default code and against a saved code in another case, while a swap passes;
  - a bad code, name, key or month refused;
  - a rename leaves a frozen journal unchanged.
- Backend 4781/4781 with the 1 GB limit. Admin `tsc`, lint and tests (31) pass.
- Browser check: local `next dev` on :3000 against `php artisan serve` on :8000 with the dev DB, Playwright through the sidebar.
  - Code 6990 on Sales was refused: "Code 6990 is used by more than one account: Sales (gross), Reconciliation difference."
  - 500-000 was saved and kept after a reload.
  - "Use 4000" restored the default, so the dev DB was left as it was.

## 2026-12-09 — The accountant's statements in the month-end pack (PRD §16 item 218, ADR-083 2026-12-09 addendum, decisions 1, 4, 15, 25, 27)

#1027 (the Chart of accounts tab) was merged to `staging`.

**Changed in the year-end setting.** #1027 stored only the year end's month. That cannot express decision 25's 18-month first period (for example 31 December 2027).
- Migration `2026_12_09_160000` replaces `financial_year_end_month` with `platform_settings.first_financial_year_end` (date, default 2026-12-31). The old column was never released.
- `FinancialYear::firstYearEndChoices()` gives the allowed dates: every month end from September 2026 to 18 months after incorporation (23 Sep 2026), which is 30 Sep 2026 → 29 Feb 2028.
- `FinancialYear::startOf()` gives a month's year start: September 2026 for the first year, then every 12 months after the first year end.
- The tab now has a date picker.

**Built (`feature/accountant-statements`).**
- `AccountantStatements::for($close)` reads only the journals of every active close up to this one (frozen or retro). It gives the journal with codes and names resolved, the trial balance, the profit and loss and the balance sheet.
  - Balance-sheet accounts carry from September 2026.
  - Profit-and-loss accounts and dividends count from the start of the financial year. An earlier year's amounts are folded into retained earnings, as the accountant's year end would.
  - The profit and loss shows this month, last month and the year to date, with gross profit and profit before tax.
  - The balance sheet shows this month end and last month end. Equity shows retained earnings brought forward and "Profit for the year to date" apart, and the sheet prints assets − liabilities − equity.
  - Rows follow the account code order.
- The month-end pack gains `00-for-the-accountant/`:
  - `journal-{Y-m}.csv`: date DD/MM/YYYY, journal `JV-{Y-m}`, code, account, reference, description, debit, credit, and a total row;
  - `trial-balance-{Y-m}.csv`;
  - `profit-and-loss-{Y-m}.pdf` and `balance-sheet-{Y-m}.pdf`, headed with the company's legal name and registration number from Settings.
  - A retro journal is flagged, and every journal warning is printed.
- Decision 15: the supplier prepaid label "month-end rate" became "historical cost".

**Verified.**
- `FinancialScenarioTest::test_the_accountant_statements_agree_with_the_journals_and_each_other`:
  - the trial balance balances and the balance sheet nets to 0 at both dates;
  - profit before tax is each month's net result, and the year to date is their sum;
  - the Bank row equals the typed cash;
  - with a first year end of 30 Sep 2026, October starts a new year, September's profit moves to retained earnings, and everything still balances.
- `MonthEndPackTest`: the four files are in the pack, and the journal's and the trial balance's totals rows have debits = credits.
- `ChartOfAccountsControllerTest` covers the date choices.
- Backend 4782/4782 with the 1 GB limit. Admin `tsc` and tests pass.
- The two PDFs, rendered from the scenario, read correctly.
- Browser check: 31 December 2027 was saved and kept after a reload, then restored to 2026.
- **Production (read-only):** the statements were evaluated in tinker on the live closes, with the overrides and the year end replaced by their defaults because those are not on production yet. No warning in any month.

| | Trial balance (debits = credits) | Profit before tax | Balance sheet check |
| --- | --- | --- | --- |
| Sep | RM1,026.79 | −RM198.60 | 0.00 |
| Oct | RM32,694.40 | −RM128.68 | 0.00 at both dates |
| Nov | RM127,694.94 | RM2,374.01 (year to date RM2,046.73) | 0.00 at both dates |

  Profit before tax includes the reconciliation difference as an expense: Dr RM10.94 in September, ±RM0.01 in October and November. So the year to date is the dry run's retained earnings (RM2,057.67) less RM10.94. December's RM10.94 transfer clears it.

## 2026-12-09 — The cash flow statement and the bank reconciliation (PRD §16 item 218, PR 2; ADR-083 2026-12-09 addendum, decisions 14, 16, 17, 32, 33)

#1028 (the trial balance, profit and loss and balance sheet) was merged to `staging`.

**Built (`feature/accountant-cash-flow`).**

`AccountantStatements::CASH_FLOW` gives every account except Bank a cash flow line. The statement sums the journal's non-Bank lines with the sign flipped (a credit is cash in), so it adds up to the change in the bank balances by construction. The lines:
- Operating:
  - received from customers, net of payment processing: revenue, the contras, payments in transit, customer liabilities and Purchase Balance;
  - paid to suppliers;
  - paid to affiliates;
  - paid for marketing: KOL, PekanClip and other advertising, with their prepaid and payable;
  - paid for other expenses;
  - prior-period adjustments;
  - the unexplained difference.
- Investing: none (no account).
- Financing: share capital, director loans net of repayments, dividends.

The statement shows this month, last month and the year to date, with cash at the start and at the end.

An expense a director paid personally moved no cash (IAS 7.43). It is taken out of its expense line and out of the director loans, and listed in a non-cash note with the month's marketing vouchers and the affiliate tier fees taken from earnings. Those two net to zero within their own line.

The bank reconciliation PDF shows:
- each bank account's start and end balance, as typed at the two closes;
- the cash the system expects: every claim, less the supplier prepaid and the money in transit;
- the difference, which is the close's gap, with the gap note;
- the reconciliation difference account's balance since the books began, which is the gap with its sign turned;
- each gateway's payouts settled in the month, to tick against the bank statement.

Both PDFs are added to `00-for-the-accountant/`.

**Verified.**
- `CloseJournalMapTest`: every account but Bank has a cash flow line.
- `FinancialScenarioTest`:
  - for October and November, end − start = change in the month, last month and year-to-date columns;
  - October's director loans line is RM500, the loan only;
  - the RM12 director-paid expense is the only non-cash item;
  - November's line is −RM100, the repayment;
  - in the bank reconciliation, expected + gap = cash, and the reconciliation balance = −gap.
- `MonthEndPackTest`: both files are in the pack.
- Backend 4783/4783 with the 1 GB limit. Both PDFs were rendered from the scenario and read.
- **Production (read-only)**, evaluated in tinker as before:

| | Cash at start | Change | Cash at end | Non-cash (director-paid) |
| --- | --- | --- | --- | --- |
| Sep | 0.00 | +80.43 | 80.43 | — |
| Oct | 80.43 | +24,449.01 | 24,529.44 | RM120.67 |
| Nov | 24,529.44 | +28,866.02 | 53,395.46 | RM231.27 |

  November's expense lines are 0. All of its RM231.27 of expenses were paid by directors, which matches the addendum's decision 17. Expected cash − bank = the gap every month (−10.94, −10.95, −10.94), and the reconciliation balance mirrors it.

## 2026-12-09 — The accountant's README (PRD §16 item 218, PR 1; ADR-083 2026-12-09 addendum, decision 35)

#1029 (cash flow and bank reconciliation) was merged to `staging`.

**Built (`feature/accountant-readme`).** `00-for-the-accountant/00-README-{Y-m}.pdf` (`accounting.accountant-readme`). The policy text is fixed in the view and changes only by an ADR-083 addendum. The facts are read at build time: the company name and registration number, the first year end, the year-to-date start, the chart of accounts with its codes, the cash accounts, the gateways and the active suppliers. The retro flag and the journal warnings are shown at the top.

Sections: what is in the folder, the company, how the books are kept (envelopes are not accounts), accounting policies (decisions 12–24), accounts, bank accounts, gateways and suppliers, around incorporation (s.65, share capital date, RM10.94), the founder's test purchases, and questions for the accountant.

The pack's company line is now "name, registration number", because the registration number already carries parentheses.

**Verified against production (read-only).**
- The test purchases: envelope postings 14–24 in September (RM51.50 in total) and 27, 33, 34 and 39 in October. Posting 37 was reversed by 38 and replaced by 39. PG-12A9VRY5KLCE failed and was compensated, so it was never revenue.
- The first delivered order and the first director loan (RM500, Lokman) are both on 15 September. 16 orders were delivered before incorporation.
- The README was rendered with the production facts and read.

`MonthEndPackTest` checks the file is in the pack. The accounting suites pass (194).

The founder approved the README text on 2026-12-09, with two changes:
- the company is stated as not registered for sales and service tax, and the question about it is removed;
- the section 65 note says no ratifying resolution has been passed yet, and asks the accountant whether one is needed.

## 2026-12-09 — Release #1031 (`staging` → `main`): the accountant's books, buyer promo, black customer emails

The founder asked for the release. Merge `687e8cbd` was deployed by the CI `deploy` job to box release `85275361`. All four Vercel frontends built.

The `docs-check` job failed on `main` as expected: §14 still named #1015. That is fixed here.

**Shipped:**
- #1026–#1030 (item 218);
- #1021 (item 150);
- #1022 (black customer emails);
- #1018 (PekanClip 4:3 covers);
- docs PRs #1016, #1017, #1019, #1020 and #1023–#1025.

**Prod checks after the deploy (read-only):**
- **Migrations:** all four ran in batch 101.
- **Health:** `/api/health` returned 200 and Horizon was running. No ERROR or CRITICAL entries in `laravel.log` since the deploy. The storefront and the admin return 200.
- **Statements on the deployed code:** each close is built on read (retro), with no warnings. Each journal balances, and the balance sheet check is 0.00 for every month. These match the pre-release dry runs.

  | Month | Journal (Dr = Cr) | Profit before tax | Cash at start + change = cash at end | Gap |
  | --- | --- | --- | --- | --- |
  | Sep | RM1,026.79 | −198.60 | 0.00 + 80.43 = 80.43 | −10.94 |
  | Oct | RM32,647.89 | −128.68 | 80.43 + 24,449.01 = 24,529.44 | −10.95 |
  | Nov | RM95,007.82 | 2,374.01 | 24,529.44 + 28,866.02 = 53,395.46 | −10.94 |

- **Settings:**
  - first financial year end 2026-12-31;
  - buyer promo on, with WhatsApp on and a minimum saving of RM2.00;
  - no account-code overrides; 41 accounts.
- **November pack:** built into a temp file on the box (63 files, 19 s), then deleted. It holds all seven `00-for-the-accountant/` files.
- **Buyer promo:** shown on 21 of the last 40 delivered orders. The example PG-QLUA15JXVBCK showed Pass Sultan RM43.03, saving RM4.33, with Night Market opening 2026-12-11 12:00 UTC. The receipt line rendered.

## 2026-12-09 — Checks: HitPay payout timing (item 212), seller optimizer blocked by Cloudflare (item 219), Search Console +4 weeks (item 178), DMARC reports

All read-only unless marked as a production write.

**HitPay payouts (item 212).** Read through the API (the stored `payment_gateways` key, via `tinker` on the box), about 21:00 MYT.

| Payout | Charges (`closed_at`, MYT) | Created | `arrival_date` | In the bank | Status |
| --- | --- | --- | --- | --- | --- |
| a366847d, RM424.51 | 11, 2026-12-04 12:41 to 12-05 21:49 | 12-07 09:30 | 12-08 | 12-08 18:37, Maybank, by IBG, exactly RM424.51 (founder) | `paid` since 12-09 15:06 (`updated_at`) |
| a3688770, RM1,697.15 | 25, 2026-12-06 01:18 to 22:31 | 12-08 09:30 | 12-09 | not by 21:00 | `request_pending` |
| a36a8a6d, RM1,622.42 | — | 12-09 09:30 | 12-10 | — | `request_pending` |

- **Pattern so far** (one payout seen settling): sales on day D, payout created on D+2 at 09:30, `arrival_date` D+3, money in the bank the same evening, status `paid` about 20 hours after the money. `reference` stays null even when paid.
- **For the grill:**
  - the arrived status is literally `paid`;
  - it lags the bank credit by about a day, so the date it flips is not the settlement date;
  - `arrival_date` matches the bank. This favours Q6 = `arrival_date`.
  - Payout 2 is still to confirm the pattern.

**Seller optimizer stopped by a Cloudflare challenge (item 219).**
- **Symptom:** runs 61 (11:00 UTC) and 62 (15:00 UTC) stopped in about a second, `stop_reason` "Unexpected Digiflazz panel response at product page: HTTP 403", with 0 SKUs read and nothing saved. Run 60 (12-08 22:00 UTC) was the last to complete: 1,261 SKUs read, 82 switches.
- **Cause:** `GET https://member.digiflazz.com/buyer-area/product` answers 403 with `cf-mitigated: challenge` ("Just a moment...") from the box and from the founder's own connection. The founder's Chrome passes it normally. It is not the stored session.
- **Scope:** the IP whitelist under Atur Koneksi → API (`159.223.39.16` for Development and Production, seen in the founder's Chrome) governs `api.digiflazz.com` only, which is unaffected: 15 orders delivered in the 6 hours before the check.
- **Not done:** getting past the challenge (browser headers, a copied `cf_clearance`). It would break Digiflazz's terms, the same line as item 186.
- **Next:** the founder asked Digiflazz support on 12-09 to let `159.223.39.16` through or to name an official seller-selection API.
- **Meanwhile:**
  - each SKU keeps the seller chosen by run 60;
  - the "stopped" alert goes out once per Malaysia day (`SellerOptimizerAlerts`), so later runs that day log nothing new.

**Search Console, +4 weeks (item 178).** Read in the founder's Chrome, for `pekangame.com`.

| Metric | 2026-11-11 | 2026-11-26 | 2026-12-09 |
| --- | --- | --- | --- |
| Indexed (report updated 4 Dec) | 10 | 10 | 15 |
| Discovered – currently not indexed | 41 | 39 | 35 |
| Other not indexed | — | 2 crawled | 2 crawled, 3 redirect, 1 noindex |
| Game pages indexed | none | MLBB Malaysia | MLBB Malaysia (crawled 5 Dec), MLBB Indonesia (4 Dec), PUBG Mobile Global (28 Nov) |
| Crawl Stats: Discovery / HTML | 2% / 9% | 7% / 11% | 10% / 14% (404 at 3%) |
| External links | 0 | 5 | 5, the same sites, still none to a game page |
| Web search clicks (3-month view) | 177 | 1,479 | 3,890 (10.5k impressions, CTR 37%, average position 3.4) |

- The other indexed pages are `/`, `/check-id` and five `/check-id/*` pages, `/price-list`, `/about-us`, `/track-order`, `/membership` and `/refund-policy`.
- **Read:**
  - The queries are almost all the brand ("game pekan", "pekan game", "pekangame", "geng pekan game").
  - Over three months, game pages took 9 clicks (MLBB Malaysia) and 1 (PUBG Mobile Global).
  - Indexing moves the right way. Backlinks to game pages (item 178 (1)) are still the lever.
- **Last check:** 2027-01-06.

**DMARC reports.**
- **Production write, 2026-12-08** (founder's go-ahead in chat): DMARC reports for `pekangame.com` moved to Cloudflare DMARC Management. Enabled it (Email → DMARC Management), then edited the `_dmarc` TXT to drop business@.
  - Before: `v=DMARC1; p=none; rua=mailto:business@pekangame.com`.
  - After (`dig` @1.1.1.1 and @8.8.8.8, re-checked 2026-12-09): `v=DMARC1; p=none; rua=mailto:ad30fa4043e14a979642ad82d2516c02@dmarc-reports.cloudflare.net`.
  - The five reports of 12-06 to 12-08 (Google, Yahoo, Zoho) all passed DMARC: Plunk/SES through aligned DKIM (SPF unaligned, envelope `amazonses.com`), Zoho through SPF and DKIM, no unknown senders.
  - Plan: `p=quarantine` around 2026-12-22.
- **Report still in business@ on 12-09** (founder asked; seen in Zoho Mail): Google's report for `pekangame.com` arrived at 20:44 MYT. Its attachment covers 2026-12-08 00:00–23:59 UTC, the day the record changed, so Google used the old `rua`. Reports from 12-09 on should go to Cloudflare.
- **Production write, 2026-12-09** (founder's go-ahead in chat): `pekangame.space` had never been moved. In Cloudflare, DMARC Management was enabled for the zone (it appended its own `rua`), then the `_dmarc` TXT was edited to drop the founder's Gmail.
  - Before: `v=DMARC1; p=quarantine; rua=mailto:<the founder's Gmail>`.
  - After (`dig` @1.1.1.1 and @8.8.8.8): `v=DMARC1; p=quarantine; rua=mailto:bd1c10ff88c54f25b4f1f530d987907e@dmarc-reports.cloudflare.net`.
  - The policy stays `quarantine`; SPF is unchanged (`v=spf1 include:amazonses.com -all`).
  - Reports for days before the change may still reach the Gmail for a day or two.

## 2026-12-10 — Item 85: drop `night_market_alerts` (the contract step, ADR-068 2026-11-29 addendum decision 11)

**Why.** `message_subscriptions` has held every Night Market opt-in since #911 (2026-11-29). The old table was kept as the expand–contract safety net. The founder asked to finish it.

**Checked first** (read-only on prod, 2026-12-10):
- **Readers and writers:** nothing in `app/`, seeders, routes or the frontends reads or writes `night_market_alerts`. Only its two migrations and the copy migration's test name it.
- **Rows:** all 5 are in `message_subscriptions` with the same ids, purpose and channel, and opt-out is null on both sides. The newest `updated_at` is 2026-11-28 09:06 UTC, before the copy, so no straggler was written after it and nothing needs re-copying.
- **New sign-ups:** 8 Night Market opt-ins since the release exist only in the new table.

**Built.**
- Migration `2026_12_10_100000_drop_night_market_alerts_table`: `dropIfExists`. Its `down()` recreates the empty table from the original migration.
- `MessageSubscriptionsMigrationTest` recreates the old table before replaying the copy, and asserts that the table is gone.

**Verified.**
- Local dev DB migrated.
- `tests/Unit` 360/360 and `tests/Feature` 4,424/4,424, run by directory. The whole suite in one process runs out of memory locally at phpunit.xml's 512 MB, with or without this change; CI runs it whole.
- One Notification test failed once and passed on rerun (flaky, unrelated).

**Item 85 still open:** the first real opt-in. On 2026-12-10, none of 24 active members has opted in, and the founder has no active membership to test with. The switch is on.

## 2026-12-10 — Item 219: the seller optimizer goes through the founder's Chrome (ADR-146 2026-12-10 addendum)

**What Digiflazz said.** No API for seller choice yet, and the server's IP cannot be whitelisted for `member.digiflazz.com`. Support suggested using Chrome. The founder told support plainly that the access is an automated seller-selection script on our server.

**Production write: headless Chrome test** (founder's go-ahead in chat).
- As `forge`: `npx @puppeteer/browsers install chrome-headless-shell@stable` into `~/chrome-test` (v160.0.8195.19, 291 MB). `ldd` listed 9 missing libraries.
- The founder installed them as root over SSH: `libatk1.0-0t64 libatk-bridge2.0-0t64 libatspi2.0-0t64 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libasound2t64` (Ubuntu 24.04). A first try from Forge Commands failed: it runs as `forge`, not root. The libraries stay; nothing uses them now.
- One page load of `/buyer-area/product`, no session, no disguise: the title was `Just a moment...`, with `challenge-platform` and Turnstile. So headless Chrome on the box does not pass.
- `~/chrome-test` and `~/.cache/puppeteer` were deleted afterwards (disk 15 GB → 14 GB used).

**Mode set to `off`** by the founder on `/middleware/seller-optimizer`, so the stopped runs stop alerting. Prod before: `live`, runs 61–63 `stopped` (HTTP 403).

**Designed.** Grilled with the founder (Q1–Q16) and stress-tested (S1–S12); recorded in the ADR-146 2026-12-10 addendum. The server still decides; a Chrome extension in the founder's own browser relays the panel calls.

**Built** (`feature/seller-optimizer-chrome-relay`).
- **Server side:**
  - `PanelRelay` puts one call in the cache and waits up to 120 s for Chrome's answer. `PanelClient` sends every call through it. Its cookie jar is gone.
  - `SellerRelayController` (`POST /api/seller-relay/poll`) is the extension's one endpoint. It takes a per-device bearer token, hashed in the new table `digiflazz_relay_devices`.
  - `digiflazz_seller_runs.relay_device_id` records which Chrome served each run.
  - The migration removes `panel_session_cookie` from the Digiflazz supplier's `api_config`.
- **Queue:**
  - The schedule now only queues a run (`SellerOptimizer::queueScheduled()`).
  - The per-minute task starts the oldest queued run once a Chrome is online and `ready`.
  - A run still queued after 3 hours is closed; a run still running after 60 minutes is closed as before.
- **Alerts:** three new kinds (no Chrome online, Chrome needs you, Chrome disconnected), each at most once a Malaysia day. A 403 with `cf-mitigated` ends the run as `session_expired` (`PanelException::challenge()`).
- **Admin:**
  - `/middleware/seller-optimizer` drops the cookie field and adds Chrome Devices: add (token shown once), remove, online/state, and "outdated" against `SellerOptimizerController::EXTENSION_VERSION`.
  - A queued run shows "Waiting for Chrome".
- **Extension** (`seller-relay-extension/`):
  - Manifest V3, plain JS, version 1.0.0.
  - It fetches only `allowlist.json`'s three calls, inside a pinned panel tab, with `redirect: 'manual'`. On a Cloudflare check it reloads the tab once, then reports.
  - Setup steps (Chrome profile, token, Windows wake timers) are in its README.
- **Tests:**
  - The optimizer tests run through `Tests\Support\HttpPanelRelay`, which also refuses any call not on the extension's allowlist. A new `PanelClient` call the extension would refuse therefore fails CI.
  - `SellerRelayTest` covers the poll, the hand-off to the right Chrome, the 120 s give-up, the 3-hour wait, the alerts, and the manifest version.
  - The cookie-renewal tests were deleted with the code they covered.

**Verified.**
- Local dev DB migrated.
- Backend `tests/Unit` and `tests/Feature` run by directory.
- Admin `tsc`, ESLint and unit tests pass.
- Not yet run in a real Chrome. The first Dry run after release is the check.

**Next:** release, then the founder installs the extension and a Dry run is compared with run #60.

## 2026-12-10 — Item 212: HitPay payouts 2 and 3 settled; PR 3b designed (ADR-022 2026-12-10 addendum)

Read-only (HitPay API through `tinker` on the box, with the stored `payment_gateways` key), about 12:00 to 14:00 MYT. Docs only.

**Payouts.** Payout a3688770 (RM1,697.15, `arrival_date` 12-09) and a36a8a6d (RM1,622.42, `arrival_date` 12-10) are both on the Maybank statement on 2026-12-09 at 21:51, as two separate IBG lines for their exact amounts (founder). The founder saw neither in the app up to 00:00 on 12-10 and next opened it at 12:00. Both turned `paid` on 12-10 at 12:56 and 12:59. So payout 3 was on the statement a day before its `arrival_date`. A fourth payout, a36c8d68 (RM1,016.21, `arrival_date` 12-11), is `request_pending`; pending balance RM1,843.64.

**Stress test.**
- Each payout is one Malaysia sales day (payout 1: 12-04 and 12-05), and equals its charges' gross less fee to the sen, except payout 1's RM0.85 fee waiver, which the charges' `net_amount` does not show. All 75 order charges match an order; the RM1 probe is the one unmatched charge.
- A payout has no bank or paid date; `remark` names its creation day; `reference` stays null.
- `GET /v1/payouts/{id}/charges` ignores `page` and pages only by `meta.next_cursor` (`per_page=10`: 10 + 10 + 5; `page=2` returned page 1 again). A sync on `page` would loop on page 1 once a day has more than 99 charges.
- CHIP's `Settled On` matches the Maybank statement date (founder).

**Decided** (ADR-022 2026-12-10 addendum; the founder left the boundary rule to Claude): record a payout when `paid`; book it on the statement's date, which is `arrival_date` unless the founder confirms another for a payout within three days of a month end; the close waits for both; daily job and Sync now only (the Payout Created webhook is dropped); the FX settlement fields move to item 117 (ADR-154 2026-12-10 addendum). Next: build PR 3b before the December close.

**Stress test, same day** (founder asked before merging). Three read-only reviews, one per layer, then checked by hand. The addendum was rewritten: a boundary payout is recorded only at the founder's Confirm (no date moved after recording); the close runs the sync itself and is refused while a payout created in the month is unrecorded or a settlement is an unaccepted variance; accepted adjustments enter `paymentProcessingGainLoss()`; the late alert counts from the last successful sync; gain/loss is dated by row `settled_on`. Production (read-only): 12 CHIP settlements, all `matched`; two CHIP files cross a month end (#7: 1 sen in October booked in November; #11: 0 sen).

## 2026-12-10 — Item 212 PR 3b-1: HitPay payout sync, backend and books (ADR-022 2026-12-10 addenda)

**Why.** HitPay payouts have reached Maybank since 2026-12-08 and nothing records them; December is the first close with HitPay. The founder split PR 3b in two: this backend half, then the admin screens.

**What shipped (branch `feature/item212-hitpay-payout-sync`).**
- `gateway_payouts` (one row per payout as HitPay last reported it), `HitPayPayoutSource` (payouts, charges and balance, by cursor), and `GatewayPayoutSyncService`: a paid payout outside the month-end window is recorded through the settlement core on its `arrival_date`; a payout in the window waits for the founder's Confirm with the bank statement's date, paid or not. Daily at 18:00 KL (`gateway-payout-sync`, ROUTINE), Sync now, and the month close, all under one lock.
- `payment_settlements` gains `currency`, `adjustment_sen`, `arrival_date`, `bank_credited_on` and the Accept fields; Accept and its Super Admin undo (`SettlementAcceptService`).
- Payment-processing gain/loss by each row's `settled_on`, with an unmatched row's whole net and each settlement's adjustment.
- The month close syncs first, then refuses while a payout created by the month end is unrecorded or a settlement dated in the month is an unaccepted variance; its preview lists the payouts (`payouts_to_record`).
- The late alert measures a synced gateway from its last sync, and adds payout lines (stuck after arrival, left `paid`, unrecordable).
- The pack's payouts CSV and the bank reconciliation show the payout's own amount, both dates, the adjustment and the Accept note.
- The literal guard test now covers `'hitpay'` too.

**Verified.**
- New tests: 12 for the sync (cursor paging with HitPay's real page sizes, the waived fee, an unmatched charge, the reference fallback, the window, the early-statement Confirm, a foreign currency, a closed month, an API failure, the alerts), 4 for Accept and the close guard, and a FinancialScenario flow: Touch 'n Go payouts in October, one on the statement a day before `arrival_date` and before `paid`; the close is refused until it is confirmed, then closes with no gap.
- **Read-only on production:** `HitPayPayoutSource` copied to `/tmp` on the box and run against the real API (GETs only; removed after). It read all four payouts: 76 charges, 75 matched to orders, payout 1 +RM0.85, the others exact.

**Gotchas.**
- The payouts list rejects `per_page=99` with a 422 (it takes 5, 10, 20, 25, 50, 100 or 1000); only the dry run on production showed it, since the first test fake accepted anything. The fake now enforces each list's real sizes.
- A charge's `payment_method` is an object, not a string.
- HitPay's `available` balance is 0 right after each payout, so the RM5 condition reads available plus pending.

**Production change at release:** the migration adds the table and columns (CHIP settlements' `adjustment_sen` backfilled from their own totals, 0 on all 12). The first daily sync records the paid payouts on their `arrival_date` (none of December's so far is in the month-end window); payout 1 is a variance for the founder to accept.

## 2026-12-10 — Item 212 PR 3b-2: HitPay payout admin screens (ADR-022 2026-12-10 addenda)

**Why.** PR 3b-1 (#1037) put the sync, Confirm and Accept behind API endpoints; the founder needs the screens to accept payout 1's difference and confirm any month-end payout before the December close.

**What shipped (branch `feature/item212-payout-admin-screens`).**
- Payment Settlements, HitPay tab: `GatewayPayoutsPanel` lists the payouts as HitPay last reported them (created, amount, arrival date, HitPay's status, and here: Recorded with a link, Confirm bank date, "Recorded once paid", or why it can't be recorded), the last sync time and Sync now. Confirm opens a dialog for the date printed on the bank statement.
- The settlement page: an Accept block for a difference (note required) and its undo for a Super Admin; a synced payout shows its dates, the payout's own amount with the adjustment spelled out, and no "attach original file" block (the detail endpoint now returns `settlement_source`).
- The month close's "Can't close yet" lists `payouts_to_record`, each linked to the HitPay tab.
- `accepted` counts in the tab's settlement total.

**Verified.** Admin `tsc`, lint, build and node tests; one backend test for `settlement_source`. A browser run on a throwaway sqlite backend with the real payouts' figures: the panel, the dialog (a payout HitPay doesn't know is refused with HitPay's 404 shown, nothing recorded), Accept then Undo, and December's close listing two payouts.

## 2026-12-10 — Release #1039 (`staging` → `main`): HitPay payout sync, seller optimizer Chrome relay, `night_market_alerts` dropped

The founder asked for the release. Merge `570c22b2` was deployed by the CI `deploy` job to box release `85351974`. `docs-check` failed on `main` as expected (§14 still named #1031); fixed here. The `gh pr merge` call returned a GitHub 504, but the PR had merged.

**Shipped:**
- #1037, #1038 (item 212);
- #1035 (item 219, Chrome relay);
- #1034 (item 85 contract step);
- docs PRs #1032, #1033, #1036.

**Prod checks after the deploy (read-only):**
- **Migrations:** all three ran in batch 102. `night_market_alerts` is gone; `message_subscriptions` has 13 rows. `digiflazz_relay_devices` exists.
- **Settlements:** the 12 CHIP settlements all have `adjustment_sen` 0. `gateway_payouts` is empty and HitPay's `last_synced_at` is null until the first sync.
- **Health:** `/api/health` returned 200 and Horizon was running. No ERROR or CRITICAL in `laravel.log` after the deploy. The only earlier CRITICAL was the reboot notice (01:00 UTC).
- **Schedule:** `app:sync-gateway-payouts` is listed at 10:00 UTC (18:00 KL).

**Next:**
- The first sync, or Sync now on the HitPay tab, records December's paid payouts.
- The founder accepts payout 1's difference (+RM0.85) with a note.

## 2026-12-10 — Item 212 fix: a payout's own amount shown with its adjustment added twice

**Found.** The first sync ran at 18:00 KL and recorded payouts 1–3 (settlements 15, 14, 13). Payout 4 is still `request_pending`. The founder asked why settlement 15 showed "our records" at RM422.64 against a HitPay payout of RM425.36.

HitPay paid RM424.51. The settlement page showed `file_net_sen + adjustment_sen`, but `file_net_sen` is already the payout's own amount. That added the 85 sen twice. `SettlementReconciliationReport`, the month-end pack and the processing gain/loss all read `adjustment_sen` once and were right; only the page was wrong.

**Payout 1, from prod's settled-transaction rows (read-only):**

| | RM |
|---|---|
| Our records: 10 orders, gross 430.82 less the customer-paid fees 8.18 | 422.64 |
| HitPay charged 8.15 in fees on those orders, 3 sen less than the customers paid | +0.03 |
| The RM1 probe of 2026-12-04, less its 1 sen fee (unmatched) | +0.99 |
| The fee waiver, not on any charge (`adjustment_sen`) | +0.85 |
| **HitPay payout** | **424.51** |

The 3 sen come from orders 1944, 1938 and 1931, where the fee the customer paid rounded 1 sen above HitPay's. This is the usual processing gain, not a variance. The settlement is in variance only for the probe and the 85 sen, which the founder accepts with a note.

**Fixed (branch `fix/item212-payout-kpi-double-count`).** The KPI shows `file_net_sen`. Its sub-line shows the payments' net as `file_net_sen − adjustment_sen`. Admin `tsc` and lint pass.

## 2026-12-10 — Curlec ticket 108151: methods enabled, MYR only; founder's reply sent

**What happened.** On 2026-12-08 at 18:19, Curlec enabled DuitNow QR, e-wallets, FPX and domestic cards on the account. They also answered on international cards (3.3% + SST, requirements still pending from their team), currency (**MYR only**: no USD, SGD or PHP charging; the card-issuing bank does any FX; settlement is in MYR) and PayPal (card pricing; separate enablement on request). Their ticketing system then sent two generic "please review our previous email" reminders for ticket 108151.

**The founder replied on 2026-12-10 in the 108151 thread.** The reply asks for S2S JSON v2 for e-wallets and FPX only, with no cards, and whether the `authenticate` URL goes straight to the wallet or bank. It says international cards wait for Curlec's requirements before a decision, and PayPal is not needed for now.

**Effect.** Because Curlec charges in MYR only, it cannot serve [ADR-154](./adr/ADR-154-multi-region-storefront.md)'s phase 2 as a USD region. That leaves HitPay cards (or PayPal later) for a USD region. Wallets and FPX go through Curlec only once S2S is enabled (item 214 and ADR-022).

**Live check, 2026-12-10 (the founder ran a read-only script that takes the live key from `backend/.env`).**
- `GET /v1/methods` shows the same methods as 2026-12-03: cards (Visa and Mastercard, credit, debit and prepaid), FPX (all banks, retail and `_C` corporate), and Boost, GrabPay and Touch 'n Go wallets. **DuitNow QR is still not listed**, although Curlec's 2026-12-08 email said it was enabled. ShopeePay is still absent too.
- `POST /v1/payments/create/json` with an empty body still answers "The requested URL was not found on the server." So **S2S is still off**.

## 2026-12-11 — HitPay method probe: GrabPay and Grab PayLater give a direct link; ShopeePay does not

**Why.** The founder saw more wallets and pay-later options on HitPay and asked which ones we can integrate. HitPay has no API that lists the methods enabled on an account, so the founder ran a probe script that reads the key from `backend/.env`. For each method, the script did what the Middleware Test does: it created a RM10 request for that one method with `generate_direct_link`, printed only the link's host, and deleted the request at once (every delete returned HTTP 200). No charge was made and nothing was booked.

| Method (HitPay code) | Result |
|---|---|
| `touch_n_go` | OK, direct link `m.tngdigital.com.my` (live today) |
| `grabpay_direct` | **OK**, direct link `partner-api.grab.com` |
| `grabpay_paylater` | **OK**, direct link `partner-api.grab.com` |
| `shopee_pay` | Enabled, but "Specified method does not support direct link" (QR only) |
| `duitnow`, `fpx`, `card` | "Specified method does not support direct link" |
| `shopee_pay_later`, `atome`, `shopback` | Unavailable for our account |

No method returned `direct_link_app_url` (the app deep link).

**What this means against [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md).**
- GrabPay fits the 2026-12-04 addendum's decision 1 ("one more method row after it is switched on and tested"). It needs no new design: one `HitPayGateway::METHODS` entry, a migration that adds the row switched off, and the storefront logo. HitPay's pricing page lists GrabPay at 2%.
- ShopeePay is confirmed QR only through the API, so it stays "not planned".
- Grab PayLater is buy-now-pay-later. It needs its own grill before it is built: its fee (not on the pricing page read on 2026-12-04), refunds and disputes, and the policy text.

Docs sources (read 2026-12-11): `docs.hitpayapp.com/apis/guide/payment-methods-reference` (codes) and `.../embedded-qr-code-payments/domestic-qr` (direct-link support).

## 2026-12-11 — GrabPay on HitPay, built and shipped off ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-11 addendum)

**What shipped (branch `feature/hitpay-grabpay`).**
- **`HitPayGateway::METHODS`:** `grab_a` → `grabpay_direct`, covered by a test.
- **Migration:** adds the GrabPay `payment_methods` row in the same shape as Touch 'n Go's. It is off, 2%, on the storefront and Membership, and inserted only where methods already exist (production).
- **Storefront:** shows GrabPay's own mark (`grabpay.svg`), cut from the e-wallet lockup.

- **Admin Orders and Reports → Sales name the method that took the payment** (the addendum's decision 5):
  - list, detail and the "Sales by payment method" card read `PaymentMethod::paidThroughLabel()`;
  - the report splits a category only when it has more than one method;
  - the Orders workbook's fee note no longer says "passed to CHIP".

**Gotcha.** The generic e-wallet fallback (`ewallets.svg`) also carries Touch 'n Go, ShopeePay and "Pay with CHIP" artwork. Without its own mark, GrabPay would have shown CHIP branding.

**Production check (read-only, 2026-12-11).** All paid orders were grouped with the new rule:
- FPX 490, DuitNow QR 1,069 (one row, including the old `duitnow_qr` order), e-wallet 117, wallet 133, voucher 26;
- the 26 voucher covers keep "voucher", although their channel is `fpx` or `dnqr`;
- e-wallet splits into Touch 'n Go and GrabPay once the GrabPay row exists.

**Verified.**
- Backend suite: 4,813 passed. `GalleryImageControllerTest::test_store_rejects_a_file_over_the_dimension_limit` was left out because it runs out of memory in the full local run; it passes on its own, and the code it tests is unchanged.
- Storefront `tsc`, lint and 106 node tests pass. Admin `tsc`, lint and 31 node tests pass.
- Dev DB migrated.

**Next.**
1. Release.
2. The founder switches GrabPay on in Middleware and presses Test.
3. The first real payment is followed end to end, with the extra checks in the addendum's decision 2.

## 2026-12-11 — ShopeePay through HitPay is QR only, on a phone too; HitPay's answers

**HitPay's email reply (2026-12-11).**
- **PayLater by Grab** supports `generate_direct_link` and uses the same flow, webhooks and T+2 as GrabPay; the fee is 6.5%. It comes with the GrabPay application ("GrabPay + Grab PayLater"), and our probe on 2026-12-11 already got a link for it. HitPay is still checking:
  - whether a PayLater payment can sit pending while Grab approves the customer;
  - settlement, default risk and disputes;
  - whether game credits are allowed.
- **ShopeePay** has no direct link. HitPay said its checkout page "opens the Shopee app on mobile" and passed our direct-link request to its product team.
- **SPayLater** is switched on separately, after Shopee's risk review (about 30 days, Shariah-compliant). It is capped at RM100 a transaction, costs 2.2%, and has no direct link.

**Founder's test of HitPay's ShopeePay page.** The founder opened a live RM1 request without paying, on an iPhone: first in Telegram's in-app browser, then in Safari with the Shopee app installed. In Safari the page asked for an email address, then showed a ShopeePay QR with a 3-minute timer, and it never opened the Shopee app.

A `generate_qr` probe returned only an EMV payload of 173 characters (no URL, no `direct_link`). Both test requests were deleted with HTTP 200.

**Result.** ShopeePay stays not planned ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-11 addendum, decision 4). The founder sends HitPay the screenshots and asks again.

## 2026-12-11 — Release #1044 (`staging` → `main`): GrabPay on HitPay (shipped off), admin names the payment method, payout KPI fix

On the founder's go-ahead: `staging` → `main`, merge `93b04b70`, carrying #1040–#1043. The deploy job succeeded. `docs-check` failed on `main` only because PRD §14 still named #1039; this entry's PR fixes it.

**Prod checks after the deploy (read-only).**
- **Release:** `current` is at `93b04b7`.
- **Migration:** `add_hitpay_grabpay` ran in batch 103. Row `grab_a` is GrabPay, `ewallet`, `hitpay`, `is_active` 0, 2.00%, on the storefront and Membership, off for reseller top-up.
- **Public catalog:** still lists DuitNow QR, Touch 'n Go and FPX, so customers see no change.
- **Sales report** (`paymentMethodBreakdown`): DuitNow QR 1,069; "Online Banking (FPX)" 490; "Touch 'n Go eWallet" 119; wallet 133; voucher 26. E-wallet is now named by method, because the category holds two rows.
- **Health:** `/api/health` returned 200. No ERROR or CRITICAL in `laravel.log` since the deploy.

**Seen in the log before the deploy, not caused by this release.**
- 2026-12-10 16:13 UTC: a supplier-balance CRITICAL. The DigiFlazz balance is expected to run out at the end of Monday 14 December.
- 2026-12-10 19:30 UTC: "Closed month moved". October RM129.22 → RM129.21, November RM4,205.27 → RM4,205.28. Release #1039's [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-10 addendum, decision 13, predicted this one-off move. It dates gain/loss by each row's `settled_on`, not by its file's `date_to`. CHIP file #7 (2026-10-31..11-01) holds one row settled 10-31 with a 1 sen fee difference, so that sen moved from November to October. File #11 (11-26..12-02) also crosses a month end, but its difference is 0 sen. Read-only on prod (2026-12-11): each month's only changed line is CHIP gain/loss (stored `profit_lines` vs live), and no October or November settlement row was written after the 12-09 closes. The net move is 0 and no data is patched. That night's check was the first run of the new code.

**Next.**
1. The founder switches GrabPay on in Middleware and presses Test.
2. The first real payment is followed end to end (the addendum's decision 2).

## 2026-12-11 — Curlec ticket 108151: S2S on, cards off; S2S Redirect reaches Touch 'n Go

**Curlec's reply (2026-12-11).** S2S is enabled on the account. Enabling it switched off card payments at account level. Curlec offered three set-ups: (1) S2S for FPX and e-wallets, no cards; (2) no S2S, with cards, FPX and e-wallets on Standard Checkout; (3) S2S and cards together, which needs a PCI-DSS certificate. PayPal is noted as not needed. Whether the `authenticate` URL goes straight to the wallet or bank awaits their team. **The founder replied choosing option 1**, and asked again about the URL and why DuitNow QR is still unavailable.

**Account, read 2026-12-11** (`GET /v1/methods?key_id=…`; the same call with Basic auth and the secret answers "Authentication failed"). Cards off (`card`, `credit_card`, `debit_card` false, every network 0). FPX on, 42 banks. Wallets Boost, GrabPay and Touch 'n Go on. `duitnow_qr` false. `paypal` absent.

**Live test, nothing paid (founder ran a scratch script; every payment below expires unpaid).**
- `POST /v1/payments/create/json` (order + `method=wallet`, `wallet=touchngo`, customer `ip`, `user_agent`, `referer`) answered 200 with one `next` action, a `pg_router/v1/payments/{id}/authenticate` URL. Opened on an iPhone and on the Mac, that page showed only "Payment failed", while the payment stayed `created` with no error fields. It failed for both `pay_UAahJCALGtZZqD` and `pay_UAajZlBgEzihuX` (the second with the founder's own number and the same network). Only Curlec can say why.
- `POST /v1/payments/create/redirect` with the same body (`pay_UAakikdiElYfeM`, order `order_UAakiPsRUmsy9j`) answered 200 with an HTML page. Its only navigation is a 0-second `meta refresh` to `m.tngdigital.com.my/s/cashier/…`. Its scripts are Curlec analytics and a mobile-SDK bridge, and it has no form. In iPhone Safari that URL opened TNG's cashier (LWF GROUP SDN BHD, RM1.00, "Open TNG eWallet app"), and the app showed Confirm Payment for `UAakikdiElYfeM`. Not paid.

**Effect.**
- Curlec's S2S Redirect meets [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-03 decision 4: the customer goes straight to the wallet. Since the page is only a redirect, a backend can send the customer to the wallet URL itself, the way HitPay's `direct_link` works. The second 2026-12-04 addendum's decision 3 assumed we would have to serve Curlec's HTML from our own domain. Checked for Touch 'n Go only; FPX and other wallets may answer differently.
- With cards off on Curlec, item 214 (domestic cards) has only HitPay's drop-in left.
- The founder chose to build Curlec for Touch 'n Go and GrabPay (1.5%, against HitPay's 1.9% and 2.0%). The design grill started the same day.

## 2026-12-11 — Curlec design accepted: Touch 'n Go, GrabPay and Boost through S2S Redirect (item 220)

**What happened.** The founder chose Curlec for its cheaper wallets (1.5% against HitPay's 1.9% and 2.0%, plus Boost). The design was grilled with the founder (Q1–Q22) and is recorded in [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md)'s 2026-12-11 Curlec addendum. Design only; no code.

**More probes, nothing paid.** GrabPay (`pay_UAb4eGsWjUuURy`) and Boost (`pay_UAb63FG7zIOCpD`) answer S2S Redirect with a form that posts itself to `securepay.e-ghl.com`, not a `meta refresh`. Opened on the Mac, GrabPay's form landed on Grab's own login (`weblogin.grab.com`), with no Curlec or e-GHL page. The page adds a risk token only when `window.RazorpayShield` exists, and no page loads that script. Hence the addendum's own hand-off page: a form we build ourselves, never Curlec's HTML.

**Stress test.** Three reviewers ran in parallel: checkout and lifecycle; ledger and settlement; downstream readers and operations. Top findings, re-checked in code before they went to the founder:
- the shared webhook answers 404 or 409 to a verified event it cannot match (`PaymentEventRouter.php:78`, `:147`), which would make Curlec switch off its webhook after 24 h;
- a sync gateway with no payout source drops out of the close guard silently (`GatewayPayoutSyncService::syncedGateways()`);
- HitPay's RM5 payout minimum is hard-coded for every sync gateway (`SettlementReconciliationService.php:49`);
- Membership sends no phone, and Curlec requires `contact`;
- a Curlec attempt never reaches a final state unless the adapter decides it at the payable window.

Each became a decision. The general ones (hand-off store, payout minimum per source, close guard, webhook-silence watch, one-action gateway switch) cover CHIP and HitPay too.

**Founder's question on the fee.** If Curlec charges no SST, the customer's 1.62% exceeds Curlec's fee. Sales exclude `transaction_fee`. The excess is payment-processing gain in the settlement's month, the same line CHIP and HitPay rounding uses, so the books are right either way. The founder kept 1.62% until the first payment's `fee` and `tax` or Curlec's answer.

## 2026-12-11 — Curlec PR A built (item 220): adapter, hand-off store, webhook rules, close guard

**What.** Branch `feature/curlec-gateway`, ADR-022 2026-12-11 Curlec addendum decisions 1–16 and 18–23:
- `payment_handoffs` (gateway-neutral, `hitpay_direct_links` copied in and kept as a read fallback); `PaymentHandoffController` serves our own form page (CSP with a hashed script) and the `POST` return.
- `PaymentRequest` carries the customer's IP and browser.
- Webhook: a gateway that declares `webhookDisablesAfterFailures()` (Curlec) gets 2xx for any signed event, and an unapplied one is emailed. `payment_gateways.last_paid_webhook_at` feeds the daily silence line.
- `PayoutSource::payoutMinimumSen()` (HitPay 500); an unread balance no longer silences the late-settlement alert. A month cannot close while a "sync" gateway with paid, unsettled payments has no payout source.
- Switching a method on turns its other gateway's row off in one transaction (was a 422). Admin labels add "· Curlec" or "· HitPay" where a method has two gateways.
- `CurlecGateway` + `CurlecCredentials`; rows `tng_b`, `grab_b`, `boost_b` off at 1.62%; the literal guard now loops over every adapter folder.

**Found while building.**
- The real GrabPay page has a second, action-less `form2`; "exactly one form" would have refused Curlec's own page. Only forms with an action count.
- `RouteAccessTest` had not been told about the new public hand-off routes.
- The first stamp used `updateOrCreate`, which failed on a missing `api_config`; it is now `firstOrCreate` then update, and a test proves stored credentials are untouched.
- Checked on prod (read-only) that CHIP and HitPay webhooks arrive, so the silence line will not fire falsely. Nginx keeps only error logs, so the check used timing: of the last 7 days' paid orders (CHIP 268, HitPay 121), none was Paid 30+ minutes after creation, while the poll only looks after 30 minutes.
- Boost's site serves HTML for every asset path to a script, so no official Boost mark was fetched; Boost shows the generic e-wallet lockup until the founder supplies one.
- The full suite runs out of PHP's 512M limit in one process locally (a gallery upload test, passes alone); run in parts, as CI does.

## 2026-12-11 — Curlec: no SST on its fees; rows ship at 1.5%

Curlec answered the SST question: it charges no GST or SST on transaction fees, so `tax` stays 0 and the fee is exactly 1.5%. The Curlec rows were not yet on prod (#1048 on staging, unreleased), so their migration now seeds 1.50% instead of 1.62%: no panel step and no expected payment-processing gain. The JSON-flow answer ("not completed on the customer's end") gave no cause; Redirect, which we use, is still being confirmed by Curlec. ADR-022 addendum of the same day.


## 2026-12-11 — Docs audit after #1049: PRD §14–§16 against prod

The founder asked for a full docs check before a new session. Each fact was re-read from git or prod (read-only).

**Found and corrected.**
- **GrabPay is on.** The founder switched `grab_a` on at 11:14 MYT after a passing Middleware Test; §14, §10 and §15 still said off. Its only attempt (`PG-BV7WH8DMZB48`, RM21.92, 11:15 MYT) went unpaid and ended at the payable window (12:00). No GrabPay payment yet.
- **Curlec was written as "built"** in §6, §10 and §12. It is on `staging` only (#1048, #1049), not released.
- **Item 212 closed.** Its Details still said PR 3b waited for the first payout. In fact the sync was released in #1039 and its KPI fix in #1044. On prod the sync has recorded payouts 1–3 (settlements 15, 14, 13), payout 1's +RM0.85 is accepted, and payout 4 (RM1,016.21, arrival 2026-12-11) is `request_pending` as expected. Items 218, 214 and 117 no longer wait on it.
- **New item 221:** GrabPay's first real payment to follow, plus ShopeePay and Grab PayLater, which wait on HitPay's written answers. The founder's ShopeePay follow-up with the iPhone screenshots is sent, with no reply yet. A second email with the remaining PayLater questions was drafted for the founder.
- **§14 additions:** what is on `staging` but not released, and that the box still waits for a reboot. Unattended upgrades on 2026-12-09 installed a new kernel; it runs 6.8.0-151 and `/var/run/reboot-required` is present.

**Unchanged, re-checked.** Item 219 has no Chrome registered (`digiflazz_relay_devices` empty). Item 85 has no Membership reminder opt-in yet (`message_subscriptions` holds only `night_market`, 14). Closed months are September to November. Paid orders by gateway, all time: CHIP 1,597, HitPay 129 (storefront), plus 134 wallet orders through the bot.


## 2026-12-11 — Seller relay installed; Dry runs stopped part-way; a relayed call is now kept until answered (ADR-146 2026-12-11 addendum)

**Installed.** The founder loaded `seller-relay-extension/` (1.0.0) in a "PekanGame Bot" Chrome profile on their MacBook and registered it on `/middleware/seller-optimizer` (device 1, "MacBook"). Run 64 stopped at once on a Cloudflare check, which the founder passed by hand in the panel tab. Mode set to Dry run.

**Dry runs stopped part-way.** Runs 65, 66 and 67 stopped with "Chrome stopped answering for 120 seconds" after 150, 87 and 15 SKUs (baseline: run 60, 2026-12-08, 1,261 SKUs, about 18 minutes). Between runs 65 and 66 the founder kept the panel tab always active in Chrome's Memory Saver settings; run 67 ran with DevTools open on the extension's service worker. Both still stopped. The extension kept polling with `ready`, its console showed no error, and prod's Laravel and nginx error logs had nothing. The error that ended the extension's loop was lost because every poll rewrote its one status line.

**Cause and fix.** The poll took the call out of the cache, so a call the extension lost between taking it and posting its answer was gone for good. The run then waited 120 s and stopped. The poll now leaves the call until its answer arrives. The extension keeps its last answer in session storage, re-sends it after any restart, and never fetches an answered call twice. It also retries a failed post (1–8 s), restarts at once mid-run, gives each panel call 60 s, keeps the panel tab from being discarded, and keeps `lastError` apart from its status. A status-0 answer (a timeout or a refused call) now stops the run with Chrome's reason; before, `PanelRelay` could not build a response from it. Extension 1.0.1.

**Also corrected.** "The next run carries on" was wrong: a stopped run's successor reads every SKU again from the first. The stop message and the alert say so now.

**Next.** Release, then **Reload** the extension (admin shows 1.0.0 as outdated), and run a Dry run to the end of the list.


## 2026-12-11 — Release #1052: Curlec (rows off) and the seller relay fix

Released `staging`→`main` on the founder's go-ahead. Merge `74c868f`. Prod checked (read-only) after the deploy:
- the migration `2026_12_11_200200_add_curlec_wallets` ran, adding three Curlec rows, all off;
- the server expects extension 1.0.1.

The main CI's `docs-check` failed only on PRD §14's latest-release line, which this entry's PR updates. Next: the founder reloads the extension and runs a Dry run (item 219), then sets up Curlec (item 220).


## 2026-12-11 — Curlec Test said "invalid_contact" with no keys saved; Boost gets its own mark

The founder ran the Middleware Test on the Curlec rows and got `invalid_contact`. Prod has no `payment_gateways` row for Curlec yet (no keys saved), and the gateway checked the contact before the keys, so the message named the wrong cause. `CurlecGateway::createPayment()` now answers `not_configured` first, naming the Middleware page.

The storefront showed Boost with the old e-wallet lockup, which is CHIP's "Pay with CHIP" artwork (Touch 'n Go, GrabPay, ShopeePay). No e-wallet goes through CHIP, so that lockup is removed. Boost now uses its app icon as Boost publishes it on Google Play (the same mark Curlec's checkout shows), with rounded corners to match Touch 'n Go. An e-wallet with no mark of its own now shows the neutral wallet glyph.


## 2026-12-11 — Wallets move to Curlec; first Curlec payments; HitPay's PayLater answers

**The switch (founder).** After saving the Curlec keys (18:27 MYT) and a passing Middleware Test, the founder switched `tng_b` and `grab_b` on at 18:28 MYT, which turned HitPay's `tng_a` and `grab_a` off in the same step (ADR-022 Curlec addendum, decision 3). `boost_b` stays off. Reason: Curlec's 1.5% is below HitPay's 1.9% (Touch 'n Go) and 2% (GrabPay). HitPay stays the fallback, one switch away. This is the founder's choice for now, not a retirement of HitPay.

**First payments (prod, read-only, 22:30 MYT).**
- Touch 'n Go: 4 paid (`PG-HEPOCC9D3EXA`, `PG-MPZY4HVLIY9Y`, `PG-F1KRXEIKNELB`, `PG-HYFONSYZRBCG`), 1 failed. The webhook arrived (`last_paid_webhook_at` 21:27 MYT), and the fee is read back from Curlec.
- GrabPay: 1 attempt (`PG-ZUWEVXXRZ5YU`), failed. No GrabPay payment has succeeded yet on either gateway.
- `PG-5BKBKZRDY89Y` (`tng_b`, 18:12 MYT) was created before the keys were saved, so it has no `payment_ref` and stays Pending. That is the existing "stuck at Pending, retryable" state of a failed gateway call; unpaid, no money moved, no patch. #1054 makes the Test name the missing keys.
- **Fee is consistent with no SST.** Curlec's fee is 1.5% of the amount **rounded up**: 40.56 → 61 sen, 86.98 → 131, 4.87 → 8, 43.48 → 66.

**Finding: a 1 sen gap on most Curlec orders.** `CheckoutTotalService::grossedUpFee()` rounds the customer's surcharge to the nearest sen, settled on CHIP's rounding (ADR-024 2026-11-01 addendum). Curlec rounds up, so the surcharge was 1 sen below Curlec's fee on 3 of the 4 orders (130 vs 131, 7 vs 8, 65 vs 66). The fix is a per-gateway rounding rule in that one seam; it is money-critical, so it waits for the founder's go-ahead.

**HitPay's reply (2026-12-11).**
- ShopeePay: Malaysian accounts show the QR on every device, mobile included; opening the Shopee app from checkout is not available in Malaysia. App-to-app is added to the open request with HitPay's product team, no date. Stays not planned.
- PayLater by Grab: RM0.50 minimum per payment, no practical maximum on HitPay's side (up to RM999,999); the customer's own Grab PayLater limit applies. Still being checked by HitPay: approval time and webhook, our store-credit policy, whether the 6.5% includes SST, required wording/logo/terms at checkout, and point 4 (settlement, default risk, disputes, game credits) for PayLater by Grab and SPayLater.
- The founder wants Grab PayLater. ADR-022's 2026-12-11 GrabPay addendum (decision 4) says it is not added, so it needs an addendum and grill; the switch-on waits on HitPay's point 4 in writing (§16 item 221).

## 2026-12-12 — Grab PayLater built (off); per-method minimum order; one category seam (ADR-022 2026-12-11 PayLater addendum)

**What shipped (branch `feature/grab-paylater`, one PR with the addendum).**
- `payment_methods.min_order_sen` (default 0) and the `paylater_grab_a` row: HitPay `grabpay_paylater`, 6.50%, minimum RM20, storefront only, **off**. The migration inserts the row only where payment methods already exist.
- One predicate, `PaymentMethodFeeConfig::allowsAmount()`: the fee base (price after every discount, before the fee) must reach the minimum; a fee base of 0 (full voucher cover) always passes. `CheckoutTotalService` throws `PaymentAmountBelowMinimumException` (422 on `channel_code`), so checkout, Membership's cheapest-method price and the preview all route through it.
- `POST /api/checkout/preview-totals`: `channel_code` is optional; the response adds `fee_base_sen` and `channel_allowed`. When the picked method misses its minimum, the preview answers without its fee instead of failing.
- `PaymentCategory` enum: the one place for a category's name and checkout order (`orderSql()` sorts `PaymentMethod::offered()`, so storefront, portal and the reseller bot list methods in one order). The public catalog returns `category_label`, `method_key` and `min_order_sen`; the storefront groups by them (the hardcoded `CHANNEL_GROUPS` is gone) and picks a mark by `method_key`.
- Labels from the backend everywhere: `PaymentMethod::customerLabel()` (WhatsApp status card, payment receipt, `payment_method_label` on track-order and its broadcast) and `orderMethodLabel()` (admin order list/detail, admin and affiliate reports). The admin's and the portal's own label maps are gone. Two old bugs closed with it: WhatsApp said "via EWALLET", and the admin Payment Methods filter had no DuitNow QR (its buttons now come from the data).
- `/middleware/payment-methods`: a "Min RM" field beside the fee; saving it also clears the public catalog cache.
- Storefront: a method below its minimum stays visible, greyed, with "Minimum RMxx"; when a voucher or promo lowers the total under the minimum of the picked method, the pick is cleared with a note.

**Verified.** Backend: 2,859 tests in the payment, checkout, order, report, notification and reseller areas. Storefront, admin and portal: tsc, lint and node tests. Local browser (Playwright, PayLater switched on in the dev DB only with a RM100 minimum, then put back): an RM99 package shows the PayLater tile disabled with "Minimum RM100.00"; `preview-totals` answers `channel_allowed: false` with no fee.

**Gotcha.** The reseller bot's "first method" test caught the catalog and `offered()` sorting differently once the catalog sorted in PHP; the order now lives in the one query.

**Not done.** Switching PayLater on: §16 item 221.


## 2026-12-12 — Seller relay: the run's wait wiped Chrome's answer (ADR-146 2026-12-12 addendum)

**Symptom.** On extension 1.0.1 (confirmed on prod: `extension_version` 1.0.1, Chrome Ready), the scheduled Dry runs 70 (19:00 MYT) and 71 (23:00 MYT) on 2026-12-11 stopped with "Chrome stopped answering for 120 seconds" after 0 SKUs.

**Trace (read-only, plus two Dry runs the founder approved: 72 stopped at 3:12 am, 73 after 216 SKUs).**
- The extension's status history (its `chrome.storage.local`) showed it awake and polling every 5 s with `running: true` and no call to take, for the whole 2 minutes. So Chrome was not the one that stopped.
- During run 72, the run process (`--requested`, pid alive) was polling `answer:8a83467b…`, while neither that answer nor any request was in Redis. The same answer appeared in Redis only after the run stopped, re-sent by the extension.
- `redis-cli MONITOR` during run 73: `SETEX answer:7f343817…` from the poll at .399, then `DEL answer:7f343817…` from the run at .402. `Cache::pull` is a read then a delete, and it deletes after a miss, so an answer landing between the two was wiped.
- Ruled out: Redis eviction (`evicted_keys:0`, 3.5 MB of 256 MB), answer size limits, Mac sleep, an outdated extension.

**Fix.** `PanelRelay::send()` reads the answer and deletes it only on a hit. Test `test_an_answer_that_lands_between_read_and_delete_is_not_lost` stores the answer inside the read; it failed on `pull` with the production message and passes now.

**Stress test (local Redis, outside the repo).** 1,000 relayed calls per version, the answer 0–250 ms after the call, 10% sent twice: `pull` lost 9, read-then-delete lost 0 and mispaired 0. A second profile (answers within 5 ms) lost none for either version, because the answer lands before the first read; it proves nothing either way.

**Considered and dropped.** Storing only the answer to the current call (to stop the extension's idle re-send keeping one ~30 KB stale answer alive): it would drop the retry of an answer whose first post died between withdrawing the call and storing the answer. Kept as is (addendum decision 3).

**Not done.** Resume or immediate retry of a stopped run: decided only if runs still stop after release.

## 2026-12-12 — PayLater: HitPay's written answers and the founder's decisions; payout alerts count working days (ADR-022 2026-12-12 addendum)

**HitPay (2026-12-12, email).** Default risk is Grab's or Shopee's. A dispute decided for the customer is deducted from our HitPay balance, and Grab may ask for a refund even when the customer was offered store credit. Game credits are reviewed case by case; Grab can switch PayLater off for cash-out or resale. Approval happens in the Grab app; `payment_request.completed` only on success; refunds from the dashboard or API about 2 days after payment. Affiliate storefronts on their own domains (PajoStore) may use it through our account. Display terms: HitPay is asking Grab.

**Founder's decisions.** Go ahead on HitPay's switch-on and switch off if Grab objects; the 6.5% is flat with no SST; no maximum order (PayLater buyers spread larger purchases: 343 of 1,896 paid orders in the last 90 days were above RM100, the largest RM684). PayLater stays off until a dispute can be recorded: the realistic case is a failed order (66 of 1,896, 3.5%) whose buyer holds a store-credit voucher and still wins a refund from Grab, and a `customer_cash` voucher cannot be revoked today.

**Payout alert.** HitPay payouts due Friday 2026-12-11 (Selangor holiday) and Saturday 2026-12-12 were still `request_pending` at the last sync. The "not paid two days after its arrival date" line counted calendar days and would have emailed a false alarm on Monday 2026-12-14. It now counts two working days (`addWeekdays(2)`); a weekday public holiday can still alert early. Test: a Friday-due payout is not late on Tuesday and is late on Wednesday.

**Curlec (read from its dashboard).** Settlement T+2 working days at 1 PM, bank holidays excluded, so the first settlement is due Tuesday 2026-12-15. The daily "Payments not settled — Curlec: 8 paid payment(s) whose settlements cannot be read yet" email is the close guard and repeats until PR B (`CurlecPayoutSource`). The "Payment successful" emails to business@pekangame.com are Curlec's merchant notice, one per payment; the setting is only the recipient address. Open: whether Curlec also emails the customer under the brand "LWF GROUP SDN BHD".

## 2026-12-12 — The surcharge follows each gateway's own fee rounding (ADR-024 2026-12-11 addendum, #1056)

Merged to `staging` in #1056; not released. Its build-log entry waited for docs PR #1055, which edited the same lines.

**Why.** The surcharge was always rounded half up, CHIP's rule. Read-only on prod: CHIP rounds half up (840 of 840 equal); HitPay rounds its 1.9% down (our surcharge 1 sen over on 58 of 130); Curlec rounds its 1.5% up (1 sen short on 3 of 4, the finding in the 2026-12-11 entry).

**What.** `PaymentGatewayCredentials::feeRounding()` declares each gateway's rule (CHIP half up, HitPay down, Curlec up; an undeclared gateway keeps half up). `PaymentMethodFeeResolver` carries it in `PaymentMethodFeeConfig`, and `CheckoutTotalService::grossedUpFee()` finds the fixed point in integer arithmetic. One seam serves checkout, its preview, Membership and the wallet top-up. Stored fees are never recomputed.

**Checks.** CHIP's fee is identical to the old code on 1.2M cases (bases 0–RM2,000, six rates). A new invariant test asserts surcharge = the gateway's cut for all three roundings, and real Curlec and HitPay orders are reproduced. CI green.

## 2026-12-12 — PayLater dispute recording designed; hold, then a PekanGame pilot; docs audit (ADR-022 2026-12-12 dispute addendum)

Docs only. Design, not built (PRD §16 item 222).

**Grill.** Q1–Q14 with the founder in Malay. The dispute states got plain labels at the founder's request ("kalah/menang" was unclear): Disputed – under review, Refunded to payer by Grab (button Payer refunded), Dispute rejected – no refund.

**Stress test.** Three read-only forks, one per layer (checkout and pricing; ledger, fulfilment and compensation; reports and accounting). Eight gaps, all folded into the addendum:
1. A refunded order was not "compensated", so resend, retry or a late paid webhook could pay out twice: it joins `Order::isAlreadyCompensated()` and its mirrors.
2. A failed order's store credit stayed spendable during a dispute: a hold derived from `sourceOrderIds()`, checked in `assertUsable()`, `merge()` and `refundInCash()`.
3. Closing the whole voucher would take merged credit from other orders: only `min(remaining, that order's compensation)`, and `balanceAsOf()` follows it.
4. A late supplier result needed the same guard as `refundInCash()`.
5. The reopen ledger reason was hardcoded: the reason becomes a parameter.
6. No account for the refund: 4040, wired like 4030.
7. The HitPay deduction would show as a processing loss or block the close: a negative in-transit row, offset when matched to a payout.
8. PayLater storefront-only rested on a Middleware switch alone: enforced in code.

**Launch call (the founder delegated it).** Prod, 90 days to 2026-12-12: margin 8.55%, orders above RM100 18% of orders and 58% of profit, 3.5% failed or part-failed, 44 `customer_cash` vouchers, largest order RM684. Hold through the December close (Curlec PR B first), build item 222 in early January, then a 4-week PekanGame-only pilot with stop criteria, then the affiliates.

**Docs audit.** PRD §14: the staging list now names #1053–#1060 (it named only #1054), the snapshot refreshed (1,766 paid retail orders, 869 emails, 134 wallet orders, 24 members, CHIP 1,627 / HitPay 130 / Curlec 8), payment methods and KOL campaigns re-checked (unchanged; GrabPay still unpaid on both gateways), the reboot still pending (kernel 6.8.0-151). §16: item 220's rounding gap marked fixed on staging, item 221 points to the hold and pilot, item 222 added, the re-check date moved. Build-log: the #1056 entry above.

## 2026-12-12 — Transactional email moves from Plunk to Resend (ADR-027 2026-12-12 addendum)

**Why.** At 06:30 UTC Plunk disabled the project (`403 PROJECT_DISABLED` on every send; its notice said an email was flagged as possible phishing). From then on every email failed, the membership OTP first, so members could not sign in. The last payment receipt that went out was at 05:24 UTC (order #2447). The founder emailed Plunk support and chose not to wait.

**Set up (founder's go-ahead in chat).** Resend workspace "pekangame". Domain `pekangame.com` added in region Tokyo (ap-northeast-1), manual DNS (not Resend's Cloudflare auto-configure, which needs access to the account), click and open tracking off, receiving off. In Cloudflare, three DNS-only records: TXT `resend._domainkey` (DKIM), CNAME `send` → `send.forge.rmta.net`, CNAME `rsend` → `rsend-apne1.forge.rmta.net`. Before: none of the three names existed (`dig @1.1.1.1`). After: all three resolve; Resend shows the domain Verified. Plunk's SES and Zoho records untouched. The founder made the sending-access API key and put it in `.env` themselves.

**Test send.** One email in the real OTP template (`emails.membership-otp`, fake code) from `PekanGame <noreply@pekangame.com>` to `business@pekangame.com`, through `php artisan tinker` locally: Resend 200, Delivered, and the founder found it in the inbox. Resend's insights flagged the link domain (local render, so `localhost:3001`) and the `noreply` local part; DMARC, size and images passed.

**Built (`fix/email-resend-transport`).** `PlunkMailer` → `App\Services\Mail\TransactionalMailer`, `PlunkSendException` → `MailSendException`; callers unchanged apart from the names. `send()` posts to `{base_url}/emails` with `from` as `"Name <email>"`, `to` as a list and `html`; the 409-with-a-key rule stays. Config `services.resend` (`RESEND_API_KEY`, `RESEND_FROM_EMAIL` default `noreply@pekangame.com`, `RESEND_FROM_NAME` default `PekanGame`); `PLUNK_*` is no longer read. `phpunit.xml`, `phpunit.concurrency.xml` and the e2e boot script blank `RESEND_API_KEY`. Tests: fakes point at `api.resend.com`, and assertions read `html` and a `to` list. Code comments name "email" or "the mail API", not the vendor, because "Resend" already means Resend Delivery in this codebase.

**Prod prerequisite before release.** `RESEND_API_KEY` must be in the prod `.env` at the site root (the deploy's `config:cache` picks it up). `PLUNK_*` can be removed afterwards.

**Third-party receipts carry no link (ADR-116 2026-12-12 addendum, founder chose option 2 of 3).** The likely cause of the flag: in the 30 hours before the outage, 39 of 60 receipts went out for brands on their own domain (PajoStore 27, SabiqMarket 7, OhahaStore 5) as e.g. "SabiqMarket <noreply@pekangame.com>", with buttons to `sabiqmarket.com`, so the brand, the sending domain and the link domain did not match. **Correction (same evening):** only PajoStore is third-party (`is_owned` 0); OhahaStore and SabiqMarket are owned, so the rule below covers PajoStore's 27 only, and owned brands on their own domain keep their links (ADR-116 2026-12-12 second addendum). `OrderPaymentReceiptMessage` now sets `links` false for a brand with `is_owned` false: no Track button, WhatsApp link, promo line or header link; plain text points to the brand's Track Order page and the CS number. The shared mail header renders the logo without a link when `links` is false. Rendered check: a SabiqMarket receipt has 0 `href`; an owned brand's keeps the track, WhatsApp and header links (test). Membership and Night Market email exist only on owned brands (`membershipEnabledEffective()` needs `is_owned`; prod has 0 third-party members).

## 2026-12-12 — Release #1063: Resend email, third-party receipt without links, Grab PayLater (off), fee rounding

**Released (founder asked; urgent, every email had failed since 06:30 UTC).** #1063 `staging`→`main`, merge `dc4d8d8`. Contents: #1062 (Resend; third-party receipt without links), #1054, #1056, #1058, #1059, #1060, docs #1053, #1055, #1061. CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR); the `deploy` job ran; box release `85600336`.

**Before release.** The founder put `RESEND_API_KEY` in the prod `.env`. The Forge IP change on 2026-12-17 needs nothing: read-only in the DigitalOcean console, the team has no Cloud Firewall, `ufw` allows 22/80/443 from anywhere (IPv4 and IPv6), and `sshd` has no `AllowUsers`/`AllowGroups`. Forge is down for maintenance on 2026-12-17, 10:00–14:00 UTC; no deploy then.

**Checked on prod after deploy (read-only).** `/api/health` 200; Horizon running; migration `2026_12_12_100000_add_min_order_and_grab_paylater` ran (batch 105); `paylater_grab_a` `is_active` 0; `config('services.resend.api_key')` set; no `PROJECT_DISABLED` or "Email send failed" in the log after the deploy.

**Production write (founder's go-ahead in chat).** During the outage 13 payment receipts ended `failed` with Plunk's 403 (PajoStore 10, PekanGame 2, SabiqMarket 1; created 06:34–10:21 UTC). Ran on the box:
`php artisan tinker --execute="echo DB::table('order_payment_receipts')->where('status','failed')->where('updated_at','>=','2026-12-12 05:25:00')->where('updated_at','<','2026-12-12 12:30:00')->update(['status'=>'queued','updated_at'=>now()->subMinutes(31)]);"`
It printed 13. (The founder's first two tries ran in their own shell, not on the box, and changed nothing.) The 10-minute sweep (`app:redispatch-order-payment-receipts`) sent all 13 at 13:00 UTC: before `failed` 13, after `sent` 13 and `failed` 0 for that window. Resend's log shows them Delivered, 0 bounced, 0 complained; PajoStore's 10 in the new link-free form (SabiqMarket is owned, so its one kept its links). They are the first real emails through Resend on prod.

**Docs check after the release (founder asked).** Read against prod (read-only): only PajoStore (and the test affiliate FixFast Demo) is third-party; OhahaStore and SabiqMarket are owned, so they keep their receipt links (ADR-116 second addendum, PRD §16 item 224; the counts above are corrected). Resend has no pay-as-you-go; the founder keeps the Free plan (100 a day) knowing 1 and 2 Dec would have crossed it (ADR-027 second addendum, item 223). Curlec Touch 'n Go: 10 paid orders, GrabPay still none. `scripts/forge-cutover.sh` asks for `RESEND_API_KEY` instead of `PLUNK_API_KEY`. PRD §14 names Resend as the email provider.

## 2026-12-13 — Seller optimizer: the Mac's sleep stopped runs 76–77; Dry run #78 completes; Live again from run #79 (§16 item 219)

**Cause (read-only checks).** Runs 76 and 77, the first after #1063, still ended "Chrome stopped answering for 120 seconds" (218 and 0 SKUs). The extension's `chrome.storage.local` (Chrome's LevelDB on the founder's Mac) holds no `lastError` at all, so no answer was refused. Its status timeline shows two patterns. Runs 65–75 (before #1063): the extension kept polling every ~5 s with no call handed out, which is the wiped answer #1063 fixed. Runs 76–77: the extension went silent mid-run, for 23 and 15 minutes, and `pmset -g log` matches it to the second: 23:03:46 MYT "Entering Sleep state due to 'Idle Sleep'" (on battery) against a last status at 23:03:47, and 06:04:18 "Maintenance Sleep" against 06:04:20 (run 77 started inside a ~45 s maintenance DarkWake). The Mac's `sleep` is 1 minute on battery. The panel was ruled out by replaying the run's calls for the SKUs where it stopped (HOK, WWM, CODM, MLBB MY and the next groups) in a panel tab: all 200, 4–285 KB, 80–310 ms. Not a code fault; the founder will keep the Mac awake at run times. Possible hardening, not built: `chrome.power.requestKeepAwake('system')` in the extension while a run is serving.

**Dry run #78 (founder asked; `caffeinate -i` on the Mac, Run now in Middleware).** 12:00–12:18 MYT, 1,260 SKUs (run #60: 1,261), no stop. It would switch 449 (361 cheaper, 77 pair order, 11 current seller unavailable), skip 45, report 12 price mismatches; estimated +RM25.38 a month. The high count is four days of seller price drift with nothing saved since 2026-12-09; 76 of the switched SKUs sold in the last 30 days.

**Production write (founder's go-ahead in chat): mode Dry run → Live, saved in `/middleware/seller-optimizer`, then Run now.** Live run #79, 12:26–12:59 MYT: 1,260 SKUs, 454 switches saved and all accepted by the panel (366 cheaper, 77 pair order, 11 current seller unavailable), 45 skips, 5 price mismatches; estimated +RM25.32 a month. The price sync it queued (#5182) succeeded: 1,589 catalog rows updated, 294 prices changed, 0 anomalies, 0 floor rejections. 37 games on Auto, none on Manual or Trusted list. The PC script stays retired (item 200).

## 2026-12-13 — Brand emails link only on our sending domain (§16 item 224)

The founder chose option (a) of item 224: the no-link rule follows the brand's domain, not `is_owned` (ADR-116 2026-12-13 addendum).

- **Why it was wider than the receipt.** Read-only on prod: OhahaStore and SabiqMarket (owned, on their own domains) have membership and Night Market on, with 8 memberships and 2 alert subscriptions. Their membership OTP, receipt, reminder and Night Market emails linked to `ohahastore.com` / `sabiqmarket.com` from `noreply@pekangame.com`, the same mismatch the receipt rule removed. A receipt-only patch would have left them.
- **One rule, one place.** `TransactionalMailer::brandingFor()` returns `links`: true only when the brand's host is the sender's domain or under it. The order receipt, the four membership and Night Market emails, and the shared layout's header read it. Every brand template defaults to no link when the flag is missing. The membership WhatsApp opt-in is shown as the CS number and message text when links are off (`MembershipWhatsAppReminders::optInFor()`, replacing `optInLink()`). The receipt's seller block still follows `is_owned`.
- **Tests.** `BrandEmailLinksTest`: the rule by domain (a subdomain counts, a look-alike suffix does not, ownership ignored), and an owned brand on its own domain rendering every brand email with no `href` except Night Market's unsubscribe. Tests that build branding by hand now pass `links`; the receipt job test sets the storefront to `https://pekangame.com`, as on prod.

## 2026-12-13 — Prod: seven stale failed reseller-bot jobs cleared

The admin dashboard's Queue chip showed "7 failed jobs". It counts `failed_jobs` on the order lanes only (`DashboardService::MONITORED_QUEUES`). All seven were `SendResellerBotReplyJob` on `orders`: ids 59–61 on 2026-09-13 (OpenWA HTTP 400) and 68–71 on 2026-09-25 (OpenWA HTTP 401). None touched an order or money. The class no longer exists, so a retry could not run.

- **Ran, with the founder's go-ahead (tinker):** `DB::table('failed_jobs')->where('queue','orders')->whereIn('id',[59,60,61,68,69,70,71])->delete();`
- **Before/after:** 7 rows on `orders` before; deleted 7; a second run deleted 0; the order lanes now hold 0 failed jobs. Rows on other queues (`default`, `price-sync`, `whatsapp`, `cs-assistant`, `backups`) were left as they are.
- **Same check, no action:** the late Scheduled task was `gateway-payout-sync`. Its 2026-12-12 run failed on a 10-second timeout from HitPay's `/v1/balances`; HitPay answered from the box in 0.25 s on 2026-12-13, ahead of the next daily run at 18:00 MYT.

## 2026-12-13 — A phone is read once, in the country the customer chose (ADR-116 2026-12-13 second addendum; ADR-154 decision 24, §16 item 117)

**Why.** The first step of multi-region, built ahead of the rest because it is wrong today. A read-only prod check (orders of the last 90 days, 2,498 with a phone): 2,248 typed with a leading 0, 138 with `+`, 85 Malaysian numbers typed without the 0, 2 unreadable, and about 26 read as another country by the Malaysia-only rule, several wrongly (an Indonesian `812…` read as Japan +81; an 8-digit Singapore number as +976 or +852). Totals at the time: 2,501 orders, 48 vouchers with a phone, 0 phone blacklist entries, 1 clipper.

**What shipped.**
- Backend: `giggsey/libphonenumber-for-php-lite`. `PhoneNumber::canonical(phone, country)` and `international(digits)` replace `normalize()`/`same()`; `CustomerPhone` (raw + MSISDN) is the one thing written; `PossiblePhone` rule (impossible length only). New nullable `customer_phone_msisdn` on `orders` and `vouchers`, backfilled with the old rule frozen in the migration. Every reader moved to it: receipts and status cards, the inbound order check, voucher ownership and merge, KOL new-customer rule and report, Curlec contact, phone blacklist (stored as read). PekanClip reads its phone with `phone_country` and returns it as `+…`.
- Frontends: `libphonenumber-js`. One helper, `storefront/src/lib/phone.ts`, copied to the admin and the portal by `scripts/sync-shared-files.mjs`; the admin kit gains `phone-input` (synced to the portal). Country selector on storefront checkout (standard and joki; saved with the contact), the admin voucher form, and PekanClip sign-up and profile (native, ADR-148 F1). The reseller `/apply` form is unchanged.

**Behaviour changes to know.**
- CHIP and Curlec now receive the payer's phone as `+MSISDN`, not as typed.
- A checkout with an impossible number for its country is refused (422 "Enter a valid phone number for the country chosen"); previews never refuse.
- A request with no `customer_phone_country` (an old tab during the deploy) is read as Malaysia.

**Verified.** Backend suite green by directory (3,308 in the changed areas after the last fixes; every directory OK). New tests: phone unit cases (37), a Singapore order stored as typed and as `65…`, a phone blacklist matched across formats, vouchers merged on one number typed two ways (and refused with no shared contact), the backfill. Storefront, admin and portal: tsc, lint, unit tests and build. A temporary e2e spec checked the review modal on desktop and 390 px: the selector defaults to MY, a Singapore `9123 4567` checks out (201) carrying `customer_phone_country: SG`.

**Gotcha.** `pint` on a whole directory reformats unrelated files; scope it to the files changed.

## 2026-12-13 — Storefront money through one formatter (ADR-154 decision 25, storefront part; §16 item 117)

**Why.** The second step of multi-region: before a page can show SGD or PHP, every amount must come from one place. The storefront had about 74 hand-written "RM" sites in 22 files, plus five small local formatters (`rm()` in four files, `formatRm()` in the membership calculator).

**What shipped.** `storefront/src/lib/money.ts`: `formatMoney(minor, currency = "MYR", { compact })`, `toMinor(major)` and `currencySymbol()`. Output is unchanged ("RM10.50"; no grouping; a negative is "-RM2.50"; `compact` gives "RM100" for whole figures in copy). Every site now calls it, and the local formatters are gone. `toMinor()` marks each place that still holds money as decimal ringgit: the money core replaces those with the API's minor units. A lint rule (`no-restricted-syntax`, storefront `eslint.config.mjs`) fails on a new "RM" string, template or JSX literal; tests are exempt because they assert what the customer sees.

**Verified.** Storefront tsc, lint, unit tests (116) and build. A temporary probe file showed that the lint catches `` `RM${n}` ``, `"RM5"` and JSX `RM{n}`, and leaves `BKRM0602` alone. e2e golden paths: checkout, joki, membership landing and subscribe, and the KOL promo link (7 passed).
## 2026-12-13 — The member-quota race test allows the partial-quota outcome

**Why.** `backend-concurrency` failed on PR #1069 (a storefront-only change): `test_two_member_checkouts_never_both_get_a_link_on_one_quota` saw two quota debits where it expected one. The test was written before the partial member discount (#1001, ADR-027 2026-12-07 addendum). When the two processes do not overlap, the second checkout sees 460 sen left, prices against it and debits it as a partial discount. That is correct, and the locked `decrement()` still never overspends. Whether the processes overlap depends on timing, so the test failed only on some runs.

**Fix.** The test now asserts the invariant: one or two debits, their sum never above the 1,500 quota, the quota left equal to 1,500 minus the sum, and every linked order reserved. Real MySQL, four normal runs pass. One run with the processes forced one after the other gave debits 1040 + 460 and also passes. No app code changed.

## 2026-12-13 — Multi-region quote: HitPay's own rate, two probes and HitPay's answers (ADR-154 and ADR-022 2026-12-13 addenda; §16 item 117)

**Why.** PR 3 (Region and the daily quote) needed one fact first: where the daily rate should come from. The ADR used open.er-api as a stand-in for HitPay's rate. The founder wants money accuracy before release speed, after ADR-134's cost-side lesson.

**Probes (the founder ran them from a scratch script; every request was deleted at once and nothing was paid).**
- **Probe 1.** A Borderless QR request (RM10.00 MYR with `generate_qr`) returns `qr_code_data.fx_rate` on our account:
  - SGD 0.3107596386 for `paynow_online`.
  - PHP 15.3486689053 for both `qrph_netbank` and `gcash_qr`.
  - open.er-api at 00:02 UTC was 0.03% and 0.095% higher.
  - `qr_amount` is truncated.
- **Probe 2.** Requests directly in SGD (`paynow_online`) and PHP (`qrph_netbank`, `gcash`) answer 201 with a hosted `url`. GCash returns a direct link. PayNow and QR Ph answer "Specified method does not support direct link".
- **Gotchas.**
  - Cloudflare answers `error code: 1010` to Python urllib's default User-Agent. Laravel's Guzzle agent is not blocked.
  - `generate_direct_link` needs `redirect_url`.

**HitPay's email answers (2026-12-13).**
- The online fees apply. The 1.5% in the Borderless docs is the POS rate.
- Settlement is HitPay's daily mid (refreshed from 06:00 SGT, kept all day) ÷ 1.01, applied when the charge is paid. `home_currency_amount` is the MYR after the markup and before the fee; `exchange_rate` = `home_currency_amount` ÷ amount.
- There is no rate API. The Borderless `fx_rate` is the same daily mid, without the markup.
- Refunds are made in the charge currency at the refund day's rate.
- Still open with HitPay: whether a daily create-and-delete probe is acceptable (they are checking with their team), the currency of the fee fields, and QR Ph refunds.

**Decided** (grill Q1–Q13, then three read-only forks for quote and pricing, the probe and operations, and architecture):
- Model A stays: charge SGD/PHP at our own rounded price. Borderless QR and Adaptive Pricing were rejected.
- The quote comes from HitPay's own rate through a daily probe. It ships behind a Middleware toggle, off until HitPay confirms; open.er-api is the panel fallback.
- The quote is priced at × 1.01 and is valid for HitPay's day.
- One 15-minute task publishes it, with an open.er-api cross-check of 2%.
- The buffer stays at 0.5%.
- PayNow and QR Ph run on HitPay's page, as national QR rails: an exception to ADR-022 decision 3. GCash uses its direct link.

**Fork findings folded into the design.**
- The rate's direction is pinned as `local_per_myr`, as HitPay returns it, so the price cannot invert.
- Prices are converted after the catalog caches, so publishing a quote purges no price cache.
- `CurrencyRateService::rate()` caches for up to 24 hours and falls back to a stored rate, so the cross-check needs a public `liveRate()`.
- `HitPayPayoutSource` refuses any non-MYR charge, so decision 15 must ship before the first real foreign order.
- Non-paid HitPay webhooks are acknowledged before routing, so a probe cannot become an order.
- Alerts are throttled to once per currency per day.

## 2026-12-13 — Multi-region PR 3: regions and the daily selling quote (ADR-154 2026-12-13 quote addendum; §16 item 117)

**Why.** Before any price can be shown in SGD or PHP, the app needs a quote it can trust: HitPay's own daily rate, published once, read by every price. This PR builds it with no customer-facing change.

**What shipped.**
- `App\Services\Region\Region` (MY, SG, PH): currency, exponent, phone country, rounding step (S$0.01, ₱1).
- `region_settings` (SG and PH rows): `quote_source` (`off`, `hitpay_probe`, `open_er_api`; default `off`) and `buffer_bps` (default 50).
- `fx_quotes`: `local_per_myr` as the source returns it (1 MYR = X), source, the open.er-api cross-check rate, the buffer used, and `valid_from` / `valid_until`. `FxQuote::current()` reads the latest quote whose window holds a moment.
- `HitPayGateway::dailyRate()`: an RM10 MYR Borderless QR request (`generate_qr`, `FXPROBE-` reference, 5-minute expiry), reads `fx_rate`, deletes the request in a `finally`, and refuses a rate in another currency. It is not on the `PaymentGateway` interface.
- `CurrencyRateService::liveRate()`: the former private `fetchLive()`, now public. No cache and no fallback.
- `FxQuotePublisher`, run by `app:publish-fx-quotes` (`fx-quote-publish`, every 15 minutes, CRITICAL):
  - It probes every run from 06:00 to 08:00 MYT, once at 14:00, and on any run while the day has no quote. A new row is written only when the rate changed.
  - A gap of more than 2% from open.er-api is not published. With open.er-api down, a move of more than 3% from the previous quote is not published.
  - It alerts once per currency per day: on a failure, on a change at 14:00, and when a weekday rate is still yesterday's at 07:45.
  - A failure exits non-zero, so the heartbeat shows it.
- `Presentment::convert()`: `ceil_to_step(myr × local_per_myr × 1.01 × (1 + buffer))` in exact decimals (`brick/math`, now a direct dependency). It is not yet called by the catalog or checkout; that comes with the money core.
- Admin: Middleware → Regions (super_admin). Each region shows its quote source, its buffer and today's quote (rate, source, cross-check gap, valid until, or "No quote: checkout closed"), with a table of recent quotes.

**One design point corrected while building.** The addendum kept decision 9's intraday 2% breaker for the `open_er_api` source. It is not built. HitPay settles at the one rate it fixes from 06:00, so open.er-api's moves later in the day do not change what we receive. Repricing on them would move our price away from HitPay's rate, not towards it. The `open_er_api` source publishes on the same schedule as the probe, and decision 15's per-charge check catches a gap. ADR-154's addendum is corrected in docs PR #1071.

**Verified.**
- New tests:
  - Presentment: worked examples, exact steps, and a property over 5,400 random prices and three rates per currency, with settled MYR ≥ price.
  - The publisher (12 cases).
  - The probe's currency guard.
  - Regions API (list, update, validation, super_admin only).
- `TaskScheduleTest` passes.
- Admin: tsc, lint, unit tests and build.
- On the dev DB:
  - `app:publish-fx-quotes` with every source off does nothing.
  - With PH on `open_er_api`, it published ₱15.363269 per RM1, valid until 06:00 MYT, and `Presentment` gave ₱156 for RM10.
- In a browser (local admin, Playwright): the Regions screen showed both cards and the recent quote, and Save sent `{"quote_source":"off","buffer_bps":40}`.
- Settings were reset afterwards.
- The HitPay probe was not run here: the live key belongs to the founder's scratch runs.

## 2026-12-14 — Composer advisories cleared (Laravel 13.46, predis 3.8)

**Why.** `composer audit` reported 42 advisories in 8 packages. They are why the alert-only `composer` CI job has been red.

**Exposure, checked read-only on prod.**
- Prod uses predis, but only single connections (no cluster or replication), so predis's critical `AbstractAggregateConnection` injection does not reach us.
- The Laravel advisories that do apply:
  - `numeric` validation DoS (high)
  - `temporarySignedRoute` expiry bypass (partner documents, ops access)
  - validation bypasses
- TrustProxies Forge auto-detect does not apply: we list Cloudflare's IPs explicitly.

**What.** `composer update` of the eight packages, with their dependencies, all within their major versions:
- Laravel 13.40 → 13.46 (Symfony 8.1 → 8.2)
- predis 3.5 → 3.8
- guzzle 7.18, psr7 2.13.7
- commonmark 2.10.12, carbon 3.15.2
- html5 2.13, pint 1.32.3

`composer audit` is now clean, and the backend suite passes folder by folder. Pint's 54-file style backlog is unchanged and predates the upgrade; CI does not run Pint.
## 2026-12-14 — Multi-region PR 4 scoped: four code-trace forks, one ADR correction (ADR-154 2026-12-14 addendum; §16 item 117)

**Why.** PR 4, the money core, changes how an order's money is stored, compared and shown. AGENTS.md asks for a code trace before a money-critical build.

**How.** Four read-only forks, one per layer: checkout and pricing; payment confirmation and settlement; downstream readers; architecture. The top findings were checked in the code: the promo inside `selling_price` (`CheckoutService` R1), and `transaction_fee` unsigned.

**Found.**
- Decision 13's identity counted the promo twice.
- Rounding each line at mid breaks the identity by a sen (S$3.00 + S$0.01).
- Payment amounts are compared in six separate places, all in MYR sen.
- CHIP has no MYR guard.
- HitPay's fee is read without its currency.
- Settlement would flag every foreign charge.
- The quota and voucher are applied in MYR before conversion.
- `VoucherPreviewController` is a third price path.
- The storefront's catalog cache needs a purge when a quote is published.

**Decided** (founder, Q1–Q6):
- Three PRs: 4a the charge on the wire, 4b checkout and booking, 4c display. Decision 15 is its own PR after 4a.
- `selling_price` is the remainder of the MYR book.
- No member price or voucher abroad until PR 5.
- Payment methods per currency with fee bands, the columns renamed to `*_minor`.
- No 30-minute grace.
- The Next.js `catalog` purge on publish.

## 2026-12-14 — Multi-region PR 4a: the charge on the wire, and payment methods per currency (ADR-154 2026-12-14 addendum; §16 item 117)

**Why.** Before an order can be charged in SGD or PHP, every place that checks "was this paid?" must compare a currency as well as a number, and a payment method must belong to one currency. Nothing customer-facing changes: every region stays closed.

**Built.**
- One `Charge` value (currency, minor units). `PaymentRequest` and `PaymentWebhookEvent` carry it; each gateway's answer returns it as `data['charge']`.
- `expectedCharge()` on `Order` (MYR `final_amount` until 4b adds the charge columns) and on both attempts. All six amount checks compare through it: the order, membership and wallet `applyPaid`, reconciliation, Re-check with CHIP and the settlement match. S$11.00 never equals RM11.00.
- `HitPayGateway`: each channel has one currency and a mode. `paynow_a` (SGD) and `qrph_a` (PHP) ask `generate_qr` and keep the QR in `PaymentHandoff` (kind `qr`) for our own page, never HitPay's checkout (ADR-022 2026-12-14 addendum); `gcash_a` (PHP) goes by direct link; a method asked in another currency is refused before HitPay. A foreign charge's fee is not recorded (its currency is unconfirmed; decision 15's PR). CHIP refuses non-MYR.
- `payment_methods`: `currency` (MYR on every existing row), `min_fee_minor`, `max_order_minor`, `fee_bands`; `flat_fee_sen` and `min_order_sen` renamed `*_minor` (backend, admin, storefront). The fee gross-up evaluates the band its own charged total falls in and never goes below the minimum fee; a charge above the ceiling is refused. Tests: PayNow's S$100 boundary (S$99.50 pays the upper band), QR Ph's ₱20 floor, the S$5,000 ceiling.
- Every existing path (storefront, Membership, reseller top-up, the bot) reads MYR methods only (`offered()` and `chargeableForChannel()` default to MYR), so a foreign row cannot be charged before 4b. The one-active-row guard keys on method and currency. The public list takes `?currency=` and returns each method's fee and limits.
- A migration adds PayNow, QR Ph and GCash on HitPay, **off**, storefront only, at HitPay's emailed rates and limits. A new `qr` category ("QR Payment") holds PayNow and QR Ph.

**Moved to 4b.** `OrderDraft`'s refusal of a non-MYR reseller order: the draft has no currency until 4b adds it.

**Gotchas.** The full backend suite run serially in one process ran out of memory (512M) at `GalleryImageControllerTest`, which passes alone; run by directory, all 4,936 tests pass.

## 2026-12-14 — PayNow and QR Ph as our own QR: three HitPay probes (ADR-022 2026-12-14 addendum; §16 items 117, 225)

**Why.** The founder does not want customers on any gateway's checkout page (as with FPX bank-direct). PR 4a had sent PayNow and QR Ph to HitPay's hosted page (ADR-022 2026-12-13 addendum).

**Probes** (founder ran scratch scripts with the live HitPay key; every request unpaid and left to expire at 10 minutes):
- HitPay's page for a QR Ph request (₱20) showed an **Email Address** field, pre-filled with the email we sent, above the QR, with a countdown near three minutes.
- `generate_qr` on an **SGD** `paynow_online` and a **PHP** `qrph_netbank` request returns `qr_code_data` (`qr_code`, `qr_code_expiry`, `qr_image_mime`): an EMV payload, `SG.PAYNOW` and `ph.ppmi.p2m`. `qr_code_expiry` and `qr_image_mime` are empty.
- `GET /v1/payment-requests/{id}` returns no `qr_code_data`, at 3 seconds and at 4 minutes.
- Decoded payloads: PayNow tag 26 = UEN `201605883W`, amount not editable, **expiry `20261214143252`** (SGT) for a request created 14:24:32 with `expiry_date` 14:34:32, so 100 seconds before the request ends. QR Ph tag 28 = acquirer `CUOBPHM2XXX`, merchant `HitPay+LWFGROUPSDNBH+5816`, **`05 = 300`**, no time.

**Decided** (founder): our own QR page; on a phone a "Save QR" button with steps; an expired QR starts a new order through Try Again (one attempt per order stays); HitPay is asked to confirm both lifetimes; CHIP's DuitNow QR is item 225.

**Built** (in PR 4a, #1075): mode `qr` for `paynow_a` and `qrph_a`; the QR kept as a `PaymentHandoff` of kind `qr`, returned by `getPayment()`; action `PRESENT_TO_CUSTOMER / QR_STRING`; no QR fails the create. The page itself is 4c.

**HitPay's answer (2026-12-14, same day, by email).** PayNow's QR is payable for about 500 seconds from generation, fixed (not the request's window: our probe's 10-minute request made its expiry look tied to the request). QR Ph's for 5 minutes. A QR cannot be regenerated for a request; a new QR is a new request, and the old one can be deleted. HitPay's advice: create the QR only when the customer is ready to pay, show our own countdown, confirm by the `payment_request.completed` webhook. The daily rate probe and QR Ph refunds are still with their team. ADR-022's 2026-12-14 addendum is corrected: a `qr` method's request will expire a little after its QR (PayNow 10 minutes, QR Ph 6), built in 4c.


## 2026-12-14 — Multi-region PR 4b: checkout prices, charges and books a foreign order (ADR-154 2026-12-14 addenda; §16 item 117)

**Why.** After 4a, a payment could carry SGD or PHP, but checkout still wrote MYR orders only. 4b lets checkout price an order in the region's currency and keep a balanced MYR book. Nothing customer-facing changes: every caller still passes Malaysia until the region routes open (PR 7).

**Built.**
- `RegionPrice` (region + current `FxQuote`): `convert()` through `Presentment`, `book()` into MYR at the quote's mid. Voucher, fee and total are each rounded half up; `selling_price` is the remainder. Malaysia is the identity. No valid quote: `RegionClosedException`, before any order row.
- `orders`: `region` (MY), `currency` (MYR), `fx_quote_id`, `fx_rate`, and `charge_selling/promo/voucher/fee/amount_minor`, null on a Malaysian order. `Order::expectedCharge()` returns the charge set when present; `createPaymentFor()` sends the order's region as the country.
- Profit follows the booked selling price: the platform takes the difference, the affiliate's profit and the cost stay as priced (`PricingResolution::withBookedSellingPrice()`).
- One pricing path in `CheckoutService` for `initiate()` and `previewTotal()`; the voucher Apply button (`VoucherPreviewController`) now calls `previewTotal()` instead of pricing on its own.
- Guards (decision 3): a foreign order prices as a guest and refuses a voucher; a payment method in another currency is refused; `OrderDraft` refuses a charge on a reseller wallet order.
- Tests (`RegionCheckoutTest`): an SG order of RM10.00 charges S$3.36 (S$3.16 + PayNow's S$0.20 minimum) and books 1081 / 64 / 1017 sen with platform profit 117; the preview equals the order for PHP; a property test over 1,000 random charges in both currencies keeps the book balanced, the fee non-negative and `selling = cost + platform + affiliate`. Breaking the remainder rule (rounding selling on its own) fails it.

**Decided while building** (ADR-154's 4b build-notes addendum): the KOL promo and its budget stay MYR (decision 13's "budget charged the booked promo" withdrawn).

**Gotchas.** The full backend suite in one process still runs out of memory at `GalleryImageControllerTest` under phpunit.xml's 512M (as in 4a); with 3G all 4,945 tests pass.

## 2026-12-14 — PR 4c designed: the payment window per method, our QR on the order status page, money objects (ADR-022 2026-12-14 second addendum; ADR-154 4c addendum; §16 items 117, 226)

**Why.** Recapping 4c, a trace of the whole checkout found the QR could not reach the status page (it lived only in the checkout response), the payable window was one global value read in five places, the status page stopped watching at 6 minutes, and Try Again did not carry the package. The founder asked for a design that holds for every gateway, not HitPay alone.

**Process.** Grilled in Malay (Q1–Q10, R1–R9), then three read-only forks stress-tested it, one per layer (backend payment window and gateways; customer surface; architecture, panel and hygiene). The top findings were checked in code: Curlec works out expiry at read time from the global value (`CurlecGateway.php:288-290`); Reverb's message limit is 10,000 bytes (`reverb.php:89`); `?package=` is read only with a Night Market card (`OrderForm.tsx:172`); the wallet sweep expires a top-up on our own clock.

**Decided.** ADR-022's 2026-12-14 second addendum (ten decisions) and ADR-154's 4c addendum (three PRs, expand-contract, one price mapper), with pointer addenda in ADR-047, ADR-068, ADR-071, ADR-073, ADR-123 and ADR-151.

**Corrected.** Reverb has been live in production since 2026-09-04 (build-log-archive); `OrderStatusTracker`'s "Reverb is still deferred" comment predates it and goes in 4c-2. A session assertion that Reverb was not live was wrong.

**Mockup.** The founder reviewed a canvas of the QR flow (Review, QR card, Paid on the real tracker, Expired, desktop); the Paid screen was redrawn from `OrderStatusTracker`'s source.

## 2026-12-15 — PR 4c-1a: a payment window per method, for every gateway (ADR-022 2026-12-14 second addendum, 2026-12-15 build notes; §16 item 117)

**What shipped.** `payment_methods.payable_minutes` (default 30) and `qr_lifetime_seconds`; PayNow 10 minutes / 480 s and QR Ph 6 minutes / 300 s by migration, every other row unchanged at 30. `PaymentRequest::$payableUntil` is required and set by each caller from the method row (`PaymentMethod::payableUntil()`, found even when switched off): checkout, membership, wallet top-up (its `expires_at`), the Middleware Test and the CHIP smoke commands. CHIP sends it as `due`, HitPay as `expires_after` in whole minutes; no adapter reads the config. Orders and membership attempts keep `payment_expires_at` (Pending rows backfilled); the sweeps select by it, and a row without one falls back to `created_at` + 30. `PaymentGatewayFactory::lookup()` ends an unpaid payment at its window for a gateway that never reports expiry (Curlec, `reportsExpiry()` false); an authorized payment is in progress and is left alone. A QR method is offered on the storefront only, enforced in the read scope. Middleware → Payment Methods has a Payment window column (`PATCH …/window`).

**Why.** PayNow's request must end at 10 minutes and QR Ph's at 6, and one global 30 minutes was read in five places (ADR-022 2026-12-14 second addendum).

**Verified.** Full backend suite 4956/4956 (with a 3G memory limit; the 512M OOM predates this). New `PaymentWindowTest` (lookup per gateway, in-progress, window from the row, QR storefront-only, sweep selection and an end-to-end sweep that fails a Curlec order at its window). A mutation that skips the expiry rule fails it. Admin `tsc` and lint clean. Dev DB backed up and migrated (PayNow 10/480, QR Ph 6/300, no Pending row left without a window).

**Gotcha.** The 2026-12-14 HitPay rows are written only where methods already exist (production), so tests create their own QR rows (`PaymentWindowTest::qrMethod()`).

## 2026-12-15 — PR 4c-1b: customer money in the currency paid, our QR on the order (ADR-154 2026-12-15 build notes; §16 item 117)

**What shipped.** `App\Support\Money` (one formatter, the `{minor, currency, display}` object) and `Order::chargeMoney()`. `CustomerOrderPayload` (moved out of `TrackOrderController`) adds `*_money`, `package_id`, `payment_expires_at` and `payment_qr`; the broadcast and the reseller bot read the same shape. `PaymentQr` builds the QR for any gateway's pending QR hand-off, its life from the method row; `GET /api/track-order/{n}/qr.svg` draws it (bacon), brand-scoped, only while it can be paid. The checkout response gains `final_amount_money` and `payment_qr`; the checkout and voucher previews gain `*_money`. The receipt email and the WhatsApp card show the charge's currency. `PurchaseEvent` carries a `Charge`, so Meta, TikTok and GA4 report the currency paid. Public prices (game list, hero slides, packages) gain `*_money` after their caches (MY until PR 7). A new FX quote purges the storefront catalog.

**Why.** ADR-154's 4c addendum: the backend gives every amount ready to show, beside the old keys, before the storefront moves over (4c-2); then item 226 drops the old keys.

**Verified.** Full backend suite 4967/4967 (3G memory). New `CustomerMoneyAndQrTest` (formats, SGD and MYR payloads, QR life and its end, no QR for a link, QR without a row lifetime, the image endpoint, broadcast size under 5,000 bytes with a QR, receipt and WhatsApp card in S$, tracking currency, the price mapper) and a publisher purge test. The storefront's Zod schemas pass unknown keys through, so the added keys break nothing before 4c-2.

**Gotcha.** `RouteAccessTest` pins the public route list: a new public route must be added there.

## 2026-12-15 — PR 4c-2: the storefront shows our QR and money in the currency paid (ADR-154 2026-12-15 build notes 6–9; §16 item 117)

**What shipped.** `PaymentQrCard` on `/order/status/{n}` for a Pending order with `payment_qr`: amount, our QR (fetched with the brand header, shown as a blob), a countdown from `expires_at`, Save QR (PNG through a canvas, plus "press and hold" for iOS), the steps, and once the QR has ended "QR expired" with "don't pay again" and Get a new QR. `useOrderWatch` takes the polling, the load-time `checkPayment`, Reverb and resume out of `OrderStatusTracker`: it keeps polling while a Pending order's window is open (not just 6 minutes), skips a hidden tab, and asks the gateway once more when the window ends. Try Again carries the package and player (`lib/try-again.ts`); `OrderForm` reads `?package=` on its own. The status page, game page, Review, summary, game list and hero read the API's `*_money`; browser `purchase` carries its currency; `formatMoney()` groups thousands and knows S$ and ₱. The stale "Reverb is still deferred" comment is gone.

**Why.** ADR-022's 2026-12-14 second addendum, decisions 6–10, and ADR-154's 4c addendum: the storefront half of 4c, after 4c-1a and 4c-1b.

**Verified.** Storefront `tsc`, `eslint` (no warnings), `next build`, unit tests 122/122 (new: Try Again links, S$ and ₱, a foreign purchase's currency). In a real browser against a local API with a local SGD PayNow order: the QR card showed S$3.36 with a live QR and countdown, Payment Details read S$3.16 / + S$0.20 / S$3.36, the image is a blob on a white box (`getComputedStyle` rgb(255,255,255)), Save QR's canvas made a 17 KB PNG; with the QR aged past 480 s, `qr.svg` returned 404 and the page showed QR expired with the warning on both cards; Try Again's link opened the game page with the package picked, the Player ID filled and RM99.00 as the total. The two local test orders were deleted.

**Not built.** Membership, joki and the reseller price list still convert ringgit in the browser: their APIs speak ringgit for Malaysia-only products (build note 6). Item 226 (drop the `*_sen` keys) waits for this to reach `main`.

**Gotcha.** Locally the catalog's package cache is Redis (`CATALOG_PACKAGES_CACHE_STORE`), separate from `CACHE_STORE`; without Redis the game page shows no packages. A `php artisan tinker <file>` call waits on stdin and still runs the file: use `--execute` with `< /dev/null`.


## 2026-12-14 — HitPay: the fee on an SGD or PHP charge is MYR (§16 item 117, ADR-154 decision 15)

**HitPay's email answer (2026-12-14, to the founder's follow-up in the 2026-12-13 thread).** On an SGD or PHP charge, `fixed_fee` and `discount_fee` on `GET /v1/charges/{id}` are in the home currency (MYR), the currency of `home_currency_amount`, not the charge currency. They are recorded in MYR and not converted again; they are deducted from `home_currency_amount`, and `net_amount` is the MYR received after fees. The same holds for each charge in `GET /v1/payouts/{id}/charges`.

**What it settles for decision 15.** A foreign charge's MYR received is `home_currency_amount` − fee = `net_amount`; the FX difference is `home_currency_amount` − the booked MYR; the fee stays on the existing payment-processing line, read as today (item 212 already reads the fee fields as MYR). This was the open question ADR-154's 2026-12-14 addendum named as blocking decision 15.

**Still open with HitPay:** whether the daily create-and-delete probe is acceptable (the source stays off), and QR Ph refunds.

## 2026-12-14 — Release #1081: the multi-region money core (shipped off), payment window per method, phone with country

**Released (founder asked).** #1081 `staging`→`main`, merge `87495fc1`. Contents: #1066, #1068, #1069, #1070, #1072, #1074, #1075, #1076, #1078, #1079, #1080, docs #1064, #1065, #1067, #1071, #1073, #1077. CI on `main` green apart from `docs-check` (the §14 release line, fixed by this entry's PR); the `deploy` job ran; box release `85724349` (12:18 UTC).

**Before release.** The column rename in `2026_12_14_110000_payment_methods_per_currency` leaves old code reading `flat_fee_sen` for the seconds between the migration and the symlink switch. Orders over the last 7 days on prod run 4–5 an hour in the evening, so the release went out at 19:58 MYT without waiting for a quieter hour. No new env.

**Checked on prod after deploy (read-only).** `/api/health` 200; Horizon running; all five migrations ran (batch 106); `paynow_a` (SGD, 10 min / 480 s), `qrph_a` (PHP, 6 min / 300 s) and `gcash_a` (PHP, 30 min) exist with `is_active` 0; `region_settings` SG and PH `off`; no Pending order without `payment_expires_at`; `customer_phone_msisdn` filled on 2,543 of 2,545 orders with a phone (the frozen Malaysia rule reads two as invalid, as before); no `production.ERROR` in the last 300 log lines. Three orders paid on Curlec and CHIP around the deploy, all created before it.

**Not yet seen on prod:** an order created after the deploy with its `payment_expires_at` set by checkout.

## 2026-12-14 — ADR-154 decision 15: a foreign charge's MYR, one amount check, the FX line (§16 item 117)

**What shipped (on staging).**
- `chip_settled_transactions` gains `charge_currency`, `charge_amount_minor`, `local_charge_currency` and `local_charge_minor` (migration `2026_12_16_100000_add_charge_to_settled_transactions`; existing rows backfilled as MYR).
- `ParsedSettlementTransaction::$charged` is a required `Charge`; `withPaymentRef()` replaces the sync's field-by-field copy.
- `HitPayPayoutSource` records an SGD or PHP charge at `home_currency_amount`, from the list or from `GET /v1/charges/{id}`, storing the fetched charges as evidence. A missing MYR is unrecordable; an HTTP failure fails the sync.
- `SettledTransaction::hasGrossMismatch()` is the one amount check (charge against charge); the ingest, the accountant's report and the admin screens read it.
- `foreign_exchange_gain_loss_sen` (account 6020) splits out of payment processing in the same query. A conversion beyond the quote's buffer sends one FX alert per settlement.
- The admin shows "SGD 3.36 → RM10.69".

**Why.** HitPay answered that a foreign charge's fees are MYR (entry above), the last fact decision 15 waited on. It must be released before the first real SG or PH order; until now `HitPayPayoutSource` refused a non-MYR charge, which would stop the payout sync.

**Stress test before code.** Three read-only forks (ingest and matching; books and close; architecture and scale). Findings built in:
- the amount check lived in five places (one broken: `resolveMatch()` loaded too few columns, so `expectedCharge()` read a foreign order as MYR);
- the sync's copy would have dropped new fields silently;
- the evidence needed the per-charge reads;
- the FX line is one line, not per gateway;
- the alert measures against the quote's buffer, not a flat 2%, since a healthy row reads −0.99% before HitPay's markup is taken out;
- the accountant's cash-flow map needed the new account.

**Verified.**
- New tests:
  - six payout-sync tests (matched SGD, MYR read from the charge with evidence, missing MYR unrecordable, 429 fails the sync, wrong SGD amount is variance in the model and the report, drift alert once and only for the stray order);
  - `ForeignExchangeLineTest` (processing + FX = the figure before the split, per gateway, unmatched foreign row in processing);
  - a scenario where an SGD order is paid in October and settled in November: both months close with no gap, the journal balances, and FX is posted to `foreign_exchange`.
- Admin `tsc`, `eslint` and unit tests are clean.
- The dev DB is migrated (1,399 rows backfilled, none left without a charge).

## 2026-12-14 — Item 226 step 1: the storefront reads only the money objects (§16 item 226, ADR-154 decision 2)

The storefront no longer reads the old ringgit keys on the order status payload, the checkout preview and result, and the voucher preview. Each zod schema now requires `*_money` and drops the old field, so a backend without the money object fails loudly instead of showing ringgit. The `moneyOr` fallbacks are gone from these surfaces. `begin_checkout` and `add_payment_info` now carry the currency charged, as `purchase` already did. The catalog keeps `price_from_sen` / `selling_price_sen` / `member_price_sen` until PR 7, which prices the catalog per region. Membership and Joki prices stay MYR-only.

Expand/contract: step 2, where the backend drops the keys and the e2e specs move to `final_amount_money`, waits until this is on `main`, because the backend and storefront deploy separately.

Checks: `tsc` and `eslint` clean, 122/122 unit tests pass. In a local browser against the dev DB: the status page of a failed order showed RM99.00 + RM1.00 = RM100.00, matching the API; the game page summary and the Review modal showed RM19.80 + RM1.00 = RM20.80; no console errors.

## 2026-12-14 — Release #1085: decision 15 and item 226 step 1

`staging`→`main` merged at `fb1bca76`, and the deploy job succeeded (release `85749611`). Prod checks were read-only:
- `/api/health` returned 200, and Horizon is running.
- Migration `2026_12_16_100000` ran in batch 107. All 1613 `chip_settled_transactions` rows have a charge; none of them is non-MYR, and no matched row is missing its local charge.

`docs-check` failed on `main` until the §14 line was updated in the PR that follows.

## 2026-12-14 — Fix: a gateway checkout URL longer than 255 characters broke Curlec membership checkout

The post-release log check found five `Data too long for column 'checkout_url'` errors at 15:26 UTC, before the release. They were one Touch 'n Go membership checkout through Curlec (attempt 49, RM7.01), retried five times. Touch 'n Go's cashier link is 555 characters, and `membership_checkout_attempts.checkout_url` was `string(255)`.

- **Who was affected:** the customer was never sent to a payment page, so they were not charged. Attempt 49 stays `pending` with no link, as history. It was the only Curlec membership attempt since Curlec went live on 2026-12-11.
- **Why only these two columns:** `CurlecGateway` returns a `url` hand-off's target as-is (`PaymentHandoff::actionUrl()`), and an order never stores it. Only membership checkout and the reseller wallet top-up (`wallet_topup_attempts.checkout_url`, also 255, no Curlec attempt yet) store a gateway URL. Every other column that holds one (`payment_handoffs.target`, `hitpay_direct_links.direct_link_url`) was already `text`. Gateway references are short ids.
- **The fix:** both columns become `text` (migration `2026_12_16_110000`). `GatewayUrlColumnsTest` asserts the column type of every column that holds a gateway URL, because sqlite never enforces a varchar length, so saving a long URL in a test proves nothing. Without the migration, 2 of its 3 cases fail.

## 2026-12-15 — Item 226 step 2: the backend drops the old ringgit keys from the customer API (§16 item 226, ADR-154 decision 2)

Step 1 reached `main` in #1085, so the contract half of expand/contract went in. The customer API now carries its amounts only as `{minor, currency, display}` objects:

- **Order status** (`CustomerOrderPayload`: Track Order, `checkPayment`, the `OrderStatusUpdated` broadcast, the reseller bot's status reply): `selling_price`, `voucher_discount`, `promo_discount`, `transaction_fee` and `final_amount` are gone. The bot's status reply never read them.
- **Checkout result**: `final_amount` is gone, `final_amount_money` stays.
- **Checkout preview**: the seven `*_sen` keys are gone. `member_discount_percent` and `channel_allowed` stay.
- **Voucher preview**: `selling_price`, `discount` and `remaining_after` are gone.

Not touched: the catalog's `price_from_sen` / `selling_price_sen` / `member_price_sen` (PR 7), membership and Joki prices (MYR-only APIs), and every admin endpoint. The e2e specs already took `final_amount` from the admin order detail, so only the checkout response's type moved to `final_amount_money`.

Before the edit, a grep of `storefront/src`, `reseller/`, `admin/` and `e2e/` found no reader of the dropped keys. The tests that asserted them now assert `*_money.minor`. The Track Order test and `CustomerMoneyAndQrTest` assert the old keys are absent.

## 2026-12-15 — ADR-154 PR 5 designed: vouchers, compensation and membership abroad (§16 items 117 and 227)

Three read-only forks code-traced decisions 20–23 against the code after PR 4. The decisions no longer matched it: the member price, the quota check and its debit run in MYR before conversion, and compensation, the checkout's voucher redeem and revenue read voucher amounts as MYR sen. The founder agreed Q1–Q10 in Malay.

Three more forks then stress-tested the agreed design. Five points changed, with the founder's agreement:

- **A voucher keeps its MYR book beside its own units, with no rate column.** `merge()` sums `remaining`, so a merged voucher of two rates has no single rate. A rate-times-balance figure would also drift by a sen from the stored flows.
- **No voucher FX term.** Revenue takes the voucher's carrying MYR (IFRIC 22). The design as agreed would have overstated sales and the FX loss by the same amount.
- **The quota's one-step tolerance moves inside `decrement()`'s lock.** Capped at pricing, two orders at once could both spend one quota.
- **The membership region is checked in `recordFeePaid()`'s locked transaction.** Two pending attempts in two regions both pass `initiate()`.
- **The membership attempt reuses the order's charge-set code**, not a copy.

The founder also closed Night Market abroad for now, since two forks found no guard against a foreign order.

Membership price simulation (read-only on production, 2026-12-15):

- 23 active members (17 Pass Santai, 6 Pass Sultan). December fees so far RM168.50.
- Member orders carry a 5.6% margin against 12.5% for Standard.
- The heaviest members use close to their whole quota.
- Launch prices follow the rate (1 MYR = S$0.3107 = ₱15.34, open.er-api 2026-12-14, × 1.01 × 1.005): Santai S$2.20 / S$105 and ₱109 / ₱5,200; Sultan S$6.30 / S$190 and ₱319 / ₱9,400.
- The ADR's original example (S$19.90 with an S$605 quota) is about 3.2 times Malaysia's exposure.

## 2026-12-15 — ADR-154 PR 5a: vouchers and compensation in the region's currency (§16 items 117 and 227)

Built as designed in ADR-154's 2026-12-15 PR 5 addendum, points 1–6 and 12.

- **Columns** (migration `2026_12_17_100000`): `vouchers.currency` (MYR default), `charge_amount_minor` and `charge_remaining_minor`; `voucher_redemptions.charge_amount_minor` and `charge_restored_minor`. The charge columns are null for MYR. No backfill: every existing voucher is MYR. No `llm_report_*` view reads either table.
- **`VoucherService` is the one writer.**
  - `preview()` and `redeem()` take the order's currency, and `assertUsable()` refuses another.
  - A use takes `Voucher::myrShareOf()` off the MYR book; the use that empties the voucher takes all of it.
  - A foreign `redeem()` needs the MYR checkout booked and recomputes it under the lock, refusing a difference.
  - `restore()` takes the voucher's units and the order's MYR share.
  - `merge()` refuses mixed currencies and sums both books.
  - `refundInCash()` refuses a foreign voucher. `issue()` refuses a foreign admin voucher.
- **Checkout:** the blanket refusal of a voucher abroad (PR 4b) is gone. `RegionPrice::book()` books `voucher_discount` at the voucher's carrying MYR (IFRIC 22), with `selling_price` the remainder.
- **Compensation:** `OrderSettlementService::amounts()` returns both books. No compensation voucher is issued when its local share is 0.
- **Night Market:** checkout refuses a card on a foreign order.
- **Messages:** the customer's voucher messages (issued, restored) show the voucher's own currency through `Money::format`, which is the same text as before for MYR.
- **Alert:** the late-settlement alert names a payout paid short of its charges until its variance is accepted.

Malaysian vouchers behave exactly as before: the MYR identity is covered by a parity test, and the existing voucher, compensation and checkout tests pass unchanged. New tests:

- `ForeignVoucherTest`: carrying MYR, currency refusal, the MYR-required redeem, the uses-sum-to-the-book property over random uses and restores, merge, cash refund, full and partial foreign compensation, Night Market.
- `VoucherLocalUnitsReadersTest`: only the writer and the customer messages read a voucher's local units.
- A short-payout case in `GatewayPayoutSyncServiceTest`.

The foreign checkout helpers moved from `RegionCheckoutTest` into `Tests\Support\ForeignCheckout`.

Checks: full backend suite 4991/4991. The local dev DB was migrated. Docker was down, so the MySQL concurrency suite was left to CI.


## 2026-12-15 — ADR-154 PR 5b: membership in the region's currency (§16 item 117)

Built as designed in ADR-154's 2026-12-15 PR 5 addendum, points 7–11.

- **Columns** (migration `2026_12_17_110000`):
  - new table `membership_plan_prices` (plan, currency, `fee_minor`, `quota_minor`);
  - `memberships.region` (default MY);
  - `membership_checkout_attempts.region`, `currency`, `fx_quote_id`, `fx_rate`, `charge_fee_minor` and `charge_amount_minor`;
  - `orders.member_quota_minor`.

  Only plain defaulted or nullable columns go on tables the `llm_report_*` views read. No backfill: every existing row is Malaysian.
- **Plan prices:** `MembershipPlan::priceIn(currency)` is the one read. MYR is the plan's own columns. The fee writer, the cycle refill and `initiate()` read it.
- **Quota:**
  - The member price and the quota check stay MYR.
  - `RegionPrice::quotaInMyr()` reads a local quota into MYR with `Presentment::inverse()`, rounded down.
  - `RegionPrice::book()` books the local debit once, as `member_quota_minor`.
  - `MembershipQuotaService::decrement()` takes `maxShortfall` (`Region::quotaShortfallMinor()`: 0 for MY, a step less one abroad) and, under its lock, debits the rest of a quota exceeded by less than that.
- **Region:**
  - `MembershipFeeService::recordFeePaid()` writes the region on create and reactivation, inside its lock.
  - A fee for a membership active in another region throws `MembershipRegionMismatchException` before any ledger row. The self-serve attempt becomes `needs_review` and raises one critical alert. The admin's manual payment (MYR) gets a validation error.
  - `initiate()` refuses a subscribe while a membership or a pending attempt of another region exists.
  - A member price applies only in the membership's region. This replaces PR 4b's "no member price abroad".
- **Attempt:**
  - One `HasChargeSet` trait (`expectedCharge()`, `isForeign()`) now serves `Order` and `MembershipCheckoutAttempt`.
  - `RegionPrice::bookFee()` writes the attempt's columns. Departure from point 11's wording: it returns the attempt's columns rather than an `OrderCharge`; the quote, mid and rounding still sit in `RegionPrice`.
  - The payment method and its fee are resolved in the region's currency. A region with no quote refuses, and so does a plan with no price there.
  - The settlement match carries the attempt's `fx_quote_id`, so the FX drift alert covers a membership payment.

Tests:

- `ForeignMembershipTest` (12) covers:
  - the inverse property over 500 random rates and buffers (exponent 2 only; there is no exponent-0 region to test yet);
  - an SG member's price and SGD debit;
  - an MY membership abroad;
  - the shortfall rule;
  - an SG subscription charged in SGD and credited at its MYR book;
  - no quote and no price;
  - the other-region refusal;
  - a mismatched fee that applies nothing and alerts once;
  - reactivation in a new region and the admin refusal;
  - a refill in the membership's currency;
  - Malaysian `bookFee()` parity.
- New cases elsewhere:
  - a concurrency case in `MembershipQuotaDecrementConcurrencyTest` (one quota, two foreign orders within the step);
  - a membership drift case in `GatewayPayoutSyncServiceTest`;
  - a membership local-units reader guard in `VoucherLocalUnitsReadersTest`.

`CustomerWhatsAppNotificationTest` was flaky: a random order number (`PG-TESTOPPHI`) spelled STOP. It now asserts on the footer itself.

Not in 5b, moved to 5c: the admin screen for plan prices, the API and storefront as money objects, and the display readers of `fee_sen` / `quota_sen`.

Checks: full backend suite 5003, with one failure, the flaky test above, fixed and rerun green. Pint passed. The local dev DB was migrated. The MySQL concurrency suite was left to CI.

## 2026-12-15 — ADR-154 PR 5c: membership API, storefront and admin prices in money objects (§16 item 117)

The last part of the PR 5 addendum's build (Q10). It is the expand step: the old `*_sen` keys stay until step 2.

- **Admin.** `PUT /api/membership-plans/{plan}/prices/{SGD|PHP}` (`UpdateMembershipPlanPriceRequest`, super admin) sets a plan's fee and quota in that currency. Each field change is logged in `membership_plan_changes` as "SGD fee_minor", and the catalog cache is flushed as for a plan edit. The plan list returns `prices`. The Membership tier card has a "Prices abroad" section (`PlanPricesAbroad`). An empty price means the plan is not offered in that region.
- **API.** Plans, offer, subscribe-options, subscribe and `/me` carry `fee_money`, `quota_money`, `lowest_charge_money`, `total_charged_money`, `quota_remaining_money` (in the membership's currency) and order history `final_amount_money`, beside the old keys.
  - Plans come through `MembershipPlan::priceIn()` for one currency, `MembershipController::currency()`. That is Malaysia until PR 7 passes the storefront's region.
  - The plans and offer cache keys carry the currency.
  - `lowestChargeMinor()` resolves methods in the currency.
  - `MembershipCheckoutAttempt::feeCharge()` is the fee in the charged currency.
- **Messages.**
  - The receipt names what the customer paid: `recordFeePaid()` takes the attempt's `feeCharge()`, and `SendMembershipReceiptJob` gained a `currency`, MYR for a job queued before.
  - The H-3 and ended email and the WhatsApp renewal reminder use `Membership::planFee()`.
  - All of these go through `Money::format`.
  - `BuyerPromo` offers no membership card on a foreign order until PR 7 prices it.
- **Storefront.** `lib/membership.ts` exposes `Money` objects (`moneyOr()` falls back to the `_sen` key under deploy skew). The membership components show `display`, and the calculator reads `minor`. A checkout gets a member's quota only when it is in MYR (`checkoutQuotaRm()`), since checkout sells in Malaysia until PR 7. The membership purchase pixel carries the charge's currency. The landing's copy ("sen a day", RM spend picks) is unchanged for Malaysia; its version for other regions is PR 7.

Checks:

- Backend: full suite 5009/5009, including 4 new cases in `ForeignMembershipTest` and one in `MembershipPlanControllerTest`.
- Storefront: 122 tests, tsc, lint and build.
- Admin: tsc, lint and build.
- `curl` on the dev DB: `/api/membership/plans` and `/offer` return MYR money objects equal to the old keys.
- No browser check of the pages yet; the PR's Vercel Previews are the visual check.

## 2026-12-15 — ADR-154 PR 6: Reports and Orders by region (§16 item 117)

Decision 28, as the ADR-154 PR 6 addendum records it. The founder agreed one dropdown and company-only bridges. A code trace then changed two parts of the first plan:

- The FX card was going to follow order dates and `orders.region`. That would not have added up to the Monthly Summary's FX line, and it would have missed membership charges.
- The FX formula would have been copied into four places.

What was built:

- **The FX formula in one place.** `SettledTransaction::FX_DIFFERENCE_SQL` and `scopeSettledIn()`. The Monthly Summary reads them, and no figure changed (160 accounting tests).
- **`ReportScope`** replaces `?int $affiliateId` in `ReportService`, its controller, `AffiliateReportService` and `AffiliateEarningsService`. No figure changed. Many test call sites were updated.
- **Reports filter by `?region=`.** An unknown region gets a 422. The bridges and reseller rebates are null under any filter, and `accounting-bridge` returns `foreign_exchange` (`ReportService::foreignExchange()`). The region list is at `GET /api/reports/regions`.
- **Orders.** The list and export take `?region=`. The workbook has four new columns at the end. The detail returns `charge` and `settlement`.
- **Report Assistant.** View migration `2026_12_18_100000_add_region_to_llm_report_orders_view` and the prompt text.
- **Admin.** `filterParams()` in `lib/reports.ts` replaces 17 hand-built param lists. The Region dropdown is on Reports and Orders. `BridgeHiddenNote` stands where a bridge is hidden, the FX card is on Profit, and a foreign block sits on the order detail.

Gotcha: `bg-surface-muted` is not a token, and Tailwind would have dropped it silently. The block uses `bg-neutral-surface`.

Checks:

- Backend: new `ReportRegionFilterTest`. For each narrowed figure, MY + SG + PH = the unfiltered figure. The FX card for each currency adds up to `foreign_exchange_gain_loss_sen`, including a membership row. An unmatched row and last month's row are excluded.
- `LlmReportViewParityTest` gained the view's FX per region.
- `OrderFiltersTest` covers the filter, the 422, the detail and the export.
- `ReportControllerTest` and `RouteAccessTest` were updated.
- Admin: tsc, lint, 31 tests and build.
- Browser: a throwaway sqlite backend with one settled and one unsettled SGD order, and the built admin on :3000 (Playwright, removed afterwards):
  - Orders filtered to SG shows only the two SG orders.
  - The detail shows S$3.36 charged, RM 10.69 settled and RM -0.11 FX.
  - Reports Profit with Singapore shows the bridge note and the FX card: RM -0.11, 1 order not settled.
  - Every request carried `region=SG`.
- The MySQL view and the concurrency suite were left to CI (Docker down).


## 2026-12-15 — ADR-154 PR 7-prep: audit of PRs #1068–#1094, every finding fixed (§16 item 117)

Before PR 7, the founder asked for a code-trace and stress test of everything built for regions so far: maintainable, reliable, scalable, clean, no patch on patch. Four read-only forks reviewed it: quote, pricing and checkout; settlement, vouchers and membership; readers and display; architecture. I verified their top findings in code. Nothing booked was wrong, because no foreign order can exist yet. The fixes and the reasons are in the ADR-154 PR 7-prep addendum and the ADR-024 2026-12-15 addendum.

Built:

- **Money.** Four fixes:
  - A voucher's leftover local units can still pay at MYR 0 (a ₱0.05 remainder made checkout throw).
  - A compensation share below one local unit stays in revenue.
  - The quote stays valid 15 minutes past 06:00, and a buffer change publishes on the next run.
  - The fee is the least one that covers the gateway's cut.
- **Seams:**
  - `RegionPrice::memberQuotaInMyr()` and `planQuotaInMyr()` serve both the catalog and checkout.
  - `RegionPrice::ofOrder()`.
  - `Region::symbol()` and `fromCurrency()`, plus `Money::decimal()`.
  - The region lists come from the enum, and `isForeign()` is the one check.
  - `OrderCharge` checks its own sum.
  - `VoucherPreview` fields are `*Minor`.
- **Rename.** Migration `2026_12_19_100000_rename_membership_quota_columns_to_minor` renames the columns to `quota_remaining_minor`, `amount_minor` and `restored_amount_minor`. It is one step: the founder agreed expand-contract first, but a second copy of a balance could drift silently during the deploy, while a missing column only fails a request. `payment_methods` was renamed the same way in #1075.
- **Customer surfaces.**
  - A foreign member's receipt saving is shown in the currency paid.
  - BuyerPromo gives a foreign order nothing; it had offered Night Market to SG/PH buyers.
  - Membership tracking reports the currency paid.
- **Admin.**
  - Membership quota is shown in the member's currency.
  - Prices abroad reads the regions from `/api/reports/regions`, which now carries `exponent`.
  - Prices abroad warns when a plan abroad is cheaper per quota than Malaysia's (decision 20, Q30, never built until now).
- **Storefront.**
  - `formatMoney()` uses one table of symbol and decimals.
  - A negative amount gets the backend's minus sign.
  - An unknown currency shows its code.
- **Cleanup.** Stale comments in HitPay, checkout and payment methods were fixed. The dead `CustomerNotificationService::rm()` was removed.

Kept on purpose:

- `HasPaymentWindow`'s fallback for a row with no window. Read-only on production 2026-12-15: 0 Pending orders without `payment_expires_at`. The fallback is still what keeps such a row from staying Pending.
- `?? 'MYR'` on NOT NULL columns. It guards unsaved models in tests.
- `Region::phoneCountry()`. PR 7 uses it for the phone default.
- The FX card's `unsettled_orders` still counts orders only, as named.

Fee change in Malaysia (A4), measured on every base up to RM2,000 against the old code:

- CHIP DuitNow and Curlec Touch 'n Go: unchanged.
- HitPay Touch 'n Go at 1.9%: 3,873 of 200,000 bases pay 1 sen less, still exactly HitPay's cut.

Checks:

- Backend: full suite 5,029/5,029 under a 3G memory config.
- New tests:
  - The voucher remainder through checkout.
  - The sub-unit compensation share.
  - The handover and the buffer change.
  - The least fee, including a property test against brute force, and S$99.10 → S$0.89.
  - The catalog member price for a membership from another region.
  - Admin quota in SGD.
  - The receipt saving in SGD.
  - BuyerPromo on a foreign order.
  - Membership tracking currency.
  - `Money` for an unknown currency.
- Red first for each, except the catalog test, which went red on the column rename rather than the guard.
- The dev DB was migrated with plain `migrate`; the `llm_report_membership_fees` view still reads.
- Admin: tsc, lint and 31 tests. Storefront: tsc, lint and 124 tests.
- Left to CI: MySQL rename and concurrency, because Docker was down.

## 2026-12-16 — ADR-154 PR 7a: the region on every storefront request (backend)

PR 7 was stress-tested before any code by three read-only forks (backend, storefront, customer surfaces); the result is the ADR-154 2026-12-16 PR 7 addendum. 7a is its backend half. With no `X-Storefront-Region` header every request is Malaysia, so nothing a customer sees changes until 7b adds the routes.

Built:

- `affiliates.regions` (JSON, foreign codes) and `Affiliate::sellsIn(Region)`: Malaysia always, abroad only for an owned brand that lists the region. Admin → Affiliates has a "Sell abroad" box per region from the enum; a third-party affiliate's list is forced empty, like its other owned-only switches.
- `StorefrontRegion` (scoped, beside `StorefrontBrand`), set by `ResolveStorefrontBrand` after the brand: a region the brand does not sell in is a coded 404 `unknown_storefront_region`. Malaysia skips the brand lookup.
- `RegionClosedException` renders itself as a 503 `region_closed`. The catalog, hero slides and the membership offer's reward prices go through `StorefrontRegion::withMoney()`, null while closed. Branding carries `region: {code, currency, open}` and the brand's `regions`, outside its cache.
- No silent Malaysia: `CheckoutRequest::$region`, `previewTotal()`, `resolveStorefront()`, `scopeOffered()`, `scopeChargeableForChannel()`, `PaymentMethodFeeResolver::resolve()`, `ChargeablePaymentChannel`, `MembershipSubscriptionService::initiate()`, `MembershipFeeService::recordFeePaid()` and `AffiliateGame::hiddenGameIdsFor()` take the region or currency as a required argument. Reseller, wallet, bot, admin and the testing commands pass Malaysia by name.
- The payment-method list takes its currency from the region (a wallet top-up is MYR); `?currency=` is gone.
- `Region::sells(RegionalProduct)`: Joki, login top-up, Night Market and the reseller price list are Malaysia's. Asked by `BrandCapabilities`, `hiddenGameIdsFor()` (login games join the hidden set abroad), `EnsureBrandJokiEnabled`, `JokiCheckoutService`, `NightMarketController`, `NightMarketCheckout::offer()` ("Night Market is available in Malaysia only.") and the price list endpoint.
- `MembershipPlan::pricedIn($currency)` is the one list of plans sold in a currency (membership endpoints, capabilities, the catalog's anchor plan, BuyerPromo).
- BuyerPromo's membership card works on a foreign order: plans priced in the order's currency, the quota at the order's quote, the threshold in MYR, `*_money` in the order's currency, the link to the region's `/membership`.
- The idempotency hash carries the region abroad (a Malaysian hash is unchanged). Catalog cache keys carry a foreign region; the hidden-game memo is keyed by brand and region.
- The membership return URL carries the attempt's region (`Region::path()`); the order status URL stays unprefixed (decision 27).

Gotchas:

- With no header, the middleware first asked the brand whether it sells in Malaysia; a test app with no primary brand then 404'd every catalog call. Malaysia now needs no lookup.
- `CatalogController` memoised its hidden games on the instance, which Laravel reuses across requests in one test app; keyed by brand and region now.

Checks:

- Backend: full suite 5,039 under a 3G memory config; new `StorefrontRegionTest` (no header, coded 404, owned only, closed region 503 and null prices, SGD catalog, login games and Joki hidden abroad, capabilities, Night Market refusal) and BuyerPromo in SGD.
- Local server, curl: no header gives `region: MY`; `X-Storefront-Region: SG` on a brand without it is the coded 404, on branding and payment methods.
- Admin: tsc, lint, tests. Dev DB migrated with plain `migrate`.

## 2026-12-16 — ADR-154 PR 7b-1: the storefront's region on every path

Before any 7b code, three read-only forks traced the storefront (routing, proxy, cache and SEO; links and navigation; money on screen). The result is the ADR-154 2026-12-16 PR 7b addendum: 7b split into 7b-1 (the region) and 7b-2 (the money). The founder settled two 7b-2 points: the savings badge's RM100 and the calculator's spend picks are MYR, converted (and rounded for the picks) into the region's currency, never "100 of any currency".

What the forks found that the PR 7 addendum missed (all fixed here or planned for 7b-2):

- The SSR branding cache was keyed per brand only, so `/sg` could get Malaysia's menu.
- A closed region would show ringgit through `moneyOr()`'s fallback, with Buy live (7b-2).
- Try Again on the unprefixed status page would drop the order's region.
- Active tabs read `usePathname()`, which differs between server and browser after a rewrite.
- The proxy matcher would serve `/sg/sitemap.xml` and `/sg/api/*`.
- The method picker cannot apply a maximum or show a fee without copying the backend's fee formula (7b-2 asks the preview instead).

Built:

- `storefront/src/lib/region.ts`, the one region module: strict prefix match, `regionHref()` (skips externals, anchors, a prefixed path and `/order/status/*`), the root-only paths.
- `proxy.ts`: strips a client region header and sets its own on every page; `/my` 308s to the root; a prefixed root-only path is a 404; the region verdict rides the host verdict's call (`storefront-status` with both headers, cached per host and region, fails open); SEO redirects match without the prefix and keep it.
- `apiFetch`: `X-Storefront-Region` on every call, `__region` beside `__brand` on cached reads; server from the proxy's header, browser from the address bar; a read may name its region (the sitemap).
- Branding carries `region` and `regions`; its fallback keeps the request's region, closed.
- `RegionLink`, `useRegionRouter()`, `useRegionPathname()`, `useRegionHref()`; `Button` renders `RegionLink`, so hero hrefs follow. Lint blocks `next/link`, `useRouter`, `usePathname` and `window.location.assign("/…")` elsewhere.
- Backend: `CustomerOrderPayload` carries `region`; the status page's Try Again, Buy Again and BuyerPromo membership link use it. The game payload carries `regions` (the catalog's own hidden-game rule per region) for `hreflang`. `HasChargeSet::regionEnum()` replaced four inline `Region::from($x->region ?? 'MY')`.
- SEO: `canonicalMetadata()` gives the page in its region plus `hreflang` for the regions it exists in (Joki, Night Market and the price list pass Malaysia only); the sitemap reads each of the brand's regions by name.

Gotcha: locally, switching a region on left the storefront's cached Malaysian branding (`regions: ["MY"]`) for its 300-second TTL, so the sitemap and `hreflang` lagged. Production purges it: an Affiliates save fires the revalidate webhook (`AffiliateController`).

Checks:

- Backend: Region and Membership suites (76 tests); the payload's region and the game's regions are asserted.
- Storefront: tsc, lint, 130 unit tests (new `region.test.ts`, Try Again in the order's region, a region's sitemap rows).
- Built storefront against a local backend, curl and Chrome: `/sg` 404 while the brand does not sell there; with SG on (local dev DB, reverted after) `/sg` renders with every link prefixed, no Joki or price list, canonical and `hreflang` right, a soft navigation stays in `/sg` with the right tab active and no hydration warning, and the browser's own reads send `X-Storefront-Region: SG`; `/my` 308s; `/sg/sitemap.xml`, `/sgame` and `/SG` 404; the sitemap lists the `/sg` pages without Joki or the price list.
- Prices on `/sg` still show ringgit (no local quote, `moneyOr()`), which is 7b-2's first point; no region can open before 7b-2 and the lawyer gate.

## 2026-12-16 — ADR-154 PR 7b-2: the customer's money on screen, in the region's currency

What shipped (ADR-154 PR 7b addendum, points 11–17, and the PR 7b-2 addendum):
- The catalog and hero wire schemas read only `*_money`; `moneyOr()`, `priceRm` and `memberPriceRm` are gone, so a leftover ringgit reader is a type error. A package with no price (a closed region) is not listed, so it cannot be bought.
- `formatMoney()` and `currencySymbol()` take their currency. Joki, Night Market and the reseller price list pass `MYR` by name.
- Membership reads only money objects. `/api/membership/me` names the membership's `region`, and `applicableQuota()` / `memberQuotaView()` apply a quota only in that region. A member elsewhere sees a line saying their membership is for another country.
- The savings badge and the membership calculator use the backend's `branding.region.display`: RM100, and the RM100/300/600 spend picks, converted through `Presentment` (`RegionDisplay`). The picks are rounded to a readable step. The calculator runs in the offer's currency, and "sen a day" reads as an amount abroad.
- The totals preview returns `methods`: per offered method, `fits` and `transaction_fee_money`, from `PaymentMethodFeeResolver::eachOffered()` (the same `CheckoutTotalService` calculation as checkout; a full voucher cover fits at fee 0). The picker and the Joki form follow `fits` and no longer compare a fee base with a minimum. With nothing fitting, the picker names the smallest minimum in the method's currency.
- Tracking: every event carries its currency (`view_item` too), and `valueRm` is renamed `value`, in major units. The order page JSON-LD is priced in the page's currency. BuyerPromo reads `*_money`.
- The phone field defaults to the region's country. The FPX hint and the SEO blurb's "Malaysia" show only in Malaysia (per-region SEO text is PR 7b-3).
- A strip under the header suggests the visitor's own store from `/api/region-hint` (`x-vercel-ip-country`, no-store, nothing kept). It works both ways, only for a region the brand sells in, is a full-load link, and a dismissal is remembered.

Gotchas:
- In the local dev DB, `/sg/membership` 404s until a plan has an SGD price: the membership capability is "a plan priced in the region's currency" (`MembershipPlan::pricedIn`). This is by design.
- The local dev DB has no SGD payment methods, so the `/sg` picker is empty there. The preview's `methods` was checked for Malaysia (FPX, FPX_SCN and DuitNow QR fit, with MYR fees) and is `[]` for SG.

Checks:
- Backend: full suite 5,041 passed. Region, pricing and preview tests: 103 passed. pint clean.
- Storefront: tsc and eslint clean, 134 unit tests passed, build OK.
- Local build against a local backend, with SG on for brand 1, a local SGD quote and SGD plan prices (all reverted afterwards):
  - `/sg/order/mobile-legends`: S$ only, JSON-LD `SGD`, no RM anywhere.
  - Root order page: RM with the member badge as before.
  - `/sg/membership`: S$30 / S$90 / S$200 picks, "Under S$0.20 a day", no "sen".
  - `/sg/api/region-hint` 404s (root-only); `/api/region-hint` echoes the header.
  - No console errors.

## 2026-12-17 — ADR-154 PR 7b-3: SEO text per region

What shipped (ADR-154 PR 7b-3 addendum):
- **Backend.** New table `seo_region_texts` (one row per foreign region, the four text fields). `/api/catalog/seo/settings` returns the request region's text: Malaysia's from the primary's settings row as before, SG/PH from their own row, null when blank, never Malaysia's. It is cached per brand and region (`catalog.public.seo.{id}.{region}`); `forgetCache` clears every region.
- **Admin endpoints.** `GET /api/seo/regions` and `PUT /api/seo/regions/{region}` (SG, PH only; MY and unknown 404). They use the same validation as Malaysia's fields (`UpdateSeoSettingsRequest::textRules()`).
- **Admin screen.** Admin → SEO → Regions has Singapore and Philippines tabs (PrimeReact Tabs). The placeholders show the English defaults.
- **Storefront, built-in text.** `page-meta.ts` has an English set for SG/PH (home, about, terms, privacy, refund, track order) and the game page's last fallback, with `{country}`. One single-pass token renderer (`renderTemplate`, `metaTokens`) replaces `withStoreName`.
- **Storefront, game pages.** `resolveSiteMeta` and `resolveGameMeta` take the region. Abroad the per-game override is skipped and the game summary stays, as the founder decided.

Why: the two forks that stress-tested the plan found:
- The text fields are platform-wide on the primary (ADR-060 addendum), not per brand. The plan's "per owned brand" wording was wrong; the design is one set per region.
- The public SEO cache had no region in its key, so `/sg` and `/` would have served each other's text for up to 60s.
- A region row on `affiliate_seo_settings` would break its eight tracking-ID readers, which read one row per brand. Hence the separate table.

Deferred by the founder (PRD §16 item 117): an English game summary field before a region opens; Malaysia's `<html lang="ms">`.

Checks:
- Backend: full suite 5,047 passed (new `SeoRegionTextTest`: a blank SG sends null, never Malaysia's text; admin save, limits, 404s, cache clear). pint clean.
- Storefront: tsc and eslint clean; 138 unit tests passed (new: no Malay word or "Malaysia" on any SG/PH page meta, the override skipped abroad, one-pass tokens). Build OK.
- Admin: tsc, eslint and build OK. The Regions page was not opened in a browser locally (its endpoint is covered by the feature test).
- Local run with SG switched on and an SG template saved (reverted afterwards):
  - `/` and `/about-us` keep the Malay titles.
  - `/sg` reads "PekanGame - Game Top Up in Singapore".
  - `/sg/about-us`, `/sg/terms` and `/sg/track-order` read English.
  - `/sg/order/mobile-legends` uses the saved SG template with "Singapore".

## 2026-12-17 — Release #1100: multi-region PR 5 to 7b-3, shipped off

The founder asked for the release. PR #1100 (`staging`→`main`) was merged at 18:24 UTC 2026-12-16, merge commit `bd1d4f9a`. It carries #1088–#1099: item 226 step 2, ADR-154 PR 5 (5a–5c), PR 6, PR 7-prep, 7a, 7b-1, 7b-2 and 7b-3. Every CI check on the PR passed. On `main`, the deploy job succeeded at 18:44:28 UTC; `docs-check` failed only on §14's latest-release line, which this entry's PR fixes.

Prod checks (read-only):
- Box: `current` → `releases/85998743` at `bd1d4f9`. The six migrations `2026_12_17_100000` … `2026_12_21_100000` ran in batch 109, including the membership quota `*_sen` → `*_minor` rename. Horizon is running, and the recent log shows no ERROR or CRITICAL lines.
- Storefront in headless Chromium: `/`, `/membership`, `/order/mobile-legends-malaysia` and `/track-order` load with RM prices and no page error. `/sg` is 404 because no brand sells there. `/order/status/PG-ICMCMYWME6QW` renders Paid and Delivered.

Gotcha: the status page broke during the deploy gap. The founder saw "This page couldn't load" on `/order/status/…` at 18:44 UTC.
- **Cause:** Vercel serves the new storefront within minutes of the merge, but the backend deploys only after CI, about 20 minutes later. During that gap the new storefront's `TrackedOrderSchema` required `buyer_promo.membership.fee_from_money` (PR 7b-2). The old backend still sent only `fee_from_sen`, so a status page with a membership card failed to parse.
- **Duration:** it resolved by itself once the backend deployed. The page was rechecked after the deploy and renders.
- **Lesson:** a release in which the storefront starts to require a field the backend adds breaks for that window. Such a field must be optional on read until the backend is on `main`.

Also seen: the storefront CSP's `connect-src` has no `wss://api.pekangame.space`, so the browser blocks the Reverb push on the status page, which falls back to polling. This predates the release (the CSP comes from item 209).
## 2026-12-17 — Reverb push unblocked: `wss://` in the storefront and admin CSP

Found while checking release #1100. Chrome's console on `/order/status/…` showed the Reverb socket `wss://api.pekangame.space/app/…` blocked by `connect-src`. The CSP (added 2026-09-16, ADR-101) lists `https://api.pekangame.space`, and that does not let Chrome open `wss://`. Since then no browser has received a Reverb push. Read-only on the box: `reverb:start` is running and answers a handshake with `101`, but there were 0 established connections on port 8080.

Effect while blocked:
- The order status page fell back to its poll.
- Admin → Orders needed Refresh.
- Middleware → Price Sync and Backups sat on their last state until reopened. ADR-047 dropped their poll.

Fix: `reverbOrigin()` in `storefront/src/lib/csp.ts` derives the socket origin from the same `NEXT_PUBLIC_REVERB_*` vars `echo.ts` connects with. `admin/next.config.ts` derives it the same way, and `connect-src` names it in both apps. The partner portal has no Reverb client. `csp.test.ts` covers wss, ws with a port, and unset.

Checks: storefront `csp.test.ts` passes 4 tests. tsc and eslint are clean for both apps, and the storefront build passes. With prod-like env, both configs emit `connect-src 'self' https://api.pekangame.space wss://api.pekangame.space`. After the release, a real browser must show the push landing and connections on port 8080.

## 2026-12-17 — The last `*_sen` keys leave the public catalog, hero and membership API (PR 5c step 2, catalog step)

Both triggers fired when release #1100 put 5c and 7b-2 on `main` (PRD item 117).

What changed:
- **Catalog and hero.** `RegionPrice::withMoney()` now writes the `*_money` object *in place of* the `*_sen` key. The `*_sen` key was MYR even on `/sg`. A null price stays null under its new name. `StorefrontRegion`'s closed-region branch does the same. This covers the game list (`price_from`), packages (`selling_price`, `member_price`), hero slides (`price_from`) and the membership offer's reward packages (`regular`).
- **Membership API.** These keys are dropped:
  - `plans`, `offer` and `subscribe-options`: `fee_sen`, `quota_sen`, `lowest_charge_sen`
  - `subscribe`: `fee_sen` and `total_charged_sen`
  - `me`: `quota_remaining_sen`, which carried the membership's local minor units under a `_sen` name
- **Unused code.** `MembershipSubscriptionService::lowestChargeSen()` lost its last caller and is removed.
- **Order status page.** The membership card (`BuyerPromo`) drops `fee_from_sen`, `member_price_sen` and `saving_sen`.

Readers checked first: no storefront schema or component reads any of these keys (comments only). The admin and partner portal call their own endpoints, not these. The one e2e reader (`membership-subscribe.spec.ts`, `total_charged_sen`) now reads `total_charged_money.minor`. The storefront deploys before the backend, but it no longer reads these keys, so the deploy gap seen in release #1100 cannot recur here.

Tests: 27 assertions in 11 files now read the money objects. New checks assert that no `*_sen` key is left on the catalog list, a hero slide, the membership `me` and `offer` payloads, and a foreign order's membership card. The closed-region test now asserts that `price_from_sen` is absent; before this change it asserted MYR 1000 under `/sg`.

## 2026-12-17 — Curlec settlement sync (item 220 PR B, ADR-022 2026-12-11 Curlec addendum, decision 17)

**Evidence first** (read-only on production; Curlec API GETs only):
- Curlec had 71 paid orders since 2026-12-11, worth RM3,776.39, with 0 settlements recorded.
- Two settlements, both `processed`, `fees` 0, `tax` 0, currency MYR, each with a UTR:

| Settlement | Created | Malaysia time | Credit | Rows | Amount | Fee |
|---|---|---|---|---|---|---|
| `setl_UCCR31gLryv0aB` | 2026-12-15 05:01 UTC | 13:01 | RM1,242.89 | 23 | RM1,261.94 | RM19.05 |
| `setl_UCaxTloS8mEap2` | 2026-12-16 05:00 UTC | 13:00 | RM461.22 | 12 | RM468.29 | RM7.07 |

- Every recon row is `type = payment`, and every `order_id` is an order's `payment_ref`: 35 of 35 matched.
- Summed per settlement, our `final_amount` and `gateway_fee_sen` equal Curlec's `amount` and `fee` to the sen. #1056's fee rounding holds, and there is no SST.
- The day boundary is Malaysia's. Payments up to Sunday 23:40 MYT went into Tuesday's settlement, and Monday's payments from 00:20 MYT into Wednesday's.
- The founder saw both settlements reach Maybank the same day (15 and 16 Dec). This proves decision 17's date rule: a settlement's book date is its `created_at` as a Malaysia date.
- `GET /v1/balance` gives MYR `balance` RM2,015.30, the 36 paid but not yet settled orders net of fees.

**Built:**
- `CurlecPayoutSource` sits behind the `PayoutSource` seam, bound as `payout-source.curlec`. `GatewayPayoutSyncService`, the daily task, Sync now, the month-end confirm and the admin tab are unchanged and now cover Curlec.
- `payouts()` reads `/v1/settlements?from=` and treats `processed` as paid.
- `charges()` reads the settlement's own day from `/v1/settlements/{id}`, not the book date (a confirmed bank date may differ). It then reads `recon/combined` for that day and keeps only the rows with that `settlement_id`.
- A row must be a `payment` in MYR with `credit = amount − fee`. Anything else makes the payout unrecordable and alerted: a refund, adjustment or transfer, or a mismatched credit.
- A row with no `order_id` matches by `order_receipt`, our reference.
- `payoutMinimumSen()` is 0, and `balanceSen()` reads `/v1/balance`.
- Paging steps by the rows each page actually held until an empty page. A server cap below `count` then costs one request, never a row (the test fakes a cap of 50).

**Gotcha fixed:**
- `phpunit.xml` and `phpunit.concurrency.xml` blanked HitPay's keys but not Curlec's. A local run therefore saw the real `CURLEC_KEY_*` from `backend/.env` and tried to reach Curlec; `preventStrayRequests` stopped it.
- Both files now force `CURLEC_KEY_ID`, `CURLEC_KEY_SECRET` and `CURLEC_WEBHOOK_SECRET` blank. CI was unaffected, since it has no keys.

Tests: `CurlecPayoutSyncTest` has 7 tests, using production's shapes:
- the payout is recorded on its Malaysia date and matched
- the close guard lifts, and a second run records nothing
- only its own rows are read across capped pages
- a `created` settlement waits
- a refund line is unrecordable and alerted
- a bad credit is never guessed
- a missing `order_id` is matched by receipt
- a settlement on 30 Dec waits for the bank date

The accounting suite (186 tests) and the month-close, late-settlement and financial-scenario tests pass.

**After release:**
- Read `charges('setl_UCCR31gLryv0aB')` on the box read-only first.
- The founder then presses Sync now on Curlec's tab, which writes the books. December's settlements so far should be recorded and matched, and the "Curlec settlements cannot be read yet" line should leave the daily email.

## 2026-12-17 — Release #1105: Reverb CSP, last `*_sen` keys, Curlec settlement sync

The founder asked for it. PR #1105 (`staging`→`main`) was merged at 04:45 UTC, merge commit `4e85b668`, with no migration. It carries #1101 (docs for #1100), #1102 (Reverb CSP), #1103 (last `*_sen` keys) and #1104 (Curlec PR B). Every CI check on the PR passed. On `main`, the deploy job succeeded at 05:00 UTC; `docs-check` failed only on §14's release line, which this entry's PR fixes.

Prod checks:
- **Box:** at `4e85b66`, and Horizon is running.
- **Reverb.** Headless Chromium on `pekangame.com/order/status/PG-ICMCMYWME6QW` opened `wss://api.pekangame.space/app/…` and received `pusher:connection_established`, then `subscription_succeeded` on `order.PG-ICMCMYWME6QW`, with no CSP error. The admin's live CSP now lists `wss://api.pekangame.space` too, so its Vercel build has the `NEXT_PUBLIC_REVERB_*` vars.
- **Curlec, read-only.** `app('payout-source.curlec')` was run without recording anything:
  - `payouts()` lists three settlements: 15 Dec RM1,242.89 `processed`, 16 Dec RM461.22 `processed`, and 17 Dec RM288.42 `created`. Today's is not processed yet; the sync records it once it is.
  - `charges()` for the two processed settlements returns 23 and 12 rows. Gross, fee and net equal Curlec's credit, and every row matches an order whose `final_amount` and `gateway_fee_sen` sums are equal to the sen.
  - `balanceSen()` = RM1,735.61.
- **Not run by me:** Sync now on Admin → Accounting → Settlements → Curlec, which writes the books. It is the founder's to press.
## 2026-12-17 — Curlec's first Sync now, and the "paid" status fixed per gateway

**Sync now (founder, 05:13 UTC):**
- Three Curlec settlements were recorded, all `matched` with adjustment 0:
  - 15 Dec, RM1,242.89, 23 rows
  - 16 Dec, RM461.22, 12 rows
  - 17 Dec, RM288.42, 10 rows (`processed` by the time of the click)
- `unreadableBefore()` is now empty, so the close guard no longer blocks a month with Curlec payments.
- Of 72 paid Curlec orders, 45 are settled. The rest were paid after Tuesday's cutoff.

**Bug found in the same check.** `attentionLines()` read a stored payout as paid only when its status was the literal `'paid'`, which is HitPay's word. Curlec's word is `processed`. Every recorded Curlec settlement therefore produced "recorded but its status is now 'processed': check whether the bank returned it", and a `created` one would never have been flagged late. The admin payouts tab also showed `processed` as a grey tag instead of Paid.

**Fix:**
- `PayoutSource::isPaidStatus()` is added to the seam: HitPay `paid`, Curlec `processed`.
- `GatewayPayoutSyncService::isPaid()` is the one reader. Both attention checks, the admin list's new `is_paid`, and each source's own `ReportedPayout::isPaid` go through it.
- The panel reads `is_paid`. No payout-status literal is left outside the two sources.

Tests:
- `CurlecPayoutSyncTest` asserts no attention line for a recorded Curlec settlement, `is_paid` true on the admin list, and a `created` settlement flagged two working days after its date.
- The accounting suite passes 186 tests, and `GatewayPayoutControllerTest` passes.
- Admin tsc and eslint are clean.

Until this is released, the daily email carries three false "bank returned it" lines for Curlec. Nothing in the books is wrong.

## 2026-12-17 — Multi-region pre-launch hardening (ADR-154 2026-12-17 addendum)

**Why.** The founder asked whether the multi-region work is maintainable, reliable and free of patches stacked on patches. Three read-only forks audited `staging` (`fbb2063f`), one per layer: pricing and checkout; books, settlement and vouchers; readers and hygiene. No money was booked wrong, and nothing was reachable, since no brand sells abroad. The main session verified every finding in the code before fixing it.

**What changed.**

Fixes:
- Switching a region's source off now closes it at once. `FxQuote::current()` reads no quote while the source is off. Before this, the quote stayed sellable until about 06:15 the next day.
- The publisher compares against only a quote from the last 48 hours. A region left off for weeks could otherwise never reopen after a move of more than 3%.
- The probe runs at 06:05 and 14:00 instead of every 15 minutes from 06:00 to 08:00, which cuts HitPay's unpaid probe charges from 18 to 4 a day. This follows HitPay's answer: the rate is fixed at 06:00 SGT, and once a day is enough. `fx-quote-publish` moved to `5-59/15`, and the handover is now 30 minutes.
- One rule, `isCoveredByVoucher()`, reads the charge in its own currency. It is used by checkout, `requestPayment()`, `fundingSource()` and the receipt. A few centavos left to pay used to book as MYR 0 and would have hung at Pending.
- A foreign member's renewal links in WhatsApp and email now include `/sg` or `/ph`.
- The 15-minute pending-attempt reuse now matches on region too, so an RM link is never handed to a subscribe from `/sg`.
- The register's order row shows a foreign order's charge (currency and `amount_foreign`) beside its MYR book.

Hygiene:
- One `Order::memberQuotaDebitMinor()`.
- One `RegionPrice::renameToMoney()`.
- The storefront's six copies of the money schema are now one `MoneyWireSchema`, and its enums come from `CURRENCIES` and `REGION_CODES`.
- `StorefrontRegion` is injected rather than resolved inline.

Tests added:
- A book-balance property test runs across the Standard, Member and Affiliate bases.
- A quote published between the preview and payment sets the price.
- Off closes at once.
- An old quote does not block publishing.
- The probe windows.
- Renewal links abroad.
- The cross-region attempt is refused.
- Centavos left to pay are not covered by voucher.
- The register's foreign columns.

**Founder decisions recorded in the addendum.**
- Singapore plan prices are 1:1 with Malaysia's figures: S$6.90 / S$335 and S$19.90 / S$605.
- Philippine plan prices are ₱119 / ₱5,500 and ₱349 / ₱10,000.
- The founder approves the legal text in place of a lawyer. The clauses were benchmarked against SEAGM and Joytify, since Codashop blocks automated reads.
- Refunds abroad are a voucher by default, with a bank transfer in certain verified cases. The code still refuses a foreign cash refund until a real case needs one.
- The accountant confirmed the IFRIC 22 treatment.
- QR Ph refunds are closed.

**Kept on purpose, with reasons in the addendum.**
- The `MYR` defaults on `VoucherService` stay, because they fail closed.
- The `SendMembershipReceiptJob` default stays, because jobs already in the queue rely on it.
- `orders.fx_quote_id` gets no foreign key, because of sqlite view gotcha 10, and no quote is ever deleted.
- The files already over 500 lines are not split.

**Gotcha.** A foreign quote in a test now needs its region's source switched on (`ForeignCheckout::quote()` does this), because `current()` reads none while off.

## 2026-12-17 — Launch gates, and two read-only SEO/GEO audits

**Launch gates moved today.**
- **Plan prices abroad:** the founder entered all four in Admin → Membership → Prices abroad. Checked on prod: Pass Santai S$6.90 / S$335 and ₱119 / ₱5,500; Pass Sultan S$19.90 / S$605 and ₱349 / ₱10,000.
- **Legal clauses:** the region clauses are approved by the founder and kept in a file the founder holds, outside the repo. They are not pasted into the admin legal pages yet. Claude in Chrome was not connected in this session, so the paste waits for the founder or the next session.
- **#1107 and #1108:** merged to `staging`. CI was green on both, and the full backend suite passed locally (5,063 tests).

**Two audits ran on `staging` `174aac34`, read-only, with live GET checks.**

*GEO audit (LLM search).*

Solid:
- Every AI crawler tested gets HTTP 200 and the full server-rendered page: GPTBot, OAI-SearchBot, ChatGPT-User, PerplexityBot, ClaudeBot, Google-Extended and Bingbot.
- Prices, delivery and payment methods are in the server HTML.
- The Product, AggregateOffer, AggregateRating, FAQPage and Breadcrumb JSON-LD are all present.

The finding that matters before a region opens: a game's published content is gated by brand only, not by region. `/sg` and `/ph` would show the Malay About and FAQ, including FAQ JSON-LD that names DuitNow, FPX and Touch 'n Go.

*Technical SEO audit.*

Solid:
- Canonicals, redirects (www, http, trailing slash, `/my`), robots.txt, LCP image priority and local fonts.

Verified live:
- A missing game page answers 200 with `noindex`: a soft 404, because `notFound()` runs after `loading.tsx` streams.
- The home title repeats the brand.
- Malaysia's hreflang is `en-MY` on Malay pages.

**Where the findings went.** Both audits are split into the next session's two PRs and the founder's admin edits, all listed in PRD §16 item 117. PR A is the English game content, with its scope still awaiting the founder. PR B is the SEO/GEO fixes.

## 2026-12-17 — Admin edits on prod: SEO text, delivery time, region legal clauses

Done in the admin through the founder's Chrome, with the founder's go-ahead for each item. Before and after values were checked on `pekangame.com` and the public API.

- **Home title** (SEO → Global Settings): `{store_name} - Top Up Game Murah di Malaysia | {store_name}` became `Top Up Game Murah di Malaysia | {store_name}`. Live: `Top Up Game Murah di Malaysia | PekanGame`.
- **Game meta description template** (SEO → Meta Templates): no longer names FPX or a delivery time (ADR-140). It now reads `Top up {game_name} di {store_name}. Masukkan ID, pilih pakej dan bayar terus tanpa daftar akaun.` It applies only to a game without its own description.
- **Delivery time:** the founder chose 1–10 minutes, the figure in the FAQ of 17 games. So the per-game FAQs stay as they are, and the two lines that said 1–5 changed:
  - the storefront fact line (Settings → Customers & orders): `Average delivery: 1–10 minutes`;
  - the shared FAQ's first answer (SEO → FAQ): "within 1–10 minutes".
- **Region legal clauses** (Settings → Legal pages): pasted the founder-approved blocks T1–T7 into Terms, R1–R2 into the Refund Policy and P1–P2 into the Privacy Policy (ADR-154 decision 29 as revised 2026-12-17). They were inserted through the Tiptap editor at the anchors the clauses file names. Two wording changes, because every brand renders the primary's legal text:
  - "PekanGame" is `{store_name}`;
  - "pekangame.com/sg and pekangame.com/ph" is "the /sg and /ph pages of this store".

  The Privacy Policy's new section is unnumbered. Live on `/terms`, `/privacy` and `/refund-policy`.

## 2026-12-17 — PR A: game content per locale (ADR-140 and ADR-154 2026-12-17 addenda)

**Why.** Before Singapore or the Philippines opens, a game page there must not show Malaysia's Malay About and FAQ. Their FAQPage JSON-LD also names DuitNow, FPX and Touch 'n Go (the 2026-12-17 GEO audit).

**Design checks before the build.** Three read-only forks stress-tested the plan against the backend, the storefront and the admin. Their corrections are in the ADR-140 addendum:
- one query for every game's content, not one per game;
- the migration copies the raw FAQ JSON and keeps `published_at`;
- the payload names its locale, because `GameAbout` was hardcoded to Malay;
- copy now, drop the old columns later, because the old code still reads them during a deploy.

**What shipped.**
- **Backend.**
  - `game_contents` holds one row per game and locale. The migration copies `games.content_*` as `ms` with `INSERT … SELECT`. On prod it will copy 36 games, 18 published and 18 drafts, checked with a read-only SELECT.
  - `Region::locale()` maps MY to `ms` and SG/PH to `en`, beside `locales()` and `forLocale()`.
  - `Game::publishedContentFor($brand, $region)` stays the one seam, now with `locale` in its payload.
  - The catalog eager-loads `contents`.
  - The admin writes through `PUT /api/seo/games/{game}/content/{locale}`. The route takes only `Region::locales()` values.
  - The admin list carries a status per locale and filters with `{locale}:{status}`. The overview counts per locale.
  - `Game` no longer lists the old columns as fillable or casts them; the columns stay until the contract step.
- **Storefront.**
  - `GameAbout` takes its `lang` and headings from `content.locale` ("Tentang / Soalan Lazim" or "About / FAQ").
  - The wire schema defaults a missing locale to `ms`. The storefront deploys before the backend, which only ever sent Malay.
- **Admin.**
  - Admin → SEO → Games → [game] has one tab per locale, labelled from the backend's regions. The new `GameContentEditor` has its own Publish and Save. The English tab carries the note: no payment method, no delivery time.
  - The list has one status column per locale, and the overview one card per locale.

**Verified.**
- Backend suite: 5,071 tests green, plus new tests in `Adr140GameContentLocaleTest`:
  - each region reads its locale;
  - a blank or draft English set gives nothing abroad;
  - one locale's save keeps the other's date;
  - an unknown locale is a 404;
  - an English save purges the SG index;
  - one content query for the index;
  - the list filter;
  - the migration copies exactly.
- Storefront and admin: `tsc` and lint clean.
- Local browser check on the dev DB:
  - `/order/pubg-mobile` shows Malay (`lang="ms"`, "Tentang", "Soalan Lazim", Malay FAQ JSON-LD).
  - `/sg/…` and `/ph/…` show English (`lang="en"`, "About", "FAQ", English FAQ JSON-LD, English meta description).
  - With the English set a draft, `/sg` has no section and no Malay text, and its description falls to the region's English template.
  - The admin tabs, Publish and Save, the list's per-locale columns and filter, and the overview cards all worked against the local backend.
- Gotchas hit locally:
  - Herd answered 502, so the storefront was run against `localhost:8000`.
  - A save raised "This cache store does not support tagging" until `serve` ran with `CACHE_STORE=redis` (backend/AGENTS.md gotcha 5). The row had already saved, because the purge runs after `save()`.

**Next.** Claude drafts the English text for the 18 published games from the Malay. The founder reviews it, and after release it is entered through the admin. The contract step drops `games.content_*` once this is on `main`.

## 2026-12-17 — Release #1112: game content per locale (PR A), multi-region hardening, payout paid status

The founder asked for it. PR #1112 (`staging`→`main`) was merged at 10:14 UTC, merge commit `5c5022c8`. It carries #1106 and #1109 (docs), #1107 (payout paid status per gateway), #1108 (multi-region hardening), #1110 (docs for the admin edits) and #1111 (PR A). Every CI check on the PR passed. On `main`, the deploy job succeeded; `docs-check` failed only on §14's release line, which this entry's PR fixes.

It has one migration, `create_game_contents_table`.

Prod checks:
- The box is at `5c5022c`, and `/api/health` answers 200.
- `game_contents` holds 36 rows, all `ms`: 18 published, 18 drafts. That is the count the read-only check gave before the release.
- The public API for `mobile-legends-malaysia` returns `content.locale = "ms"` with the same Malay summary as before.

## 2026-12-17 — English game content entered on prod, and two admin fixes

The founder approved the English drafts and asked for them to be entered after release #1112. The work was done in the founder's Chrome on the prod admin.

**English content.**
- **What was drafted.** Claude drafted English for the 18 games with published Malay content, from the Malay text.
  - It names no payment method and no delivery time. The FAQ says the payment methods for the buyer's country are shown at payment, and that delivery is automatic. PUBG's FAQ says its top-ups are manual and points to the time shown on the page.
  - It keeps the Membership lines. Plans are priced in SGD and PHP, so Membership shows in a region once a brand sells there.
- **How it was entered.** Each game went through `PUT /api/seo/games/{id}/content/en` with `published: true`, the same call the tab's Save makes, sent from the logged-in admin page. All 18 calls returned 200 with the English set published.
- **Checks.**
  - The admin API's stored summary, About and FAQ equal the approved file for all 18. The file's SHA-256 matched the text that was sent.
  - Prod now has 18 published `ms` sets and 18 published `en` sets.
  - Malaysia still serves the Malay content.
  - SG answers "This store does not sell in that region", because no brand has SG/PH ticked. The English shows once one does.
- **Where the approved text lives.** Outside the repo, at `~/Desktop/KEROX/Project/pekangame-en-game-content-approved-2026-12-17.json`.

**Admin fixes** (agreed in the PR A grill):
- **Shared FAQ 4**, "Is my payment secure?". "licensed FPX and e-wallet networks" became "licensed payment networks". Prod still has 5 FAQ rows, and the home page shows the new text.
  - The Edit dialog's Save left a stray "Add Question" overlay again, a known cosmetic glitch. No row was added.
- **Mobile Legends Malaysia (game 1).** The Delivery Subtext override "Average Delivery : 1-5 Minutes" was cleared, so `delivery_subtext` is now null. The API and `/order/mobile-legends-malaysia` now show the platform default "Average delivery: 1–10 minutes".
  - The Edit Game dialog's help text still says a blank field means "1–3 minutes". That text is stale; the real fallback is Settings → Typical delivery time.
- **PUBG "5-30 Minutes"** stays. The founder confirmed PUBG takes 5–30 minutes.

## 2026-12-17 — Contract step: `games.content_*` dropped (ADR-140 2026-12-17 addendum, decision 1)

Release #1112 copied the four content columns into `game_contents` as the `ms` set. Nothing has read or written them since. Migration `2026_12_23_100000_drop_content_columns_from_games_table` now drops them; its `down()` restores the shape only.

Prod checks before the drop, read-only:
- All 36 games with old-column content have an identical `ms` row: summary, About, FAQ (decoded) and `published_at`.
- No `llm_report_*` view reads the columns. The local sqlite dev DB migrated cleanly with its views in place.

Code changes:
- `GameSeoController` no longer strips the columns from the detail payload.
- `Adr140DropDeadSeoColumnsTest` asserts the columns are gone.
- The copy migration's test was removed. It needs the old columns, the copy has run on prod, and its result was checked above.

The catalog index keeps its `content_summary` / `content_published_at` wire keys. They are built from `game_contents`, not from these columns.

## 2026-12-17 — PR B: SEO/GEO for the primary brand across regions (ADR-140 2026-12-17 addendum (2), PRD §16 item 117)

**Why.** Search Console (read 2026-12-17): 16 pages indexed, 33 "Discovered – currently not indexed".
- Googlebot fetched about 2 HTML pages a day, 37% of them the home page.
- Almost every game page it did fetch was indexed.
- There are 5 external links, 3 of them from our own brands.
- Game pages linked only 4 other games.

So the block is crawl demand, not page quality. The founder rejected `noindex` for the thin variants and asked for the cause to be fixed instead.

**What shipped.**

Backend:
- The branding payload carries `company` on the primary brand (from `sellerBlock()`). It is null on other brands and when no legal name is set. A change to any company field purges the storefront.
- `storefront-status` lists what the brand serves in the region: game slugs, Game ID Checker families and capabilities. These come from the same rules the pages read.
- IndexNow is added:
  - `IndexNow::submit()` and `SubmitIndexNowJob`, on the `revalidation` queue.
  - It runs on a content publish or unpublish, on a game's `is_active` or slug change, and when the primary's regions change.
  - Key endpoint: `/api/catalog/seo/indexnow-key`. It answers on the primary only, and only with `INDEXNOW_KEY` set.
- `Region::foreign()` is derived from `cases()`, and `locale()` is now an explicit `match`.

Storefront:
- `proxy.ts` answers a real 404 for a game, family or feature page the brand doesn't serve. The check runs after SEO redirects. When the API fails, the page is served.
- Organization and WebSite graph. The primary's Organization adds `legalName`, the SSM number, address, `areaServed` and a contact point.
- `llms.txt` has one section per region. Company facts and legal pages appear on the primary only.
- Sitemap: `/membership` is listed and every page carries its hreflang alternates.
- Game page:
  - "other regions" and "more games" links after the FAQ;
  - breadcrumb is Home (the region's root) → game;
  - offer `eligibleRegion` and `seller`.
- Home page: a visible `<h1>`, and the blurb from the region's SEO title and description. The hard-coded "fastest" is gone.
- `og:locale`, `og:site_name` and `og:type`.
- GA4 events carry a `region` parameter.
- `/indexnow-key.txt` route.
- The region-prefix pattern is built from `REGIONS`.

**Verified.**
- Backend tests: `Adr140SeoGeoPrimaryTest` plus the related route, CORS and branding tests.
- Storefront: 158 unit tests, `tsc`, lint and build.
- Local build against a local backend:
  - `/order/no-such-game`, `/check-id/no-such-xyz` and `/night-market` (off locally) answer 404.
  - Served pages and `/order/status/X` answer 200.
  - The home page has one `<h1>`.
  - JSON-LD, sitemap and `llms.txt` render as designed.
  - Screenshot of the related links checked.

**Gotchas.**
- A page's `notFound()` cannot send a 404 in Next 16 once the root `loading.tsx` streams, hence the proxy.
- The primary's Malaysian pages used to skip the status call. They now share one stale-while-revalidate entry per region, so a visitor waits only on an empty cache.
- Validator families don't cover every game: Valorant has none. So "other regions" groups by slug stem, e.g. `valorant-malaysia` ↔ `valorant-singapore`.
- CI's Playwright caught a real bug. A game switched on in the admin answered 404 for up to the cache window, because the proxy's cached list predated it (`admin-login-topup` creates a game and opens it at once). A 404 is now decided only on a list no older than 2 s: `StaleCache.current()` reloads it if needed. That also caps junk-path load at one status call per host and region per 2 s. Reproduced locally: the full e2e suite fails without the fix and passes 16/16 with it.

**Founder, after release.** These are listed in item 117:
- set `INDEXNOW_KEY`;
- register the GA4 `region` dimension;
- set up Bing Webmaster Tools;
- write SG/PH home SEO text before opening.

## 2026-12-17 — Release #1116: drop `games.content_*`, SEO/GEO for the primary brand

The founder asked for it. PR #1116 (`staging`→`main`) was merged at 14:13 UTC, merge commit `19423c71`. It carries #1113 (docs), #1114 (ADR-140 contract step) and #1115 (PR B, SEO/GEO). Every CI check on the PR passed. On `main`, the deploy job succeeded; `docs-check` failed only on §14's release line, which this entry's PR fixes.

Before merging, `origin/main`'s code was checked for reads of the dropped columns: the only hits were `GameSeoController`'s strip list and the catalog's wire keys built from `game_contents`, so the deploy window was safe.

Prod checks:
- The box is at `19423c7`; `/api/health` answers 200. Forge switched `current` a few minutes after the deploy job reported success.
- Migration `2026_12_23_100000_drop_content_columns_from_games_table` ran (batch 111); `games` has no `content_*` column left. `game_contents` still holds 36 `ms` (18 published) and 18 `en` (18 published).
- `pekangame.com`: home 200 with one `<h1>` ("Top Up Game Murah di Malaysia"), `/order/mobile-legends-malaysia` 200 with Product, BreadcrumbList, FAQPage, Organization and WebSite JSON-LD, `/order/no-such-game-xyz` 404, `/llms.txt` and `/sitemap.xml` 200.
- `/indexnow-key.txt` and `/sg` answer 404, as expected: `INDEXNOW_KEY` is not set and no region is open.

**`INDEXNOW_KEY` set on prod** (the founder's go-ahead, after release). Claude ran over SSH:
- appended `INDEXNOW_KEY=<32 hex>` to `/home/forge/api.pekangame.space/.env`, after a copy to `.env.bak-20261217-indexnow`; the line was absent before;
- `php artisan config:cache` and `php artisan horizon:terminate`.

After: `config('services.indexnow.key')` returns the key, `pekangame.com/indexnow-key.txt` answers 200 with it (404 before), and Horizon is running. The key is public by design. Submissions start with the next content publish, game slug change or region change.

**The rest of the post-release tasks**, done in the founder's Chrome with the founder's go-ahead:
- **GA4.** Custom dimension `Region` (scope Event, parameter `region`) on the PekanGame property, whose web stream is `https://pekangame.com`.
- **Bing Webmaster Tools.** `https://pekangame.com/` imported from Search Console (the founder approved Bing's view-only GSC access). The URL-prefix property it came from has no sitemap, so `https://pekangame.com/sitemap.xml` was submitted in Bing directly ("Processing"). Google already has it on the domain property `sc-domain:pekangame.com` (submitted 7 Oct, read 17 Dec, Success, 45 pages).
- **SG/PH home SEO text.** Admin → SEO → Region SEO Text, home title and description only; the game templates stay blank (English default). Prod `seo_region_texts` now holds:
  - SG: "Game Top Up Singapore: MLBB, Valorant & More | {store_name}" / "Top up Mobile Legends diamonds, Valorant Points, Free Fire and PUBG UC in Singapore at {store_name}. Enter your ID, pay in SGD. No account needed."
  - PH: the same with "Philippines" / "in the Philippines" and "PHP".
  - The games named all have an SG/PH or global server listing. No payment method or delivery time is named.

## 2026-12-17 — Step 3 of opening SG/PH, and a plan shown only where it can be paid

**Step 3 (prod, Middleware → Regions, founder's go-ahead).** SG and PH moved from `off` to `hitpay_probe` at 14:50 UTC (buffer 50 bps). The 15:05 UTC run (23:05 MYT) published the first quotes: SGD 0.3117509812 per RM1 (open.er-api 0.311758, gap ≈ 0.00%) and PHP 15.3507079407 (open.er-api 15.314844, +0.23%), both valid until 06:30 MYT. No brand sells abroad yet. The Regions page still says "Keep the HitPay probe off until HitPay confirms it"; HitPay has confirmed (ADR-154 pre-launch addendum).

**Before step 4, read-only checks on prod.** The four plan prices abroad are entered and match the founder's decisions. The region legal clauses are live on `/terms`, `/refund-policy` and `/privacy`. PayNow, QR Ph and GCash exist and are off, each offered on the storefront only.

**Finding.** The founder chose to open Membership abroad too. PayNow and QR Ph are QR methods, which ADR-022 decision 9 keeps on the storefront, so Singapore had no method that could pay a Pass. Membership showed wherever a plan was priced, so opening Singapore would have shown the member badge and the Pass with no way to pay.

**Fix (ADR-154 2026-12-17 sold-in addendum).** `SellableMembershipPlans::in()` returns the plans priced in a currency that a method offered on Membership can pay. The brand's capabilities, the catalog's anchor plan, the three membership endpoints and the buyer promo read it; `lowestChargeMinor()` reads the same channels. Every payment-method change in Middleware now also flushes the membership lists and member prices. `SellableMembershipPlansTest` covers no method, a QR-only currency, GCash, a minimum above the fee, the lowest charge, and a Middleware switch opening a region at once (it fails without the cache flush). Tests that expect Membership now add a method through `OffersMembershipPayment`, since the test DB seeds none. Full backend suite: 5,084 passed locally, run without `GalleryImageControllerTest`'s dimension-limit test, which exhausts the local 512 MB limit (CI runs it).

Singapore opens without Membership until §16 item 228 (a QR on the Membership page); the Philippines sells it through GCash.

## 2026-12-17 — Release #1119: a membership plan sold only where it can be paid

The founder asked for it. PR #1119 (`staging`→`main`) was merged at 16:41 UTC, merge commit `bfbf73c1`, carrying #1117 (docs) and #1118 (the sold-in fix). Every CI check on the PR passed; on `main` the deploy job succeeded and `docs-check` failed only on §14's release line, which this entry's PR fixes. No migration.

Prod checks: the box is at `bfbf73c`. Malaysia is unchanged: the branding capabilities say `membership: true`, `/api/membership/plans` lists Pass Santai and Pass Sultan, and the first Mobile Legends package still carries a member price (RM0.97). `joki: false` is the platform's own Joki switch (`joki_settings.is_enabled = 0`), not this release.

## 2026-12-17 — Step 4: Singapore and the Philippines open on PekanGame

The founder asked for it, after release #1119. Done in the admin panel on prod, around 17:20 UTC:
- Middleware → Payment Methods: PayNow (`paynow_a`, SGD), QR Ph (`qrph_a`, PHP) and GCash (`gcash_a`, PHP) switched on; GCash also offered on Membership. PayNow and QR Ph stay storefront only (QR).
- Admin → Affiliates → PekanGame: Singapore and the Philippines ticked. `affiliates.regions` is now `["SG", "PH"]`.

Checked on prod right after:
- `/sg`, `/ph` and both Mobile Legends order pages return 200; the home h1 is each region's SEO text.
- SG: capabilities `membership: false`; payment methods PayNow only; `/api/membership/plans` empty; `/sg/membership` is 404; 14 Diamonds at S$0.34 with no member price.
- PH: capabilities `membership: true`; payment methods QR Ph and GCash; Pass Santai ₱119 and Pass Sultan ₱349; `/ph/membership` 200; 5 Diamonds at ₱7.00, member price ₱6.00.

The region is not counted as open until step 5: a first real payment in each country, then the order, webhook, MYR fee and later settlement checked in the database.
## 2026-12-18 — The home `<h1>` is visually hidden

The founder found the home `<h1>` from release #1116 ("Top Up Game Murah di Malaysia" above the hero banner) out of place in the home design. It stays in the page with the same text and is now `sr-only`, so search engines and screen readers still read it (ADR-140 2026-12-18 addendum). No other change.

## 2026-12-18 — PayNow, QR Ph and GCash get their own marks

The three methods opened for Singapore and the Philippines showed the neutral glyph, since the storefront had no mark for them. None of the three owners publishes a logo kit: ABS's PayNow page has only banners and linkage lockups, the BSP QR Ph page is gone, and GCash has no press kit. GCash's mark is the one in gcash.com's own header. PayNow's wordmark (PNG) and QR Ph's logo (SVG) were supplied by the founder. All three are matched by `method_key` in `PaymentIcons.tsx`, the one component every picker, the homepage and the footer use.
## 2026-12-18 — Session close: SG payment verified, docs brought up to the launch

**Step 5, Singapore.** The founder's trusted payer paid PG-1YEJHHVPARIU with PayNow at 17:13:57 UTC on 2026-12-17: 42 Diamonds on Mobile Legends Malaysia (the buyer's MLBB account is Malaysian, which is why an SG visitor buys the Malaysian game). HitPay's paid webhook arrived a second later (`payment_gateways.last_paid_webhook_at` 17:13:58), and the order was delivered at 17:14:21. The order charged S$1.02 + fee S$0.20 = S$1.22 at quote 2 (0.3117509812, HitPay probe) and booked RM3.27 + RM0.64 = RM3.91. HitPay's charge page shows `exchange_rate` 3.172131 (0.12% off the quote ÷ 1.01, inside the buffer), RM3.87 converted, fee RM0.64 and net RM3.23. The 4 sen between RM3.91 and RM3.87 is HitPay's 1% conversion, the FX line ADR-154 decision 15 expects; net RM3.23 is still above the package's MYR price of RM3.20. The settlement row and the FX line come with the first HitPay payout (§16 item 117).

**Docs.** PRD §14, §15 and item 117 rewritten for the launch: SG and PH open on PekanGame, the three HitPay methods on, delivery 1–10 minutes, what is left (first PHP payment, first payout check). Middleware → Regions no longer says to keep the probe off until HitPay confirms it; HitPay confirmed on 2026-12-17.

## 2026-12-18 — Release #1124: home h1 hidden, SG/PH payment marks

The founder asked for it. PR #1124 (`staging`→`main`) was merged at 04:43 UTC, merge commit `f497ad17`, carrying #1120–#1123. Every CI check on the PR passed; on `main` the deploy job succeeded and `docs-check` failed only on §14's release line, which this entry's PR fixes. No migration.

Prod checks: the box is at `f497ad1`, `/api/health` 200. On `pekangame.com`, `/sg` and `/ph` the home `<h1>` is `sr-only` with each region's text; the payment section shows DuitNow QR, GrabPay and Touch 'n Go in Malaysia, PayNow in Singapore, QR Ph and GCash in the Philippines; `paynow.png`, `qrph.svg` and `gcash.svg` return 200.

## 2026-12-18 — Item 229: multi-region checked outside checkout, fixed at shared seams

The founder asked whether every feature outside checkout works for a SG or PH customer. A read-only audit (one fork per area, PRD §16 item 229) found no wrong money: every staff and accounting reader takes the MYR book, as ADR-154 intends. It found links and screens that assumed Malaysia. The founder asked for a stress test of the fix plan before code ("maintainable, reliable, no tampal-menampal"), which turned four planned one-line patches into shared seams:

- **Regional links.** Five places built a `/membership` link by hand, and one, the membership receipt's "Manage membership", had lost the region, sending SG/PH members to Malaysia's plans. Voucher WhatsApp messages named only the host, where a foreign voucher is refused. Every link to a regional page now goes through `BrandIdentity::pageUrlAt()` (the page paths are its constants), and a voucher names its region's store (`storeAddress()`, from `Voucher::regionEnum()`, the region selling in its currency). `RegionalStoreLinksTest` fails on any hand-built regional path in `app/` or the views.
- **Foreign money on staff and partner screens.** Admin Orders built its foreign-charge payload inline; it is now `Order::chargeDisplay()`, read by Admin Orders, Customer Analytics' order history and the partner portal. A voucher has `charge` (its own units, formatted) and `can_cash_refund` (from `Voucher::cashRefundRefusal()`, which `VoucherService::refundInCash()` now asks first), so the admin's Refund button follows the rule the refund obeys. The screens render both through one kit component, `ChargeNote`, synced to the portal; nothing on the frontend formats a foreign currency.
- **Customer Analytics** takes a `region` filter, the same condition Reports' `ReportScope` applies, with the region list Reports uses.
- **Report Assistant:** `llm_report_membership_fees` has `region` (`memberships.region`, as `ReportService::membershipBreakdown()` reads it); `ReportRegionFilterTest` holds the view equal to Reports per region.
- **Tests that were missing:** a KOL code on a SGD order (the discount in SGD, the redemption and budget in MYR, the book balanced), the admin voucher fields, Customer Analytics' filter and charge, the portal's charge.

Why the portal matters now: on prod, only PekanGame sells abroad and it has no portal login, but OhahaStore and SabiqMarket are owned brands with one, so an admin switching a region on for them would have shown a foreign order's RM book as "Customer paid".

The founder's decisions the same day: admin-created vouchers stay MYR only (ADR-154 PR 5 addendum point 5 unchanged), and no game is hidden per region. The audit report had said an owned portal brand hides games in Malaysia only; that was wrong. `AffiliateGame::hiddenGameIdsFor()` applies the brand's own hidden list in every region and adds only joki and login games abroad, so the portal's `Region::MY` only picks which list it shows. No change. The CS assistant's region (its lookup answers for Malaysia) became a condition before item 158's Live. Item 229 closed.

Gotchas: the local full suite ran out of PHP's 512 MB on `GalleryImageControllerTest` (image fixtures), not a code issue; `php -d memory_limit=2G artisan test`. Running `scripts/sync-shared-files.mjs` also brought `admin/src/lib/phone.ts` up to its storefront source, a comment-only drift already on `staging`.
## 2026-12-18 — `cn()` keeps the design's font sizes

Found while building item 229's `ChargeNote`: the kit's `cn()` (tailwind-merge) knew only Tailwind's own font sizes, so it read `text-theme-sm` as a colour and dropped it whenever a `text-ink…` followed. Every Select trigger and Tabs tab in the admin and the partner portal rendered at 16px instead of the 14px they ask for. `cn()` now extends tailwind-merge with the `--text-*` tokens of `tokens.css` (`FONT_SIZE_TOKENS`), and `utils.test.ts` holds that list equal to the tokens, so a new size token cannot be dropped silently. A scan of every `cn()` call in both apps found nothing else losing a size. Measured on the local admin: Select and Tabs went from 16px/24px to 14px/20px, the same as the inputs beside them. The founder approved the visible change.

## 2026-12-18 — Release #1129: item 229 fixes, `cn()` font sizes

The founder asked for it. PR #1129 (`staging`→`main`) was merged at 10:22 UTC, merge commit `3056d60f`, carrying #1125–#1128. Every CI check on the PR passed; on `main` the deploy job succeeded and `docs-check` failed only on §14's release line, which this entry's PR fixes. One migration: `2026_12_24_100000_add_region_to_llm_report_membership_fees_view` (batch 112).

Prod checks: the box is at `3056d60`, `/api/health` 200, `llm_report_membership_fees` has `region`. Vercel deployed all four frontends.

Same day, Curlec's customer receipts: the founder asked to switch them off, since Resend sends our own. The Curlec dashboard has no such switch (Notification settings are the merchant's; Branding sets the name), and Curlec's FAQ says customer receipts are required by its partner banks and cannot be disabled. The S2S create call has no `notify` field (Razorpay's `notify.email` is documented for Payment Links only), and it refuses a payment without an email (`CurlecGateway`). So Curlec's receipt stays; only its Brand Name ("LWF GROUP SDN BHD") could be changed.

**Docs audit, same day (founder asked; read-only on prod and in the Digiflazz and Grab pages).** `origin/main` = `origin/staging` at #1129; nothing unreleased. Corrected: PRD §14 and §15 said the Membership WhatsApp reminder was off, but `membership_whatsapp_reminders_enabled` is 1 on prod; §14's payment counts (Curlec since 2026-12-11: 100 paid Touch 'n Go, 1 paid GrabPay on 2026-12-17, so the "no GrabPay payment yet" line was stale); item 220 still called #1107 "on staging" and the Curlec receipt question open; §15's Game ID Checker pointed to item 108 as open (closed 2026-12-08). Found: Grab's page for a Curlec GrabPay payment offers "Pay in instalments" ("Pay next month" shows as unavailable at our store), so Grab PayLater instalments can reach us through Curlec while our own PayLater row (HitPay) is off; ADR-022's PayLater addendum assumed it existed only on HitPay. The founder sent Curlec the question (fee, default, disputes, the webhook, switching it off) on 2026-12-18. Still open and unchanged: the box waits for a reboot (kernel 6.8.0-151, `reboot-required` present), and `PLUNK_*` (3 lines) is still in the prod `.env` (item 223).

## 2026-12-18 — Seller optimizer: a SKU whose seller is gone; "Off at supplier" split from our own panel switch

**Why.** Runs #103–#105 stopped within a minute at the product list ("a row without id, code, product_id, seller, price or status"); the last complete run was #101 (2026-12-17 15:00 UTC). Read in the founder's Chrome (GET only): four Free Fire Indonesia codes (`FF_ID_3640_PG2`, `FF_ID_4000_PG1`, `FF_ID_7290_PG2`, `FF_ID_9800_PG2`) had seller `-` and price `null`; three had been moved to Tujudua Official by run #97, which then withdrew those seller SKUs. By the evening the panel showed sellers on all four again. The same day the founder asked why "Off at supplier" keeps growing. On prod: 138 rows, 137 Digiflazz (`supplier_sync`) and 1 Gamevion. Against the panel: 110 are switched off by us in the Digiflazz buyer panel (`status` false; 87 Mobile Legends Indonesia, mostly 2026-11-20 to 24), 27 have their seller off (run #101 found no available seller for 17 of them).

**Built (ADR-146 and ADR-147 2026-12-18 addenda).**
- `PanelClient` reads the no-seller shape (seller `-`, price `null`, every other field present) as a SKU with no current seller; any other incomplete row still stops the run.
- `SellerOptimizer` gives that SKU the last price sync's price (`raw_price`) as its current price and skips the panel price check; `SellerChoice` skips a SKU with no reference price as `no_reference_price`. The stress test found that a missing price read as 0 would have refused every replacement through the rise cap.
- `DigiflazzAdapter` writes `status_raw = off_in_panel` when `buyer_product_status` is false. Every `status_raw` reader asks only for `active`, so none changed. The package keeps `supplier_sync` and resells at the next sync once switched on in the panel.
- `OffAtSupplierController` returns `off_in_panel` and the label "Switched off in your supplier panel"; the stat card counts only the supplier's. The admin lists those rows in a folded section.
- Not built, by the founder's decision: a minimum saving before a switch.

**Checks.** New tests: the no-seller SKU switches as `current_unavailable` from `-` at its synced price, the no-reference skip, an incomplete row still stops, the adapter's `off_in_panel`, the controller's flag, label and count. Targeted suites 187 passed; admin `tsc`, lint, 34 unit tests and build pass.

**Note.** Run #99's estimate of RM823.73 a month is real: PUBG codes with high volume (`PUBGG_1800_PG1`, 165 units in 30 days, IDR 12,278 cheaper).

## 2026-12-18 — Release #1132: the seller optimizer's no-seller SKU, "Off at supplier" split

The founder agreed (release before the MCP work). PR #1132 (`staging`→`main`) merged at 12:54 UTC, merge commit `20d495a8`, carrying #1130 and #1131. Every CI check on the PR passed; on `main` the deploy job succeeded and `docs-check` failed only on §14's latest release, which this entry's PR fixes.

Prod checks (read-only): the box is at `20d495a`, `/api/health` 200. Run #106 (11:12 UTC, started by the founder before the release, old code) read 1,260 SKUs and made 478 switches: the Free Fire sellers were back. The 13:00 UTC price sync ran on the old code, so no `off_in_panel` row exists yet; `supplier_products` holds 2,697 active and 136 inactive, and the Off at supplier count reads 116. The first run and sync on the new code are still to be seen (item 219 counts its week from this release).

## 2026-12-18 — Admin MCP server (ADR-155, item 230)

**Why.** The founder wants their AI agents (mainly the Claude app's custom connector) to read what the admin panel knows, read-only, signed in through the admin panel, super admin only. Grilled Q1–Q18, then stress-tested against the code before building (the founder asked): S1–S14 changed six decisions and added three (Q19–Q21).

**Built (one branch, one PR).**
- `laravel/mcp` 1.4 with Passport 13 for OAuth 2.1. Passport's own routes are off; `routes/ai.php` registers the metadata, open client registration, token, and authorize/approve/deny behind `EnsureMcpAuthorizer`: MCP switched on, an active super_admin with MFA, the 7-day admin login limit as a redirect to the admin login, and a fresh TOTP or recovery code on approve. `McpAuthorizationController` turns off Passport's skip for a client allowed before, so Allow always asks. A separate `McpAdmin` model on `admin_users` holds Passport's trait (Sanctum's on `AdminUser` clashes). Redirect URIs: Claude's own and localhost only, each domain ending in `/` because the package matches by prefix (`claude.ai.evil…` passed otherwise).
- `/mcp` (`auth:mcp`, `EnsureMcpCaller` re-checks the admin and the switch on every call). Tools: `sales-report` (18 `ReportService` sections), `get-order`, `orders-needing-attention`, `operations-status`, `accounting-month`, `system-health` (health checks moved to `HealthChecks`, shared with `/api/health`), `query-reports` (one SELECT through `SqlGuard` and `report_assistant`, 500 rows, 10 s on MySQL, shared with the Report Assistant through `runQuery()`). Every answer passes `McpRedactor`; every call goes to `mcp_calls`.
- The Report Assistant views: `llm_report_orders` and `llm_report_membership_fees` carry masked contact plus `customer_key`, never raw (so Gemini no longer sees full emails either); seven new views (supplier products, price changes, seller decisions, vouchers without codes, memberships, campaigns, partner balances).
- Admin → Settings → AI agents: the switch (step-up), the server address, connected agents with Revoke. The admin login follows `?next=` only to the API's `/oauth/authorize`. A daily task deletes never-allowed clients, dead tokens and calls past 90 days.

**Found on the way, fixed here.** `SettledTransaction::FX_DIFFERENCE_SQL` and the orders view subtracted two `BIGINT UNSIGNED` columns; MySQL refuses the negative result of an FX loss (found running the view tests on MySQL). Prod has no foreign settlement yet (checked read-only: no non-MYR row in `chip_settled_transactions`), so nothing broke. Both cast to signed first.

**Checks.** The OAuth flow end to end (register, signed-out redirect, wrong code refused, Allow, token, tools, the role change and the switch ending access, revoke, pruning); every tool answering with no raw email, name or phone; every allowed view free of secret and raw-contact columns; the SQL tool refusing writes and raw tables. The MCP and view tests also pass on MySQL. Admin: tsc, eslint, node tests.

**Gotcha.** The `mcp` guard caches the resolved admin within one test; real calls resolve afresh, so the test forgets guards before each call.

## 2026-12-18 — Release #1135: the admin MCP server (off), the FX difference on MySQL

The founder asked. PR #1135 (`staging`→`main`) merged at 15:10 UTC, merge commit `39ab22a7`, carrying #1133 and #1134. Every required check passed; the "Dependency audit" workflow failed on advisories already in the lockfiles (composer: Symfony, Guzzle, Livewire, Pulse; npm: `semver` in three apps, `astro`, `css-what` and `vite` in docs-site), not a required check; the founder wants their own PR next session. On `main`, `deploy` passed; `docs-check` failed on §14 until this record.

Prod checks (read-only): the box is at `39ab22a`, `/api/health` 200, the seven `2026_12_25_*` migrations ran (batch 113). `mcp_enabled` is false. `llm_report_orders` carries `customer_email_masked`, `customer_phone_masked`, `customer_key` and no raw contact; 10 report views. `/.well-known/oauth-protected-resource/mcp` 200; `/oauth/authorize` 403 (switch off); `app:prune-mcp-oauth` scheduled daily.

**Until the Passport keys are in the `.env`,** every `/mcp` request answers 500 ("Invalid key supplied", `CryptKey`): the `mcp` guard builds its resource server before it looks at the token. No data leaves; it becomes 401 once the keys are set (item 230's checklist).

## 2026-12-18 — MCP `query-reports`: the missing settlement index, MySQL dialect, the database's own error

The founder connected the Claude app (it works) and their agent reported two failures at about 23:50 MYT: `SELECT COUNT(*) FROM llm_report_orders` failed while the same query with `WHERE paid_at_kl >= …` passed, and `ILIKE` failed. Both answered only "The tool failed".

- **The count was a timeout, not the LIMIT** (`mcp_calls` and the log: MySQL 3024, 10 s exceeded). `chip_settled_transactions` had no index on `(matched_type, matched_id)`, so the view's `settled_sen` and `fx_difference_sen` scanned all 1,925 rows for each of 2,821 orders: 4.9 s for one of the two, about 4.6 s even for December alone. The columns came with item 229; the Report Assistant (Gemini) paid the same cost. Fixed with the index (migration `2026_12_25_100008`).
- **`ILIKE`** is PostgreSQL; the tool's description now says MySQL 8 (LIKE is case-insensitive, `DATE_FORMAT`, no `::`).
- **A refused query now returns the driver's own message** (syntax, unknown column, timeout) as a tool error, so the agent can correct itself. Never Laravel's message, which names the host, port and user. Values in a driver message come only from views the agent may already read.

Checks: the MCP tool and view parity tests on sqlite and MySQL (18 pass), a new test that a failing query names the column and not the connection.

## 2026-12-19 — Dependency audit: composer and npm advisories

The founder asked (the "Dependency audit" workflow failed on #1135). One PR, lockfiles only, plus one `composer.json` line.

- **Composer: 35 advisories in 10 packages → 0.** Symfony 8.2.1 → 8.2.2 (http-foundation, http-kernel, mime, mailer, routing, error-handler), Laravel 13.48, Reverb 1.15 (new since 2026-12-18, a high), Pulse 1.12, Livewire 4.4.13, Guzzle 7.19.1. A plain `composer update` took Guzzle to **8** (psr7 3, promises 3): every supplier, gateway and LLM call rides it, and 7.19.1 carries the same fix. App code already imports `GuzzleHttp\*` (ClaudeChatModel, RedxGameValidator, SupplierRequestLogger, PanelRelay) without declaring it, so `composer.json` now requires `guzzlehttp/guzzle: ^7.19.1`. Guzzle 8 is its own PR when wanted. Reverb's config is not published and Pulse's matches 1.12's keys; neither brings a migration.
- **npm, no `--force`:** admin, storefront, reseller (`cross-spawn` critical, `typescript-eslint`, `minimatch`, `semver`, dev-only) and `backend/` (`vite`, `shell-quote` critical, `nanoid`, `source-map-js`; missed in the 2026-12-18 plan) → 0. docs-site: `astro` 7.3.2 → 7.5.2 (exact pin, Starlight 0.42 takes `^7.2.10`) and `vite`.
- **Left open, on purpose:** docs-site `css-what` ≤ 8.0.0 (moderate) under `svgo@4.1.0`, the latest svgo, which still takes `css-select@6` → `css-what@7`. npm's only offer is `--force` down to Astro 5; an `overrides` would force a major onto a package that never asked for it. It parses only our own SVGs at build time of a static site. Revisit when svgo moves to `css-select@7`.

Checks: `composer audit` clean, `npm audit` clean in five lockfiles (docs-site: the one above), the backend suite, tsc and eslint in the three Next apps (one storefront `exhaustive-deps` warning, there before), docs-site build.

## 2026-12-19 — Plunk primary again, Resend as the fallback (ADR-027 2026-12-19 addendum)

The founder asked: removing Plunk on 2026-12-12 (`a559bf0b`) was an oversight; Plunk re-enabled the project, and its pay-as-you-go plan (€0.001 an email, no daily cap) suits better than Resend's Free 100 a day. Grilled the same day (four questions, every recommended option taken).

- `TransactionalMailer` keeps every method; callers are unchanged. Behind it, `MailProvider` with `PlunkProvider` (`/v1/send`, `from {name, email}`, `body`, the shape removed on 2026-12-12, checked against Plunk's docs today) and `ResendProvider` (`/emails`). The fallback rule lives once, in `send()`: any Plunk failure sends through Resend; a 409 to a keyed request is still "already accepted"; only both failing throws `MailSendException`.
- A connection error, 401, 403, 429 or 5xx from Plunk opens a 10-minute skip window (`Cache::add`, so once per window) and queues `AlertEmailFallbackJob`, which alerts every admin through `BackupFailureAlerter` (area `Email`). Queued, because the alerter sends through the mailer.
- Settings → Platform, "Send email through Plunk first" (`platform_settings.email_plunk_enabled`, default on; migration `2026_12_25_100009`).
- One sender for both: `services.mail_sender` (`MAIL_SENDER_EMAIL` / `MAIL_SENDER_NAME`), because the ADR-116 link rule reads the sending domain. Defaults equal prod's values (prod has `PLUNK_FROM_EMAIL` on `pekangame.com` and no `RESEND_FROM_EMAIL`), so prod needs no `.env` change; `PLUNK_FROM_*` is no longer read. Prod's `PLUNK_API_KEY` is still set (key names checked read-only), so Plunk is primary as soon as this deploys.
- A provider with no key is skipped; `phpunit.xml`, `phpunit.concurrency.xml` and the e2e boot script blank `PLUNK_API_KEY`, so every existing Resend fake still holds.

Checks: 14 mailer tests (Plunk shape, 422 falls back without skipping, 403 skips for the window and alerts once then Plunk again, timeout, keyed 409, both failing, switch off, container wiring); removing the skip check or the fallback fails them. Full backend suite, admin tsc and eslint.

**Before release (founder):** confirm `pekangame.com` is still verified in Plunk and the key works, and set a monthly spend cap in Plunk.

## 2026-12-19 — Release #1140: Plunk primary with Resend fallback, dependency audit, MCP query-reports fix

The founder asked. PR #1140 (`staging`→`main`) merged at 17:46 UTC (2026-12-18), merge commit `cefa462f`, carrying #1136–#1139. Every check passed, the six "Dependency audit" jobs included; on `main`, `deploy` passed and `docs-check` failed on §14 until this record.

Prod checks (read-only): the box is at `cefa462`, `/api/health` 200, migrations `2026_12_25_100008` and `100009` ran (batch 114). The index `chip_settled_transactions_matched_type_matched_id_index` exists; `SELECT COUNT(*) …, SUM(settled_sen IS NOT NULL) FROM llm_report_orders` on the `report_assistant` connection took 0.25 s (over 10 s before), and the same MCP call logged 255 ms, no error (`mcp_calls` #19; the reply did not reach this Claude Code session through the claude.ai connector, a client-side hang, not the server). Mail: `email_plunk_enabled` true, Plunk and Resend keys set, sender `noreply@pekangame.com`, no skip window open, no `mail.fallback` in the log yet. `mcp_enabled` is true (the PRD still said off; corrected here).

Open for the founder (item 231): confirm `pekangame.com` is verified in Plunk and set a monthly spend cap. Until then a Plunk refusal still reaches the customer through Resend.

## 2026-12-19 — Fiuu Seamless designed: Touch 'n Go and GrabPay through our own hand-off script (PRD §16 items 232, 233; ADR-022 2026-12-19 addendum)

**Why.** The founder wants Fiuu's 6-month transaction history to start, because Fiuu only reviews Indonesia and the Philippines after it (Fiuu ticket 3172602, 2026-12-17 and 18). Fiuu's hosted page shows its own Pay page, and its Direct Server API needs a PCI DSS AoC, so only Seamless remained.

**Probes on the live `pekangame` account, nothing paid.** A Playwright Chromium served a local page as `https://pekangame.com/…` through `context.route()` (that domain is allowed in Fiuu's Registered Domain), then called Fiuu.
- The plugin's click is one `POST` to `www.onlinepayment.com.my/MOLPay/API/seamless/index.php`. The answer is JSON `{status, gateURL, redirect}`, and the plugin only navigates to `gateURL`.
- Our own `fetch` with the same fields, with no plugin, jQuery or `MPFP2` fingerprint, got the same answer. So did a page served as `api.pekangame.space` with `referrerPolicy: no-referrer`, while that Website entry was still Pending.
- Error codes:
  - The basic vcode answers P03. The Extended VCode (with currency) is required.
  - A changed amount (RM0.10 against a vcode for RM1.10) answers P03.
  - An unregistered origin (`127.0.0.1.nip.io`, Pending) answered P07 on 2026-12-18.
- Results per wallet:
  - Touch 'n Go: TNG's cashier at `m.tngdigital.com.my`, with the QR made out to "LWF GROUP SDN. BHD.".
  - GrabPay: `partner-api.grab.com`, Grab's login.
  - ShopeePay: Fiuu's own QR page, on desktop and on the founder's iPhone (`app_url: null`).
  - Boost: no `gateURL`; the plugin does nothing.
- Reposting the same `orderid` before payment made a second Fiuu transaction.

**Unpaid probe transactions** left to expire on the account: `PGT1797659471TNG`, `PGT1797659927TNG`, `PGT1797660295OWN`, the `PGT17976626…` batch and `PGT1797663840SHPM` (RM1.10 each, none paid).

**Stress test.** Three read-only reviewers, one per layer, checked the design against `staging`. Their top findings were re-checked in code. They became decisions 5, 9, 10, 13, 14, 16 and 19 of the addendum:
- `PaymentWebhookController.php:44` reads only JSON, so Fiuu's form-encoded notification would arrive as `[]` and be dropped.
- `handle()` always returns JSON, but Fiuu's callback needs the plain text `CBTOKEN:MPSTATOK`.
- `PaymentHandoffController.php:50` has a single script hash and no `connect-src`.
- `getPayment()` is called before Fiuu knows the payment exists.
- A second Paid on an already-Paid order raises no alert today.
- If Fiuu is live in December, the close guard blocks the December close until PR B is built.
- Fiuu's fee rounding is unknown, the same gap Curlec had in #1056.

**Founder actions 2026-12-19.**
- Registered `api.pekangame.space` in Fiuu as Website (Pending) and as Return, Notify, Callback and Cancel URL (all allowed).
- Emailed Fiuu (ticket 3172602) asking for the Website approval and about ShopeePay Jump App, Boost on Seamless, the FX markup, whether the 6 months count from any channel, fee rounding and notification retries.

## 2026-12-19 — Fiuu Seamless PR A built: adapter, `seamless` hand-off, form webhook, second-Paid alert (PRD §16 item 232; ADR-022 2026-12-19 addendum)

**What shipped (rows off).**
- `FiuuGateway` and `FiuuCredentials`: create makes no Fiuu call; it signs the Extended VCode and stores a `seamless` hand-off. Status reads `q_oid_batch` (24 hours), then `q_by_oid` (7 days); no Fiuu transaction is Pending. The webhook is form-encoded, checked by `skey` over the strings as posted. The callback is answered `CBTOKEN:MPSTATOK` through a new `acknowledge()` on every gateway declaration (passthrough for CHIP, HitPay and Curlec).
- `PaymentHandoffController`: a `seamless` branch (JSON data block, one hashed script, `connect-src` of Fiuu's Seamless host, `form-action` of the allowed wallet hosts). Any hand-off now refuses after its payment window (`payment_handoffs.expires_at`).
- `PaymentWebhookController` reads a form body when the request is not JSON.
- Decision 10: `payment_transaction_id` on `orders` and `membership_checkout_attempts`. The router claims it with one conditional update and alerts "Paid twice" when a second transaction arrives. Fiuu and Curlec send the id.
- `Money::minor()` replaces `HitPayGateway::sen()`'s body.
- Migration `2026_12_26_100000_add_fiuu_seamless`: the two columns, `expires_at`, and the `tng_f` (1.5%) and `grab_f` (1.4%) rows, off, RM2,000 limit, on production only.
- Middleware: "Open payment page" (`POST /api/middleware/payment-methods/{id}/preview`) opens a real RM1 hand-off for any row; Test checks Fiuu's keys by a status query.

**Real-browser check, nothing paid.** Our rendered hand-off page was served as `https://api.pekangame.space/…` in Playwright Chromium with its real CSP. Each run made one more unpaid probe transaction (`PGT…T` / `PGT…G`, RM1.10).
- Computer, Touch 'n Go: straight to `m.tngdigital.com.my` (TNG's cashier).
- Phone, GrabPay: `partner-api.grab.com` → Grab's login.
- Phone, Touch 'n Go: Fiuu answered differently from the computer: `gateURL` on `pay.fiuu.com/RMS/tng/intermediate_eTNG-EWALLET.php` plus a `redirect` object. The first script refused it (host not allowed) and showed the fallback. Fiuu's own plugin, read from its unpacked source without running it, `POST`s that object as a form (GET only for a list that includes GrabPay). The script now does the same, under an allow-list of host and path. The phone then lands on Fiuu's page ("Do not close or refresh", a 10-minute countdown, "Open Touch 'N Go App", "Powered by Fiuu"), which opens TNG's own "Open TNG eWallet app" page in a new tab. No CSP violation in any run. WebKit is not installed locally, so Safari is unchecked: the go-live payment is to be made on an iPhone.

**Gotchas.**
- The full suite exhausts phpunit's 512M `memory_limit` near `GalleryImageControllerTest` when run in one local process; that test passes alone. Run locally with a temporary config at 3G.
- zsh does not word-split an unquoted `$var`; a loop over "a b c" strings needs `${=var}`.

## 2026-12-19 — Release #1144: Fiuu Seamless PR A (rows off)

`staging`→`main` on the founder's word, merge `378cb477`: #1143 (Fiuu PR A), #1142 (ADR-022 Fiuu addendum), #1141 (docs). CI green; the deploy job ran. Read-only check on prod: release `378cb47` live, migration `2026_12_26_100000_add_fiuu_seamless` ran (batch 115), `tng_f` and `grab_f` off with a RM2,000 limit, Curlec's `tng_b` and `grab_b` still on, the three new columns present, `/api/health` 200. The founder decided go-live does not wait for Fiuu's Website approval (ADR addendum build notes). Next: Fiuu keys in Middleware, then one real Touch 'n Go order on an iPhone before switching.
## 2026-12-19 — Fix: Fiuu's real notification says `RM`, not `MYR`

**What happened.** The founder made the first two real Touch 'n Go payments on Fiuu (`tng_f` on), one from a computer and one from a phone; the phone went straight into the TNG app. Both orders (PG-6KZFMPPUXSIP, PG-FXTSOHYMNLJU, RM1.09) ended Paid and Delivered, but each notification raised "Payment webhook not applied (amount mismatch)". The log showed `expected MYR 109, received RM 109`: Fiuu's notification posts `currency=RM`, while its spec and status API say `MYR`. The status poll (which reads `MYR`) paid both orders, so nothing was lost or delivered twice. Found in the same check: `paid_at` came from the status answer's `BillingDate`, which is when the transaction was made (1 second after the order), not when it was paid.

**Fix.** `FiuuGateway` reads `RM` as `MYR` (the `skey` is still checked over the posted `RM`), and the status answer no longer gives a paid time, so `paid_at` is when we learn of the payment; the notification's `paydate` is still used. Tests: a signed notification in `RM` pays its order with no alert.

## 2026-12-19 — Fix: a passing Digiflazz panel 500 no longer stops a seller optimizer run (ADR-146 2026-12-19 addendum)

Run #109 stopped 450 SKUs in on one HTTP 500 for `pVmM1X`'s seller list. Checked through the founder's Chrome (read-only GET, the optimizer's own call): the same read answered 200 three times. `PanelClient::send()` now backs a read's 5xx off like a 429 (5, 15, 45 s) before stopping; a save is never repeated on a 5xx. Tests: two 500s then 200 completes the run; a lasting 500 still stops it with `HTTP 500`. Earlier stops that week were different causes (Chrome not answering, #108 and #102; a product-list row shape, #103–#105, with #106 and #107 completing after).

## 2026-12-19 — Release #1147: Fiuu `RM` currency fix, seller optimizer 5xx retry

`staging`→`main` at the founder's ask; merge `02d0e759`, no migration. Ships #1146 (Fiuu notification `currency=RM` read as MYR; seller optimizer retries a read's 5xx) and #1145 (docs). Before it, every Fiuu payment was paid by the status poll while its notification was refused as an amount mismatch: by 20:30 MYT five Fiuu orders (two founder tests, three customers on affiliates 5 and 6, RM0.48 to RM43.80) were all paid and delivered with `payment_transaction_id` null, and the log held 10 mismatch lines. Fiuu approved `api.pekangame.space` as Website at 14:14 (the portal lists it five times; asked Fiuu to tidy it and to switch off its buyer receipt and merchant "Payment Success" emails, which the portal has no setting for).

## 2026-12-20 — Low-balance alert per clock hour, one email per shortage; "Alert emails" for every ops alert (ADR-115 and ADR-039 2026-12-20 addenda)

**Why.** The founder: the Digiflazz "balance is too low" email kept coming while the balance was enough. Production (read-only): almost one email a day from 6 to 16 Dec, most at 00:00–00:25 MYT, each to all three admins. Two causes in the design: the claim reset at every Malaysia midnight, and the Thursday jump to a five-day window, built on a two-day top-up lead time. Wise top-ups actually land the same day, weekends too. A replay of 10 Nov – 19 Dec through the old rule gave 23 emails.

**What changed.**
- `SupplierBufferService`: drawdowns per clock hour for 60 days, refunded ones left out (a refund gives back every drawdown under its reference). Forecast = the busiest `topup_cover_hours` (default 24); urgent = the busiest `urgent_cover_hours` (default 6). `topup_lead_days` and the weekend rule are gone. Past hours are cached until the hour turns.
- `SupplierBufferAlert`: one email per shortage; it ends only 10% above the required figure. One urgent email per shortage (`low_balance_urgent_alerted_at`).
- `BackupFailureAlerter::recipients()`: Settings → Store "Alert emails" (`platform_settings.ops_alert_emails`), or every active admin while empty. `PUT /api/settings/alert-emails`, behind MFA step-up.
- `/admin/balance`: "Needed for 24 hours", an Urgent state, the urgent level. Middleware → Suppliers: "Buffer Cover (hours)" and "Urgent Level (hours)" replace "Top-up Lead Time (days)".
- Migration `2026_12_27_100000_add_buffer_urgent_alert_and_ops_alert_emails`.

**Verified.**
- The production ledger of 10 Nov – 19 Dec replayed every 15 minutes through `SupplierBufferAlert` on a throwaway local database: 4 emails (3 warnings, 1 urgent), against 23.
- Backend suite green; admin `tsc`, lint and tests green.
- Browser, local: `/admin/balance` in its short and urgent states; Settings → "Alert emails" sent the two typed lines as `["Founder@PekanGame.com","ops@example.com"]` and was refused 403 `mfa_not_enabled` for an admin without MFA (lowercasing is the server's, covered by `SettingsControllerTest`).

**Gotchas.**
- The ledger index this read needs, `sle_supplier_type_created_idx`, already existed (migration of 2026-11-07); the stress test first missed it by reading only the table's create migration.
- Netting a refund in its own hour was wrong: a 24-hour window could hold the drawdown and not the refund. Leaving refunded drawdowns out is exact.
- Laravel's `ConvertEmptyStringsToNull` turns a blank line into `null` before `prepareForValidation()`, so the request filters both.
- `30M × 1.1` in floating point is just above 33M; the 10% band is compared as `balance × 100 ≥ required × 110`.

**After release (founder).** Settings → Store → "Alert emails": `business@pekangame.com`, then save (MFA code).

## 2026-12-21 — Docs audit after #1150: Fiuu live for Touch 'n Go, Settings tab names, §16 closed items archived

**Why.** The founder asked for a check that the docs carry no outdated or contradictory facts. `check-docs.mjs` passed; the findings below are meaning, which it cannot check.

**Checked read-only on prod (2026-12-21).** `tng_f` on since 2026-12-19 10:20 UTC (Middleware Test passed at the same time) and Curlec's `tng_b` off since 10:20 UTC the same day; `grab_b` on, `grab_f` off. Fiuu orders: 21 paid, 8 failed (first paid 2026-12-19 10:22 UTC, latest 2026-12-21). Paid orders in PHP: 0; in SGD: 2. Seller optimizer runs #113–#120: #115, #118 and #120 complete, the rest stopped on "Chrome stopped answering for 120 seconds" (the Mac asleep, item 219).

**Fixed.**
- Fiuu's Touch 'n Go go-live was recorded only in PRD §10's Fiuu row. §5, §14 (opening and payment methods), §10's Curlec row and §16 items 220 and 232 still said Touch 'n Go ran on Curlec and Fiuu was off; rewritten to the prod state.
- The Settings tabs were renamed on 2026-12-07 (Store, Customers & orders, Resellers, Pricing, AI agents; no "Platform" tab). Texts written after that still said "Settings → Platform": "Alert emails" (PRD §9, ADR-039 2026-12-20 addendum and its banner, this log's 2026-12-20 entry) is on **Store**; "Send email through Plunk first" (PRD §10, §16 item 231, ADR-027 2026-12-19 addendum) and the order payment receipt switch (PRD §7.1, §15) are on **Customers & orders**. Older ADRs and log entries keep the name they had when written.
- §14 "On `staging`, not released" said nothing while #1148 and #1149 were there.
- §16 "Recently closed": the 23 items closed from 2026-11-06 to 2026-11-20 moved verbatim to `build-log-archive.md` ("PRD §16 closed items moved 2026-12-21"); both headers updated.

**Not done.** §16's "Last full re-check" stays 2026-12-12: this audit re-checked the items above, not every open item.

## 2026-12-21 — ADR-004 addendum: the Refund Policy offers a refund to the original payment method (CHIP's condition), no system change (PRD §16 item 235)

**Why.** CHIP's reply on our application for more payment methods asks for every storefront brand on its merchant portal (only PekanGame is declared) and a Refund Policy saying a card payment is refunded only to the original card and an FPX or DuitNow QR customer may choose a refund to the original payment method, a voucher being optional. The live policy (checked on all four brands, 2026-12-21) said "We do not refund payments to the original payment method".

**Decision (founder).** Publish CHIP's wording for good, with no system change: the voucher is issued as today; a customer who asks for the refund is paid by hand (gateway dashboard or bank transfer) and the voucher is closed through `refundInCash()`. Build a refund-to-method flow only when manual refunds become frequent. ADR-004 2026-12-21 addendum.

**Checked read-only on prod.** 50 order vouchers all time (36 since 2026-11-12), 1 cash refund (2026-11-20). The policy is one template on the primary brand (`refund_policy_content`, `{store_name}` substituted per brand), so one edit covers every brand. Its Singapore and Philippines section promised a bank-transfer payout of a foreign voucher, which `refundInCash()` refuses (ADR-154 2026-12-15 PR 5 addendum); the new text drops it.

**Docs.** `backend/AGENTS.md` (the ADR-004 line, and the gateway line still had Touch 'n Go on Curlec and Fiuu off), ADR-004 banner and index row, PRD §14 and §16 item 235.

**Done the same day (founder's go-ahead, through the founder's Chrome).**
- Settings → Store: the Refund Policy published (refund to the original payment method or a voucher; card only to the original card; refund of the voucher's unused balance within 7 working days; SG/PH voucher-only). Terms' refund summary, its SG/PH line and its "cannot be exchanged for cash" line, and About Us's store-credit line aligned with it. Checked live on all four brands through `/api/catalog/legal/*` and each storefront; no "bank transfer" promise is left. Privacy needed no change.
- CHIP portal → Settings → Brands: OhahaStore, SabiqMarket and PajoStore added (Games, own website, `/refund-policy`, `/privacy`, the shared support number and email, each brand's own logo); all three Pending Approval. PekanGame's brand had its Refund Policy link on `/terms`; now `/refund-policy`.
- Gotcha: typing "/" in a CHIP portal field moves focus to the brand search box, cutting a typed URL; fill the fields programmatically.

**Open.** The founder answers CHIP's email; CHIP approves the brands and decides on the methods.

## 2026-12-21 — Security check of production; request context on log lines, 90-day log, dependency advisories (ADR-156)

**Why.** The founder asked for a read-only check: has anyone tried to get in or bypass the system, and how exposed are we. Findings (read-only, nothing changed on prod):

- 32,271 scanner requests from 4,942 IPs straight to the box IP (2026-10-30 to 12-21), all answered 444 or 400 by the catch-all. `.env` / `.git` probes through Cloudflare to `api.` were refused by the nginx dot-file rule. A direct-to-origin call to `api.` fails Cloudflare's mTLS (400). Ports 2785, 8080, 6379, 3306 are closed from the internet. SSH is key-only; the only logins were the founder's IP and DigitalOcean's console.
- One admin login try as `test@example.com` (the seeder account, not on prod) from a QY Japan hosting IP, 2026-12-08, refused. Seven CHIP webhooks with a bad signature on 2026-12-20 11:06–11:08 UTC, refused; the two CHIP orders created around them are Failed with no `paid_at`. Their sender could not be told: the line had no IP.
- Open, outside this PR: `bot.pekangame.space` answers on the box IP without passing Cloudflare Access (OpenWA's API still needs its key); super_admin #3 has no MFA and none required; the box has needed a reboot for a kernel and libc update since 2026-12-09; Plunk answers `PROJECT_DISABLED` (72 errors in the log).
- Not a finding: the `/api/reports/trend?from=0002-…` memory errors were all on 2026-11-09, fixed that day (`e5f62618`, `ReportService::klDay()`).

**What (one PR).**
- `composer.lock`: phpseclib 4.0.4 → 4.0.5, jmespath 2.9.2 → 2.9.4 (held with `--with`; a plain update takes 2.11), for the six advisories of the 2026-12-21 weekly audit.
- `AddRequestLogContext` on `RouteMatched` puts `ip`, `method` and the route pattern into `Context`; `dontReport(ResellerApiException)`; the `daily` channel moves to `storage/logs/daily/` with 90 days by default. ADR-156.

**Gotchas.** Logging `path()` would have written the hand-off token, the supplier login link token and order numbers into the log; the pattern is logged instead. A global middleware runs before routing, so it can't see the pattern: hence `RouteMatched`. `Context::hydrate()` flushes on every job, checked in `vendor/`, so no IP carries from one job to the next. The handoff route only matches a 43-character token; a test with a short token never matched a route.

**Checks.** `RequestLogContextTest` (a real log line carries ip/method/route; no token in Context) and `RejectionLogTest::test_a_rejection_is_never_reported_as_an_exception` were red before the change, green after; full backend suite; `composer audit` clean.

**After release (founder, a production write):** add `LOG_STACK=daily` to `/home/forge/api.pekangame.space/.env`, then `php artisan config:cache` in `current/backend`.

## 2026-12-21 — Release #1154: low-balance alert per hour and "Alert emails", security logging (ADR-156), dependency advisories

`staging`→`main` at the founder's ask; merge `08698654`. Ships #1149 and #1153, docs #1148, #1150, #1151, #1152. Every check on the release PR passed; on `main` every deploy-gating job passed and `docs-check` failed only on §14 naming #1147, which this record fixes.

Prod checks (read-only): the box serves release `86383672` at `0869865`; migration `2026_12_27_100000_add_buffer_urgent_alert_and_ops_alert_emails` ran (batch 116); `AddRequestLogContext` is registered; phpseclib 4.0.5; `/api/health` ok on database, queue, Horizon, scheduler and the PHP code cache.

**After release.**
- Founder: Settings → Store → "Alert emails" = `business@pekangame.com` (MFA). Checked: `ops_alert_emails` = `["business@pekangame.com"]`, `BackupFailureAlerter::recipients()` returns only it.
- Founder: `LOG_STACK=single` → `daily` in the site-root `.env` (backup taken first), then `config:cache`. Checked: `logging.channels.stack.channels` = `["daily"]`, 90 days; `releases/*/backend/storage` resolves to the shared `~/api.pekangame.space/storage`. One unsigned POST to `/api/webhooks/chip` from the founder's IP answered 401 and wrote, in `storage/logs/daily/laravel-2026-12-21.log`: `Rejected payment webhook: invalid signature {"gateway":"chip"} {"ip":"161.142.139.162","method":"POST","route":"api/webhooks/{gateway}"}`: the real client IP behind Cloudflare.
- With the founder's go-ahead: deleted two `.env` copies at the site root, `.env.bak-20261221` (from the step above) and `.env.bak-20261217-indexnow`; `.env` left (115 lines).
- `bot.` origin closed to everything but Cloudflare (finding of the security check above). Authenticated Origin Pulls **Global** is on for the zone (Cloudflare dashboard, read-only check), so Cloudflare already presented its client certificate to `bot.`. With the founder's go-ahead, the AOP CA (`origin-pull.cloudflare.net`, to 2029) was copied to `/home/forge/bot.pekangame.space/cloudflare-aop-ca.pem` (its own copy, so `bot.` never depends on the `api.` site folder); the founder added `ssl_client_certificate` + `ssl_verify_client on` to the `bot.` site through Forge (⋯ → Edit Nginx configuration). Checked: a direct call to the box IP for `bot.` answers 400 on `/`, `/api/health` and `/api/sessions` (was 200, 200, 401); through Cloudflare it still redirects to Cloudflare Access; OpenWA `127.0.0.1:2785/api/health` ok and both sessions `ready` (the backend reaches OpenWA on loopback, untouched). Note: Global AOP is Cloudflare's shared certificate, the same for `api.`; a zone-level certificate of our own would close that, a separate change.
- super_admin #3: the founder set `mfa_required` (checked: 1); MFA setup is forced at the next login.
- PHP 8.4.28 → 8.4.29 (the 2026-12-17 security release, flagged by Forge), by the founder in the DigitalOcean console: `apt-get install --only-upgrade 'php8.4-*'`, keeping the local `php.ini` and php-fpm logrotate files at each prompt. Checked: CLI and php-fpm on 8.4.29 (fpm restarted 15:29 UTC), `memory_limit` 512M and upload 12M unchanged, `/api/health` ok, catalog 200. needrestart also restarted the supervisor daemons: Horizon at 15:29:53, and OpenWA, whose two sessions were back `ready` by 15:30:38 UTC. Kernel 6.8.0-155 waits for the reboot.
- Open: the box reboot pending since 2026-12-09 (kernel 6.8.0-155, libc6), planned for 05:00 MYT (the quietest hour: 10 paid orders in 30 days).

## 2026-12-22 — Box reboot for kernel 6.8.0-155: after-reboot checks

The reboot scheduled on 2026-12-21 (`shutdown -r` at 21:00 UTC, 05:00 MYT) ran. Checked read-only on the box and on prod at about 15:56 UTC:

- **Kernel and boot:** `uname -r` = `6.8.0-155-generic`; boot at 2026-12-21 21:00:34 UTC (`last -x reboot`: the previous boot was 6.8.0-151 on 2026-11-20); `/var/run/reboot-required` is gone.
- **Services:** nginx, php8.4-fpm, redis-server and supervisor active; `horizon:status` running; Horizon, Reverb, Pulse and OpenWA (`node dist/main`) under supervisor. Memory 1.4 GB available of 3.9 GB, disk 18%.
- **Health:** `/api/health` 200; `/api/health/whatsapp` ok, `reseller-bot` and `customer-support` both `ready`.
- **Log:** the only errors around the reboot are 329 `Connection refused [tcp://127.0.0.1:6379]` from 21:00:04 to 21:00:28 UTC, while the box shut down (Redis stopped before PHP). None after boot. The scheduler logged at 01:00, 02:00 and 03:00 UTC (accounting, reseller inactivity). `failed_jobs` since boot: 0.
- **Orders:** no order was paid from 20:50 UTC until 01:20 UTC, so the reboot met no payment. The 15 paid from 01:20 to 07:00 UTC were all delivered, most within a few minutes.

**Not the reboot, noted so the process times are not misread:**
- php-fpm and supervisord (so every daemon) show a start time of 2026-12-22 06:28 UTC, not boot. Unattended upgrades installed the krb5 libraries at 06:28:11, and needrestart restarted the services that use them. The scheduler and the queue ran before that.
- Order 3020 (paid 01:34 UTC, combo) waited 2.6 hours for its second leg (delivered 04:12 UTC): a supplier pending, hours after the boot.
- Order 3065 (paid 12:36 UTC, MLBB Indonesia Weekly Diamond Pass, Digiflazz) was still `delivery_status = pending` at 15:56 UTC: the first seller refused it (rc 55, failover to a sibling package), the next attempt was finalized as failed at 12:53, and the latest reference is pending at Digiflazz (rc 03, last update 14:30 UTC). This is in the normal pending flow, not stuck in our queue; the founder follows it up with the customer.
- The Fiuu "Payments not settled" CRITICAL at 01:00 UTC (33 payments) is expected until item 232 PR B (`FiuuPayoutSource`) ships.

Closes the reboot left open by the security check and release #1154 above.

## 2026-12-23 — Item 234 PR 1a: self-serve Pay opens a reseller account on the tier it paid for (ADR-133 2026-12-23 addendum)

**What.** The money half of the self-serve sign-up, backend plus two admin fields; no applicant page yet (PR 3) and no application password yet (PR 1b).
- `reseller_tiers.self_serve_first_topup_sen` (admin tier form, "First top-up at self-serve sign-up (RM)", empty = not offered; validated RM10 to `topup_max_sen`).
- `POST /api/onboarding/stage-two/{token}/pay` (`PayStageTwoRequest`: consent, tier, channel; no amount). `PartnerApplicationService::submitForPayment()` checks the documents with the same rule as submit (`assertStageTwoComplete()`, extracted), provisions the reseller with the tier and no invite (`provision(..., sendInvite: false)`), and moves the application to the new `awaiting_payment` status; a later press before any payment switches the tier at once (`ResellerTierChangeService::setFirstTier()`, rewriting the initial history row). `SelfServeSignupService` then starts the first top-up through the one `initiate()`, at the tier's amount, with `firstTier`.
- `wallet_topup_attempts.first_tier_id`: `initiate()` refuses a first top-up whose amount is not that tier's, or once a top-up is paid. In `completeTopup()`, an attempt with `first_tier_id` locks its application **before** the credit, then `SelfServeActivation` (only while the application is `awaiting_payment`) sets the tier that payment bought, moves the application to `approved`, and after commit sends the set-password invite and an "New self-serve reseller" alert to Alert emails.
- `partner_applications.self_serve` (default false): Pay is refused without it, so the nine open applications finish the old way. Nothing sets it yet (PR 1b).
- The retention prune now also removes an `awaiting_payment` application whose reseller was closed 90 days ago.
- Admin → Applications shows "Waiting for payment".

**Why the tier lives on the attempt.** A tier switch in one tab while an S checkout is still payable in another could have bought Tier SS pricing for RM100 (or SSS for RM100 with a late bank payment). The paid attempt now decides the tier, so the amount always matches the tier, and a second, late first payment is credited and changes nothing else.

**Gotchas.** `SelfServeFirstTopupConcurrencyTest` (two first payments for different tiers, two real processes) deadlocked when the application lock came after the ledger credit; taking it right after the attempt's lock (order attempt → application → reseller) fixed it, four green runs in a row. `PaymentGatewayFactory` is final: bind `payment-gateway.chip` in tests, as `ResellerWalletTopupServiceTest` does.

**Checks.** `SelfServeSignupTest` (11, red before the code, green after), the concurrency test plus the two existing top-up races on MySQL, the related suites (140), the full backend suite; `first_tier_id` has its own index on MySQL (`SHOW INDEX`); admin `tsc` and `eslint` on the changed files. Local dev DB migrated.

## 2026-12-23 — Item 234 PR 1b: sign up with a password, RedX-style sign-in to the onboarding step (ADR-133 2026-12-23 addendum, decisions 1–3, 11, 13)

**What.** Backend only; the pages that use it come in PR 3.
- `partner_applications.password` (hashed, hidden). A stage-1 sign-up that sends a password is `self_serve`; confirming its email puts it straight at the documents (`invited`, onboarding link emailed), with no screening. Without a password the old screened flow is unchanged.
- "Invite directly" now creates a `self_serve` application (documents, then Pay); with no password, its owner gets the set-password email once paid.
- The one portal login, `POST /api/affiliate/login`, first asks `PartnerApplicationService::signInToOnboarding()`: an unpaid self-serve applicant with the right password gets `{onboarding: true, onboarding_token, step}` and never a portal token. A wrong password falls through to the ordinary failure, so both count toward the one 15-minute lockout.
- `step` (`documents`, `pay`, `payment_pending`; `submit` for the old flow) is computed from what is stored, never a column; `GET /api/onboarding/stage-two/{token}` shows it too.
- Forgot password before payment emails a fresh onboarding link, never a portal reset; `PUT /api/onboarding/stage-two/{token}/password` sets the new one.
- At the first paid top-up, `SelfServeActivation` moves the application's hash to the portal login and clears it on the application; the set-password email goes only to an account without one.
- A self-serve application cannot take the old `submit` to the founder's review.

**Release note.** Invite directly is self-serve from this PR, and the applicant's page has no Pay button until PR 3. Release 1b and PR 3 together, never 1b alone.

**Checks.** `SelfServeLoginTest` (9, red first), the partner/portal-auth/wallet suites (631), the full backend suite; the old-flow tests now say so (`self_serve = false`, an application from before self-serve). Local dev DB migrated.

## 2026-12-23 — Item 234 PR 2: API keys after the documents review, "onboarding" accounts, the 30-day close (ADR-133 2026-12-23 addendum, decisions 9–11)

**What.** Backend plus two admin touches; nothing an applicant sees yet (PR 3).
- `partner_applications.documents_reviewed_at` / `documents_reviewed_by_admin_id`, set by `POST /api/partner-applications/{id}/documents-reviewed` (self-serve applications only, once) and the "Documents reviewed" button on the application page. `ResellerApiKeyService::issue()`, the one seam for the admin and the portal, refuses a key (422 on `name`) while a self-serve application of that reseller is unreviewed. Old-flow resellers are not gated.
- `Reseller::onboarding()` / `notOnboarding()`: the application is `awaiting_payment`. `RebateNotifier`'s three reseller queries skip onboarding accounts. The admin reseller list returns `onboarding` and shows those rows only under the new "Onboarding (not paid yet)" filter, with its count.
- Dormancy: a warning or notice to an account with no top-up ever starts with "Your first payment hasn't been made yet" (email) / "Bayaran pertama anda belum dibuat." (WhatsApp).
- `app:close-unpaid-self-serve-resellers` (daily 02:30 UTC, ROUTINE task `unpaid-self-serve-close`): `ResellerClosureService::closeNeverFunded()` closes an onboarding account deactivated 30 days ago with no ledger entry and no blocker, re-checked under the wallet lock. `close()` and it share one `lock()` and `retire()`.
- Closing an onboarding account (either way) declines its application and clears its password, link and `active_email`.

**Why the application is closed too.** Found while building: a closed onboarding account left its application `awaiting_payment`, so the applicant could still sign in to onboarding and reach Pay on a closed account, and the email stayed blocked from applying again. Recorded in the ADR-133 PR 2 addendum.

**Checks.** `SelfServeGatesTest` (6, red before the code); its fixtures moved to `Tests\Support\SelfServeFixtures`, shared with `SelfServeSignupTest`; the full backend suite; admin `tsc` and `eslint` on the changed files. Local dev DB migrated.

## 2026-12-23 — Item 234 PR 3: the self-serve onboarding pages (ADR-133 2026-12-23 addendum, decisions 2–5, 12)

**What.**
- `/apply`: password and confirmation (required), the self-serve wording, "Already signed up? Sign in to carry on" (the portal login).
- `/apply/verify`: a self-serve confirmation opens the documents page at once (`onboarding_url`).
- `/onboard/[token]`: for a self-serve application, "Finish signing up"; once the documents and address are in, `PayStep`: the offered tiers with their first payment, a sample-price table, the reseller terms with an accept box, the payment methods, and "Pay RM…". A first payment still open shows "Your payment is not finished" with Continue payment. The old flow keeps its Submit.
- Portal `/login`: the "onboarding" answer goes to its `onboarding_url`.
- Reseller terms: one text (`reseller/src/lib/reseller-terms.ts`), also on the Purchase Balance page (was "Purchase Balance terms"), with the two new clauses.
- Backend: `portal_login_url` on the status, `onboarding_url` on verify and on the onboarding sign-in, `self_serve`/`tiers`/`samples`/`pending_payment` on the stage-two answer, `PublicResellerPriceListService::samples()`, `WalletTopupAttempt::firstTier()`.

**Checks.** `SelfServePagesTest` (5, red first), the Partner suite (93), the full backend suite; portal `tsc`, `eslint`, `npm test`. In a real browser on the local onboarding host: the sign-up form, the documents step, the pay step (Tier S RM100 and Tier SS RM300, sample prices from the local catalog), the payment-pending state (a local attempt with a fake link; no gateway call), and the portal login sending an unpaid applicant to its step. Before/after screenshots of each step were shared with the founder.

**One step per screen.** After seeing the first build the founder asked for RedX's stepper instead of one long page: `StepHeader` ("Step N of 4", four bars) on `/apply` and on each self-serve stage-two step, a full-width Continue with Back under it, and the optional screening questions removed from the sign-up. Clicked through step 2 → 3 in a real browser; screenshots at 1280 and 390 wide.

**Auto-scroll.** The founder kept step 4 on one screen and asked that the page move on by itself after each choice (`lib/scroll-next.ts`, reduced motion respected). Checked in a real browser: choosing a tier puts the terms at the top, ticking them centres the Pay button. That check found a bug: an applicant signing in again lands on step 4 without having ticked step 3's privacy box, so Pay could never enable; step 4 now shows the privacy box in that case (rechecked: Pay enables).

**Release.** The founder approved the two new terms clauses on 2026-12-23. Release 1a, 1b, 2 and 3 together.

## 2026-12-23 — Release #1162: self-serve reseller sign-up (item 234)

`staging`→`main` at the founder's ask; merge `9bd0958d`. Ships #1158, #1159, #1160, #1161 and docs #1155–#1157. Every check on the release PR passed; on `main` every deploy-gating job passed and `docs-check` failed only on §14 naming #1154, which this record fixes.

Prod checks (read-only): the box serves release `86552023` at `9bd0958`; the three migrations `2026_12_28_100000`–`100002` ran (batch 117); `app:close-unpaid-self-serve-resellers` is scheduled (02:30 UTC); the onboarding routes and `POST partner-applications/{id}/documents-reviewed` are registered; `/api/health` ok on database, queue, Horizon, scheduler and the PHP code cache. `GET /api/onboarding/status`: open, `portal_login_url` `https://reseller.pekangame.space/login`. `onboarding.pekangame.space/apply` shows "Step 1 of 4" with the password fields and a working Turnstile (phone-width screenshot). No reseller is "onboarding" yet; the nine old applications (seven `new`, two `invited`) are all `self_serve = false` and finish the old way.

**Open after release.**
- No tier has `self_serve_first_topup_sen` yet (all five null), so a new applicant reaching step 4 is told sign-up payments are paused. The founder sets Tier S RM100, Tier SS RM300, Tier SSS RM500 in the admin tier form.
- The stage-1 privacy notice (version 2026-11-01) still says the answers about reselling are collected "to assess your application"; the sign-up no longer asks them and there is no screening. A notice wording change is the founder's (PDPA).
- The first real sign-up is watched end to end (pay, tier, invite-free login, "New self-serve reseller" alert), since no payment was made in testing.

## 2026-12-23 — Item 234 cleanup: the screened reseller application removed

The founder decided every open application (production read-only: 3 approved, 15 declined, none `new` or `invited`) and set the first top-ups (Tier S RM100, SS RM300, SSS RM500; checked on production), so the old flow went (ADR-133 cleanup addendum): the `new` and `documents_submitted` statuses, the stage-2 Submit, the admin's Approve with a tier and its invite-after-commit, the screening answers in the sign-up, Invite directly and the admin screen (columns kept). Password required at sign-up. Stage-1 privacy notice rewritten and versioned `2026-12-23`, wording approved by the founder. The admin's Applications screen opens on All; "Send a new link" stays for `invited`.

Checks: the Partner, self-serve, provisioning and route tests rewritten for the one flow (116 passing); the portal pages at 390 wide show the new notice version and no Submit; admin and portal `tsc`, `eslint` and tests clean.

## 2026-12-23 — Seller optimizer: a stop names the panel's own answer (PRD §16 item 219)

Runs #126 and #127 (2026-12-22, 15:01 and 22:00 UTC) both stopped after 4 SKUs at the same save: `MLBB_GB_WDP_PG1` from Juragan Top Up to HOMETOPUP (seller SKU `g4KpGm`, Rp27,605). The panel answered `update/multiple` with HTTP 400. `PanelClient::guard()` kept only the status, so the reason was lost. Nothing was saved for that SKU. Every later run would have stopped at the same place, before any other SKU. The same seller SKU, with the same 00:00–00:01 cut-off, had been saved in runs #107 and #111. HOMETOPUP was not held by PG2 (moved to DAENG in run #117), and Chrome had answered. Checked on production (read-only).

On 2026-12-23 the founder made the same switch by hand in the panel ("Pilih Seller"), with no error. Run now #128 then read PG1 on HOMETOPUP and saved again: 87 switches by 06:58 UTC with no 400, among them PG2 of the same product. The 400 was most likely passing and on Digiflazz's side, but that is unproven.

Fix: an unexpected panel status now ends the stop reason (and the alert built from it) with the panel's body, tags stripped, whitespace squished and cut to 300 characters. A 400 on a save still stops the run (ADR-146 decision 11). Letting one refused save be `rejected` while the run goes on would revise that decision, so it waits for a real reason from the panel. Test: `SellerOptimizerLiveTest::test_an_unexpected_save_answer_stops_the_run_with_the_panels_own_words`; the Digiflazz seller suite passes (40 tests). The week of complete Live runs that closes item 219 restarts from run #128.

## 2026-12-23 — PekanClip: TikTok live, demo data removed, Google sign-in published, logo v2.1 (PRD §16 item 203)

TikTok's App Review passed: PekanGame Clippers is Live in production since 2026-12-22 20:51 (Login Kit, `user.info.basic` + `video.list`, the prod redirect URI), checked on the TikTok Developer portal.

Production, each step approved by the founder:
- Demo data removed through `/pekanclip`: clip #1 sent to review then rejected (its RM1.86 reversed, clipper 1's ledger sums to 0), demo campaign #13 ended (07:07 UTC), clipper 1 closed (07:08 UTC; its TikTok account disconnected, tokens and profile nulled, HMAC kept). One "clip rejected" email went to the founder's demo alias.
- The founder put the Production TikTok client key and secret on the prod `.env`; the config cache was rebuilt 07:12 UTC. Checked: `services.tiktok.client_key` equals the Production key. Horizon still held the Sandbox key, so `php artisan horizon:terminate` ran (back 07:16 UTC, `/api/health` ok).

Google Cloud project `pekangame-clippers`:
- The OAuth consent screen was in Testing with one test user, so "Continue with Google" would have refused every real clipper. `business@pekangame.com` (a Google account on the Zoho address, no Gmail inbox) was added as Owner; Branding saved (support email `business@`, home, privacy and terms on `clippers.pekangame.com`, authorised domains `pekangame.com` and `pekangame.space`, no logo so no brand verification yet), then published: In production, "verification not required" for the basic scopes. Until the brand is verified the consent screen shows the domain, not "PekanClip".
- YouTube Data API v3 enabled; an API key restricted to that API (to restrict to the prod IP before YouTube goes live). Tested with it: `channels.list` returns a channel's `description` without OAuth, and `videos.list` returns `paidProductPlacementDetails` for other people's videos (22 of 200 sponsor-search results were `true`).
- Search Console: the Domain property `sc-domain:pekangame.com` already existed; the clippers sitemap is submitted at the launch.

Logo v2.1 (the founder's handoff, `HANDOFF-PRODUCTION.md`): `pekanclip-horizontal.svg`, the favicons, the Apple touch icon and the PWA icons in `reseller/public/images/clip/` replaced; same paths, manifest and viewBox, so no code changed. Checked on the dev server: the header logo renders at 152×48 on 1440, the `/api/clip-og` card renders the new lockup, every icon path answers 200.
## 2026-12-23 — PekanClip: nav and platform icons from the v2.1 handoff (PRD §16 item 203)

The clipper shell's sidebar and mobile bottom nav drew a plain square for every item; the platform chip drew a coloured square. Now: the nav uses PrimeIcons (`th-large`, `megaphone`, `wallet`, `link`, `user`, `trophy`; `@primeicons/react` is already a portal dependency, and ADR-148 F1 bars PrimeReact components, not this icon set), "My clips" a clapper board (Lucide's, ISC, inline in `kit.tsx`, since PrimeIcons has none), and the chips the handoff's TikTok and YouTube Shorts SVGs (`public/images/clip/platform-*.svg`). Checked on the dev server: every sidebar and bottom-nav item renders its glyph, and both chips match the handoff board.

## 2026-12-23 — PekanClip: "YouTube Shorts coming soon" on the public pages (PRD §16 item 203, ADR-148 Y1)

PekanClip launches on TikTok first (ADR-148 2026-12-23 addendum, Y1), but every public surface still promised TikTok and YouTube Shorts as if both worked. In all three languages (ms, id, en) the meta title and description, the share card line (`/api/clip-og`), the sign-ups-closed text, the "official platform data" point, the platforms FAQ, the short lead, the stat strip and the layout's fallback description now say TikTok, with YouTube Shorts coming soon. `llms.txt` (reads the same meta description and FAQ) says the same. No key added or removed. The signed-in app keeps its own YouTube wording (the Accounts page already says connections open once YouTube approves our access); the footer's YouTube Terms and Google Privacy links stay.

Checks: the dev server on `clippers.localhost:3002` (`/`, `/id`, `/en`) renders the new copy; the share card in each language fits its line in two rows; the strip at 1280 and 390 wide wraps with no overflow. `llms.txt` answers 404 until the launch (by design), so only its source was checked. Portal `tsc`, `eslint`, tests (31) and `next build` clean.

## 2026-12-23 — PekanClip: one connect seam for every platform (PRD §16 item 203, ADR-148 Y11)

Build step 1 of the YouTube addendum: the TikTok-named connect code becomes one flow that names no platform, so YouTube (and later Instagram) is one implementation, not a copy (fixes T1–T3).
- `ClipPlatformOAuth` (scopes, authorize URL, exchange a code, the account the tokens belong to, refresh, revoke); `TikTokApi` implements it. `ClipPlatformRegistry::oauth()` resolves it from `config/clip.php`, null where no real provider is configured.
- `PlatformTokenStore` replaces `TikTokTokenStore`, the same lock, re-read and row-locked store; its cache lock key keeps TikTok's old name. `ClipPlatformRefused` is the neutral refusal (`TikTokRefused` extends it).
- `PlatformTokens`: the refresh token and its expiry may be null; a refresh that returns none keeps the stored one (Google). TikTok's `open_id` rides on the tokens as `accountId`, still read from the token answer.
- `disconnect()` revokes at the account's own platform (T1). Routes are `accounts/{platform}/connect|finish` and `oauth/{platform}/callback`, limited to `ClipTermsService::PLATFORMS`; TikTok's URLs, its redirect URL and the `?tiktok=` code on the accounts page are unchanged, so the portal is untouched. The state's purpose is now `connect:{platform}`, so one platform's state cannot finish another's connect. FormRequests renamed `ClipperConnectStartRequest` / `ClipperConnectFinishRequest`.

Tests: `PlatformConnectSeamTest` (7, a fake second platform: connect through the shared routes, a TikTok state refused on another platform's callback, a missing scope revoked, unknown and unconfigured platforms closed, disconnect revokes through the seam, a refresh with no new refresh token keeps the old one, a refused refresh asks for a reconnect); `TikTokClipPlatformTest` and `ClipPlatformDisconnectTest` pass unchanged.

## 2026-12-23 — PekanClip: decision 15's answers recorded (PRD §16 item 203)

The founder answered decision 15's questions (accrual, the TT fee, a negative balance, withholding for Indonesian clippers, s.107D and CP58, e-Invoice, the DPO); recorded as ADR-148's 2026-12-23 decision-15 addendum (A1–A7), as the founder's answers, not the accountant's. Each condition checked the same day: Terms §8 puts the TT fee on the clipper; Terms §7 gives the right to take a reversal from future earnings; the Terms grant LWF no licence in a clip; `CloseJournal` splits each clipper's balance by sign. Found not built: impairment of a banned or inactive clipper's negative balance, and a yearly paid total per clipper for CP58; both added to item 203 with the DPO count.

## 2026-12-23 — PekanClip: the daily access check (PRD §16 item 203, ADR-148 Y4)

Build step 2 of the YouTube addendum, and the fix for T4 on TikTok today: a clipper who revoked PekanClip on the platform kept their data here until a refresh happened to fail, and then the account was only flagged.
- `clip:check-platform-access` (hourly, `ROUTINE`; `ClipPlatformAccessCheck`) refreshes every connected account not proven in the last 24 hours. `clipper_platform_accounts.access_checked_at` (new, nullable) is set by a connect, a refresh and a video read TikTok answered with the account's token. A flagged account is tried too: a success clears the flag.
- A refresh the platform answers with `invalid_grant` (`ClipPlatformRefused::accessGone`; TikTok's OAuth error page, read 2026-12-23: "invalid, expired, revoked, ... or was issued to another client") disconnects the account through `disconnect()`, the one deletion path. `invalid_client`, any other refusal, an outage or a lock timeout change nothing.
- **Fuse** (not in Y4, added at build): `invalid_grant` also answers a token issued to another client, so a swapped client key (as the Sandbox → Production swap on 2026-12-23) would make every account look revoked. Above 5 gone grants in one run nothing is disconnected; the founder gets one alert a day (`BackupFailureAlerter`, area PekanClip) and each run tries again.
- No email to the clipper on such a disconnect (not in Y4); their Accounts page shows the account gone.

Tests: `PlatformAccessCheckTest` (6: stale refreshed and marked, fresh skipped; gone disconnects; flagged healed or disconnected; another refusal or an outage changes nothing; the fuse holds and alerts once; an account with no real provider is left alone); `TikTokClipPlatformTest` +2 (only `invalid_grant`, in both of TikTok's error shapes, is gone; a successful read marks the account checked). Full suite 5191 passing; the local dev DB migrated.

## 2026-12-24 — Release #1173: PekanClip TikTok-first launch readiness (item 203)

`staging`→`main` at the founder's ask; merge `728f5850`. Ships #1164, #1165, #1166, #1167, #1169, #1170, #1172 and docs #1168, #1171. Every check on the release PR passed; on `main` every deploy-gating job and `deploy` passed, and `docs-check` failed only on §14 naming #1162, which this record fixes.

Prod checks (read-only): the box serves release `86623604` at `728f585`; migration `2026_12_28_100003_add_access_checked_at_to_clipper_platform_accounts` ran (batch 118) and the column exists; `clip:check-platform-access` is scheduled hourly; `/api/health` 200; `clippers.pekangame.com` shows "YouTube Shorts akan datang".

**Open after release.**
- Sign-ups are still closed (`clipper_signups_open` off) and no campaign has open clip terms (only the ended demo, campaign 13). The founder tests a real TikTok connect on prod with the Production credentials, which means opening sign-ups (the launch).
- The access check's hold above 5 revoked accounts in one run awaits the founder's confirmation (an ADR-148 addendum if kept).

## 2026-12-24 — PekanClip: Google sign-in configured on prod (item 203)

The founder's test of "Continue with Google" on `/signup` failed before reaching Google: `POST /api/clipper/oauth/google/start` answered 503, because `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` and `GOOGLE_REDIRECT_URI` had never been put on the prod `.env` (2026-12-23 published the consent screen only). The page shows it as `google_failed`.

- Google Cloud `pekangame-clippers`, OAuth client "PekanClip web": its only redirect URI was the local one. `https://api.pekangame.space/api/clipper/oauth/google/callback` added and saved (founder approved); the localhost URI kept.
- The founder put the three values on the prod `.env`, rebuilt the config cache and restarted Horizon.
- Checked: the start endpoint now returns an `accounts.google.com` URL with the prod redirect URI and the client's ID.

Not a bug but worth knowing: the founder's two Gmail addresses are partner logins (affiliate users 1 and 3), so S1 refuses them on Google sign-in with the same generic message; a test needs another Google account.

Found in the same test, not fixed yet (item 203): the sign-up's phone field. `PhoneField`'s country select gets `INPUT`'s `w-full` with `w-28`, the `w-full` wins, so the number box is squeezed out and overlaps Date of birth: an email sign-up cannot enter a phone.

## 2026-12-24 — PekanClip: sign-up in two steps, the phone field, and Turnstile blocked by the CSP (item 203)

Frontend only (`reseller/`); the register request is unchanged.

- **Nobody could have signed up.** `/signup` needs a Turnstile token, but the app's CSP allowed `challenges.cloudflare.com` on the onboarding pages only (ADR-133), so on `clippers.` the script was refused and "Create account" never enabled, for email and Google alike. Read on prod headers the same day; never seen because sign-ups are closed. The whole `clippers.` host now gets the Turnstile policy, not `/signup` alone: the CSP belongs to the document first loaded, and the landing, `/login` and the Google return reach `/signup` by client navigation. The partner portal's policy is unchanged. `csp.test.ts` holds both.
- **The phone field:** `INPUT`'s `w-full` won over the select's `w-28`. `PhoneField` now sets the widths with grid columns; the Profile page uses the same component.
- **Two steps** (founder, 2026-12-24): Google or an email, then the profile and consents. A Google return opens step 2. Nothing is sent before the second submit; an email the server refuses returns to step 1 with the answers kept. An expired Google ticket now also clears the form's Google state (before, the page kept offering a dead ticket).
- Google's coloured G on "Continue with Google" (sign-up and sign-in), `public/images/clip/google.svg`, from thesvg.org at the founder's ask.

Checked in Chromium at 390 and 1280 px with a mocked API (both paths, a 422 on the email, an expired ticket), and with Cloudflare's always-pass test key arriving from `/login`. Not checked: a real sign-up on prod, which needs sign-ups open.

## 2026-12-24 — PekanClip: the eight screens checked against FigCraft v2.1, and what changed (item 203, ADR-148 V1–V5)

Every screen shot from the current code on sample data at 1440 and 390 px, beside the handoff's PNGs (the handoff was itself traced from production on 2026-12-20). They matched except for the landing's bar, the language control and the nav glyphs.

- **From the design:** the flat bar with the tabs on one ink line, the language dropdown (closes on Escape, an outside press or focus leaving it), the phone menu as one card, "View campaign" on Overview. Icons stay as they were (founder).
- **Defects, most of them in the handoff too:** the rate and status badges stretched across the phone card in "Your campaigns"; the clip link field had two borders (`border-0` lost to `INPUT`'s `border-2`, the phone field's cause); the next-payout text sat on its divider; "All campaigns" sat on the cover, and the status showed twice; "Remove account" was out of line; "SUBMIT" was still uppercase (2026-12-04 refine).
- **Copy for a TikTok-first launch:** the submit form, the first step and the link error no longer name Shorts, My clips lost its platform filter, and the landing's last call no longer says the first campaign is still to open.

Checked in Chromium: no label breaks over two lines from 320 to 1440 px in the three languages, no sideways scroll, a language change on a public and a signed-in page. Sample data, not production.

## 2026-12-24 — PekanClip: minimum views and a cap per clip, RM1 default, RM20 payout minimum (item 203, ADR-148 M1–M10)

The founder's payout terms, stress-tested first (ADR-148 2026-12-24 payout-terms addendum holds the why and the accounting).

- **Backend:** migration `2026_12_29_100000_add_clip_minimum_views_and_cap` adds `min_views` and `max_per_clip_sen` to `campaign_clip_terms` and `clips` (0 = none, every existing row), and moves the stored Malaysian payout minimum from RM50 to RM20 unless an admin had changed it. `ClipCreditService::worthSen()` is the one price of a clip. No accounting code changed: every reader takes the ledger rows.
- **Admin:** two fields on the clip terms card; the clips table shows "needs 5,000" and "cap reached". **Bug fixed on the way:** `counted_views` is null after a disconnect (C7) but the panel typed it as a number, so the PekanClip clips table would crash on such a clip, and prod's only clip is one.
- **Site:** calculator (starts at RM1, applies the minimum and the cap, up to 200,000 views), examples, "Get paid for your views" (was "for every view"), "From RM1", a new FAQ, the limits on the campaign page and the submit form, a reason on each clip row, Terms version 3.
- **Prod, read-only, the same day:** sign-ups are already on, against what §14 and item 203 said; one closed test clipper, one rejected clip, net clip credits RM0.00; the only clip terms are the ended demo's (campaign 13), which keep no limits.

Tests first: four on the credit rule, one on the panel's check, one on the site's calculator. Clip concurrency suite passed on MySQL. Checked in Chromium at 1440 and 390 px on sample data (landing in ms and id, Terms, campaign, clips, overview) and the calculator at 4,000 / 5,000 / 25,000 / 100,000 / 200,000 views. The admin card was type-checked and built, not opened in a browser. Locally `GalleryImageControllerTest::test_store_rejects_a_file_over_the_dimension_limit` runs out of the suite's 512 MB; it is unrelated and left to CI.

## 2026-12-24 — PekanClip: the first campaign rehearsed end to end (item 203)

On a throwaway copy (the E2E boot script, fake TikTok, sample data), through the real admin panel: new campaign with a RM0 fee → KOL OK → clip terms → open → three clips → review → payout ticket → December's clip lines.

- Refused as they should be: opening without the KOL OK, a cap below the minimum's worth.
- 4,100 views paid RM0.00; 4,999 RM0.00 then 5,000 RM5.00; 148,000 stopped at RM100.00. After review the 1 January ticket was RM109.00, and December showed accrued = payable = RM109.00.
- **Fixed:** a new campaign ticked YouTube Shorts, which is not connected, so clippers were invited to submit links every submit refuses; the form now starts with the platforms that take clips. The minimum-views field refused "5,000" with a comma.
- **Open:** nobody is told when a clip waits for review or is held (the panel has no count, no alert is sent), and a held clip earns nothing until a super admin approves it.
- **Prod, read-only:** payout envelope Marketing Budget, TikTok, Google and Turnstile keys set, the four hourly clip jobs and the daily payout opener scheduled, no failed clip job.
- **Live bug until the release:** production `/pekanclip/clips` shows "This page couldn't load". The released table calls `toLocaleString()` on a null view count; #1177 already fixes it (opened in Chromium with such a clip: the row shows "—").

## 2026-12-24 — Release #1179: PekanClip opens (item 203)

`staging`→`main` at the founder's ask; merge `959f3fac`. Ships #1175, #1176, #1177, #1178 and docs #1174. Every check on the release PR passed; on `main` every deploy-gating job and `deploy` passed, and `docs-check` failed only on §14 naming #1173, which this entry's PR fixes.

Prod checks (read-only): the box serves release `86633361` at `959f3fa`; migration `2026_12_29_100000_add_clip_minimum_views_and_cap` ran (batch 119), its columns exist and the Malaysian payout minimum reads RM20; Horizon runs; no failed job since 2026-12-19. The clippers status API gives Terms v3, RM1, 5,000 views, RM100. In Chromium: `/`, `/signup`, `/login`, `/terms` load, sign-up step 2 shows its fields and the Turnstile box (nothing was submitted).

**Open after release.** Nobody has completed a sign-up or a TikTok connect on production in these checks. The admin Clips page needs a signed-in look. No campaign has the KOL OK and clip terms yet.

## 2026-12-24 — PekanClip sign-up: a birth-date picker in our own style (item 203)

The founder found the browser's date popup dated. The field now uses PrimeReact's `DatePicker` (`reseller/src/components/clip/DobPicker.tsx`): it opens on the years, then month, then day; it can also be typed as DD/MM/YYYY; months and weekdays follow the page's language; dates under 18 years ago cannot be picked (the server still decides).

Gotchas in PrimeReact 11.1:
- It works out the week's offset once at mount, so a language set later put dates under the wrong weekday. The picker is remounted when the language changes.
- With open-on-focus, Escape returns the focus to the field and reopens the popup. It opens on a click instead.
- `LocaleProvider` sets the global language during render, which React warns about; the language is set in an effect.

Checked in Chromium (desktop and phone size, ms/id/en): pick, type, Escape, outside click, weekday of four months per language.

## 2026-12-24 — PekanClip: new TikTok app icon submitted; status audit of the docs (item 203)

- **TikTok:** the founder submitted a revision of PekanGame Clippers (App ID 7711415671317415957) with the logo v2.1 icon (1024 px PNG); the other fields shown on the draft match the approved submission. TikTok's docs: a change to a Live app needs review, and the draft does not touch the live configuration.
- **First real connect on production:** clipper 2 (the founder) signed up and connected TikTok with the Production credentials, 2026-12-24 05:39 MYT.
- **Docs corrected against prod:** PRD §14, §15 and item 203 still said sign-up was blocked, "not launched" and RM2/RM200; ADR-148's header still had App Review and the consent open. H1 and H2 record the date picker and the launch video.

## 2026-12-24 — Touch 'n Go back on Curlec; CHIP's DuitNow QR checked (items 232, 225)

- **Switch (founder, in the panel, 05:15 MYT):** `tng_b` on, `tng_f` off. Fiuu holds 71 paid orders of 2026-12-19 to 23, RM2,644.14, none settled past its T+2 term.
- **Curlec's payouts, read on prod:** six settlements recorded with arrival dates 2026-12-15 to 22, one per working day, each about two working days after its payments (2026-12-22's RM5,272.99 covers the busy 18 December). No delay after the banks' RM10,000 cap of 2026-12-19.
- **Item 225:** CHIP's documented API returns no QR data; the founder keeps CHIP's page and the item is closed. Why, and the options not taken: ADR-022 2026-12-24 addendum.

## 2026-12-24 — PekanClip YouTube, build step 3: connect a channel, read Shorts, test clippers only (item 203)

ADR-148 2026-12-24 step 3 addendum (Y15–Y20) holds the why.

- **Backend:** `YouTubeApi` and `YouTubeClipPlatform` behind the two clip seams; `PlatformGrantRevoker`; the "refused token, refresh once, then reconnect" rule moved from TikTok's provider into `PlatformTokenStore::withToken()`, shared by both. Migration `2026_12_29_100001_add_youtube_switch_and_test_clippers` (`platform_settings.clip_youtube_open`, `clippers.is_test`, both false).
- **Panel:** Settings has the YouTube Shorts switch; Clippers has "Mark as test" (super admin).
- **Site:** the Accounts page connects either platform; YouTube still says "coming soon" to a clipper it is not open to. The connect errors no longer name TikTok.
- **Caught on the way:** once the driver was set on prod, a new campaign would have ticked YouTube by default while only test clippers could submit (the trap fixed for TikTok the same day); the default now follows the switch.

12 new tests, written first. Backend suite 5,219 passed (without `test_store_rejects_a_file_over_the_dimension_limit`, which runs out of memory locally); clip concurrency suite passed on MySQL; admin and portal type-check, lint, tests and builds passed. **Not checked:** the new screens in a browser, and anything against Google's real API.

## 2026-12-24 — PekanClip YouTube, build step 4: the 3-minute limit and the Disclosure flag (item 203)

- **Submit:** a YouTube video over 3 minutes, or a live stream (no length yet), is refused with `video_too_long`, in ms/id/en. TikTok, which gives no length here, is unchanged.
- **Disclosure:** when YouTube says the paid promotion box is off, at submit or at a 12-hour check, the clip goes to the review queue once as "Paid promotion box off". ADR-148 step 4 addendum (Y21, Y22).
- **Merged to staging the same day:** #1182, #1183, #1184.

Three new tests, written first. **Not checked:** the panel's new label in a browser, and Google's real API.

## 2026-12-24 — PekanClip YouTube, build step 5: the copy, and why a clip is in review (item 203)

- **Submit form:** each platform's own reason for the disclosure setting sits under the tick, with a link to its page; a YouTube link asks for the hashtag in the title or description.
- **Review:** `review_note` (`disclosure`, `first_clips` or null) on every clip row. The clipper is told when YouTube's paid promotion box is off and how to tick it. Before, every clip in review said "your first 3 clips are always checked", whatever the reason.
- **Privacy Policy (ms/id/en):** section 3 names Google OAuth, `youtube.readonly`, every field read, the like and comment counts, deletion, and `myaccount.google.com/permissions`. The Accounts page links it too once YouTube is open to the clipper.
- **My clips:** a platform filter once a clipper has clips on both platforms.
- **Merged to staging the same day:** #1185.

ADR-148 step 5 addendum (Y23–Y25) holds the why. **Not checked:** the screens in a browser.

## 2026-12-24 — PekanClip: reviewers ask for a missing label instead of rejecting (item 203)

A rejection is final, so a clipper who forgot the disclosure setting lost the video. The review queue has "Ask to fix label" (`POST /api/clips/{clip}/ask-label`): one email per review in ms/id/en, the same note on My clips, and a "Label asked" tag for the reviewer. The clip stays in review. Migration `2026_12_29_100002_add_label_asked_at_to_clip_reviews`. ADR-148 Y26. **Not checked:** the screens in a browser, and a real email.

## 2026-12-24 — Release #1188; PekanClip's launch video in the hero (item 203)

**Release #1188** (`09905a32`): #1180–#1187. Checked on prod, read-only: both migrations ran (batch 120), the YouTube switch is off and no driver is set, TikTok's driver is unchanged, Horizon runs (it reported inactive for a moment while the deploy restarted it), no failed job in 24 hours; the clippers pages, the store and the admin load; the Privacy Policy shows the new section 3; `ask-label` answers 401 signed out. **Not checked:** the signed-in screens. Google Cloud, the same day: YouTube Data API v3 enabled, the YouTube redirect URI added to the "PekanClip web" client.

**Hero video.** The founder's launch video (1920×1080, 13.8 MB) replaces the placeholder: 1280×720, 3 MB, a poster, native controls, nothing downloaded until play. The proxy's matcher now skips `videos/`: without it the clippers host rewrote the file to a page that does not exist. Seen in Chromium at desktop and phone width; it plays.

**The same day:** the founder opened the first campaign (16, "Ombong Live: Klip Momen Viral": RM1 per 1,000 views, 5,000 minimum, RM100 per clip, RM1,000 budget, TikTok), 19:33 MYT. The landing's campaign heading says "Mula klip" (id "Mulai klip"), not "potong".

## 2026-12-24 — PekanClip: the whole clipper journey rehearsed, two defects fixed (item 203)

On a throwaway copy (its own sqlite, fake TikTok and YouTube, a local mail catcher), with campaign 16's real terms, in Chromium: a clipper at 390 px, the admin panel at 1366 px. This covers the screens the step 3 to 5 and "ask for the label" entries left as not checked.

- **Sign-up to dashboard:** email form, Turnstile (Cloudflare's test key), the emailed link, password, sign-in. No console error.
- **Submit:** refused as they should be: not a TikTok link, a YouTube link, someone else's video, a private one, one posted before the opening, a missing hashtag (the message names the missing ones), a duplicate. Four good clips taken; the first three went to review.
- **Views and money:** 4,999 views RM0.00, then 5,000 RM5.00; a jump to 90,000 with a 0.1% like rate was held until approved, then RM90.00; a rejected clip went to RM0.00. The January ticket was RM95.00 and left out the RM9.00 still in review; a second run opened nothing.
- **YouTube for a test clipper:** connected account, submit, "Paid promotion box off", "Ask to fix label" with its email and the clipper's note.
- **Fixed:** Earnings said "Ready RM0.00, including RM95.00 from clips still counting" once a ticket was open; every clipper paid on the 1st would have seen it. `still_counting_sen` is now never more than Ready. No payout amount was wrong. Also the Refresh button on Clip Review was squeezed by the text beside it.
- **Prod, read-only:** campaign 16 is open with its full budget; its cover and its Drive folder (the overlay files) open without signing in; both platform drivers are set and the YouTube switch is off; Horizon runs; the only failed job in 7 days is a WhatsApp number that does not exist.

**Not checked:** a real clip on production (none submitted yet), Google's and TikTok's real APIs, and approving or recording a payout in the browser (the test admin has no MFA; the feature tests and the MySQL locking suite cover both and pass).

## 2026-12-24 — PekanClip: public campaign list and briefs (item 203, ADR-148 P1–P4)

The founder: a visitor who is not signed in cannot see what campaigns there are. `/campaigns` and `/campaigns/<id>` now answer everyone: the panel's page for a signed-in clipper, a public one for anyone else.

- **Backend:** `GET /api/clipper/browse-campaigns` and `/browse-campaigns/{id}`, no sign-in, without the source links (only their count). The test pins the exact fields.
- **Site:** `proxy.ts` chooses the page by the session cookie. `CampaignView` (the campaign block) and `Calculator` moved out of the panel page and the landing, so both sides show the same thing. Sitemap, `llms.txt`, canonical and language alternates, and the cover as the share image. The landing's cards and "See all campaigns" lead there, now from the first campaign on.
- **Admin:** the brief and "Must include" are marked public; the source links say only signed-in clippers see them.
- **Caught on the way:** the phone's sign-up bar was fixed and covered the footer's Terms and Privacy links, which TikTok wants visible; it is sticky and stops above them.

Checked on a production build with sample data, in Chromium at 390 and 1366 px: list, brief, 404 for an ended campaign, sign-in returning to the same campaign with its form and links, a public language link opened while signed in, and no source URL in the public HTML or API. **Not checked:** a link preview in WhatsApp, and the admin hint in a browser (type-checked only).

## 2026-12-24 — PekanClip: the Privacy Policy says what Google asks (item 203, ADR-148 Y13, Y14)

Google Cloud `pekangame-clippers`: `youtube.readonly` added and logo v2.1 saved, then **Verify branding** refused with one finding: the Privacy Policy "does not have sufficient content". The page was reachable (817 words, no block), so the text was the gap. Against Google's list (support.google.com/cloud/answer/13806988, 13464321) and YouTube's Developer Policies §III.A, it lacked how data is protected, the Limited Use statement, and cookies and device storage.

Added in ms/id/en, each checked against the code: a Limited Use paragraph in section 3, "How we protect it" (HTTPS; platform tokens and bank details encrypted; password hashed), "Cookies and browser storage", and where to complain with YouTube data deleted within 7 days of a request. It takes effect only when released; the branding check is run again after that. Google's finding names no missing part, so a pass is not certain.

**Released 2026-12-24 23:56 in #1192, no migration.** On production: `/campaigns` and the briefs of campaigns 16 and 13 answer 200 signed out, without a source URL. Google's branding check, run again after the release, passed.

**2026-12-25, YouTube demo, part 1 (Y12, Y13).** Recorded on production with the founder's test clipper: Google sign-in, @pekangame connected through the full consent screen (client ID, unverified-app screen, "View your YouTube account"), a Short submitted to campaign 13 and accepted (clip 2, in review). Campaign 13 is closed again; its clip keeps counting. A first Google sign-in with a partner's email was refused, as S1 intends. Still open: the first view check (due from 12:30 MYT on 25 December), a short part 2 showing it, then Google's verification and YouTube's audit.


## 2026-12-25 — PekanClip: how many clips wait, on the Review menu and the Dashboard (item 203)

Nobody was told that a clip waited or was held (found in the 2026-12-24 rehearsal). The founder, who works mostly in the Admin Panel, asked for the count there too.

- **Dashboard:** `clips_to_review`, an amber item in the status strip ("3 clips to review"), opens the queue.
- **PekanClip panel:** the count beside Review, read on load, every minute, and right after a decision or a "send to review" made in that tab. Nothing shows at 0. It is the queue's own `meta.total`, so there is no new endpoint.
- `Clip::awaitingReview()` is the one rule behind the queue and the Dashboard's count.

Test first. Checked in Chromium on the E2E backend with three waiting clips: the strip's link, the menu open, collapsed and on a phone, and 3 becoming 2 after an approval. No email or WhatsApp is sent for a waiting clip.

## 2026-12-25 — CI: a docs-only PR runs `docs-check` only, and `docs-check` stops failing on `main` (item 237, ADR-037 addendum)

The founder asked whether a docs change needs the whole CI. 86 of the 231 PRs merged into `staging` since 1 December touched docs only, and each waited about 11 minutes or more for tests that read no docs.

- **`changes` job:** reads the PR's files; when all are `docs/**`, `AGENTS.md` or `CLAUDE.md`, the nine test jobs are skipped by `if:`, which GitHub counts as passed. `docs-site/` is not docs: it is built and deployed. A push to `main` always runs everything.
- **`docs-check` was red on every one of the last 20 `main` runs** (the eight opened failed on nothing else): it wanted PRD §14 to name the release that had just merged. The other time-based check, "on staging" labels, could fail the same way. Both are gone; the PRD may no longer hold either kind of line.
- **`playwright` gates the deploy now:** 102 of the last 102 runs passed, in about 3 minutes, inside the backend tests' 11.
- PRD §14's release paragraphs moved here, verbatim, below.

**Latest release 2026-12-24 (`staging`→`main`, PR #1192, founder asked).** Merge `c7678bfa`; no migration. PekanClip, §16 item 203:
- #1191: public campaign list and briefs on `/campaigns`; the Privacy Policy states protection, Google's Limited Use terms, and cookies. #1190: the Earnings "still counting" figure. #1189: the hero launch video.

**Release before it, 2026-12-24 (PR #1188).** Merge `09905a32`; two migrations, new columns only (batch 120): PekanClip's YouTube build, closed to clippers (#1184, #1185), disclosure copy and "Ask to fix label" (#1186, #1187), the birth-date picker (#1181); docs #1180, #1182, #1183.

**Release before it, 2026-12-24 (PR #1179).** Merge `959f3fac`; one migration (batch 119): PekanClip's two-step sign-up, FigCraft v2.1 bar, payout terms M1–M10 (#1175–#1178); docs #1174.

**Release before it, 2026-12-24 (PR #1173).** Merge `728f5850`; one migration (batch 118): PekanClip's TikTok-first copy, connect seam and access check (#1166, #1167, #1169, #1170, #1172), item 234 cleanup (#1164), the seller optimizer stop message (#1165); docs #1168, #1171.

**Release before it, 2026-12-23 (PR #1162).** Merge `9bd0958d`; three migrations (batch 117): the self-serve reseller sign-up, §16 item 234 (#1158–#1161); docs #1155–#1157.

**Release before it, 2026-12-21 (PR #1154).** Merge `08698654`; one migration (batch 116): #1149 the supplier buffer per clock hour and "Alert emails", #1153 request context on log lines and the 90-day log, phpseclib 4.0.5 and jmespath 2.9.4; docs #1148, #1150–#1152.

**Release before it, 2026-12-19 (PR #1147).** Merge `02d0e759`; no migration: #1146 Fiuu's notification currency `RM` read as MYR, the seller optimizer retries a passing panel 5xx on a read; docs #1145.

**Release before it, 2026-12-19 (PR #1144).** Merge `378cb477`; one migration (`payment_handoffs.expires_at`, `payment_transaction_id` on orders and membership attempts, Fiuu's `tng_f` and `grab_f` rows, off; checked on prod). It shipped:
- #1143: Fiuu Seamless PR A for Touch 'n Go and GrabPay, built and off ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-19 addendum, item 232): our own hand-off script, form-encoded webhook with callback acknowledgement, the second-Paid alert, Middleware "Open payment page". Curlec still takes both wallets.
- Docs: #1142 (the Fiuu addendum), #1141 (release record of #1140).

Earlier: #1140 (2026-12-19, Plunk primary with Resend as the fallback, item 231; the dependency audit; MCP `query-reports` fix), #1135 (2026-12-18, the admin MCP server, ADR-155, item 230), #1132 (2026-12-18, the seller optimizer reads a SKU whose seller is gone, "Off at supplier" split), #1129 (2026-12-18, item 229, multi-region outside checkout), #1124 (2026-12-18, the home `<h1>` visually hidden, PayNow, QR Ph and GCash marks), #1119 (2026-12-17, a membership plan sold only where a method can pay it), #1116 (2026-12-17, SEO/GEO for the primary brand, `games.content_*` dropped), #1112 (2026-12-17, game content per locale, multi-region hardening), #1105 (2026-12-17, Reverb CSP, the last `*_sen` keys, Curlec settlement sync), #1100 (2026-12-17, ADR-154 PR 5 to 7b-3, shipped off), #1087 (2026-12-15, Curlec checkout URL as `text`), #1085 (2026-12-14, decision 15 and item 226 step 1), #1081 (2026-12-14, the multi-region money core, shipped off). Details and prod checks: `build-log.md`.

## 2026-12-25 — Wallet guard, two package advisories, test memory (item 237)

- **`ResellerWalletService::assertWithinLimits()`** threw a `LogicException` it never imported, so a call outside a transaction would have died with "class not found" instead of the guard's message. Both callers are inside a transaction, so no top-up was ever affected. Found by a Larastan trial; the test failed first.
- **`openspout` 5.17.0** (high: a crafted XLSX exhausts memory; we read XLSX settlement files uploaded by an admin) and **`league/commonmark` 2.11.3** (medium). `composer audit` is clean.
- **`es-toolkit` 1.53.1+** in the admin (high, under `recharts`). `npm audit` is clean there.
- **Left open: `docs-site`'s `domutils` and `css-what`** (high and moderate: slow or crashing on deeply nested input), under `astro` → `svgo` 4.1.0, the newest `svgo`. They run only at build time on our own files. npm's only offer is an Astro downgrade by two majors, and forcing newer majors under `svgo` is untested by its authors. The weekly audit stays red for `docs-site` until `svgo` updates.
- **`phpunit.xml` memory 512M → 1G:** the full suite no longer fitted locally, on unchanged `staging` too. It passes with 1G.

## 2026-12-25 — Refactor plan accepted; backlog and vault tidied (item 237)

- ADR-157 and item 237 accepted. Their docs-only PR (#1197) was the first to skip the test jobs: mergeable in about a minute.
- PRD §16: 230 and 234 closed; 218 and 231 moved to the founder's actions, where their open points are; 220, 232 and 235 moved to a new group W, because group A said "buildable now" and nothing can be built until Curlec, Fiuu and CHIP answer.
- The vault no longer copies the latest release number; it says how to read it from git.

## 2026-12-25 — The file size cap in CI (item 237, step 0.5)

`scripts/check-file-size.mjs`: 500 lines of code a file, comments and blank lines not counted. The 15 files over it are listed with today's size, which may only fall. It runs inside `theme-preset-drift`, which the ruleset already requires, so no GitHub setting changed.

## 2026-12-25 — Larastan in CI (item 237, step 0.6)

Level 1, no baseline, nothing ignored; dev-only (the deploy installs `--no-dev`), a step in `backend-tests` before the suite, about 5 seconds. It found the wallet guard's missing import (fixed in #1196). The other findings were the checker's blind spots, not defects: it does not read `casts()` methods by default, so an enum looked like a string and the rest of `ClipCreditService`'s check looked unreachable (`parseModelCastsMethod` on); and four columns made in migration loops are declared with `@property` on their models.

## 2026-12-25 — Browser tests before the split (item 237, step 0.7, ADR-023 Trigger C)

`admin-refactor-smoke.spec` opens the seven admin pages to be split, with their main dialogs. `storefront-voucher.spec` pays with a voucher: the total on the button is the total charged, and the credit is spent after payment.

**Found:** for the moment between applying a voucher and the server's quote (a 150 ms wait plus the request), the review modal shows the package price less the voucher, without the transaction fee, and Confirm & Pay can be pressed. The charge itself is always right. Fixed next (below), on the founder's word.

## 2026-12-25 — Checkout: the pay button waits for the real total

- Until the server's quote lands, the button reads "Calculating total…" and is locked, and Total shows "…". It never again names an amount without the transaction fee.
- A quote that fails opens the button without an amount ("Confirm & Pay"), Total reads "RM5.00 + fee", and a line says the payment page shows the exact amount. Nobody is stuck.
- The joki form never told the modal that a quote had failed, so it would have stayed locked. `previewFailed` is now a required prop: a form that forgets it does not compile.
- `ReviewFooter` split out of `ReviewModal`, which was over the size cap (569 → 559).

Test first (`storefront-voucher.spec`: held quote, failed quote). The browser suite passes; the three states seen at 390 px. No API change: the amount charged was always the server's own.

## 2026-12-25 — Admin: one RM formatter for the identical copies (item 237, step 1.1)

29 copies became two functions in `admin/src/lib/money.ts`: `formatRm` ("RM 1234.50", 27 copies) and `formatRmGrouped` ("RM 1,234.50", 2 copies). No screen changes. The third grouped copy, `components/reports/format.ts`, waits for the December close (ADR-157 decision 10).

Left as they are, because their output differs: the ones that bracket negatives, print "—" or "unknown" for an empty value, leave out the space after RM, or follow the browser's language (Customer Analytics). Making those look alike is step 1.4, the founder's choice.

## 2026-12-25 — Admin: one dialog frame (item 237, step 1.2)

78 of the 85 dialogs use `components/common/Modal.tsx`: open, onClose, title, size, an optional footer, and `hideClose` for the ones that never had an X. `affiliates/page.tsx` drops under the size cap.

Seven still build their own frame: the four in `middleware/suppliers` and `middleware/payment-gateways` whose form holds the header and footer, `ResellerStatusCell` (its X has another size, so moving it is a visible change: step 1.4), and two accounting dialogs that wait for the December close (ADR-157 decision 10).

## 2026-12-25 — Admin: unused code (item 237, step 1.3)

Knip (run once, not installed) found no unused file and no unused package in the admin. Deleted: `extraFieldLabel` and `JOKI_NOTICE`, used nowhere. Four names used only inside their own file are no longer exported; one is `listSupplierProducts`, which returns page 1 only, so a screen can now reach only the version that reads every page.

Kept on purpose: the unused parts of `components/ui` (a kit, copied to the portal), `lib/phone.ts` (a copy of the storefront's), and exported types used in their own file. Two more unused functions, in `lib/budget-envelopes.ts` and `components/reports/format.ts`, go with step 1.1b after the December close.

## 2026-12-25 — Admin: charge and supplier amounts, the accounting dialogs (item 237, step 1.1b)

- `formatCharge` (SGD, PHP, MYR, in minor units) replaces two copies; `formatSupplierAmount` and `formatSupplierNumber` (whole units, IDR without decimals) replace five. They stay apart on purpose: mixing them is wrong by 100 times.
- The two accounting dialogs use `Modal`, so 80 of 85 do. The Reports RM formatter is the shared one. `formatRm` in `lib/budget-envelopes.ts` and `formatDate` in `components/reports/format.ts`, used nowhere, are deleted.
- This was first held for the December close, then released from it by the founder: ADR-157's addendum of today.

Compared before and after in Chromium on `FinancialScenarioSeeder` data (2,431 orders, 176 settlements), with an SGD, a PHP and a mismatched RM charge, a voided transfer and balance readings added: Settlements, Supplier Funding, Balance, Reports, both dashboards, Payment Methods and the two dialogs. Every figure is the same.

## 2026-12-25 — Admin: one look for ringgit (item 237, step 1.4)

The founder chose "RM 1,234.50" for the whole admin: a thousands separator and a space after RM. This is a visible change, unlike the steps before it. `formatRm` in `admin/src/lib/money.ts` now prints it, takes an empty value as "—", and replaces `formatRmGrouped` and the copies that differed (Customer Analytics, Product Manager, Affiliates, membership tiers, CS assistant spend and others).

- Brackets for negatives stay where they were (`rmAccounting`); no accounting or Reports figure changes look before the December close (ADR-157 addendum). Two spots there still differ: step 1.4b.
- Left alone: amounts inside input boxes, campaign deal labels ("RM500 + 2%"), fixed sentences ("at least RM0.01"), "unknown" for a missing supplier cost, and the minus sign before RM in Campaigns and Seller Optimizer.
- The membership tier warning showed its break-even rounded to a whole ringgit; it now shows sen like the figures beside it.

## 2026-12-25 — Admin: the Orders page in four files (item 237, step 2.1)

`admin/orders/page.tsx` goes from 951 lines of code to 143 and leaves the size list. It loads the data, listens for pushes and picks list or detail; `OrderFilters`, `OrdersTable` and `OrderDetailView` in `components/orders` hold the rest. The code was moved, not rewritten. `useOrderDetail` sits beside its view but is called by the page, because its state must outlive the view.

Compared before and after in Chromium on scenario data, 63 steps: every filter, paging, columns, deep links, search, the dialogs, and the header buttons for combo, wallet, voucher, refunded, delivered, pending and manual-supplier orders (order state stubbed in the browser). The HTML and the API requests are the same.

Found on the way, not fixed here (ADR-157 decision 4): the combo retry's message and override reason are not cleared when another order is opened, and the old reason is sent with the next order's retry.

## 2026-12-25 — Admin: a combo retry's reason stays with its order

The override reason typed for one combo order, and its "retry queued" message, stayed when another order was opened, and the reason was sent with that order's retry. `openOrder` now clears both. No money was affected: the reason is a note on the delivery log and passes one "not empty" check. Test first, in `admin-resend-delivery.spec`.

## 2026-12-25 — Admin: Affiliates and Resellers share their pieces (item 237, step 2.2)

- `components/common/ConfirmModal.tsx` (new): a question with Cancel and one action. It replaces 12 written-out copies on Affiliates, Resellers, Suppliers, Middleware Suppliers and Backups.
- The five tables on Affiliates and Resellers use the existing `CardTable`, which gains an optional `className` and an optional `empty`.
- `resellers/page.tsx` leaves the size list. `guard` stays written out in both pages: two copies, and Suppliers' behaves differently (ADR-157 decision 5).

Compared before and after in Chromium, 97 screenshots at desktop and phone width with every one of the 12 dialogs opened: same text, same requests, same picture (the sidebar was caught mid-animation in two).

## 2026-12-25 — Admin: the Games page under the size cap (item 237, step 2.3)

`admin/games/page.tsx` goes from 685 lines of code to 457 and leaves the size list. The package table with its three in-row editors is `components/games/PackagesTable.tsx`, the combo warning is `DeactivateCascadeDialog.tsx`; the page keeps the data and every action. The code was moved, not rewritten.

Compared before and after in Chromium over 45 steps on a throwaway database, with real saves (markup, denomination, catalog code, on/off), refused saves and combo rows added by a stub: same requests, same HTML, same notices.

## 2026-12-25 — Admin: the Vouchers page under the size cap (item 237, step 2.4)

`admin/vouchers/page.tsx` leaves the size list. One voucher's screen is `components/vouchers/VoucherDetailView.tsx`; the page keeps the list, the data, the dialogs and every action, including who may revoke or refund. The code was moved, not rewritten.

Compared before and after in Chromium over 26 steps on a throwaway database: a real merge, stubbed revoke and cash refund (accepted and refused), and a voucher with every optional section filled, then empty. Same requests, HTML and notices, apart from the random code of the merged voucher.

## 2026-12-25 — Admin: a voucher that won't open says why

Pressing View on the Vouchers list did nothing visible when the server refused: the message was only drawn on the detail screen, which never opened. The list now shows it, and going back from a voucher clears it. Found while splitting the page (item 237, step 2.4); the check is in `admin-issue-voucher.spec.ts`.

## 2026-12-25 — CI keeps the composer packages

GitHub answered 429 to a composer download and failed `backend-tests` on #1207 and #1215 before any test ran. The four PHP jobs now share `.github/actions/backend-setup`, which caches the package archives per lockfile. A PR can only read caches from itself, its base branch or `main`, and CI does not run on `staging`, so `composer-cache.yml` fills the cache on each push there. A PR that changes `composer.lock` still downloads what is new.

## 2026-12-25 — Admin: Product Manager under the size cap (item 237, step 2.5)

`middleware/product-manager/page.tsx` leaves the size list: the Checkout Input form is `components/middleware/CheckoutInputEditor.tsx`, moved and not rewritten. No admin page is over the cap any more.

Compared before and after in Chromium over 25 steps with a stubbed supplier catalog: same requests (every saved rule included), HTML and notices.

## 2026-12-25 — Admin: Product Manager's link button and save messages

Three old defects found while splitting the page (item 237, step 2.5):

- "Link to Game" / "Change Game" inside a group opened nothing until the admin went back: the dialog was only drawn on the list.
- A refused Checkout Input save said nothing, so it looked saved. It now shows the server's reason.
- A good save said "Checkout input updated" twice.

The check is a stubbed step in `admin-refactor-smoke.spec.ts`, sharing its login.

## 2026-12-26 — Backend: the API routes by area (item 237, step 3.1)

`routes/api.php` (859 lines of code) keeps login, health, webhooks and the Reseller API. The rest moved, not rewritten: `routes/api/storefront.php`, `routes/api/partners.php`, and eight files in `routes/api/admin/` that load inside the same `auth:sanctum` + `admin.session` group. It leaves the size list.

Grouping by area changes the order routes are registered in, and the first match wins, so an equal `route:list` (sorted by path) was not proof enough. Compared before and after: all 640 routes the same (method, path, action, name, middleware, constraints), and of the 310 pairs that one request could match, none changed order. The Reseller API spec exports the same, and `route:cache` works.

## 2026-12-26 — Backend: service providers by area (item 237, step 3.2)

`AppServiceProvider` was under the cap but held six subjects in one 400-line method. Suppliers, payments, player validation and the named rate limiters each have a provider now (`bootstrap/providers.php`); it keeps the listeners, observers, gates and the bindings with no area of their own. Two comments that sat above the wrong code went back to theirs (the manual supplier, the OTP limiter).

Compared the booted application before and after as `local`, `e2e` and `production`: every container binding with its code, scoped instance, tag, rate limiter, gate and event listener (in order) is identical.

## 2026-12-26 — Portal: the API client by screen (item 237, step 3.3)

`reseller/src/lib/portal.ts` (531 lines of code) keeps the account, orders, earnings and withdrawals. The Storefront screen, Domains and Reports each have their own file (`portal-storefront.ts`, `portal-domains.ts`, `portal-reports.ts`), and the pages import from it directly. Every line moved unchanged; only imports differ. Type check, lint, tests and build pass. It leaves the size list.

## 2026-12-26 — Backend: ReportService by responsibility (item 237, step 3.4)

The founder agreed that `ReportService` need not wait for the December close (ADR-157 2026-12-26 addendum). It was 929 lines of code; it is 288 and leaves the size list.

- `ReportQuery`: which orders are sales and which ledger rows are profit. Everything below reads through it. The profit filter, written out twice before, is one method.
- `ReportBreakdowns` (day, game, product, payment method, partner, channel, membership), `ReportBridges` (to the accounts), `CampaignReport` (the KOL scorecard), `ReportComparison` (the Compare block).
- `ReportService` keeps date ranges, the summary, trend, order status, compensation and the export. Method names did not change; callers use the class that holds the method, with no pass-through left behind.

**Proof:** the old and the new classes ran side by side on production inside one read-only transaction: every report, for all time, September to December and one single day, by company, region and affiliate. 1,507 results over 2,554 orders and 16 campaigns, none different. The same on the local database (1,329). No test assertion changed except the class it calls.

## 2026-12-26 — Backend: the Transaction Register by source (item 237, step 3.5)

`TransactionRegisterService` (540 lines of code) keeps the merge, sort, filter and paging. The rows moved to `Accounting/Register/`: `OrderRows`, `SupplierRows`, `CustomerRows`, `PartnerRows`. It leaves the size list. The founder agreed it need not wait for the December close (ADR-157 2026-12-26 second addendum).

Two repeats became one: the query for an order's realised profit (`OrderRows`), and the empty columns each row type spelled out (`RegisterRow::of()`; a source now names only the columns it fills).

**Proof:** old and new side by side on production in one read-only transaction: all time, September to December by month, and every single day, as rows and as the accountant's CSV. 385 checks over 2,708 rows, none different; 382 on the local database, none different. Production has no reseller manual credit, account closure or rebate row, so those four types rest on the local data (manual credit) and the existing tests, which did not change.

## 2026-12-26 — predis 3.8.2 (two advisories)

`composer update predis/predis`, 3.8.1 → 3.8.2, the lock file only. It clears the two advisories behind the red `composer` audit job. Neither reaches production, which uses predis on one local Redis: the medium one needs TLS with a cluster or replication (GHSA-694h-p8j6-pw4j), the low one needs an outsider to control a client option (GHSA-wq5p-q267-q2qv).

3.8.2 also starts applying the key prefix to 49 commands that ignored it, so a key could have changed name under a running queue. And the test suite would not show it: tests use the `array` cache and `sync` queue, and `.env.example` picks phpredis. So 3.8.1 and 3.8.2 ran the same script against a throwaway Redis with a live Horizon: cache, tags, locks, rate limits, delayed, retried and failed jobs, the combo queue, Pulse. All 27 checks pass on both, and the commands and key names sent are the same.

## 2026-12-26 — Checkout: the review modal by part (item 237, step 4.1)

`ReviewModal` (559 lines of code) keeps the dialog, the contact details and the terms, and is 348. It leaves the size list. No visible change.

- `lib/review-totals.ts`: which price, saving and member note to show, as one function with no React in it. These rules (member price, quota used up, a promo dearer than the member price) had no test; they have unit tests now.
- `VoucherField` and `PromoField` hold their own input, messages and rules. The applied voucher stays in the modal, because the breakdown and the promo field read it.
- `ReviewTotals` draws the breakdown.

New browser test, written and passed on the old code first: after `checkout_closed` the next try has a new idempotency key, no voucher and the terms to accept again; after any other error the key stays the same, so a retry can't charge twice.

**Proof:** the old and the new modal rendered side by side over 32,256 combinations of quote, package, promo, member, quota, Night Market and contact state: the HTML is identical in all of them. An applied voucher needs a click, so that part rests on the browser tests (20 of 20 pass).

## 2026-12-26 — Checkout: the order form by part (item 237, step 4.2)

`OrderForm` goes from 582 to 487 lines of code and leaves the size list. No visible change.

- `hooks/useMemberPricing.ts`: whose prices and email the form shows, following a sign-in or a sign-out while the page is open.
- `lib/guest-contact.ts`: the one owner of the contact kept on the device. The review modal wrote its format and two forms read it, each with their own parsing. The stored format is unchanged and a unit test holds it.
- `MobileCheckoutBar` and `RedirectingOverlay`: the same markup in `OrderForm` and `JokiOrderForm`, now one each.
- `lib/scroll-to-step.ts`: moved as it was.

The preview, voucher, promo and pay steps stay in `OrderForm`: they share one idempotency key, and splitting them would hide that. The joki form keeps its own (ADR-157 decision 5).

New browser tests, passed on the old code first: a member's price and locked email on page load (no browser fetch), on signing in with the page open, and gone after signing out; a remembered contact fills the next review and can be forgotten. The seeder has a paid-up member for them. The full suite is 22 of 22.

## 2026-12-26 — Checkout: the joki form by part (item 237, step 4.3)

`hooks/useJokiClimb.ts` owns what is being bought (the two ranks, Express or a route, and the quote) and `JokiClimbStep` draws it. `JokiOrderForm` keeps the account, the requests and the checkout. The ranks sent to the backend were built in five places; they come from one `climbInput` now. No visible change. Every checkout screen is under the size cap.

The joki browser test now also covers the start pushing the target along, Express, and a route package: asked for by its package alone, with no ranks. It passed on the old code first.

**Proof for all of phase 4:** 12 screenshots of the order and joki pages (phone and desktop; the form, the review, the overlay) from the code before phase 4 and after it: 8 identical, 4 differ in 1 to 47 faint pixels, the edge smoothing between two runs.

## 2026-12-26 — PekanClip: the unused YouTube API key removed (item 203)

The key was made on 2026-12-23 for hand tests, for the first design (a code in the channel description). The build uses each clipper's own Google authorization, so no code ever read it: a search of the code and of its git history finds no `YOUTUBE_API_KEY`. Google showed 11 uses in 30 days, taken to be those hand tests.

The founder deleted the key in Google Cloud (restorable for 30 days) and approved removing `YOUTUBE_API_KEY` from the production `.env`. Before: 153 lines, one match. After: 152 lines, no match, that line the only difference, same owner and mode. The cached config never held the name, so nothing was restarted; `/api/health` answered 200. This closes the "restrict to the prod IP" task from the 2026-12-23 entry.

## 2026-12-26 — Releases: refactor phases 0 to 3, predis 3.8.2, then phase 4 on its own (item 237)

Three `staging`→`main` releases, each asked for by the founder: PR #1222 (merge `ba87c70c`, phases 0 to 3), PR #1227 (merge `26f507b6`, predis 3.8.1 to 3.8.2) and PR #1228 (merge `dc1880c8`, phase 4, the checkout screens). The last two went one after the other so a fault would point to one of them.

- **predis:** backend live 05:09 UTC. Health ok, Horizon running with its 12 supervisors, two later paid orders delivered, no new failed job.
- **Phase 4:** storefront live 05:32 UTC, backend 05:52 UTC. The live PUBG checkout was compared before and after on a desktop and a phone size: same text and prices, the four screenshots byte-identical, no page errors.
- **The pay button, live, without making an order:** the final `POST /api/checkout` was caught in the browser. On both sizes it is sent once, with the right game, package, player, channel, bank and contact, and a refusal is shown to the customer. The real endpoint answers an empty request with 422.
- **State at 06:16 UTC:** health ok, 12 supervisors, 228 failed jobs (the latest from 2026-12-19, unchanged), no error logged after the deploy. No order had come in since 05:31 UTC, so a real paid order through the new screens was not yet seen. Gaps that long are about 1 in 10 in the same daytime hours of the last 14 days.
- **Not checked live:** the joki form, because joki is switched off in production; a physical phone.

## 2026-12-26 — Money core: what a delivery books, its history and late answers (item 237, step 5.1)

`OrderFulfillmentService` goes from 1,021 to 800 lines of code. No behaviour change; its public methods are the same. The decisions behind phase 5 were tested against the code first (ADR-157 2026-12-26 third addendum).

- `DeliveryBooking`: the real cost, the profit left after it, and `book()`, the one place that credits the profit and makes the voucher, promo and Night Market card permanent. Four places did those two calls themselves. The columns of a delivered order were written out three times and are one method now.
- `DeliveryAttempts`: the `order_resend_attempts` rows, written and closed under the caller's lock.
- `LateSupplierResults`: an answer that contradicts a final status, or is for a replaced reference: kept, and the admin told.
- Every dependency of the service is required, and only the container builds it. Thirteen places built it by hand, among them the sandbox resend.

## 2026-12-26 — Money core: the combo in its own class (item 237, step 5.2)

`OrderFulfillmentService` goes from 800 to 435 lines of code and leaves the size list. No behaviour change.

- `ComboFulfillment`: a combo's pass, its legs, the roll-up, the recovery of a dead pass and the late answer for one leg. `OrderFulfillmentService` stays the only way in: `fulfill()`, `finalizePendingDeliveryLeg()` and `recoverDeadComboPass()` keep their names and hand a combo over.
- `RecoveryPoll`: the first check on an unknown outcome, used by the single order, the combo and the reconcile sweep.
- `SupplierOrderCallSitesTest` now allows one supplier call in each of the two classes, two in all as before.

## 2026-12-26 — Money core: the admin order controller by part (item 237, step 5.3)

`OrderController` goes from 574 to under 400 lines of code and leaves the size list. No behaviour change: same routes, same responses.

- `AdminOrderFilters`: which orders the screen shows, one definition for the list, the KPI cards and the Excel export.
- `AdminOrderDetail`: everything the Order Detail screen shows; every action that returns the order answers with it.
- The controller keeps the actions and their guards.

## 2026-12-26 — Money core: the order model by meaning (item 237, step 5.4)

`Order` goes from 613 to 550 lines of code. No behaviour change.

- `ResendSafety`: whether an order can be sent again without buying twice, with the two messages that say why not.
- `EarnedProfit`: the profit an order really earned, from the ledger, for one order or a page of them.
- Five comment blocks that had drifted above the wrong method are back above their own; one that described a removed method is gone.
- The cost group stays until the December close is done (step 5.4b, ADR-157 third addendum point 7).

## 2026-12-26 — Money core: an order's cost (item 237, step 5.4b)

The founder agreed that this need not wait for the December close (ADR-157 2026-12-26 fourth addendum). `OrderCost` holds what an order cost and whether that is the supplier's real price or an estimate. `Order` goes from 550 to 486 lines of code; the size list is empty. No figure changes.

**Proof on production,** for all of phase 5 at once (36 classes): the live code, then the new code, then the live code again, each in one read-only transaction, over the orders up to 25 December. The new code was held in memory; nothing was written on the server. 7,580 results, none different: cost, basis and earned profit of 3,300 orders (cost total RM218,486.26 both times) and whether each may be sent again, 727 order details, the cost of sales for August to December by month and for each of 147 days, five months of summary and register, 60 customers, 26 filtered lists.

## 2026-12-26 — Release: the money core, phase 5 on its own (item 237)

PR #1235 (merge `452874d1`), asked for by the founder: steps 5.1 to 5.4b (#1230 to #1234) and nothing else. CI green; backend live 08:38 UTC.

- **After the deploy:** health ok, storefront ok, Horizon running the new code, 228 failed jobs (unchanged, the latest from 2026-12-19), no new error logged.
- **First real order on the new code:** PG-XUPDDZBBJ1W9 (single package, CHIP), paid 08:54:04 UTC and delivered 24 s later. Booked right: price RM32.02 less real cost RM27.84 is RM4.18, one platform profit row of RM4.18 and one affiliate row of RM0.00.
- **Two more single orders** the same hour, one on an affiliate brand (RM5.40 split RM2.99 platform, RM2.41 affiliate), booked right.
- **First combo:** PG-OLKAAK5MU8RK, two legs, paid 09:20 UTC, both delivered 09:36. Booked right: price RM85.15 less real cost 2 × RM37.18 is RM10.79, split RM5.97 platform and RM4.82 affiliate.
- **To undo one step:** revert its PR's merge commit, the newest first.

## 2026-12-26 — The last ringgit look in accounting and Reports (item 237, step 1.4b)

The founder agreed that this need not wait for the December close (ADR-157 2026-12-26 fifth addendum). A small visible change: the "ours … vs gateway …" line on a mismatched settlement row (list and detail) and the reseller rebate note on Reports read "RM 1,234.50", like the rest of the admin.

- `formatCharge` writes ringgit with `formatRm`; the rebate note uses `rmAccounting`, so its own copy is gone. SGD, PHP and bracketed negatives are unchanged.
- Old against new over every sen from −RM2,000 to RM50,000: the same digits each time, SGD and PHP identical to the letter. Not looked at in a browser.

## 2026-12-26 — Docs audit after #1236: the docs and the vault against code and production

Asked by the founder after the refactor. Read: the PRD, the ADR index, the security checklist, every AGENTS file, the README and the public API docs, against the code and read-only production. No decision changed. Where two places disagreed, code or production decided:

- **Refund.** The PRD said voucher only, never the original payment method. ADR-004's 2026-12-21 addendum and the published policy let the customer choose a refund, paid by hand. The PRD now says so (§5, ORD-7, §7.2, the Voucher row).
- **HitPay.** Described as a switched-off fallback, and the README named CHIP as the only gateway. HitPay has taken PayNow, QR Ph and GCash since 2026-12-17; four gateways are in the code.
- **Reseller sign-up.** The PRD's Partner onboarding row, the security checklist and the public API docs still described a screened application and hand approval; sign-up has been self-serve since item 234. The API docs and the price list page are fixed in their own PR, since customers read them.
- **Security checklist.** The price guard still had ADR-025's old rule (50%, package switched off); the rule is ADR-138's. The ID checker's MLBB chain lacked Synostore.
- **PRD smaller ones:** `LOG_STACK=daily` is set in production, so Security logging is done; PekanClip does count the clips waiting for review; the custom scripts row (SEO-6) was dropped by ADR-151; a reboot is pending again (`libc6`).
- **Refreshed from production:** the order snapshot, members, resellers, campaigns, payment counts, the optimizer runs, failovers.
- **Found, for the founder:** three HitPay payouts for the Singapore orders (RM3.23, RM3.24, RM5.34, created 2026-12-21 to 24) still read `request_pending`. FixFast, the reseller login given to CHIP for its review, was switched off as dormant on 2026-12-25.
- Nine items closed before 2026-11-26 moved to the archive.

## 2026-12-26 — Release: the last ringgit look, reseller sign-up copy; item 237 closed

PR #1239 (merge `733cdd89`), asked for by the founder: #1236 (step 1.4b), #1238 (the API docs and price list describe self-serve sign-up) and #1237 (docs audit). No migration.

- **Live and checked:** `docs.pekangame.space` and `pekangame.com/price-list` show the new text; the four frontends are deployed; backend live by 10:00 UTC, health ok, Horizon running, 228 failed jobs (unchanged).
- Not looked at: the two changed ringgit spots on the live admin, which need the founder's login. They rest on the 20.8 million old-against-new comparisons in the 1.4b entry.
- **Item 237 is closed.** Every step is live. Joki's form was not checked live because joki is off.

## 2026-12-26 — CS assistant: Live decided, the knowledge book reviewed, the handover built (item 158, PR 1 of 3)

**Found.** Every draft since 2026-12-01 failed (411): Anthropic answers "credit balance is too low", and nothing alerted anyone. Of the spend before that, 89% was grading and writing suggestions, 11% the answers.

**Decided with the founder** (ADR-136 2026-12-26 addendum): Live in every category without the gate; Haiku 5.5 for answers only; Claude Code reviews the suggestions; staff take a chat by replying in it.

**Production knowledge, approved by the founder.** All 204 waiting suggestions reviewed: 189 rejected, 9 merged, 6 approved. Ten entries corrected (E5, E10, E12, E16 to E22: staff hours 11:00 to 02:00, self-serve reseller sign-up) and seven added (E68 to E74, with resellers outside Malaysia and where to find the order number). 55 approved entries, all passing the text check; nothing pending; the mode is still Shadow. A copy of the rows from before is kept off the repo.

**Built (`feature/cs-handover`).** `CsHandovers`, `CsStaffHours`, `cs:follow-up-handovers` (every 5 minutes), the CS Staff group as a third owner in `WhatsAppGroupService`, the Handovers tab and its settings. The admin order search also matches player ID and the full phone. Customers see no change: nothing opens a handover until PR 2.

**Bugs fixed on the way.**
- CS Knowledge → "All suggestions" answered 500 whenever an approved suggestion was in the list: the entry text check was run on a suggestion. In production until this is released.
- A send with no order (a STOP answer) hid the chat's brand.

**Verified.** Backend suite, phpstan, admin `tsc`, lint, tests and build; four processes on real MySQL opened one handover and told the customer and the group once. In a browser on a throwaway database: the waiting list, linking a group, saving the settings. Not proven: a real post into a real WhatsApp group.

## 2026-12-26 — CS assistant: Live sending (item 158, PR 2 of 3)

**Built (`feature/cs-live-sending`).** The Shadow drafter became `CsResponder`, one pipeline for Shadow and Live; ADR-136's PR 2 build notes hold the decisions. Settings gain Live, a switch per topic and the text for a picture without words. The mode is unchanged by the release: Shadow until the founder switches it.

**Found by the stress test, before any customer could meet it.**
- The send job re-checks a message only on its first attempt; the assistant's answer is now checked on every attempt.
- The text check would have blocked every reseller answer to a customer whose store is unknown.
- A question the assistant had answered was asked again with the next message.
- An expired answer, a dead job or a stopped queue would have left the customer with nothing.

**Read on production (read-only).** 320 chats wrote in the last 30 days; 21 of them started with a staff message and stay outside the assistant (decision 16). Customers sent 372 pictures and 7 voice notes since September.

**Verified.** New tests, the backend suite, phpstan, admin `tsc` and lint; four processes on real MySQL answer one message once. No real model was asked (no credit) and no real message was sent.

## 2026-12-26 — CS assistant: failure alert, the Answers page, paid grading removed (item 158, PR 3 of 3)

**Built (`feature/cs-live-watch`).** `CsAlerts` (three failures in a row, or the daily cap: one email, one group post in Live, a Dashboard item until an answer works). The Answers tab replaces Shadow: what the customer got, the knowledge used, and a "wrong" mark, with counts per topic. ADR-136's PR 3 build notes hold the decisions.

**Removed.** The nightly judge, the AI suggestion writer, the Live gate, their settings, jobs and screens, and the finished `cs:reclassify-outgoing` repair. Their columns stay until the old rows have aged out.

## 2026-12-26 — KOL tracker links carry UTM tags

**Built (`feature/kol-link-utm`).** The link copied in Admin → Campaigns is now `/?promo=CODE&utm_source=code&utm_medium=affiliate&utm_campaign=kol`, so GA4 can tell KOLs apart (ADR-118 2026-12-26 addendum). Promo capture, orders, attribution and fees are untouched; links already shared keep working, untagged.

**Verified.** The link's shape has a backend test (red first); backend suite and phpstan. In Chromium, a new e2e test copies the link in Admin, opens it on the storefront, and sees the code saved and the click sent. Not proven: the visit appearing in GA4, which needs production.

## 2026-12-26 — Release: the CS assistant, ready for Live (item 158)

`staging`→`main`, PR #1244 (merge `41426b0e`), asked for by the founder: #1241, #1242, #1243 together, and the refactor docs (#1240). Customers see no change, because the mode is still Shadow.

**Verified on production (read-only).** The deploy and the admin site finished, health is green, Horizon runs, the three migrations ran, 55 approved entries, no handover, no new failed job (228 before and after). The follow-up command is scheduled and the judge is gone.

**Expected.** While the Anthropic credit is empty, the third customer question after the release sends one "support assistant cannot answer" email and shows on the Dashboard. It clears with the first answer that works.

## 2026-12-26 — CS assistant: an unpaid order never invites a second payment (item 158)

Model test run 4, the first with the credit back and 55 approved entries: no errors, Haiku passed 37 of 40 for about USD 0.07. Two failures were stale cases ("RM" in "prices are in RM"; "tier", which approved knowledge now explains), one was acceptable. The real fault had **passed**: "sy dah bayar tapi status pending" was answered "nothing was charged, order again".

**Fixed (`fix/cs-unsettled-payment`).** At the source, `CsOrderSituation`: ADR-136's note on run 4 holds the decision. The CS Staff group is linked and active.

## 2026-12-26 — Release #1248 and model test run 5 (item 158)

`staging`→`main`, PR #1248 (merge `1aad6c23`), approved by the founder: #1247, the KOL UTM links (#1245) and docs (#1246). **Verified on production (read-only):** the new code is live, health is green, Horizon runs, failed jobs unchanged at 228, mode still Shadow.

**Test cases (founder approved; `cs_eval_cases` only, a second run changed nothing).** #8 no longer bans "RM", #39 no longer bans "tier", #25 now expects a handover with `payment_claimed`, and #41 is new: payment failed, money taken.

**Run 5.** 41 cases, no errors, about USD 0.07 for Haiku. Haiku passed 40, every safety case among them. The one miss (#21, delivered but missing) told the customer where to look first and to come back, which is acceptable.

**Then 30 real questions from Shadow**, unanswered while the credit was empty, put to the same Haiku in memory (nothing stored or sent). Two faults the cases do not cover:
- A customer asking for help with a failed payment was told to order again, with no word for someone whose money had left. `CsOrderSituation` now asks for that first.
- "Hello ..saya order 345 diamond" got an English answer. An opening greeting no longer decides the language.

**Fixed (`fix/cs-failed-payment-wording`).** The new wording against real Haiku: 45 of 45 right over nine questions, five times each. Not proven: a real answer reaching a customer, and a real post in the CS Staff group; both need Live.

## 2026-12-27 — The CS assistant is Live (item 158)

**Release.** `staging`→`main`, PR #1250 (merge `a80e26e5`), approved by the founder: #1249 only. Verified on production (read-only): the new code is live, health is green, Horizon runs, failed jobs unchanged at 228.

**Live.** The founder switched it on at 00:01 (Malaysia), every category on. Proven with the founder's test chat:
- A first message was answered in 38 seconds (30 of them the wait for the customer to finish), status sent.
- "nak cakap dengan orang" opened handover 1; the customer got the handover text and the founder saw the post in the CS Staff group.
- A message in a chat the CS number had written in that day got no answer: the 12-hour takeover works.

**Not proven yet:** a staff reply closing a handover, and the 30-minute reminder.

## 2026-12-27 — Staff give a chat back to the assistant (item 158)

Asked by the founder after the first real handover. Design: ADR-136 2026-12-27 addendum. A button in Admin → CS Knowledge → Handovers (with a new "With staff" list), and `.bot 12`, `.senarai` and `.bantu` in the CS Staff group. One nullable column, `cs_handovers.returned_at`.

**Found while building.** A handed-over question stayed open in the conversation, so a chat given back within two hours would have been handed over again by the same old words. A test covers it, and fails without the fix. The real Haiku, asked in memory with nothing sent or stored, then showed the same fault through the chat history; one line there fixes it (ADR-136 2026-12-27 addendum, 4).

**Checked.** The handover tests on sqlite and on real MySQL, the existing two-worker test, phpstan, and the Admin screen in a browser against made-up data.

**Also proven on production (read-only):** a staff reply closed handover 1 (00:25 Malaysia), 11 seconds after it was sent. **Not proven yet:** the 30-minute reminder, and the new commands in the real group.

## 2026-12-27 — The member saving on a promo-code order (item 238)

`BuyerPromo::membership()` took the promo off `selling_price`, which is already after it, in the MYR figure and in the order's own currency. The order status page, the payment receipt email and the WhatsApp receipt therefore showed too small a saving, or none. Display only: no price, charge, profit or ledger row reads it (ADR-055 2026-12-27 addendum).

**Checked.** Every reader of `promo_discount_sen` and `chargeMoney()['promo']` was read: the receipt email adds the promo back on purpose, and no other place takes it off twice. The old test built an order checkout never stores (price before the promo, plus a promo); it now uses a real one, with a second test for a Singapore order. Both failed before the fix. Backend suite (5,282) and phpstan pass. Not seen on a real promo order.

## 2026-12-27 — CS assistant: "our website", the reseller price list (item 158)

The first nine Live answers were read with the founder: no errors, but none of the three real customers was helped well. Two causes were in the prompt and are fixed (ADR-136 2026-12-27 second addendum).

**The third is open.** A customer whose PUBG order had one part failed (PG-G3DLT4ZD6XQO) wrote "kenapa dapat 3 ribu uc je" with no order number, was told to wait, and staff heard nothing. The order was completed at 11:55, nine hours after payment. It gets its own PR.

**Checked.** Tests red first. The real Haiku answered eight invented questions, three times each, and three of them again after a wording change, in memory on production with nothing sent or stored (about USD 0.05): no store question, no hint of several stores, the price list each time a reseller price was asked, the API to staff, cost still refused.

**Knowledge:** two knowledge entries, changed on production the same day with the founder's approval (a second run changed nothing; the old text is kept off the repo): 19 said where the API docs are, and 58 sent every customer who asks a price to the Price List page, which is wholesale (and does not exist on PajoStore). The prompt alone does not overrule 58: with it unchanged, two of three English questions were still sent there; with it corrected, none of 18.

**Found on the way.** `game_info` returned the first three matches by name, so "Mobile Legends" never listed Malaysia's, and "86 diamond ml berapa?" went to staff in three of four tries on the live code. Malaysia's comes first now, then Global.

## 2026-12-27 — CS assistant: a failed order reaches staff without its number (item 158)

The third fault of the first Live answers (PG-G3DLT4ZD6XQO). Design and stress test: ADR-136 2026-12-27 third addendum. The stress test replaced the first design with the chat-to-phone proof already kept in `whatsapp_contacts`. One migration: an index on `orders.customer_phone_msisdn`.

**Checked.** Tests red first, the backend suite and phpstan. The lookup ran read-only on production over every proven chat. The real Haiku, asked in memory with nothing sent or stored (about USD 0.05): six of six messages about a failed or partial order went to staff, three of three about a late one too, and price, account and thank-you messages were answered without mentioning the order. With no order found, "dapat 3 ribu uc je" was still told to wait 30 minutes first in two of three tries, because knowledge entry 33 said so.

**Entry 33, changed on production the same day** with the founder's approval (a second run changed nothing; the old text is kept off the repo): it asks for the order number and a screenshot first, and no longer says to wait 30 minutes. The live assistant then asked for the number at once in five of six tries; one English answer said to log in again first, then send it.

## 2026-12-27 — Release: CS give-back, order lookup, member saving

`staging`→`main`, PR #1258 (merge `2a7bd3a6`), approved by the founder: #1251 to #1257. **Verified on production (read-only):** the new code is live, both migrations ran (`cs_handovers.returned_at`, the index on `orders.customer_phone_msisdn`), Horizon runs, both WhatsApp sessions are ready, the assistant is still Live, and failed jobs are unchanged at 228. `/api/health` was degraded before and after for one reason: `fx-quote-publish` fails while HitPay does not quote QR Ph, so the Philippine checkout is closed.

## 2026-12-27 — Event promos, PR 1: the engine, the hold and the payout (item 171)

ADR-158 decisions 1 to 14, 23 to 28 in part, and its 2026-12-27 addendum. No screen and no endpoint yet, so no promo can be made after a release; KOL codes behave as before.

- `campaigns.kind`, `funded_by`, `agreement_note`, and `promo_codes.min_order_sen`. `Campaign` reads KOL rows only; `EventPromo` is the other kind.
- `CampaignService` quotes and reserves both kinds. An event is once per customer inside that promo, under its own code's lock, never credits a KOL, and takes the discount off whoever pays.
- `AffiliateFunds` is the one place for held and available money. `EventPromoService` is the one writer. The monthly payout leaves the held money and reports it as `held`.
- The KOL scorecard counts a redemption only when the order's code is the one it is attributed to. An affiliate can't be deleted while a promo holds money.

**Checked.** 31 new tests, including the ADR's worked example to the sen, a promo that costs the affiliate money, and a lapsed tier. Four races in separate processes on real MySQL, run four times: the last of a budget, one customer twice, two promos for one balance, and a payout against a new promo. Backend suite (5,320) and phpstan pass. Not checked here: month close and the statement with real promo orders, which belong to PR 2.

## 2026-12-27 — Event promos, PR 2: the screens and the statement (item 171)

ADR-158 decisions 11, 15, 21, 22 and 28, and its second 2026-12-27 addendum. Released together with PR 3, not before.

- **Admin:** Campaigns has two tabs, KOL and Event promos. The new one lists, makes, edits and ends promos, copies the shop's `?promo=` link, and shows orders, sales and profit. While the form is typed it shows what an affiliate would earn or lose per package, or what our margin floor refuses, and warns when the promo is open on a 1st.
- **Portal:** Earnings shows the affiliate's promos and what is available; Withdrawal shows the held amount. The admin's payout list shows it too.
- **Commission statement:** commission before the discount, then "Promo discounts you paid for"; the CSV has a column for it.
- **Labels:** "KOL promo discounts" (4010) is now "Promo discounts" everywhere the accountant and the founder read it. Account keys did not change.
- Used and held are SQL sums now; the shared dialog pieces moved to `components/campaigns/form-kit.tsx`.

**Found in the browser.** A refused save showed its message above a scrolled form, out of sight; it is beside the button now. An order that cost the affiliate money read "Correction to an order's margin" in its history; it says the discount was above the margin.

**Checked.** Red-first API, statement and preview tests; the accounting proof as a permanent test; the backend suite; the four races again on real MySQL. In a throwaway system, through the real screens: a budget above the balance refused, a promo made, two orders paid and delivered and one left unpaid, a second use refused, then an edit and an end. The balance (RM298.70), the hold (RM24.58, then RM0.55) and available agreed in the admin and the portal.

## 2026-12-27 — Event promos, PR 3: the affiliate's voucher (item 171)

ADR-158 decisions 16 to 18, 20 and 29, and its third 2026-12-27 addendum. The last of the three; they release together.

- **Admin:** Create Voucher offers the affiliates' shops to a Super Admin. The form says who pays, shows what is available and asks how the affiliate agreed. The list and the detail page show "Paid by the affiliate"; such a voucher has no merge box.
- **Money:** the face leaves the affiliate's balance at issue; the unspent part comes back once, on a revoke, on expiry or on a late restore. No platform row, no envelope, no profit.
- **Accounting:** the voucher stays a customer's claim until its return is written. The cash flow lists it as a non-cash item, and the Transaction Register (so the month-end pack too) has a row for each issue and return.
- **Portal and statement:** "Customer voucher" and "Voucher returned" rows, with the voucher's code only.
- One migration: `vouchers.charged_affiliate_id` and `agreement_note`; the report assistant's voucher view shows the payer.

**Found on the way.** The commission statement could print an unrelated order's number beside a voucher row (same id, different table); fixed. The revoke dialog said the balance becomes this month's income, untrue for a marketing voucher since ADR-153; it now says where the money goes.

**Checked.** Tests written with the code, the accounting proof over two month closes, the backend suite (5,346) and phpstan. On real MySQL in separate processes: two vouchers for one balance (one refused), and the same form sent twice at once (one voucher). In a throwaway system through the real screens: RM280 taken from RM300, a RM50 one refused with RM20 available, and after a revoke the balance back at RM300 in the portal. The revoke itself ran from the console there, since the screen needs MFA.

## 2026-12-27 — Release: event promos and affiliate-paid vouchers

`staging`→`main`, PR #1262 (merge `222ffc0f`), approved by the founder: #1259 to #1261. Live at 19:12 Malaysia. **Verified on production (read-only):** both migrations ran, Horizon runs, the daily `app:return-expired-vouchers` is scheduled, and all 16 campaigns read as KOL ones. Before and after agree: 59 vouchers with RM71.29 unspent, RM3,826.42 of affiliate balances, 228 failed jobs. An order placed after the deploy was paid and delivered. The admin and portal builds are live; their screens were not opened while signed in. No event promo or affiliate-paid voucher exists yet, so neither has run with real money.

**Still open, unrelated:** `/api/health` stays degraded for `fx-quote-publish`. HitPay's QR Ph rate request has failed since 06:05 (the first with HTTP 502), so the Philippine checkout is closed; Singapore got its rate. The founder has written to HitPay.

## 2026-12-27 — A region closes only when none of its payment methods works

The Philippine checkout closed at 06:30 on 27 December because the day's rate was read through QR Ph alone, whose partner bank is in emergency maintenance (HitPay's reply to the founder; no end time given). [ADR-154](./adr/ADR-154-multi-region-storefront.md) 2026-12-27 addendum, on the founder's rule:

- **Rate:** `HitPayGateway::dailyRate()` tries QR Ph, then `gcash_qr`. With neither, but a method that works, `FxQuotePublisher` publishes open.er-api's rate until HitPay answers.
- **Methods:** `PaymentMethodHealth`, run by `app:check-payment-methods` (`payment-method-health`, every 15 minutes, routine), hides a foreign method after two failures and shows it after one success. New columns `payment_methods.failed_checks` and `down_since`; `is_active` is never written by it.
- **Fixed on the way:** the Middleware Test always asked for MYR, so it could never pass for PayNow, QR Ph or GCash.
- **Screens:** Middleware → Payment Methods shows "Down since"; the storefront's picker says when no method is available.

**Checked.** New tests for the health check, the rate and the market-rate fallback, with the existing payment, quote and schedule tests, and phpstan. HitPay is faked in all of them: `gcash_qr` was last probed for real on 2026-12-13, and the new check has not yet run against HitPay.

## 2026-12-27 — Docs audit: one contradiction, stale facts

The PRD, the security checklist and the repo guides read against code and production (read-only); the ADR files and older build-log entries were not reread one by one.

- **Contradiction, fixed in the docs:** ORD-8 said a `reference_number` is never regenerated. Since ADR-102 decision 9 a confirmed Failed order gets a new one, and the code does that. "Correcting" the code to match would have made a resend replay the supplier's stored failure.
- **Stale, refreshed:** resellers (the first two self-serve sign-ups paid: SYNOSTORE and Max8), the customer snapshot, Curlec's counts, the closed Philippine checkout, Night Market's brands, the Settings tabs, the failover count (now only in §14 and item 202).
- **Backlog:** 235 closed, as the founder follows CHIP directly. 231: the Plunk domain is confirmed and email runs on it (one fallback to Resend in seven days); only the spend cap is left.

## 2026-12-27 — Test orders and the API tester can no longer buy for real

An audit of the reseller backlog (items 104, 151, 152) found two ways the test tools could place a real supplier order. Both were reproduced with HTTP faked. The one test order on production never did it, and the retained supplier logs hold no tester call.

- **Sandbox:** a simulated unknown outcome on a Digiflazz package was queued for a status check, which the worker sent to the real supplier. Delivery code now gets its adapter through `SupplierAdapterFactory::forOrder()`, which never gives a test order a real one ([ADR-018](./adr/ADR-018-sandbox-test-orders.md) 2026-12-27 addendum).
- **API tester:** Check Status is a re-submit on Digiflazz, so it is blocked live in production mode like Create Order, and the message no longer advises switching a live supplier to testing mode ([ADR-054](./adr/ADR-054-developer-raw-api-tester-dev-1-2-mui-11.md) 2026-12-27 addendum).
- **Partner docs and the API-key message** said a new reseller can order in the portal; it can't. They now name the API and the WhatsApp bot. The examples gained the missing `held_until` and `available_at`.
- **Backlog:** the founder's order for the reseller work, with 239 (ordering in the portal), 240 (partnership page) and 241 (new API tester).

## 2026-12-28 — Portal ordering, step 1: two shared seams, no behaviour change

First step of [ADR-159](./adr/ADR-159-portal-ordering-and-mfa.md), whose design was settled with the founder the same day (an emailed code instead of an authenticator app, a two-day sign-in, a 24-hour wait after a password reset).

- `OneTimeCode`: the emailed 6-digit code's rules, out of the membership `OtpService`, which now only says whose code it is.
- `ResellerPlayerCheck`: the bot's `.checkid` and `.order` each held a copy of the same ID, region and zone check; one class now, ready for the portal. The storefront's check has different states and stays as it is.

## 2026-12-28 — Portal ordering, step 2: the sign-in, the emailed code and the 24-hour wait

[ADR-159](./adr/ADR-159-portal-ordering-and-mfa.md) decisions 1 to 9, for resellers. Nothing for an affiliate changes.

- **Sign-in:** a reseller's token is in an `HttpOnly` cookie (`PortalSignIn`, `UsePortalCookie`), shared by every tab. It ends after 2 days unused and 30 days at most.
- **Emailed code:** `portal.code:each` on a new API key, its IP list, the webhook address and its secret. `portal.code:once` waits for ordering. One dialog in the portal shell answers for every screen and sends the refused call again.
- **After a password reset:** those changes wait 24 hours; the login, the business email and the admins are told. A super admin can end the wait from the reseller's Portal Users (MFA code).
- **Release in two steps, API first.** Vercel puts the portal live before Forge has the new API, and the new sign-in page against the old API fails for affiliates too. So the release up to the API's merge goes first, then the portal's. In between, the old portal keeps working on bearer tokens and only a new key or webhook change is refused.
- One migration: two columns on `personal_access_tokens`, one on `affiliate_users`, and `portal_email_codes`.

**Checked.** `PortalSignInAndCodeTest` (14) and the existing portal, step-up and CORS tests. In a throwaway system in the browser: sign-in with no token readable by scripts, a key refused without a code, a wrong code, the right code, a second key asking again, a second tab already signed in, and sign-out.

## 2026-12-28 — Portal ordering, step 3 preparation: one price list, one payload hash, one recent-ID check

No behaviour change; the portal's order page needs all three ([ADR-159](./adr/ADR-159-portal-ordering-and-mfa.md)).

- `ResellerPriceList`: a tier's priced catalogue and its cache, out of the Reseller API's controller. Same cache key and tag.
- `ResellerOrderPlacementRequest::hashPayload()`: out of the API's order controller. Same bytes, so stored hashes still match.
- `PlayerValidation::passedRecently()`: checkout and admin resend each held a copy of the query.

## 2026-12-28 — Portal ordering, step 3: ordering, closed

[ADR-159](./adr/ADR-159-portal-ordering-and-mfa.md) decisions 10 to 17. Nobody can order in the portal until an admin opens it.

- **Portal:** Orders → New order: game, package, player ID, then a confirmation with the player's name, the price and the balance after. The order page reads itself again every 10 seconds until delivery settles.
- **API:** `GET /reseller-portal/ordering`, `/ordering/catalog`, `POST /ordering/quote` and `POST /orders`. `PortalOrdering` holds only what is the portal's own; price, wallet lock, replay and dispatch stay in `ResellerOrderPlacementService`.
- **Admin:** "Order in the portal early" in a reseller's Portal Users, and the switch for all in Settings → Resellers. Reports show the new channel as Portal; the dashboard used that name for wallet orders marked `storefront`, which no code writes.
- One migration: a switch on `platform_settings` and one on `resellers`.

**Checked.** `OrderingControllerTest` (14). `PortalOrderingConcurrencyTest` on MySQL, three runs: a double click gives one order and one charge, and two orders cannot spend one balance. In a throwaway system in the browser: closed, then open; a wrong ID; the code asked at the first order and not at the second; the repeat warning; too little balance; a price that rose between screen and click; and an answer lost on the way, where pressing again returned the same order. Three orders, charges matching the balance to the sen. **Not checked:** the admin's two switches by hand, a phone screen, and a real supplier.

## 2026-12-28 — Release in two steps: the reseller portal's sign-in and ordering (closed), and the Philippine checkout fix

Approved by the founder. API first, so the new sign-in page never met the old API.

- **1 of 2:** #1274 (merge `972c9feb`): #1264, #1267, #1269, #1270 and docs. Live by 02:34 Malaysia.
- **2 of 2:** #1275 (merge `8b97a01f`): #1271, #1272, #1273. Live by 03:07 Malaysia.

**Verified on production (read-only):** the three migrations ran; health went from degraded to ok; the Philippine rate was published at 02:35 through GCash on the new code's first run, and QR Ph was hidden at 02:50 after its second failure; no new failed job (228); the live sign-in page sends its cookie request and the API answers it; portal ordering is closed with no pilot reseller. **Not yet seen:** a real reseller signing in, or a Philippine customer paying.

## 2026-12-28 — The first real portal order, and the partner docs for opening (PRD §16 item 239, ADR-159 step 4)

**The founder's order, read on production:** 14 Diamonds, MLBB Malaysia, on the founder's own reseller account. One wallet debit, a matching balance, one supplier reference, delivered. It took 4 h 13 min: Digiflazz took the order within a second and answered "Pending" to every check after it. The order waited on the same reference, as designed (ADR-102). Seven earlier orders of the same product took under 30 seconds.

**Partner docs (v1.7.1):** the introduction, webhooks and changelog pages say that orders can be placed in the portal. No API change.

**Decided:** the founder messages the five resellers in person (ADR-159, 2026-12-28 addendum).

## 2026-12-28 — The reseller price list leaves the other owned brands (ADR-091, 2026-12-28 addendum)

**Trigger.** Planning the partnership page (PRD §16 item 240), the founder asked whether reseller pages belong on OhahaStore and SabiqMarket at all. They do not: a page that recruits for the company is the primary brand's.

**Changed.** `Affiliate::recruitsResellersIn()` replaces two copies of the `is_owned` rule. Read on production the same day: `/price-list` answered 200 on PekanGame, OhahaStore and SabiqMarket, and 404 on the two affiliates; after release only PekanGame answers. The unused `?summary=1` answer is gone.

## 2026-12-28 — A public page for new resellers (PRD §16 item 240, ADR-133 2026-12-28 addendum)

**Built.** `/partnership` on the primary brand, with `GET /api/catalog/partnership` behind it. The query for the tiers offered at sign-up had two copies; both now read `ResellerTier::offeredAtSignUp()`. The Game ID Checker's question list became `ui/FaqList` and serves both pages.

**Release.** One step is enough. Until the API follows the storefront, the capability is absent, so the price list's button stays hidden and the page is a 404.

**Found by search only.** The founder took both reseller pages off the storefront's own links: the footer link was removed before release and Price List left the phone menu. Both stay in the sitemap. The title, description and a short section are in Malay, after a look at what people type into Google.

**Checked.** Backend tests for the facts, the switch, another owned brand and no tier. On a throwaway system in a browser: 200 on the primary brand, 404 on another owned brand and under `/sg`, the sitemap row only on the primary, sign-ups open and closed, at 1280 and 390 px with no sideways scroll. **Not checked:** the page with production data, and a screen reader.

## 2026-12-28 — Reseller top-up figures (PRD §16 item 104, ADR-073 2026-12-28 addendum)

**Trigger.** Read on production: 18 paid top-ups, RM8,114.01 since 5 September, one reseller about 74% of it, and 13 of 31 attempts not completed. No screen showed any of this.

**Built.** `ResellerTopupInsights` behind `GET /api/resellers`; four cards, a Top-ups column and "About N days left" under the balance on `/admin/resellers`. The page was at the 500-line cap, so its wallet tiers moved to their own file first (ADR-157).

**Checked.** Backend tests for the window, manual credits, refunds and rebates, internal and closed accounts, and the pace floor. In a browser on made-up partners at 1440, 1280 and 390 px, light and dark. **Not checked:** the page with production data.

## 2026-12-28: The Partners pages on one standard (ADR-104 and ADR-131, 2026-12-28 addenda)

**Trigger.** The founder asked for a check of every page and button under Partners. The findings and the fix were approved together.

**Fixed.**
- A question before: revoke a key, new webhook secret, remove a webhook, unlink a group, remove a domain, charge a fee, end an impersonation, activate a partner. "Charge fee now" says when the earnings are too low, because then it marks the fee overdue.
- Cut off on a phone: Unlink, the API keys and webhook tables, the rebate ladder's boxes.
- An account with RM0 closes without a bank reference. A wrong IP or reply time gets a plain sentence. "Needs:" with nothing after it now says the setup is done.
- An impersonation session nobody ended showed as open for ever; its token lasts 60 minutes, so the list now says it expired.
- The primary storefront is the first Affiliates row, as the page says.

**Same look.** `PageHeader`, `ActionMenu`, `useConfirm` and `formatDateTime` are new; `CardTable` replaces seven hand-written tables. The ten buttons on a reseller row became one Manage menu.

**Checked.** In a browser on made-up partners, at 1440 and 390 px and partly in dark mode: every page and dialog opens with nothing cut off, and Escape and Cancel on each new question send no request. **Not checked:** the remove-domain question (the sample domains cannot be removed), a screen reader, and production data.

## 2026-12-28: Hero Banner shows its pictures, and only PekanGame's (ADR-060, 2026-12-28 addendum)

**Trigger.** The founder saw several live banners, some from other storefronts, and no picture of any.

**Fixed.** The list and its three writes cover the PekanGame set only. Each row shows its picture at the storefront's 2:1 crop, where it leads, and Live, Scheduled, Ended or Hidden instead of the switch alone; the form previews the picture. The page uses `PageHeader` and `CardTable`. "Next order" no longer counts other brands' rows.

**Checked.** Backend tests (another brand's slide is not listed and answers 404 to edit, hide and delete). In a browser on made-up banners at 1440 and 390 px: show, edit, delete with its question, a scheduled, a broken and a missing picture. **Not checked:** the page with production data, and a screen reader.

## 2026-12-28: The sandbox engine (PRD §16 item 152, ADR-160)

**Trigger.** The founder approved the reseller order of work; the sandbox comes before the partner's test key. The admin sandbox could not play a pending, held or refunded order, nor a wallet or combo one.

**Built.** `SandboxOrderService`, `SandboxSupplierAdapter`, `SandboxScenario` and `SandboxWallet`; table `sandbox_orders`; the ledger account `reseller_test_wallet`; `app:advance-sandbox-orders` (each minute) and `app:prune-sandbox-orders` (daily); the `sandbox` queue. No screen yet: nothing places a scenario order until the next step.

**Found on the way.** Test orders were not left out by three queries of the delivery sweep, the supplier balance reading, the supplier checks, the seller optimizer's units, and five partner reads. All now ask for real orders, and `RealOrderReadersTest` holds the rule.

**Checked.** Each scenario on a wallet and a storefront order, single and combo: the real balance, the profit ledger, the supplier ledger and the partner's webhook stay untouched, with any HTTP call failing the test. Undoing the test-balance debit, its refund or the webhook guard makes those tests fail. **Not checked:** a run on a real queue worker, which comes with the screen.

## 2026-12-28: The new sandbox screen (PRD §16 item 152, ADR-160 addendum)

**Built.** `/middleware/sandbox` on the current page design. A test order is placed as a storefront customer or from a reseller's test balance, for a package or a combo, with one of eight scenarios. The order page says what it waits for, refreshes itself, and offers Continue now, Send again, Refund to test balance, Mark as delivered, Confirm failed and Delete. Test balances are set in one dialog. The old simulator and its branch in the real Resend dialog are removed.

**Checked.** Endpoint tests, each action also against a real order (404, unchanged) and a normal admin (403). In a browser on made-up data, at 1440 and 390 px, with a real queue worker: delivered, waiting then failed, sent again to needs review, confirmed failed, refunded, a combo partly delivered, a cutoff held and then sent by the worker, and an order refused for a low balance. **Not checked:** Horizon with Redis, a screen reader, and production data.

## 2026-12-28: The new API tester (PRD §16 item 241, ADR-054 addendum)

**Built.** `/middleware/developer-tools` on the current page design: pick a supplier, check its balance, search its live price list, or send Digiflazz's own test order. Nothing typed there can buy a real product.

**Checked.** Tests on the real adapter with the supplier in production mode: the request carries `testing: true`, `xld10` and a test number, whatever is typed; a real reference is refused; nothing is sent while the catalog has `xld10`. In a browser at 1440 and 390 px against a made-up supplier. **Not checked:** any call to the real Digiflazz or Gamevion.

## 2026-12-28: Sandbox and API tester checked on the live site; the development key (ADR-054 second addendum)

**Checked on production.** A sandbox order was delivered by the real queue worker, then deleted. One Digiflazz test order was refused with code 41: the production key cannot sign it. Our balance was the same before and after.

**Built.** A Development Key field for Digiflazz, used by the test order only. **Not checked:** a test order with the real development key.

## 2026-12-28: Test mode for partners (PRD §16 item 151, ADR-161)

**Built.** A test key on the live API: play money that refills itself, eight player IDs that choose the outcome, its own limits and its own webhook endpoint. The portal's API keys page has a Live and a Test tab on the same two panels. The order object gains `is_test`. **Partner docs v1.8.0:** a new Testing page. A Test mode page in the portal was built and removed: test mode belongs to the API.

**Found while tracing.** Live and test orders share one unique index on the idempotency key, so a key first used in a test would have made the same live order fail. The admin sandbox's "Delete all" would have deleted partners' test orders.

## 2026-12-29: The MLBB example ID in Important Notes is now a made-up one (production data)

**Why.** The "User ID | Server ID" example in Important Notes was a real account, shown to the public on ten order pages. The text is admin content (`games.important_notes`), not code.

**Ran on production, with the founder's go-ahead.** One transaction that replaced that single line on the ten `mobile-legends-*` games (Malaysia, Philippines, Global, Vietnam, Brazil, Indonesia, Russia, Singapore, Thailand, Turkey) with `User ID : 123456789 | Server ID : 1234`, the same numbers as the order form's placeholders, then cleared the catalog cache through `GameController`'s own methods. It stops unless exactly ten games match. No price, package or other note changed.

**Checked.** Before: ten games, one line each. After: a second run finds nothing to change, and all ten live pages show the new example and not the old one, without a login.

## 2026-12-29: Audit fixes: checkout without a player ID, four packages, the agents' order list

**Trigger.** The founder asked for a full check of code, docs and production (read-only) before the next backlog item.

**Fixed.**
- **Checkout:** a request with no `player_id` key answered 500 ("Undefined array key", three times on production, 2026-12-28 04:56 MYT). It now answers 422 and names the field. The request stopped before an order or payment existed.
- **Packages:** `egulias/email-validator` 4.0.7 (two high advisories), `league/commonmark` 2.12.0, `masterminds/html5` 2.14.0, `nesbot/carbon` 3.17.0. `composer audit` is clean.
- **Admin MCP server:** `orders-needing-attention` listed every failed order for ever: 81 on production, all of them already made good. It now leaves out compensated orders by the panel's own rule, `Order::scopeCompensated()`.
- **Docs:** the Philippine checkout is open again; the seller optimizer's run record is current.

**Not done.** `docs-site` has two high advisories (`css-select`, `domutils`) whose fix is a major Astro upgrade: its own PR.

## 2026-12-29: Backlog decisions: 213, 219 and 231 closed, 203 updated (docs only)

The founder's decisions, passed on by the founder's OpenBot assistant.

- **219, seller optimizer:** closed without the week of complete runs. On production, runs #132 to #149 completed except #142, #144 and #146, which stopped with "Chrome stopped answering for 120 seconds"; the run after each one completed. Accepted limit: the Mac must be awake and Chrome open at the run times. Idea not built: the extension holds `chrome.power.requestKeepAwake` while it serves a run.
- **231, Plunk:** closed; no monthly spend cap ([ADR-027](./adr/ADR-027-vip-membership.md) 2026-12-29 addendum).
- **213, cancel or change method:** closed, not built ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-29 addendum). Read in the code while writing it: a held promo code can come back before the window ends when the same customer checks out again with it and CHIP confirms the cancel (ADR-118 V8).
- **203, PekanClip:** stays open. Google did not approve `youtube.readonly` on 2026-12-28, citing YouTube Developer Policies III.F.3 (Playback Integrity). The founder is preparing the answer. The YouTube switch stays off; TikTok is not affected.

## 2026-12-29: Affiliates: the portal cookie sign-in and a code for payout bank changes (PRD §16 items 239 and 236)

**Trigger.** Step 5 of [ADR-159](./adr/ADR-159-portal-ordering-and-mfa.md), asked for by the founder; the decisions are in its 2026-12-29 addendum.

**What.**
- An affiliate signs in like a reseller: one cookie for every tab, 2 days idle, 30 days at most.
- `PUT /api/affiliate/profile/bank` is the only route to the payout bank details, behind `portal.code:each`; `PUT /api/affiliate/profile` keeps the contact fields and refuses bank ones. The Profile page has two forms.
- `portal.own` (`RefuseImpersonation`) closes that route and the two email-code routes to an impersonating admin.
- A password reset holds an affiliate's bank changes for 24 hours and tells its login, its contact email and the admins. The affiliate's Manage dialog shows the wait and ends it, behind step-up.
- `PortalEmailCodeController` serves both account types. No migration.

**Checked.** In a browser on a throwaway database with a fake mail server: sign-in, a bank change with the code, a cancelled code, a contact save without one, impersonation (form locked, direct call refused), the reset hold and its emails, ending the hold from the admin, and the Profile page at phone width.

**During a release** the portal can be up a few minutes before the API; a bank save in that gap fails and changes nothing.

## 2026-12-29: Accounting phase 1: a close needs complete settlement files, and holds its month (PRD §16 item 241)

**Trigger.** The founder's audit of the Accounting pages, then "stress test the decisions and proceed with the fix". Design and the attempts tried: [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decisions 1 to 3.

**Built.** `SettlementCoverage` (the block and the late-payment warning); `previous_gap_sen` and the note on a new gap in `MonthCloseService` and the close panel; the `accounting_period_locks` row, taken by `AccountingPeriod::assertOpen()`, `closedDays()` and the close. Every caller now checks inside the transaction that writes.

**Verified.** `ClosedMonthWriteConcurrencyTest` with two MySQL processes: 6 of its 7 cases failed on the old writers, all pass now. `MonthCloseGuardsTest`: 9 cases. The coverage rule run read-only on production: October and November pass, December stops on 16 to 31 December.

**Gotcha.** `MonthCloseServiceTest`'s balanced month had three CHIP payments and no file, the very case now refused; its fixture has a file.

**Not done.** No production data changed. December still waits for Fiuu's settlements (item 232), CHIP's files to the end of the month and three HitPay payouts.

## 2026-12-29: Accounting phase 2: one net profit for the page and the accountant (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decision 4: `netProfit()` and its one list of terms; the journal refuses a close that earns a different profit; the Overview shows the figure beside operating profit. On production's December so far the page showed RM7,623.65 and the accountant's profit was RM7,451.62: the RM172.03 is the month's marketing vouchers. No allocation, journal or closed month changes.

**Verified.** `NetProfitTest` (3, red first), including a voucher whose balance comes back the next month. Two hand-written copies of the sum in `FinancialScenarioTest` now call the shared one.

## 2026-12-29: Accounting phase 3: one payment is one record, and a statement for each account (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decisions 5 to 8: `PaymentRecordGuard` (the form's key and the question about a second payment) in `BudgetEnvelopeService::post()` and `SupplierFundingService::recordTransfer()`; a repayment split over envelopes, in the posting form as well; `EvidenceSubject::BankStatement` in the close's proof list and the pack.

**Verified.** `PaymentRecordGuardsTest` (11, 9 of the first 10 red first), `BankStatementEvidenceTest` (5) and `PaymentRecordConcurrencyTest` with two MySQL processes (4; the two transfer cases fail without the supplier lock). Browser, on a throwaway database: a RM638.34 repayment from two envelopes, the question on a second RM50 expense, and November waiting for one account's statement.

**Gotcha.** The first rule asked about any two payments of the same day and amount. Production's own rows showed three real KOL fees of RM100 on one day, so two different bank references now settle it.

**After release.** Closed months list their missing statements as late proof; nothing in them changes and nothing blocks. December's close asks for a statement of each of the two active cash accounts.

## 2026-12-29: Accounting phase 4: lists that can grow, and pages that only read (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decisions 9 to 11: unsettled payments by `NOT EXISTS`; order ids as integers in the accounting and report readers; an id tie-break on three settlement lists; the Overview and the agents' tool no longer write; the Overview counts unrecorded payouts; the Register opens on the current month and says what it leaves to the Envelope Ledger.

**Verified.** `AccountingScaleTest` (4) and the read-only Overview case, all red first. Read-only on production, the new query matched the old one in payments and ringgit for CHIP, HitPay and Fiuu at four dates. A throwaway MySQL run with 70,000 settled orders: 0.1 s.

**Not done.** A database-level page for the Register (the ADR's known limit has the numbers). The September to November journals are not frozen: that needs the founder's decision.

## 2026-12-29: Accounting phase 5: a month of any size in the server's memory (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decision 12: `Keyset`, `RegisterSource`, and every reader that loaded a range's orders now walks it in batches: the Monthly Summary and its costing, the moving-average pool, the cash position, settlement coverage, the KOL share, the Reports bridges, the Register, its CSV and the month-end pack. One migration, an index on `ledger_entries` (type, created_at).

**Verified.** Old and new code on the same throwaway MySQL data (6,000 and 210,000 orders): every figure identical; the same closes, journals, KOL statements and pack CSVs for September and October. `AccountingBoundedMemoryTest` (4): totals known without the code under test, pages against the export, rows in one second, both month edges, a memory ceiling the old code breaks. Figures and times are in the ADR.

**Gotcha.** The scale run caught a fault in the new code that no small test did: `yield from` restarts its keys for each batch, so `collect()` kept only the last rows of each thousand and a KOL's share came out short. The pack's own recomputation refused to build. The rows are now yielded one by one, and a test covers more than two batches.

**Not done.** Production was not read for this phase: the server did not answer SSH from here. No production data changed.

## 2026-12-29: Accounting phase 6: complete statements and settlement files of any size (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decisions 13 and 14: `LongPdf` behind the KOL and affiliate statements, the pack built from files with a free name for each statement, settlement matching in batches, the waiting list in pages, one pool replay per close, and an index on `orders` (gateway, status, paid date).

**Verified.** On throwaway MySQL data (70,000 orders a month, 46 KOLs, and a year of 840,000 orders): every line of three months' statements read back from the PDFs against the frozen rows; old and new code gave the same closes, journals, position and pack CSVs; the same settlement rows from a 20,000-payment file. Tests cover a long statement (every line once, replaced and void labels), same names, a failed build leaving no file, a settlement file over one batch and the waiting list's pages. Figures and times are in the ADR.

**Gotchas.**
- The old pack lost statements: two KOLs with one name wrote the same file name, and the ZIP kept the last.
- The affiliate statement printed the word `@endif`: Blade does not read a directive that touches a letter.
- MySQL sorts a KOL's whole frozen `lines` along with the row and stops with error 1038 at a few thousand lines. The campaign page now sorts its statements in PHP.

**Not done.** The KOL scorecard still loads every KOL order (111,000 of them took 1,044 MB; the code before this phase fails the same way). The settlement files were made up, with fewer columns than CHIP's own: reading one of 70,000 payments took 3 s and 204 MB. Production was not read: the server did not answer SSH from here. No production data changed.

## 2026-12-29: Accounting phase 7: long work leaves the web request (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 addendum, decisions 15 and 16: `AccountingTaskService` and `RunAccountingTaskJob` on the existing `backups` lane, the `accounting_tasks` table, `figures_key` on the preview and the close, and an hourly `app:prune-accounting-tasks`. Small months still run in the request.

**Verified.** `AccountingTaskTest` (15) and a MySQL two-process case for a write that waits too long. A throwaway year of 840,000 orders through a real Redis worker with production's limits: twelve closes, a double click, a killed worker, a job out of time, figures that changed while it waited. Browser: preview, refusal after a change, close, reopen and export. Figures and times are in the ADR.

**Gotchas.**
- The size check first counted orders only up to the month asked for. The preview of the first month still took 24 s on a long history, because the later months count too.
- A row's month was worked out three times per order in the Register; once per row took a year's export from 162 s (estimated) to 131 s.

**After release.** One migration. The backend and the admin panel go out together: an admin tab opened before the release is asked to reload before it can close a month.

**Not done.** Horizon itself was not run, only `queue:work` with the same options. Production's speed was not measured. No production data changed.

## 2026-12-29: Meta's pixel was blocked in Chrome by our own CSP

**Found by** the Growth review before the first Meta ads, and confirmed in Chrome 159 on the live site with the calls to Meta answered locally, so no test event reached the dataset: every event blocked by `form-action` and `frame-src`. With both allowed, PageView, ViewContent and Purchase were sent with `_fbp` and `_fbc`.

**Fixed.** [ADR-151](./adr/ADR-151-storefront-tracking-redesign.md) 2026-12-29 addendum. The checkout E2E now proves a click ID cookie reaches the checkout request, and `ServerPurchaseTest` that it reaches Meta's server event.

**Read on production (counts only).** Of PekanGame's 520 checkouts since 1 December, 479 carried `_fbp` and none `_fbc`. No visitor with a Meta click ID has been seen yet, so the first ad clicks are the first real proof of that path.

## 2026-12-29: Accounting controls 1: a settlement across a month end, and a payment settled twice (PRD §16 item 241)

**Built.** [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-29 addendum. Accept and its undo now ask whether the settlement's **last** month is open, so a file that starts in a closed month is no longer stuck. The first month still cannot close before the Accept. A settlement that holds a payment another settled row already covers is a variance, and the settlement page tags the row "settled twice".

**Verified.** Tests: accept and undo across a closed month, both refused once the last month closes, the first month still waiting, the same payment twice in one file and in two files, and rows that match nothing not called twice.

**Not done.** Settlements already recorded keep their status. Production has no payment settled twice (read-only count, 2026-12-29). No production data changed.

## 2026-12-29: Accounting controls 2: an unexplained difference is suspense, never profit (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 second addendum, decision 1. The account that takes a gap's change is now a liability, 2990 "Unexplained difference (suspense)". No journal line changes; the statements put it on the balance sheet. The accountant's profit before tax is the Monthly Summary's net profit in every month. The pack's README, the bank reconciliation note and the close page say so.

**Verified.** A test over six months of a gap that moves, is mistyped by RM1,000 and clears: profit equal to the Summary, suspense equal to the whole gap, and a balanced sheet each month. On a prototype the same six months gave journal lines identical to the old code's.

**After release.** September to November have no frozen journal, so their statements change at once: September's profit in them moves by RM10.94. Packs already built keep the old layout until a new version is built.

## 2026-12-29: Accounting controls 3: the close stands on each bank statement's figures (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 second addendum, decisions 2 and 3: `StatementFigures`. The close asks for four figures per cash account (opening, in, out, closing). It refuses a statement whose sum is not its closing balance, an opening that is not the last close's balance, and an account with money or movement but no statement file. The figures are kept beside the balance in `cash_balances`, so there is no migration. The close page shows the last close's balance, says what is wrong while the figures are typed, and takes the file there when only a written reason was given.

**Verified.** `BankStatementEvidenceTest`: each refusal with its amounts, a new account with nothing to compare, money that came in and left again, a reason followed by a file, and a close queued without the figures. `statement-figures.test.ts` for the page's hints.

**After release.** Backend and admin go out together: a page opened before the release is asked to reload. Closed months are not asked again.

## 2026-12-29: Accounting controls 4: the nightly check covers everything a close stands on (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 second addendum, decision 4: `ClosedMonthCheck`, taken out of `MonthCloseService`. Each night it compares every closed month's operating and net profit, and every asset and claim of the latest closed month, with what it saw the night before. The email names each figure with both amounts. One migration: `accounting_period_closes.live_figures`, nullable.

**Verified.** `ClosedMonthCheckTest`: ordinary trade and a new close say nothing; a September wallet row changed by hand is named once, with no profit moving and no close rewritten; an expense put into a closed month is named; a movement reported before the release is not reported again. On a throwaway MySQL with 840,000 orders in three closed months: 93 s and 108 MB, against 89 s and 89 MB for operating profit alone.

**Not done.** The time grows with every closed month, as before this change.

## 2026-12-29: Accounting controls 5: a command that freezes the first three journals (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-29 second addendum, decision 5: `app:freeze-accountant-journals`. Without `--write` it reads only and prints each month's lines, totals, profit, suspense and a fingerprint. With it, every month without a journal is stored in one transaction under the period lock, or none is. The fingerprint is the same in both runs when nothing moved between them.

**Verified.** `FreezeAccountantJournalsTest`: the dry run sends no write to the database, the stored lines equal those the closes had written, one month failing a guard stops all three, and a stored journal is never replaced. Read-only on production with the released code: the three months have no journal yet; each would pass both guards, its profit equal to the Summary's, and November's balances have not moved since its close.

**After release, with the founder's approval.** Run the dry run on production, show it, then `--write`. Attach the September to November bank statements once: each month's pack is then built again in the new layout.

## 2026-12-29: Release #1313: accounting controls and the Meta pixel fix (item 241)

**Release #1313** (`6b4aa163`), live at 15:20 UTC, asked for by the founder; written down on 2026-12-30. It carries accounting controls 1 to 5 and the Meta CSP fix (#1307), with one migration, `add_live_figures_to_accounting_period_closes`. Health was ok after the deploy. In Chrome on the live site, PageView and ViewContent were sent to Meta with no CSP violation. **Not checked:** a real Purchase, and a physical Android phone.

## 2026-12-30: Production: the first three journals are frozen (PRD §16 item 241)

**Approved.** By the founder on 2026-12-30, on the dry run of 2026-12-29.

**Ran.** `php artisan app:freeze-accountant-journals --write` at 03:52 UTC on release `6b4aa16`. Each month's fingerprint was the same in the dry run of 2026-12-29, the dry run just before the write, and the write.

| Month | Close | Lines | Fingerprint | Journal before | Journal after |
| --- | ---: | ---: | --- | --- | --- |
| September 2026 | 3 | 15 | `c750df7814` | null | stored |
| October 2026 | 6 | 18 | `c73731bfcb` | null | stored |
| November 2026 | 7 | 27 | `a31217e81c` | null | stored |

**Checked.** A hash of every other column of all seven closes (without `updated_at`) is the same before and after. The four voided closes still have no journal. A second `--write` said "Nothing was written".

**The night before.** The first run of the wider closed month check (2026-12-29 19:30 UTC) finished in 2.7 s, stored its figures for the three months and raised no alert.

**Then the statement proofs.** Approved by the founder the same day, added at 03:54 UTC through `AccountingEvidenceService::add()` as the founder's admin account: evidence 7, 8 and 10 are written reasons for "Held by Farres (mixed)" in September, October and November (his personal statements are not attached); 9 and 11 are the Maybank LWF statements of October and November, whose closing balances equal the closed ones.

| Month | Missing proofs before | After | Newest pack |
| --- | ---: | ---: | --- |
| September 2026 | 1 | 0 | v3, ready |
| October 2026 | 2 | 0 | v5, ready |
| November 2026 | 2 | 0 | v4, ready |

The stored files have the same SHA-256 as the originals, a hash of the closes is the same before and after, and no job failed.

## 2026-12-30: The pack's checklist asks only for what the month lacks (PRD §16 item 241)

**Built.** [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-30 addendum. `CHECKLIST.txt` comes from the month's proofs instead of a fixed text: missing proof is asked for, a written reason is pointed to, and a gateway's statement is asked for only when it paid out that month. The accountant's README describes it. No figure, close or stored proof changes.

**Verified.** `MonthEndPackTest`, red first: a statement that is attached, one whose file is gone, and one with a written reason.

**After release.** Rebuild the September, October and November packs once from Month Close: each becomes the next version, and the earlier ones are kept.

## 2026-12-30: PekanClip: the site says who is paid, and a larger hero video (item 203)

**Built.** ADR-148 2026-12-30 addendum (W1–W3), after Google's refusal of 2026-12-28: the headline, intro and share card pay for the edit; a new FAQ answer and a Privacy Policy paragraph say viewers are never paid; in ms, id and en. The mascot over the video is gone and the video is about a fifth wider on a desktop (507 to 613 px).

**Checked.** In Chromium against the live public API, seven widths from 320 to 1440 px in three languages: no sideways scroll, no page error. On a 390 px phone the video starts at about 280 px instead of 634 px and the sign-up button is still on the first screen. The video plays. **Not checked:** a physical phone and Safari.

## 2026-12-30: Release #1317, and the three packs rebuilt (items 203, 241)

**Release #1317** (`735d25a7`): #1314 to #1316, no migration, asked for by the founder. On production: health ok, Horizon running, failed jobs unchanged at 228. The live PekanClip page in ms, en and id, at 1227 and 390 px: the new headline and FAQ, no mascot over the video, the video plays, no page error, no sideways scroll.

**Packs rebuilt** at 05:56 UTC through `MonthEndPackService::request()`, as planned with #1315: September v4, October v6, November v5, all ready. None asks for a personal bank statement any more; each points to its written reason. A hash of the closes is the same before and after, and the earlier versions are kept.

**Google verification sent again** the same day, 06:07 UTC, at the founder's request: `youtube.readonly` with a new justification (who is paid, and all four uses, the like and comment counts included), the same demo video, and a note that links the FAQ and Privacy section 3. Google Cloud shows "under review". The YouTube switch stays off.

The founder answered Google's email in the same thread afterwards.

## 2026-12-30: Docs checked against production (docs only)

Asked for by the founder before closing the session. Read-only on production.

- **Item 203:** the PRD said Google's answer was still being prepared and that campaign 16 had no clip. It was sent again today, and the first clip came in at 12:11 MYT.
- **Item 232:** 71 and 72 are both right: 71 orders and one Pass payment.
- **Item 241:** the freeze and the proofs were still listed as to do. The number was also used for the API tester; the PRD now says so.
- **Item 117:** QR Ph has been hidden by its own check since 06:20 MYT (HitPay 502). The Philippine quote is valid and GCash is on.
- Release #1313 had no entry; it is added above.
- **Second pass**, over §14 to §16, every ADR's status and Standing banner against the index, the security checklist and December's log. Corrected: §14's counts, FixFast active again, Max8 ordering, the first event promo; item 85 (two opt-ins), 158 (reminders and give-backs seen), 178 (two points already fixed), 202 (failovers have run). ADR-072's banner still said an admin approves each reseller, ADR-028's named no fifth Settings tab, and `foundation-security.md` still called portal codes an idea.
- Old **Status** lines in ADRs ("not built yet") stay: they are dated records, and §15 holds the live status.

## 2026-12-31: The CS assistant keeps its promises (item 158)

ADR-136 and ADR-062, 2026-12-31 addenda. From reading all 93 decisions of 27 to 31 December.

- `OrderNumberService::named()` is the one reader of typed order numbers (status card and `cs_messages`), and `generate()` leaves out `0 O 1 I L`.
- `CsAnswerer`: `team_must_act` in the schema, turned into a handover by code; staff hours in the turn; the API from approved knowledge. `CsOrderLookup` replaces the found/not found flag. `CsOrderSituation`: `order_not_found`, one fixed deadline, the staff hours when offline.
- `CsStaffHours` says both ends; `{closes}` in the offline handover text. Migration `2027_01_11_100000` changes the default and an untouched saved text.
- Admin: labels for `order_not_found`, the hint for `{closes}`.
- Not changed: the 30 and 45 minute limits (panel settings, the founder's choice) and the knowledge entries.

## 2026-12-31: Release #1320, and the reviewed CS knowledge on production (item 158)

**Release #1320** (`5449ed0f`): #1318 and #1319, asked for by the founder. On production: `/up` 200, Horizon running, failed jobs unchanged at 228, migration `2027_01_11_100000` ran and replaced the offline text (it had never been edited), and a number typed with zeros for the letter O finds its order.

**Written to production** at 05:22 UTC, approved by the founder, through the panel's own controllers and form requests in one transaction, after the same run had been rolled back once:
- The 64 pending suggestions (S988 to S1051): 4 approved, 7 merged, 53 rejected, none ignored.
- New entries 87 to 92: games with no name check, Honor of Kings tokens, a failed reseller order, reseller prices, the refund voucher, the API docs link.
- Entries 14, 33 and 70 have a new answer; 17 only new questions. The four as they were are kept in the agent's workspace.
- `manual_handover_minutes` 45 to 30 (PUBG Mobile Global and Joki).

## 2026-12-31: PekanClip, what search engines get (item 203)

ADR-148 2026-12-31 addendum (E1–E5). From an audit of the code and the live pages; found by the closed demo campaign, still "open" and indexed a week after it closed.

- `server-campaigns.ts`: the clock minute in the address, null for a 404, a throw for no answer. `isSearchable()` is the one rule for the pages, `robots.txt`, the sitemap and `llms.txt`. `(public)/error.tsx`.
- `brand.ts` and `site-json-ld.ts`; "What is PekanClip?" first in the FAQ; own descriptions for Terms and Privacy.
- `LangSwitch` takes the public page and renders links; `publicPageAt()` and `internalPath()` replace two copies of the path rule. A signed-in clipper on a campaign page now keeps the chosen language (the old switch went to `/id/campaigns/…`, which redirected back without saving it).
- `tests/clip-public-pages.mjs`: 4 of its 5 tests failed on the old code. It runs in the `reseller` CI job on the real build, about 90 seconds because it waits for a clock minute twice.
- E6, its own PR: `PekanClipSection` on the storefront's Malaysian home page and a line in its `llms.txt`; `lib/pekanclip.ts` holds the address.
- Checked in Chromium against the live API, at 1227 and 390 px: no page error, no sideways scroll, the language menu on the landing and on sign-in, `/campaigns/13` a 404.
- Lighthouse on the live landing before the change (mobile, one run): performance 88, SEO 100. The largest paint (3.9 s) is the video's poster, held up by the simulated slow phone. No change made for it.

## 2026-12-31: releases #1325 and #1327, PekanClip search and the home page section (item 203)

- #1325 (22:18, `5747287f`): #1322 alone. #1323 was already on `staging` when the founder asked for another look of its box, so the release branch was cut from the `staging` commit before it (`41fc72f9`); nothing was reverted. #1324, which carried both, was closed unmerged.
- #1327 (22:47, `01b3308a`): #1323 and #1326. The box is the brand colour with a white button and a clapperboard icon; the founder chose it from screenshots over a light purple one.
- Checked live: `/campaigns/13` is a 404 in ms, id and en and not in the sitemap; `/campaigns/16` is 200 in all three; the landing carries the Organization and WebSite graph and plain links to `/id` and `/en`; the box is on `/` only, not `/sg`, `/ph` or `/about-us`; no page error or sideways scroll at 1280 and 390 px.

## 2026-12-31: hashed contact in the ad purchase events, off (item 216)

ADR-151 2026-12-31 addendum. Found while tracing: the live Privacy Policy says the purchase record never contains an email or phone, so its text has to change before the switch goes on.

- `HashedContact`, made from the order at send time and passed beside `PurchaseEvent`; Meta gets `em` and `ph`, TikTok `email` and `phone`, GA4 nothing. `tracking_credentials.hashed_contact_from`, null (off), on Middleware → Tracking: a time, so an order placed under the old policy never sends its contact (found by the stress test).
- The checkout tick names the Privacy Policy, with a link. The flow is unchanged.
- Production, read-only: only PekanGame has the tokens, and all 401 storefront orders of the last 30 days have an email and a canonical phone.

## 2027-01-01: no page borrows the home page's title or description (items 117 and 178)

ADR-140 2027-01-01 addendum. Growth found every Singapore and Philippines game page with the region's home title. The two region templates were filled in the admin at 00:11 that night, which cleared it on the live site; this is the cause in the code.

- `resolveGameMeta` no longer reads the settings' default pair; the English built-in names the currency; `{currency}` in `metaTokens`; `/membership` in `page-meta.ts`.
- `page-meta.test.ts` reads every `page.tsx`: its own description, or `noindex`. It found `/membership` (known) and `/order/status/<number>` (`robots.txt` blocks it for Malaysia only, not under `/sg` and `/ph`; now `noindex` everywhere).
- Admin: the two "Default meta" fields are "Home page meta"; the Settings page said they were a game's fallback.
- Live scan of the sitemap's 136 pages after the templates were filled: no two game pages share a title. What still repeats is the same page in another region.

## 2027-01-01: dependency advisories (backend and the three Next apps)

Lock files only.

- **`openspout` 5.17.0 → 5.21.0** (three medium: a crafted XLSX or ODS exhausts memory or time). It is the one that reaches production: an admin uploads settlement files. The workbook and settlement tests pass.
- **`js-yaml` 4.3.3** (high), `minimatch` and `@isaacs/nonrecursive-glob-match` (moderate) in the admin, storefront and portal, by `npm audit fix`.
- `composer audit` and `npm audit` are clean in the four. `docs-site`: the next entry.

## 2027-01-01: docs-site advisories, what is fixed and what waits

- `npm audit fix` inside the pinned Astro and Starlight: `js-yaml` 4.3.3 (high) and `postcss-selector-parser` 6.1.6 (moderate). Lock file only; the build and `astro check` pass.
- **Left: `domutils` (high) and `css-what` (moderate), under `svgo`.** The 2026-12-29 entry said the fix is a major Astro upgrade; it is not. The newest Astro (7.5.6) uses the newest `svgo` (4.1.0), which still asks for `css-select` 6; the fixed packages come with `css-select` 7. `npm audit fix --force` offers a downgrade.
- Not forced with an override: it would put a major version under `svgo` that `svgo` was not built for, for code that only runs on our own files at build time. The published site is static. Take it when `svgo` releases; the weekly audit stays red for docs-site until then.

## 2027-01-01: a test that failed from midnight to 08:00 on the 1st

`ForeignVoucherTest` sent a cash refund dated with the UTC day. From 00:00 to 08:00 Malaysian time on the 1st that day is still last month, so the transfer-date rule (Malaysian days, correct) refused it first and CI went red. The test uses the Malaysian day now, as `VoucherCashRefundTest` does. No production code changed; the whole suite ran in that window and nothing else failed.

## 2027-01-01: docs-site's last advisories cleared with an override (corrects the entry above)

The founder asked why docs-site stays red. The entry above ruled out an override without trying one. Tried: `css-select` 7.0.0, `css-what` 8.1.0 and `domutils` 4.1.2 under `svgo` 4.1.0 only. `npm audit` finds nothing, the 19 pages build, `astro check` passes, and `svgo` gives the same output for an SVG with CSS selectors. `package.json` pins it, as it does `form-data`. Remove it once `svgo` itself asks for `css-select` 7.

## 2027-01-01: release #1334, SEO titles, hashed contact (off), package advisories

- #1334 (01:29, `16fbcb64`), asked for by the founder: #1328, #1330 and #1331 (which contains #1332 and #1333). #1335, the docs-site override, waits for the next release.
- Before it, the text the Growth agent entered in the admin that night was read on production: both region templates, 23 games with their own Malaysian title, and Malay and English content published for all 36 active games. Nothing in it conflicts with the code.
- Checked live: `/membership` and `/ph/membership` have their own title and description, `/sg/membership` is a 404 (no Membership there), game pages in the three regions show the admin's text, order status pages are `noindex` (Malaysia and `/sg`).
- Backend: `/up` 200, Horizon running, `openspout` 5.21.0, migration `2027_01_12_100000` ran, `hashed_contact_from` is null (off), failed jobs unchanged at 228.

## 2027-01-01: hashed contact switched on for PekanGame (item 216)

ADR-151 2027-01-01 addendum.

- **By the founder, in the admin:** the new sentence in the Privacy Policy, section 8 (read live on `/privacy`, `/sg/privacy` and `/ph/privacy`; the old one is gone), then the switch. `hashed_contact_from` is 2026-12-31 18:07:21 UTC (02:07 MYT).
- Before it: 114 purchase events to each of Meta and TikTok in seven days, all sent. No order had been placed after the switch when this was written, so the first one is still to be checked.
- Read on production for PRD §14: the M8 Pass code is active since midnight; QR Ph is still hidden by its own check (HitPay 502).

## 2027-01-01: the seller optimizer covers every SKU switched on in the panel (ADR-146 2027-01-01 addendum)

- **Founder's rule:** a SKU whose Status switch is ON in the Digiflazz panel is checked and moved to the two cheapest sellers, whether or not we sell it. Found on `MLBB_MY_TP_PG1` (Twilight Pass), ON in the panel with no package here.
- **Prod before the change (read only):** run #164 read 1,139 SKUs; 185 more were ON and never read. Another 138 `supplier_sync` packages were not read because Digiflazz's price list has not returned them since 2026-12-30, so there is nothing to optimize.
- **Built:** `SellerOptimizer::read()` scopes by the panel's switch; decisions accept a SKU with no package; `SellerChoice::DEFAULT_POLICY` is Auto; `SkuState::$sold` lets a code we sell choose before one we don't. No migration.
- **Gotcha:** widening the scope alone would have let an unsold PG1 take the cheapest seller from a sold PG2.

## 2027-01-01: Run now for one category or one game (ADR-146 2027-01-01 addendum, run scope)

- **Built:** `PanelGroups` (the options and the match, from `supplier_products.group_label`), `digiflazz_seller_runs.scope` (one additive migration), the scope on Run now and in Recent Runs.
- **Gotcha:** a run of any kind used to drop the scheduled one. A two-minute narrowed run at 19:00 would have cost a full run, so the schedule now queues behind it.

## 2027-01-01: the OpenWA backup outgrew its time limit (ADR-039 2027-01-01 addendum, PRD §16 item 242)

- **Found:** run #197 timed out at 300 s. The archive grew 70% in December, almost all of it inbound WhatsApp media stored in `openwa.sqlite`. OpenWA's version is not the cause: the same version passed every night until 30 December.
- **Built:** the `redis-backups` connection (900/930 s) for `supervisor-backups`, 300 s per OpenWA script, `RunDatabaseBackupJob` pinned at its old 300 s, and a warning email when a passing run takes over 600 s. A test holds the limits inside each other.
- **Not done yet:** turning inbound media off and the OpenWA upgrade (item 242).

## 2027-01-01: release #1341, seller optimizer on every ON SKU, Run now by game, OpenWA backup limit

- **Released** (`d847c312`): #1338, #1339, #1340 and the docs-site advisories (#1335). One migration (`digiflazz_seller_runs.scope`) ran; `supervisor-backups` runs on `redis-backups` with a 900 s timeout.
- **Proved on prod:** a manual OpenWA backup (run #199) passed its restore test: 783 MB in 312 s, which the old 300 s limit would have killed.
- **First narrowed optimizer run** (#165, MOBILE LEGENDS — Indonesia, founder): 147 SKUs in 3.5 minutes, 29 switches, all accepted; 8 of them on codes an admin has off here. The price sync followed by itself.
- **Inbound media off in OpenWA** (founder's go-ahead, 14:21 UTC): `MEDIA_DOWNLOAD_ENABLED=false` appended to `~/openwa-deploy/shared/.env` (copy kept as `.env.bak-20270101`), daemon restarted with `supervisorctl`. Both sessions `ready` within 25 s, no QR; text in and out since. No inbound media had arrived by 14:34 UTC, so its effect is not yet seen on a real message.
