# ADR-158: Event promos and affiliate-paid discounts — a short campaign anyone can use once, paid by our margin on an owned brand and by a held part of the affiliate's balance on theirs; an affiliate's voucher is taken from its balance

> **Standing (2026-12-26):** In force. Revises [ADR-118](./ADR-118-marketing-campaigns.md) (V1, V2 and V5, for event promos only) and [ADR-153](./ADR-153-marketing-vouchers-charged-to-an-envelope.md) (decision 2: an affiliate's brand may get a voucher, paid by that affiliate). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted, 2026-12-26. Grilled with the founder and stress-tested against real code and read-only production data the same day (trace below). A second stress test after the founder's yes added decisions 22–28; none changes the founder's answers. **Build starts only after the CS assistant is Live and steady** (founder).

## Context

**The ask (founder, 2026-12-26).** A short campaign for Christmas, payday or 11.11: a promo code with a percentage, a budget and dates, for every customer, once each. It can run on an owned brand or an affiliate's brand, and an affiliate's campaign is paid by that affiliate. A voucher for an affiliate's brand works the same way: RM30 comes out of its RM300 balance.

**What the code does today (traced 2026-12-26).**
- A promo code belongs to a KOL campaign on the primary brand, for new customers only (ADR-118 V1, V5). `CampaignService::priced()` takes the discount off `selling_price` and off `platform_profit`, and refuses any basis but Standard.
- An affiliate with a wholesale tier is priced on the **Affiliate** basis, so its orders would all be refused. A lapsed tier falls back to Standard and still earns a markup.
- A voucher with no order can be issued for an owned brand only and is charged to the Marketing Budget (ADR-153).
- An affiliate's balance is Σ `ledger_entries`. A delivered order writes one `order_profit` row with `orders.affiliate_profit`. The column and the writer both accept a negative figure.
- Withdrawals are opened by the platform on the 1st (`AffiliateWithdrawalService::plan()`), and the debit happens at approve.

**Production (read-only, 2026-12-26).** PajoStore is the only real affiliate brand: all 1,628 orders on the Affiliate basis; 1,195 delivered in 60 days, average RM81.12, affiliate profit 5.62% of sales (4.49% to 5.83%); balance RM3,787.91; tier fee RM0. The busiest brand-day in 60 days was 58 orders. On owned brands' Standard orders over the same time, the 2% floor would refuse 4 of 988 at 5% off and 118 of 988 at 10%.

## Decision

**The event promo**

1. **One promo engine, a second kind.** `campaigns.kind` is `kol` or `event`. An event promo is one campaign row with exactly one code; it uses the same quote, reserve, commit, restore and reopen. No fee, clip terms, share or statement.
2. **Existing readers cannot see an event by accident.** `Campaign` gets a global scope `kind = kol`; `EventPromo` is a second model on the same table, scoped to `event`. `PromoCode::campaign()` reads both. Fees, clips, the scorecard, the close journal, the envelope and the voucher pickers therefore keep today's rows with no filter to remember.
3. **Fields:** brand, name, code, percentage, budget, start and end (both required), and optional maximum discount and minimum order (on the price before the discount). Percentage and brand are fixed once redeemed. An admin creates it; an affiliate cannot.
4. **Every customer, once per promo.** Same identity test as ADR-118 (`PromoCustomer::sameAs()`: email, phone or player account), compared only with that promo's own redemptions. A redemption that is still held, in whole or in part, counts as used: a full refund frees the customer, a partial delivery does not. Using another promo before does not matter.
5. **It ends at the first of:** the end date, the admin ending it, or the budget. An order whose discount is larger than what is left is refused, never given a smaller discount. An unpaid order holds its share until it expires, so a promo can look used up for a while.
6. **One code per order, normal purchases only.** No member price, Night Market or joki, as today. A voucher may still pay for the order.
7. **No KOL credit.** An event redemption never attributes a customer (`attributionFor()`, `claimLaterOrders()`), and its order keeps the KOL the customer already belongs to. Today `CheckoutService` stamps the redeemed code itself; that line applies to KOL codes only. An event redemption does not count as "holds a KOL code" either.
8. **Its own lock.** An event reserve locks its own code row only. A KOL reserve keeps the brand lock over KOL codes.

**Who pays**

9. **The payer is frozen when the promo is made** (`campaigns.funded_by`: `platform` or `affiliate`), read from `is_owned`. Flipping `is_owned` later changes no running promo.
10. **Owned brand:** as a KOL code today. The discount lowers our `platform_profit`, Standard basis only, the 2% floor stays. The budget is a cap, not money set aside, and nothing is charged to the Marketing Budget.
11. **Affiliate brand:** the discount lowers `orders.affiliate_profit` instead, which may go below zero. `platform_profit` is what it would have been. Affiliate and Standard bases are both accepted, since a lapsed tier prices on Standard. No margin floor: the budget covers the loss, and the form shows the expected profit or loss per order.
12. **The budget is held, not debited (founder).** Nothing is written to the ledger when the promo is made. The discount reaches the balance inside the order's own `order_profit` row, at delivery.
   - Held = for an open promo, the larger of budget and used; for a closed one, used; less what delivered or settled orders already took. Computed from the redemptions, never stored.
   - A `committed` redemption, or a `restored` one that kept a part, has reached the ledger. A `reserved` one has not.
13. **One "available" figure:** balance − open withdrawal tickets − held − tier fees due before the next payout. One service (`AffiliateFunds`) computes it. It is read, under the affiliate's `ledger_accounts` lock, by: making a promo or raising its budget, issuing a voucher (decision 16), and `plan()` for the monthly payout. Each refuses, or pays out, only what is available.
14. **A tier fee ignores the hold.** It may use the whole balance, so a promo never makes an affiliate lose its tier.
15. **Agreement is recorded.** The form requires a note on how the affiliate agreed. The portal shows the affiliate its promos (budget, held, used, orders) and "available" beside its balance. There is no approve button in v1.

**An affiliate's voucher**

16. **It is debited in full at issue**, because the customer then holds the value. `vouchers.charged_affiliate_id` names the payer, frozen at issue; null is today's behaviour. The ledger row is `voucher_issued` on the affiliate, in the voucher's own transaction. No platform ledger row and no envelope posting. It is refused above "available". An expiry date and the agreement note are required.
17. **The unspent part comes back once to the affiliate** (`voucher_returned`): on a revoke, on expiry through ADR-153's daily and pre-close sweep, and on a restore after expiry, with ADR-153's key shapes. One writer, beside `MarketingVoucherCost`. Lock order: redemption → voucher → ledger account.
18. **It is not a marketing voucher.** `isMarketing()` and `scopeMarketing()` exclude it. It cannot be merged with any other voucher, refunded in cash, or linked to a KOL campaign. It pays for an order like any voucher: the affiliate earns its normal profit on that order.

**The books**

19. **No new account and no change to the close equation for a promo.** Sales are booked after the discount, the discount shows as contra-revenue (4010, relabelled "Promo discounts"), and commission expense is lower by the same amount.
20. **An affiliate's voucher moves a claim, not profit:** affiliate earnings down, vouchers outstanding up. It is never an expense, breakage or an envelope cost. It stays in vouchers outstanding until its close-out row is written, not until its expiry time; otherwise a voucher that expires at the last second of a month leaves a gap until the sweep.
21. **The commission statement shows the cost.** Commission by rate is shown before the discount, then one "Promo discounts" line, from the orders' `promo_discount_sen`. The voucher rows already fall under adjustments. The statement must still tally with the ledger.

**Added by the second stress test**

22. **One page, two tabs.** Admin → Campaigns has **KOL** and **Event promos**, each with its own list, form, detail page and endpoints. A KOL is judged on new customers and fees; an event on budget, orders, discount and profit. One table for both would show empty columns and mix the totals.
23. **A code is edited only through its own kind.** `PATCH /promo-codes/{id}` finds a code by id whatever its campaign, so it could raise an event's budget past "available". The KOL route refuses an event code; the event route goes through the hold check.
24. **The KOL scorecard's "redeemed" test changes** from "the order has a promo code" to "the order's code is the code it is attributed to". Otherwise a KOL customer's later order with an 11.11 code counts as a KOL redemption.
25. **Cancel-and-replace stays inside one promo.** `abandonedCheckoutOf()` looks for an unpaid checkout across the brand's codes; for an event it looks at that promo only. The refusal has its own text: "once per customer", not "new customers only".
26. **Lock first, then read.** Every writer that reads "available" takes the affiliate's `ledger_accounts` lock as the first statement of its transaction. Under MySQL's REPEATABLE READ a read before the lock would keep an old balance (ADR-118 met this in `reserve()`). Order: ledger account → promo code.
27. **The once-per-customer check narrows in SQL** (email, phone or player ID, inside that promo's redemptions), then `sameAs()` decides. Today's check loads every row into PHP, on each total preview; an event would grow it on its busiest day.
28. **A hold can delay a payout by a month.** The payout opens once, on the 1st. A promo still open then keeps its hold out of that payout, and what it frees on the 5th waits for the next 1st. The form warns when the dates cross a 1st, and the payout worklist and the portal show the held amount as the reason.

29. **An affiliate's voucher is not cash in the accountant's cash flow.** Its movement (issued less returned) leaves the Affiliates line and the Customers line and is listed as a non-cash item, as a director-paid expense is. Without this the statement shows cash "paid to affiliates" and "received from customers" that never moved; the total is right either way. The month-end pack lists each voucher's issue and return as rows.

## Accounting proof (simulated, 2026-12-26)

The design's figures were put through the real checkout, delivery, settlement and month-close code in a throwaway test: a promo that left the affiliate a small profit, two that cost it money, one order failed and refunded, one paid on 30 September and delivered on 1 October, and an affiliate's voucher issued in September and spent in October. September and October were both closed.

- Close gap 0, journal debits equal credits, profit and accounting bridges unexplained 0, and the commission statement tallies, in both months of every run.
- Order profit on the platform ledger: RM20.21 with and without the promos. Operating profit differed by 33 and 5 sen, all of it gateway fees: the customer paid less, so the gateway took less.
- The voucher left sales, commission, breakage and profit unchanged, and showed the mislabelled cash flow that decision 29 fixes.
- Not simulated, since the code does not exist yet: the hold, the return of an expired voucher (decision 20) and a foreign order. They stay in the build's tests.

## Worked example (affiliate, 5% off)

An order of RM81.16 where the affiliate normally earns RM4.56, with a RM30 budget:

| Moment | Customer | Hold | Affiliate's balance |
|---|---|---|---|
| Checkout | pays RM77.10 plus the payment fee | RM30.00, of which RM4.06 reserved | no change |
| Delivered | has the item | RM25.94 | +RM0.50 (4.56 − 4.06) |
| Failed and refunded instead | gets a RM77.10 refund voucher | RM30.00 again | no change |

At 10% off, the order costs the affiliate RM3.56 net.

## Rationale

- **Hold, not debit.** A debit at the start needs a second movement for every end: the unspent part, a late failure after the promo closed, a month closing in between, and a new claim line in the close. A hold needs none, and the affiliate sees the same RM270 available of RM300.
- **Off `affiliate_profit`, not a separate funding row.** Every later path uses `revenue − cost − affiliate_profit` (resend ADR-105, combo residual ADR-107, real cost ADR-111, failover, partial settlement) and leaves `affiliate_profit` alone or takes its share. They stay right with no change.
- **A voucher is different.** Its value is already with the customer and can be spent on any day, so it is a debt, not a plan.

**Rejected.** (i) Debiting the budget at creation. (ii) A second promo system. (iii) A filter on each campaign reader: about ten places, and one forgotten filter puts a promo in a KOL's books. (iv) Capping the discount at the affiliate's profit on each order: at 5.62% it allows almost nothing (founder). (v) A smaller discount when the budget is nearly gone: the customer sees one price and pays another. (vi) Charging an owned brand's event promo to the Marketing Budget: the discount is already in our order profit, so it would count twice.

## Code trace

| Path | Result |
|---|---|
| `creditOrderProfit()`, `reverseOrderProfit()` | Write the signed `affiliate_profit`; a reopen gives the discount back. No change. |
| `DeliveryBooking::book()` | Profit and `campaigns->commit()` run under one order lock and transaction, so the hold falls when the balance does. |
| `OrderSettlementService` | A full failure credits no profit and restores the promo. A partial splits `affiliate_profit` and the promo by the same share, to within 1 sen. |
| `LateFailureReopenService` | The ledger goes up and the redemption returns to `reserved`, so "available" does not move. |
| Resend, combo, real cost, failover, `OrderCost` | Residual formula, `affiliate_profit` untouched. No change. |
| `RecognisedRevenue`, commission lines, `ordersUndelivered` | Read `selling_price` and the ledger. Balanced with no change. |
| `voucherBreakageLines()` | Already skips a gift voucher with no order. |
| `AffiliateController` delete | Must also refuse while a promo holds money or an affiliate-paid voucher is open. |
| Foreign orders | Budget and discount in MYR, converted once with the price (ADR-154). No change. |

## Consequence to track

- **A balance can still go slightly below zero:** an order that failed, then was delivered after its promo closed and the money was paid out (ADR-118 V9 never blocks a delivery). It is flagged `over_cap` and the next profits cover it.
- **A customer whose promo order is refunded after the promo ended** gets back what they paid, so buying the same package again costs them the discount. Resend first: it keeps the price (founder informed).
- **For the accountant, at the December pack:** an affiliate-paid discount is shown as a lower sale (4010) and an equally lower commission (6100). Profit is the same if they prefer it as money recovered from the affiliate; only the lines change. A month's commission can be negative if promos cost more than the affiliate earned.
- **One per person is by details, not identity.** New email, phone and player account together pass. The budget limits the damage.
- **A KOL can lose a new customer to an event.** One code per order: a new visitor from a KOL's link who uses the 11.11 code instead is not credited to that KOL (decision 7).
- **Fix first, on its own:** `BuyerPromo::membership()` takes `promo_discount_sen` off `selling_price`, which is already after the promo, so a receipt understates what a member would have saved. Display only; its test repeats the mistake.
- **Tests before money code:** "available" under two racing writers (payout against a new promo; two vouchers), two checkouts for the last of a budget, the same customer twice at once, late failure after close, partial delivery with a negative affiliate profit, a voucher expiring at a month end, a statement that tallies, and platform profit equal to the sen with and without an affiliate promo (Malaysian orders; a foreign order's rounding stays with the platform, as today).
- **Build in three PRs, released together:** (1) the engine, the hold and the payout, money code with no screen; (2) the admin form and list, the portal, the statement line and the storefront messages; (3) the affiliate's voucher.
- KOL campaigns, their fees and marketing vouchers on owned brands do not change.

### 2026-12-27 addendum: decided while building PR 1 (engine, hold, payout)

None changes the founder's answers.

1. **A closed promo stays closed.** Once ended, past its end date, or switched off, it can't be edited or reopened; a new offer is a new promo with a new code. So a closed promo's hold can only fall. Its budget running out does not close it: a refund frees room again.
2. **An edit is refused only when it holds more.** The rule compares the hold before and after the change with what was available before it. Lowering a budget or renaming a promo passes even when the balance has since fallen below the hold.
3. **Ending also switches the code itself off**, in the same transaction. A checkout waiting for the code's row reads that row fresh, but reads the campaign from its older snapshot, and would have taken the discount after the end.
4. **`AffiliateFunds::lock()` takes three locks:** the ledger account, the affiliate's promos, then their codes. The codes make a checkout that is taking a discount finish before the hold is read. Everything after them is one plain snapshot, so the balance and the redemptions can't come from two different moments.
5. **The once-per-customer check fails closed.** If a redemption's order is too new for this transaction to see, the checkout is refused before anything is paid. It locks redemptions, never another buyer's order, which would deadlock with that order's delivery.
6. **Two more KOL readers found outside Eloquent's scope:** the report assistant's `llm_report_campaigns` view, and the voucher form's campaign rule (it checks the table directly). Both now read KOL campaigns only.
7. **The existing new-customer rule does not run for an event**, so a reseller's own email or phone may use one too ("every customer", decision 4).

### 2026-12-27 second addendum: decided while building PR 2 (screens, statement)

None changes the founder's answers.

1. **The two tabs are two routes:** `/admin/campaigns` and `/admin/campaigns/events`, so each has its own link, list and detail page (decision 22).
2. **Used and held are sums in SQL,** one grouped query for any number of promos (`PromoCodeRedemption::usageOf()`, `AffiliateFunds::heldFor()`). PR 1 loaded every redemption into PHP, on each total preview and each list. Still never a stored counter.
3. **One package check for both kinds** (`PromoPackageCheck`): the form's preview runs the checkout's own discount rule on every package the brand sells, at that brand's price. The KOL form uses it too, so it now leaves out games hidden from the shop.
4. **`EventPromoReport` feeds the admin and the portal,** on Reports' own sales and ledger profit. The portal never receives our profit.
5. **The statement reads the redemption, not only `promo_discount_sen`** (decision 21): a partly delivered order gave away only the part it kept. A discount given back in full later still shows in its month, because the delivery row and the reversal are both in the ledger; so a past statement never changes. The headline commission stays the net figure, and the CSV has the discount as its own column.
6. **A code before its start says "has not started yet",** not "has ended".
7. **No share link without a live domain:** the shop's address then falls back to ours, where the code is refused.
8. **The hold starts when the promo is made, not on its start date,** so the form's payout warning counts from today to the end date (decision 28).

The accounting proof above is now a permanent test (`EventPromoAccountingTest`): a promo that leaves a profit, one that costs money, a failed and refunded order, and one paid in September and delivered in October. Both months close with a gap of 0, the journal and bridges balance, the statement tallies, and our profit per order equals an order without a promo.

### 2026-12-27 third addendum: decided while building PR 3 (the affiliate's voucher)

None changes the founder's answers.

1. **One lifecycle, two payers.** ADR-153's rules for giving back the unspent part (revoke, expiry sweep, restore after expiry, once per key) moved to an abstract `VoucherCost`. `MarketingVoucherCost` and `AffiliateVoucherCost` say only which vouchers are theirs and write their own books. `VoucherCosts` holds both, so revoke, restore, the daily task and the month close never ask who paid. The task is now `app:return-expired-vouchers` (`voucher-expiry`).
2. **The payer is read from the brand inside `VoucherService::issue()`,** not passed in, so no caller can charge the wrong book. `Affiliate::paysForDiscounts()` is the one rule for promos and vouchers.
3. **Only a Super Admin can issue one,** as for an event promo: it spends an affiliate's money. The form shows what is available.
4. **A double submit is one voucher.** The second request waits for the affiliate's lock, then finds the first one's voucher; without that it would be refused for the money the first had just taken.
5. **A restore is in the close-out or on its own, never both.** Both sides now compare the same stored `restored_at` with the expiry. ADR-153 asked the clock a second time, which could give a restore in the expiry's last second back twice.
6. **No close check for it.** The claim lasts until the return row exists (decision 20), so a voucher that was not swept leaves no gap; a marketing voucher still has its check, because its envelope posting is dated the expiry day. A voucher that ends with a month's last second therefore comes back in the next month's books and statement.
7. **The affiliate reads the voucher's code, never the customer or the admin's reason.**
8. **The statement printed an unrelated order's number** on a row whose reference had the same id as an order. It now reads an order number only from a row about an order.

`EventPromoAccountingTest` has a second case: one voucher spent in part and then expired, and one never used that ends on 30 September. Both months close with a gap of 0, nothing is breakage, our profit per order is unchanged, and "Paid to affiliates" is 0 when no payout was made.
