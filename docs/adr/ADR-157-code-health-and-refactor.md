# ADR-157: Code health — CI-checked limits, and a refactor that changes no behaviour

> **Standing (2026-12-26):** In force. The 2026-12-25 and 2026-12-26 addenda narrow decision 10: until the December close, figures wait; a same-output refactor of the screens, `ReportService`, `TransactionRegisterService`, an order's cost and the ringgit look of step 1.4b does not.

**Status:** Accepted, 2026-12-25 (founder). The plan was stress-tested against the code before any refactor was written. Work order: PRD §16 item 237.

## Context

A full audit on 2026-12-25 found the code sound in structure (little dead code, 0.3–0.7% duplication in the backend, storefront and portal) and heavy in a few places:

- `OrderFulfillmentService` 1,021 lines of code without comments, the admin Orders page 981, `ReportService` 929, `routes/api.php` 859.
- The admin panel repeats itself: about 46 RM formatters, 76 files with the same dialog frame, about 312 lines shared by the Affiliates and Resellers pages.
- `AGENTS.md` asked for files under about 500 lines and nothing checked it. The rules CI checks (colour tokens, generated copies, route access) held.

## Decision

1. **A rule that matters gets a check.** What cannot be checked is guidance and says so.
2. **Size cap: 500 lines of code per file, comments and blank lines not counted.** Our comments carry the reasons and must not be the thing people cut. Files already over it are listed with their present size, which may only fall; a hotfix may raise one in the same PR, with its reason beside it. Generated copies, dictionaries and theme data are exempt.
3. **Larastan at level 1, no baseline.** The trial gave 12 findings there, one a real defect (a missing import in the wallet limits guard), against 825 at level 2, nearly all about Eloquent's types. A baseline of hundreds of ignored errors would hide the next real one. Raise the level only when the new one can start clean.
4. **A refactor PR changes no behaviour.** No feature, API, database or visible change in it. A bug found on the way gets its own PR.
5. **Extract on the third copy,** and only copies that behave the same. The RM formatters do not all: some print thousands separators, one brackets negatives, one says "unknown". Only the identical ones merge; making the rest look alike is a visible change for the founder to choose.
6. **Public surfaces stay.** The methods of `OrderFulfillmentService` that others call keep their names and meaning; the inside moves out behind them. Queued jobs and listeners are never renamed or moved, because a job queued before the deploy names its class.
7. **Split by responsibility, not by line count.** Moving `Order`'s methods into traits only hides the size. A group leaves the model when it has a meaning of its own; otherwise it stays.
8. **Routes:** the first match wins, so a split is proved by an identical `route:list` before and after, plus `RouteAccessTest`.
9. **Money core last, one PR per step,** each with the full suite, the MySQL concurrency suite and the browser tests, and each released apart from other work so it can be reverted alone.
10. **Reports and accounting are not touched until the December close is done.** A moved figure in the middle of a close cannot be told from a wrong one.
11. **Not in this work:** the supplier call that runs inside the order's row lock. Changing it changes behaviour; it needs its own ADR.

## Rationale

Checks come before the refactor so that what is cleaned stays clean. The order runs from low risk to high, so the method is proven on admin screens before it reaches paid orders.

## Consequence to track

- The list of oversized files is the progress measure. It should be empty, or hold only files we chose to keep, at the end.
- A cap can push people to split badly. If a split makes a flow harder to follow, raise that file's limit and say why in the list.

### 2026-12-25 addendum — What waits for the December close is a figure, not a file

Founder, 2026-12-25. Decision 10 read literally held back every accounting and Reports screen. Its reason covers less: a figure that moves in the middle of a close. So until the close is done:

- **Waits:** code that works a figure out (`ReportService`, `TransactionRegisterService` and what they call), and any change to how a figure looks on an accounting or Reports screen.
- **Does not wait:** a refactor of those screens that prints the same thing, once the screens it touches are compared before and after in a browser.

### 2026-12-26 addendum — `ReportService` does not wait for the December close

Founder, 2026-12-26. Read against the code, the close takes no sales or profit figure from `ReportService`: accounting only uses its `dateRangeFromDates()`, which turns two dates into a time range. So of the two services named above:

- **`ReportService` goes now,** provided its old and new versions return the same for every figure on production data (read-only) before the merge. `dateRangeFromDates()` stays as it is.
- **`TransactionRegisterService` still waits.** Its rows go into the accountant's month-end pack, and it is 40 lines over the cap, so waiting costs little.
- What works out the close itself (`MonthlyAccountingSummaryService`, `MonthCloseService`, the settlement matching) and any change to how a figure looks still wait.

### 2026-12-26 second addendum — nor does `TransactionRegisterService`

Founder, 2026-12-26, the same day. This replaces the "still waits" point above. The register calculates nothing for the close: it lists existing rows, and only its screen, its export and the month-end pack's CSV read it. The reason to wait was that a difference during the close would be hard to trace, and a comparison on production answers that: old and new must give the same rows and the same CSV for every closed month, or it does not merge.

The third point stands: what works out the close itself, and how a figure looks, still wait.

### 2026-12-26 third addendum — Phase 5, the money core, step by step

Decisions 5, 6, 7, 9 and 11 were tested against the code before phase 5 began, at the founder's request. They hold. What the trace added:

1. **Four steps, small pieces first.** 5.1 takes the shared pieces out of `OrderFulfillmentService`; 5.2 the combo; 5.3 `OrderController`; 5.4 `Order`, in two parts (point 7). The combo and the single order use the same pieces, so moving the combo first would have copied them or made two classes call each other.
2. **`CheckoutController` leaves the list.** It holds 434 lines of code, under the cap, with one responsibility. It is skipped for the reason Price Sync was. Splitting working checkout code to no end is risk without gain.
3. **The service is built one way, by the container.** Thirteen places in twelve files built it by hand, so each new dependency had been added as an optional argument with a default to spare them. A missing one would then have been silent. All its dependencies are now required and nothing builds it by hand.
4. **Passing tests are not enough proof.** Swapping the order of the profit credit and the voucher commit left all 225 fulfillment tests green. So each step also records every query with its values, every transaction edge, log line and queued job, test by test, on the old code and the new, and the two must match. The swap above shows up in 118 tests.
5. **Lock and transaction edges do not move.** An extracted class works under the caller's lock and in its transaction, and says so. The supplier call inside the lock (decision 11) stays as it is.
6. **Built like phase 4** (founder, 2026-12-26): one PR per step, merged to `staging` in order, released when the founder asks. Each step stays its own merge commit, so a release can still stop at any one of them and a fault can be reverted alone (decision 9).
7. **An order's cost waits for the December close.** `Order::effectiveCostPriceSen()` and the cost basis behind it feed the cost of sales in the close (`FundedCostOfSales`), which the addenda above hold back. So 5.4 moves the resend rules and the earned profit now, and 5.4b moves the cost after the close; `Order` leaves the size list then.

### 2026-12-26 fourth addendum — an order's cost does not wait for the December close

Founder, 2026-12-26, the same day. This replaces point 7 above. An order's cost moves now, provided the old and new code give the same figures on production data (read-only) before the merge, and it stays its own PR so it can be reverted alone. The comparison covers what the close reads from it: the cost of sales by month and by day, the monthly summary and the register.

The rest of decision 10 stands: the classes that work out the close itself are not refactored, and how a figure looks does not change, until the December close is done.

### 2026-12-26 fifth addendum — the last ringgit look does not wait either

Founder, 2026-12-26, the same day. Step 1.4b is three texts on two accounting screens and Reports: the "ours … vs gateway …" line on a mismatched settlement row (list and detail), and the reseller rebate note. They get the thousands separator and the space the rest of the admin has. The figure comes from the backend unchanged, and the accountant's pack and every CSV are built there, so nothing the close reads or files moves. SGD and PHP charges and bracketed negatives stay as they are.

What still waits for the close, if anyone wants to change it: the classes that work out the close itself. No refactor of them is planned; they are under the size cap.
