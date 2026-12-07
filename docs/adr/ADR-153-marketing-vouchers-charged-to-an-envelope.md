# ADR-153: Marketing vouchers — an admin-issued voucher is charged to the Marketing Budget envelope, owned brands only, with an expiry, a campaign link and a return of what is never spent

> **Standing (2026-12-07):** In force. Revises [ADR-024](./ADR-024-voucher-at-checkout.md) (2026-10-12 addendum decision 4: a revoked or expired admin voucher now gives back its unspent part; PRD §16 item 83), [ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) (2026-10-10 addendum decision 11: the admin-issued voucher line leaves operating profit) and [ADR-118](./ADR-118-marketing-campaigns.md) (the revenue-share base, scorecard sales, qualified customers and CAC). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted, 2026-12-07. Grilled with the founder (S1–S7), then stress-tested against real code and read-only production data (code-trace pass below). The stress test added decisions 6, 7 and 9 and the idempotency and lock rules; it changed none of the founder's answers.

## Context

**The ask (founder, 2026-12-07).** The founder issued three RM43 gift vouchers for a KOL's room tour (reason "Room UC - KLUQ"). A KOL fee and a PekanClip payout come out of the Marketing Budget envelope; these vouchers did not. The founder's rule: a voucher the platform creates, for any of its brands, is a marketing cost and is charged to Marketing Budget.

**What the code did (traced 2026-12-07):**
- `VoucherService::issue()` with no `order_id` makes a `gift` voucher and debits the platform ledger by its face (`voucher_issued`, ADR-024 2026-10-12 addendum). The Monthly Summary subtracts the same face from operating profit as "Admin-issued vouchers (no order)" and adds the unspent balance back as breakage when the voucher expires or is revoked (ADR-083 decision 11, ADR-127 P1).
- An envelope is an allocation of profit (ADR-083 2026-10-10 decision 1). Operating profit is allocated across envelopes at the month close; a cash expense recorded on an envelope is kept out of operating profit so it is not counted twice (decision 11, Q9). So a gift voucher's cost was shared by every envelope in the founder's split, not charged to Marketing Budget.
- A voucher is a payment instrument, not a discount: `voucher_discount` never touches `platform_profit` or `affiliate_profit`. On a third-party Affiliate brand the Affiliate still earns its markup on a voucher-paid order, funded by the platform.
- A KOL code and a voucher stack. A KOL's revenue share and the scorecard's sales read `selling_price` (`RecognisedRevenue::attributedSales()`, `ReportService::campaignBreakdown()`), so a free order would earn the KOL a share. A voucher has no campaign; CAC is fees ÷ qualified customers.
- `expires_at` is optional on a gift voucher. A voucher with none never returns its unspent part.
- The platform ledger's `voucher_issued` debit is never given back on revoke or expiry (PRD §16 item 83, waiting for "the first admin-issued voucher").

**Production (read-only, 2026-12-07).** Gift vouchers: 3, ids 46, 47, 50, RM129, PekanGame, issued 2026-12-02 and 2026-12-04, no expiry; redeemed by orders 1715, 1716, 1887 (Delivered, none attributed to a KOL code), RM1.98 unspent. Every other voucher is `customer_cash`. No gift voucher has ever expired or been revoked. September–November are closed; no gift voucher or gift breakage falls in them. Marketing Budget holds RM19,274.05.

## Decision

**What a marketing voucher is**

1. **A marketing voucher is a `gift` voucher with no `order_id`**: one an admin issues (`VoucherController::store()`), or a merge target whose sources are all marketing vouchers. It is derived, not stored (ADR-024 2026-10-12 rejected a "kind" column as a second source of truth). A sandbox order's compensation voucher is `gift` with an `order_id`, so it is not one; `merge()` refuses to mix a marketing voucher with any other voucher.
2. **Owned brands only (S3).** `CreateVoucherRequest` accepts only an `is_owned` brand, and the panel's brand picker lists only those. Failed-order (`customer_cash`) vouchers are unchanged on every brand.
3. **An expiry date is required (S2).** The create form fills today + `marketing_voucher_expiry_months` (a platform setting, default 3, editable in the panel); the admin may change it per voucher. A merge of marketing vouchers needs an expiry unless a source has none (the existing ADR-036 rule, which keeps the three legacy vouchers valid).

**The charge and the return (S1, S6)**

4. **Issuing charges the envelope at once, in the same transaction.** One envelope posting of a new type, `marketing_voucher`, one line of −face on the envelope named by the platform setting `marketing_voucher_envelope_id` (set in the panel, like `clip_payout_envelope_id`; issuing is refused while it is unset), dated the Malaysia day of issue. The platform-ledger debit stays as today. A `marketing_voucher` posting is system-written only (`isManual()` false), needs no proof (the voucher row is the record) and cannot be voided by hand.
5. **The unspent part comes back, once.** One seam (`MarketingVoucherCost`) is the only writer of marketing-voucher postings and of their ledger reversals; each event writes both, in one transaction:
   - **revoke:** +balance at the moment of revoking, dated now;
   - **expiry:** +`balanceAsOf(expires_at)`, dated the Malaysia day of `expires_at`;
   - **restore after close-out** (a reserved redemption given back after the voucher expired; `revoke()` already refuses a voucher with an open redemption): +restored amount, dated now.
   The ledger side is a new platform ledger type `voucher_returned` (positive), referencing the voucher. Each event carries a unique idempotency key (`marketing-voucher:{id}:charge`, `marketing-voucher:{id}:close-out`, `marketing-voucher-restore:{redemption id}`) on a new nullable unique `budget_envelope_postings.idempotency_key` and the ledger's existing one, so a retry or a race writes nothing twice.
6. **Expiry is swept by a daily task and by the month close.** A `TaskSchedule` task (ROUTINE) returns every marketing voucher whose `expires_at` has passed and has no close-out yet. `MonthCloseService::close()` runs the same sweep for the month before computing it, so a month never closes with an expiry unreturned. Without this, a close run before the daily task would leave the return dated in a closed month (refused by `AccountingPeriod`) and a gap in that month's cash equation.
7. **An expired voucher cannot be revoked.** `revoke()` checks `isExpired()`. Today revoking an expired voucher books its balance as breakage twice (once at expiry, once at revoke; production has no case). This closes that for every voucher.

**The books (revises ADR-083 decision 11)**

8. **Operating profit no longer subtracts admin-issued vouchers, and voucher breakage no longer includes marketing vouchers.** Both now live in the envelope, like every other envelope expense. The Monthly Summary shows one information line, "Marketing vouchers (Envelope), net" (charges − returns in the month, from the postings). `ReportService::profitBridge()` drops its `admin_issued_vouchers` row in the same change (its `unexplained_difference` test holds them together); the month-end pack labels and the admin summary page follow. The formula change touches no closed month: proven on production, September–November have 0 admin-issued vouchers and 0 marketing breakage.
9. **The envelope checks know the new type.** `CashPositionService::envelopeIdentity()` counts a `marketing_voucher` posting by its signed amount (its `match` has no default, so a missing case fails loudly). The evidence gate (`AccountingEvidenceService`) and the manual-expenses information line leave it out. The cash equation is unchanged: Σ envelopes is the same as before; only which envelope bears the cost moves. Vouchers outstanding stay a claim, as today.

**Campaigns (S4, S5; revises ADR-118)**

10. **The marketing-voucher-paid part of an order is not a KOL's sales.** One helper on `RecognisedRevenue` gives an order's customer-paid sales (recognised sales less its marketing-voucher share; on a settled partial delivery, the share `OrderSettlementService` already computes). The revenue-share base, the campaign statement lines, the scorecard's sales and its qualified-customer test all read it. A customer whose first order was paid fully by a marketing voucher qualifies only by returning with a paid order. The `customer_cash` part of an order still counts: it is the customer's own money.
11. **A marketing voucher may name a campaign.** A nullable `vouchers.campaign_id`, chosen on the create form. The scorecard shows "Voucher cost" per campaign (charges − returns of its vouchers in the range) and CAC becomes (fees accrued + voucher cost) ÷ qualified customers. The envelope posting's own `campaign_id` stays null: on a posting it means cash paying a KOL fee (ADR-118 V12), and setting it would count as fee paid.

**Transition (S7)**

12. **The three existing marketing vouchers are charged in December** by a one-off artisan command, run after the release that ships decisions 4–9 and before December is closed: one `marketing_voucher` posting each (−RM43), dated its issue day, with the decision 5 idempotency key; a second run changes nothing. They keep no expiry; their RM1.98 stays charged as history. Their ledger debits already exist and are not touched.

## Rationale

- **One seam, both books.** Every way a marketing voucher's cost moves (issue, revoke, expiry, restore after close-out) goes through one writer that updates the envelope and the platform ledger together, with one invariant test: for every marketing voucher, Σ envelope postings = Σ ledger rows = −(face − returned). That is what closes item 83 rather than patching it.
- **Charged at issue, not at redemption.** The founder wants the Marketing Budget balance true at any time, like PekanClip. Expensing the face at issue and returning the unspent part keeps ADR-083's timing (an admin voucher is a cost when issued), so the cash equation, vouchers outstanding and undelivered orders keep their definitions. Charging at redemption would change six readers and the timing the accountant owns (ADR-083 2026-10-11 decision 4).
- **Its own posting type.** An `expense` posting is cash leaving the company: it needs proof at the close, it shows in the manual-expenses line, and the admin can void it. A voucher has none of those properties.
- **Expiry by date, not a revoke.** "Expired" (the customer did not use it) and "revoked" (an admin cancelled it) stay distinct in the books and the reports.

**Rejected.** (i) A locked month-close allocation line: no job, but Marketing Budget would read high all month (founder, S1). (ii) Reusing `expense`: see above. (iii) Charging at redemption: see above. (iv) Letting a third-party brand use marketing vouchers, or zeroing its markup on the voucher part: the first funds another company's commission from our budget, the second changes order pricing (S3). (v) Tagging the envelope posting with the campaign: it would read as a fee payment.

## Consequence to track

- **Proven on production (read-only, 2026-12-07):** December operating profit to date RM3,301.50 → RM3,430.50 (+RM129); Marketing Budget RM19,274.05 → RM19,145.05 (−RM129) once decision 12 runs; Σ envelopes after the December close identical either way. September–November unchanged.
- **Lock order:** voucher → redemption → envelopes, on every path (issue, revoke, restore, the sweep, the close). The sweep against revoke and against restore gets a subprocess concurrency proof (`tests/Concurrency`).
- **Release order:** set the two platform settings in the panel, then run decision 12's command, then close December.
- **The accountant:** the statutory books are unchanged (the cost and its timing are as before); only the internal allocation moves. Tell the accountant with the December pack.
- The `pekangame-accounting` skill's admin map and month-close notes gain the marketing-voucher line once built.
- PRD §16 item 83 is replaced by this build.
