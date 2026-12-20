# ADR-115: Supplier balance comfortable-buffer forecast — learned, per-supplier top-up threshold

> **Standing (2026-12-20):** In force. The 2026-12-20 addendum revises the 2026-11-05 addendum's decisions 1, 2, 4 and 7: the busiest 24 clock hours instead of a day window with weekend cover, refunded drawdowns left out, one email per shortage (ending 10% above the line) plus one urgent email; recipients are ADR-039's "Alert emails". Its polled balance is the hourly reading of [ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md)'s 2026-12-04 addendum. Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Parked — grilled 2026-09-28 (`/mattpocock-skills:grilling`, 3 rounds), fully designed and decided below, **build deliberately deferred**. No automatic trigger to start building (decision 10) — the founder will say when.

**Context:**

Companion to the new `/admin/balance` page (built same day, no ADR — pure composition of ADR-046/073, see `docs/build-log.md`). While discussing that page, the founder raised a broader question: today the "comfortable" Digiflazz balance to keep topped up (currently a static, eyeballed RM15k-in/RM5k-reorder rule) is a guess, not a measured figure — and topping up via bank transfer/Airwallex has a real 1-2 day settlement lag. If real spend across all three order channels (direct storefront, Affiliate storefronts, Reseller wallet) ever runs meaningfully hotter than that guess, a top-up started too late could land after the balance already hit zero, breaking checkout for every channel drawing on Digiflazz.

Two facts, checked against real code before grilling further:

- `Supplier.balance` already **auto-polls daily**, not just on manual click — `app:refresh-supplier-balances` (`routes/console.php`, `->daily()`, ADR-069 decision 12). That same command already checks a per-supplier `api_config['low_balance_threshold']` and `Supplier::fundingDrift()` (ADR-083 decision 6, ledger-vs-polled-balance variance) — both **`Log::warning()` only**, no UI surface, no admin sees either unless they read log files directly. Part B's real starting point is "surface an existing static threshold + silent warning," not a blank slate.
- `supplier_ledger_entries` (ADR-083) already records one `ORDER_DRAWDOWN` row per order (per leg, for combo) in the supplier's own native currency, append-only, with a timestamp — a clean, ready-to-aggregate daily-spend data source, provided `REFUND` rows are netted against it (otherwise any day with a refund overstates real net spend).

**Critical constraint driving the "parked" status**: PekanGame has **zero real external customers** as of this ADR (2026-09-28) — every order to date is the founder's own manual testing. A statistical model trained on that data now would learn testing noise, not real demand. Building the mechanism now would produce a confidently-wrong number.

**Decision:**

1. **Design now, build later — no automatic trigger.** The founder will explicitly say when to start building (typically once real customer orders exist). There is currently no `is_test_order` flag distinguishing founder-testing orders from real ones, so this trigger is a manual founder call, not something the system can detect on its own — adding that flag is out of scope here (a candidate for its own future decision if it turns out useful for Reports/Analytics too, not just this).
2. **Scope: Digiflazz only.** Gamevion's launch gate was retired 2026-09-24 (founder decision, `docs/prd.md` §16) — integrated but deliberately unfunded/deprioritized, effectively zero real spend. One supplier to model.
3. **One blended buffer, not per-channel.** Direct storefront, Affiliate, and Reseller-wallet orders all eventually draw down the same single Digiflazz balance pool at fulfillment time — the question "how much buffer do I need" is inherently about combined drain on one shared pot. A per-channel breakdown is a legitimate analytics view but not what sizes the buffer.
4. **Formula: rolling lead-time-window-sum, high percentile — not a flat daily rate.** Rejected the naive "average daily spend × lead-time days," because it assumes every day inside the lead-time window is typical — if a top-up lands right after a recurring high-volume day (the founder's own example: MLBB in-game events cluster Friday afternoons, materially higher volume than an ordinary day), that assumption underestimates. Instead: over a trailing window (default 60 days, giving ~8 weekly cycles of signal), compute the sum of `ORDER_DRAWDOWN` net `REFUND` inside **every rolling window equal to the lead-time length** (2 days, per decision 5), then take a high percentile (p90) of those window-sums. Because any historical 2-day window that happened to include a Friday spike is already inside that distribution, the recurring pattern is captured automatically — no day-of-week special-casing, no hardcoded event calendar to maintain.
5. **Lead time: 2 days, one global config value, not per top-up method.** The founder confirmed today's real worst case (topup today, funds land tomorrow) is 2 days across both bank transfer and Airwallex. A single admin-configurable number per supplier, set to the worse-case of whichever methods are actually used — not a per-method model, which would be complexity with no evidence it's needed.
6. **Cold-start: fall back to the founder's own manual number, admin-editable, until the trailing window has enough history.** Never show a percentile-derived figure computed from under ~2 weeks of data as if it were confident — it isn't. The existing static rule (currently RM15k/RM5k, held as `api_config['low_balance_threshold']`) stays the operative figure until the computed suggestion has enough trailing data to be trustworthy.
7. **Currency: show both IDR (native, Digiflazz's own denomination) and MYR side by side — never a silent single-currency conversion.** Reuses the existing FX-conversion mechanism ADR-033 already established for pricing, applied here only to the final display figure (the underlying spend computation stays in native IDR throughout, per the ledger's own native-currency storage). Showing both, rather than picking one, keeps the FX assumption visible and checkable rather than hidden inside one number — the founder tops up in MYR (Malaysia-based), so MYR is the actionable figure, but IDR stays alongside it as the ground truth.
8. **Output is informational only — no auto-action.** A suggested-buffer figure plus a visible UI warning when the live balance actually crosses it. No automatic top-up, no blocking of checkout, no external push (email/WhatsApp) — the existing `MAIL_MAILER=log` / silent-alert history (`docs/build-log.md`'s 2026-09-14 backup-alert incident) argues against adding a second alert channel with no proven delivery path yet.
9. **Surfaces in two places, reusing an existing pattern, not inventing a new one.** Full detail (IDR + MYR figures, last-computed time) on `/admin/balance`. A short amber chip on the Dashboard — mirroring the funding-ledger-drift chip ADR-083 decision 6 already put there — links through to the Balance page, so the founder doesn't have to remember to check a page proactively; Dashboard is what they land on.
10. **Implementation shape (recorded for whoever builds this, not re-litigated at build time unless the founder wants to)**: extend the existing `app:refresh-supplier-balances` daily command (natural home — it already runs daily, already touches this exact `Supplier` row, already computes the low-balance and drift warnings) rather than a new scheduled job; store the computed suggestion as new columns on `suppliers` (native-currency amount + computed-at timestamp), separate from `api_config['low_balance_threshold']` — the computed value is a recommendation the admin can choose to copy into the operative threshold, never a silent auto-overwrite of an admin-set safety number.

**Rationale:**

- Every design decision above traces to a real, already-observed constraint (the zero-real-customer state, the Friday-spike pattern, the 2-day lead time, the existing silent-warning gap) rather than a generic best-practice guess — consistent with this project's own "data-driven pricing/threshold modeling" discipline.
- Reusing existing seams throughout (the daily scheduled command, the ADR-033 FX mechanism, the ADR-083 Dashboard-chip pattern, the `supplier_ledger_entries` data source) means Part B is additive to already-decided architecture, not a new subsystem — smaller blast radius whenever it does get built.
- Recording the full design now, while explicitly deferring the build, follows this project's own practice for gated/future features: the *decisions* are settled and challengeable again at build time if circumstances changed, but nothing here is silently assumed or left to be re-derived from scratch by a future session.

**Consequence to track:**

- **Do not build this until the founder explicitly triggers it** (decision 1). A future session should not interpret "we have some real orders now" as sufficient on its own — confirm with the founder first, since there is no automatic real-vs-test order signal yet.
- If an `is_test_order` flag (or equivalent) is ever built for other reasons, revisit decision 1 — an automatic trigger (e.g. "N real orders in the last 30 days") becomes possible and may be preferable to a manual call.
- The 60-day trailing window and p90 percentile (decision 4) are defaults recorded here, not proven against real data (none exists yet) — treat them, like the rest of this design, as fully re-arguable once real spend data actually exists to tune against, not just numbers to tweak in isolation.
- If Gamevion is ever re-funded/re-activated (reversing the 2026-09-24 launch-gate retirement this ADR's scope decision 2 relies on), this ADR's single-supplier scope needs revisiting.

### 2026-10-13 addendum — a low-balance email alert joins the build scope (revises decision 8)

**Context.** The 2026-10-13 docs audit found PRD §9 promising an admin
notification for low supplier balance that does not exist. Checked on prod
(read-only, 2026-10-13): Digiflazz, the only live supplier, has no
`api_config['low_balance_threshold']` set, so even the existing
`Log::warning` in `app:refresh-supplier-balances` never fires. The Dashboard
chip is the only signal, and only if someone opens the Dashboard.

**Decision (founder, 2026-10-13).**
1. Decision 8's "no external push" is revised: when this ADR is built, the
   same build adds one email alert to every active admin when the polled
   balance crosses the buffer (the learned figure, or the manual cold-start
   number from decision 6).
2. It goes through the existing ops-alert path, `BackupFailureAlerter`
   (Plunk, with its own `$area`), throttled like the stale-FX alert (at most
   once a day per supplier).
3. Still no auto-action: no automatic top-up, no checkout blocking.
4. Not built ahead of the rest of this ADR. The trigger is unchanged
   (decision 1: the founder says when).

**Rationale.** Decision 8 rejected email because of the `MAIL_MAILER=log`
history. That reason no longer holds: since 2026-09-14 ops alerts go through
`PlunkMailer`, not Laravel's `Mail::`, the same path that delivers the
membership OTP and receipts to real customers. With Digiflazz the only live
supplier, an unnoticed empty balance fails every order.

**Consequence to track.** Settle at build time (grill): the throttle, whether
a recovery ("back above the buffer") mail is wanted, and the manual
cold-start number for Digiflazz. Until then, setting Digiflazz's
`low_balance_threshold` would at least make today's log warning fire; it
still reaches nobody without a log reader.

### 2026-10-14 addendum — trigger set; the manual threshold is live

**Context.** Group D of PRD §16 reviewed with the founder. Prod that day:
Digiflazz balance IDR 2,285,108 (about RM 521 at the sync rate 0.000228);
28 Digiflazz orders in the last 30 days costing RM 525; largest single order
RM 333.50; payments off since 2026-10-07, so spend is near zero.

**Decision.**
1. The build (forecast plus the low-balance email) starts **two weeks after
   launch**, meaning payments back on for real customers. Before then the
   data is the founder's own testing, and the cold-start rule (decision 6)
   would only repeat the manual number.
2. The email is not built ahead of the forecast (founder): with no real
   spend, the Dashboard chip is enough until launch.
3. The founder set Digiflazz's `low_balance_threshold` to IDR 10,000,000
   (about RM 2,280) on 2026-10-14, the cold-start number of decision 6. The
   Dashboard "low balance" chip and the log warning now work; the chip
   shows while the balance stays under it.

### 2026-11-05 addendum — built: the busiest window of the last 60 days, weekend cover, the higher of floor and forecast

**Context.** The 2026-10-14 trigger fell on 2026-11-05, two weeks after real
payments came back. The founder started the build. Prod scale, checked
read-only on 2026-11-04 (Digiflazz, `supplier_ledger_entries`):
- 2026-10-22 → 11-04: 37 drawdowns, IDR 9.57 million (about RM 2,289 at the
  landed rate 0.00023913);
- spend comes in bursts: 31 Oct and 1 Nov alone are IDR 7.58 million;
- of the 59 two-day windows in the last 60 days, 36 spent nothing;
- the balance was IDR 15,406,587, the same in the polled `balance` and in
  the funding ledger; the manual threshold was IDR 10,000,000.

The founder asked for a stress test of the design before code. The design
was then traced against the code and the data above.

**Decisions (founder, 2026-11-04 and 2026-11-05, in Malay).** These revise
decisions 4, 5, 6, 8, 9 and 10 and the 2026-10-13 addendum where they differ.

1. **The forecast is the busiest window of the last 60 days, not its p90**
   (revises decision 4). The stress test computed p90 on the real data: IDR
   0.77 million (RM 184) for two days, against a real two-day burst of IDR
   7.58 million (RM 1,813). With most windows empty, p90 skips exactly the
   bursts the buffer exists for. The maximum also rises the day a new record
   is set; its cost is that one outlier holds the figure up for 60 days.
2. **The window length depends on the Malaysia weekday** (revises decision
   5). A transfer started on a Thursday or later may not land before
   Monday, because banks do not process at the weekend. Monday to
   Wednesday, the window is the lead time: `topup_lead_days`, default 2.
   Thursday to Sunday, the window runs from today through Monday: 5, 4, 3
   and 2 days. The window is never shorter than the lead time. Today counts
   as a full day. Days are Malaysia calendar days (`MalaysiaTime`).
   Public holidays are not modelled in v1.
3. **Required balance = the higher of the floor and the forecast × (1 +
   margin)** (revises decisions 6 and 10).
   - The floor is the admin's `low_balance_threshold`, never overwritten.
   - The margin is `buffer_margin_pct`, default 0.
   - The forecast can raise protection on its own but never lower it below
     the floor, so the figure follows sales without the admin copying it in.
   - No floor and no history means nothing is watched (fail-safe to silent,
     as ADR-069 decision 13).
4. **Computed when read, not stored** (revises decision 10's columns). One
   query sums `ORDER_DRAWDOWN` per Malaysia day for the last 60 days,
   cached on the supplier, today's date and the latest ledger id. No figure
   can go stale, so there is no "computed at" column and no stale label.
   `REFUND` has no writer today, so the sum reads drawdowns only.
5. **The balance compared is the lower of the polled balance and the
   funding-ledger balance.** The polled figure moves only on a Digiflazz
   webhook, a poll or a Refresh. The ledger moves on every drawdown. Using
   the lower of the two never misses a drop that only one of them has seen.
6. **Checked at three points, through one seam each:**
   - after every drawdown, from `SupplierFundingService::recordOrderDrawdown()`,
     which all five delivery paths share;
   - after every polled-balance write, from `Supplier::recordPolledBalance()`,
     which replaces the five direct writers;
   - once a day, from `app:refresh-supplier-balances`, a CRITICAL task
     (ADR-122).

   The first two queue a `CheckSupplierBufferJob` (unique per supplier, on
   the `default` lane), so neither a webhook nor a delivery waits on it.
7. **One email per supplier per Malaysia day while short; no recovery email**
   (settles the 2026-10-13 addendum's open points).
   - `suppliers.low_balance_alerted_at` is claimed by an atomic conditional
     update, the pattern `CheckPriceSyncStalenessCommand` uses. Two
     concurrent checks therefore send one email.
   - The claim is cleared when the balance is back above the required
     figure.
   - The email goes through `BackupFailureAlerter`, area "Supplier
     balance".
8. **One assessment feeds every reader.** `SupplierBufferService::assess()`
   is the only rule for "short". It feeds the email, the Dashboard chip and
   briefing (`DashboardService`'s own threshold comparison is replaced),
   `/admin/balance` and the daily command's log line.
9. **Decision 7's MYR figure is at the landed rate** (ADR-134 decision 15),
   as everywhere else a supplier balance is shown in ringgit.
10. **`/admin/balance` shows the buffer and is restyled with the report kit.**
    - KPI cards: the balance, the required figure and the window that set
      it, and "enough until Mon 10 Nov" or "top up now".
    - The `ReportCard` layout of the Campaigns page.
    - The two tables keep their content.

    `topup_lead_days` and `buffer_margin_pct` are optional supplier
    settings in `/middleware` → Suppliers.
11. **Scope** is every active, API-backed supplier (decision 2's "Digiflazz
    only" falls out of that: Gamevion is off and manual suppliers have no
    polled balance).

**Rationale.** Each change answers a gap the stress test found in code or
data:
- p90 against bursty spend;
- the weekend lead time;
- a forecast the admin would have had to copy by hand;
- a stored figure that can go stale;
- a polled balance that lags the ledger;
- five balance writers and two "low balance" rules;
- a throttle that two webhooks could both pass.

**Consequence to track.** If a single outlier keeps the forecast high for
60 days and ties up capital the founder needs, revisit decision 1 (for
example, the second-busiest window). Malaysian public holidays are the next
gap if a transfer is ever late because of one.

### 2026-12-20 addendum — per clock hour, 24 hours of cover, one email per shortage plus an urgent one

**Context.** The founder (2026-12-20): the low-balance email "keeps coming" while the balance is in fact enough. Checked on production, read-only, over 10 Nov – 19 Dec (40 days):
- The email went out almost every day (log, 6–16 Dec), most of them at 00:00–00:25 Malaysia time. Decision 7 of the 2026-11-05 addendum resets the claim at each Malaysia midnight, so the first order after midnight sends a new email while the balance is still short. Every email went to all three active admins.
- Thursday at midnight the window jumped from 2 days to 5 (decision 2), so the required figure doubled (IDR 64 M → 120 M) with nothing having changed. On 10 Dec it asked for IDR 120 M against a balance of IDR 110 M; the next five days spent IDR 55 M.
- Decision 2's premise does not hold: all eight Digiflazz top-ups since 2 Nov went by Wise and landed the same day, weekends included (Sun 15 and 22 Nov, Sat 28 Nov). On 17 Dec the polled balance rose by IDR 130 M at 11:25 MYT, before the transfer was even recorded (13:36). The founder: Wise is instant, and Digiflazz confirms the receipt within about 10 minutes.
- `REFUND` has a writer since the 2026-12-01 addenda of ADR-102 / ADR-127 (`SupplierFundingService::recordOrderRefund()`); decision 4 of the 2026-11-05 addendum said it had none.
- Replaying the 40 days through the old rule: 23 emails, and still 2 days where the balance would have run out first.

The founder asked for a stress test before the build. The decisions below are what it settled (founder, 2026-12-20, in Malay).

**Decisions.** These revise decisions 1, 2, 4 and 7 of the 2026-11-05 addendum.
1. **Clock hours, not Malaysia days.** Spend is summed per clock hour (UTC) for the last 60 days. The forecast is the busiest run of `topup_cover_hours` hours (supplier setting, default **24**) in those 60 days. The 60 days stay, so two paydays always sit inside the history.
2. **No lead time in days and no weekend rule.** `topup_lead_days` and "Thursday to Sunday through Monday" are removed. `topup_cover_hours` is how long the balance must last before a top-up can land, including the time the founder needs to notice (asleep, away). If top-ups ever become slow, raise it in Middleware → Suppliers.
3. **A refunded drawdown is not spend.** A refund gives back every drawdown under its reference, so those drawdowns are left out in their own hour. Netting the refund in its own hour was rejected: a window could hold the drawdown but not its refund, which comes hours later.
4. **One email per shortage, not per day.** The shortage starts when the balance falls below the required figure (`low_balance_alerted_at` claimed) and ends only when it is back at the required figure **plus 10%** (both claims cleared). The 10% band means a small refund or a polled correction near the line cannot end the shortage and start a new email on the next order. A real top-up clears it. Nothing is sent on recovery.
5. **An urgent email, once per shortage.** It goes when the balance falls below the busiest `urgent_cover_hours` (default **6**, never more than the cover hours) × the margin. It has its own claim, `low_balance_urgent_alerted_at`. A drop straight past both levels sends only the urgent email.
6. **Past hours are cached until the hour turns**; only the current hour is read each time. The cost per check stays the same however many orders a supplier has. A row stamped just before the hour turned, or a refund of a past hour's drawdown, shows from the next hour (the late refund errs on the safe side). The index `sle_supplier_type_created_idx` already covers the read.
7. **Unchanged:** the floor (`low_balance_threshold`), `buffer_margin_pct`, the lower of the polled balance and the ledger, the three check points, one assessment for every reader (email, Dashboard chip and briefing, `/admin/balance`, MCP `operations-status`, daily log).
8. **Who gets the email** is now ADR-039's "Alert emails" setting (its 2026-12-20 addendum), not every admin.

**Replay.** The production ledger of 10 Nov – 19 Dec, replayed every 15 minutes through `SupplierBufferAlert` itself (a throwaway local database): 4 emails (Tue 10 Nov 20:15, urgent 23:30; Sat 14 Nov 20:30; Wed 16 Dec 21:30), against 23. In the same data each warning came at least 35 hours before the balance would have run out without a top-up, and no hour was short without an email.

**Consequence to track.**
- An email at 23:00 leaves about a day before the balance can run out. If a top-up ever takes longer (a Wise review, a Digiflazz delay on a holiday), raise `topup_cover_hours`.
- With an empty history and a floor, the urgent level is zero: only the floor email can fire.
