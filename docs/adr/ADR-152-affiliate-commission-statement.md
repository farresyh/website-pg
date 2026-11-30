# ADR-152: Affiliate commission statement — a monthly statement of account (PDF) with order detail (CSV), read from the ledger

> **Standing (2026-12-01):** In force. Reads the affiliate ledger ([ADR-002](./ADR-002-ledger-based-balance-not-a-mutable-column.md)) on one date basis, the ledger row's `created_at`, the same as the monthly payout ([ADR-132](./ADR-132-affiliate-monthly-auto-payout.md)); decision 10 makes `recognised_at` ([ADR-127](./ADR-127-financial-truth-dated-facts.md)) equal to it for every automatic credit, so portal Reports ([ADR-149](./ADR-149-affiliate-portal-reports.md) decision 12) agrees too. Adds the statements to the month-end pack ([ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) 2026-11-25 addendum). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted, 2026-12-01. Grilled with the founder (Q1–Q15), then stress-tested by three read-only reviewers, one per layer (ledger and tally; surfaces and privacy; month-end pack and maintainability). Their findings are folded into the decisions below.

## Context

**The ask (founder, 2026-12-01).** A Reseller can download a Payment Receipt PDF for every Add Balance (ADR-131). An Affiliate has nothing like it for its earnings. The founder wants a commission statement: the month's orders, the commission rate and the total commission. The affiliate downloads it from the portal; the admin downloads the same file from the Withdrawals page and keeps it for internal records.

**What the code does today (traced 2026-12-01):**

- An affiliate's balance is its `ledger_entries` rows (`owner_type = affiliate`). Three app writers, all through `LedgerService::credit()`: `creditOrderProfit()` (`order_profit`, once per order, at delivery or a partial delivery's settlement), `AffiliateTierFeeService::chargeCycle()` (`affiliate_tier_fee`) and `Admin\WithdrawalController::approve()` (`withdrawal`, at approval, not at ticket open, `reference_id` = the ticket). `created_at` is not fillable, so nothing backdates a row, and `LedgerEntry` refuses update and delete. The rows inside a past month never change.
- `creditOrderProfit()` stamps `orders.recognised_at` and then writes the rows, two separate `now()` calls. Reports and the Monthly Summary date commission by `LedgerEntry::orderProfitDateSql()` (`recognised_at`); the balance, the cash position and the payout cut-off use `created_at`. On prod the largest gap is 1 second and no row has crossed a month yet, but a delivery at 23:59:59.9 MYT would split the two.
- The per-order commission the portal shows is the ledger credit (`Order::earnedProfitsFor()`). `orders.affiliate_markup_pct` stores the markup at checkout; it is applied to the wholesale price, so commission is not `rate × sales`. A partial delivery keeps `final_amount` at the full price and prorates the commission.
- The payout ticket (`AffiliateWithdrawalService::plan()`) is `min(balance at cut-off, current balance) − fee reserve`; the reserve is not stored. The ticket snapshots the bank details (`withdrawals.bank_*`).
- Two DomPDF documents copy the same letterhead markup and build the seller block twice: the KOL Sales Statement (`CampaignStatementPdf`, ADR-118) and the Purchase Balance receipt (`ResellerWalletReceiptService`). The KOL one omits the address.
- `App\Support\Csv` has no guard against formula injection; three exports (Customer Analytics, Reports, Rebate) call `fputcsv` themselves with customer names and emails.
- The portal and the admin download helpers revoke the object URL right after `click()`, which can cancel the download in Safari.

**Production, 2026-12-01 (read-only).** Five affiliates. Affiliate ledger types: `order_profit` (1,076 rows, none with a reason) and `affiliate_tier_fee` (2). The owned brands PekanGame and OhahaStore have 561 `order_profit` rows of RM 0. PajoStore, November 2026 (MYT): 507 recognised orders, RM 30,419.40 sales, RM 1,683.26 commission (122 orders at 5% markup, 385 at 6%; effective 5.53% of sales). Its balance at the 1 December cut-off is RM 1,683.26, equal to payout ticket #1 (`payout_period` 2026-12, Pending). November is not closed yet.

## Decision

1. **One statement per non-owned affiliate per Malaysia calendar month**, available once the month has ended, for every month with at least one ledger row, including a month that paid nothing out (Q1, Q2, Q3). Owned brands (`is_owned`) never get one. A soft-deleted affiliate with activity in the month is included in the month-end pack.
2. **One date basis: the ledger row's `created_at`** (MYT month bounds). Opening + lines = closing by construction, and closing equals the payout ticket's cut-off balance.
3. **Statement of account (PDF)**, in English (Q8), titled "Commission Statement" (Q7), never "invoice", on the shared letterhead (decision 9):
   - number `CS-<affiliate id, 4 digits>-<YYYYMM>` (Q11), period, affiliate business name; the bank from the payout ticket opened from this month (its snapshot, so a later bank change never rewrites it), account number masked to its last four, and the holder. A month with no ticket shows no bank line (Q4);
   - opening balance;
   - commission: per markup rate (orders, order amount, commission) and in total;
   - tier fees; payouts approved in the month, each with its ticket number; any other row type as "Adjustment" with its reason, so a future writer cannot break the tally;
   - closing balance, asserted equal to opening + lines;
   - one note under it: "Payout ticket #N: RM X. RM Y remains in the balance." when a ticket was opened from this month (never labelled a fee reserve, never a status, Q9), "No payout: below the RM 10 minimum." when the closing balance is under it, otherwise "No payout ticket was opened from this balance." (the affiliate's current bank details are not a fact about a past month, so a missing bank is not given as the reason).
4. **Order details (CSV):** one row per commission line: order number, recognised date (MYT), game, package, order amount (`final_amount`), delivery status, markup %, commission (the ledger amount), customer name (unmasked, Q5), email, phone and player ID masked (`ContactMask`; a login order uses `publicPlayerLabel()`). Written through `App\Support\Csv`.
5. **Never shown:** wholesale price, `cost_price`, `standard_selling_price`, `platform_profit`, the tier's markup, supplier names.
6. **One builder.** `AffiliateStatementService` (beside `AffiliateEarningsService`, explicit `owner_type`/`owner_id` filter; orders loaded through `Order` by the rows' `reference_id`) returns the month's figures; one PDF renderer and one CSV writer read them. Computed on demand: no table, because ledger rows in a past month cannot move and the header reads the ticket snapshot.
7. **Surfaces.** One "Download" control (a popover: Statement PDF, Order details CSV):
   - Portal: a Statements list on the Withdrawal page, newest first. Routes in the affiliate group (reads pass a read-only affiliate), throttled.
   - Admin: on each affiliate ticket on the Withdrawals page, for the month the ticket pays (`payout_period` − 1 month), in the existing `super_admin,admin` withdrawals group, throttled. A month without a ticket is reachable through the month-end pack (Q10).
   - Month-end pack: every statement PDF of the closed month (Q6), and a pack check that the statements' closing balances sum to the close's frozen affiliate earnings position.
8. **CSV formula injection fixed at the seam** (Q13): `Csv::toString()` prefixes `'` to a text cell starting with `= + - @`, tab or CR (numbers stay numbers), and the Customer Analytics, Reports and Rebate exports move onto `Csv`.
9. **Shared document parts** (Q14): one Blade letterhead partial (title, logo, seller name, registration number and address) used by the receipt, the KOL statement and this statement; one seller block on `PlatformSettings`; `ContactMask::accountNo()` replaces `AffiliateBankDetailsService::lastFour()`; the receipt uses `MalaysiaTime::TIMEZONE`; one portal download helper for the receipt and the statement; both apps revoke the object URL after the download starts; the reseller receipt route is throttled too.
10. **Root fix of the date gap** (Q12): `creditOrderProfit()` takes one timestamp and writes it to `recognised_at` (when it stamps it) and to the rows' `created_at`. A row is still dated the moment it is written, never earlier.
11. **e-Invoice** (Q15): whether affiliate commission needs a self-billed e-Invoice (LHDN lists commission to agents and dealers) is added to the accountant's questions, PRD §16 item 206. It does not block this build.

## Rationale

- **Ledger, not orders:** the payout amount is a ledger figure; a statement read from `orders.affiliate_profit` could disagree with the ticket.
- **Summary by rate:** the markup applies to the wholesale price and can change mid-month, so one rate times sales never equals the commission.
- **On demand, not frozen:** freezing guards inputs that can move. The money rows cannot; the one input that could (the bank in the header) is read from the ticket snapshot.
- **Fix at the seams:** the CSV guard, the letterhead and the download helper each have one home, so this statement adds no third copy and the existing documents get the fixes for free.

## Consequence to track

- **Tally test:** opening + lines = closing, and closing equals the ticket's cut-off balance, for a month with commission at two rates, a partial delivery, a tier fee, an adjustment and a withdrawal; a delivery across midnight on the 1st lands in one month on every reader.
- **Tenant and privacy tests:** an affiliate cannot fetch another affiliate's statement; the fields in decision 5 are absent from the PDF text and the CSV; a formula-injection name is neutralised.
- **Pack check:** the sum of closing balances equals the frozen affiliate earnings position.
- Customer names appear unmasked in the CSV although email, phone and player ID are masked (founder, 2026-12-01). The pack carries PDFs only, so no customer data enters it.
- Skipped: a `(owner_type, owner_id, created_at)` index on `ledger_entries`; add it when one owner passes about 200k rows.
