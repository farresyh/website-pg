# ADR-149: Affiliate portal Reports — a simple, brand-scoped Reports page for every Affiliate, built on ReportService through a whitelisting seam

> **Standing (2026-11-26):** In force. Adds an affiliate-portal read surface over [ADR-086](./ADR-086-reports-restructure.md)'s `ReportService` and a brand scope to [ADR-049](./ADR-049-customer-analytics-anl-1-4.md)'s customer segments.

**Status:** Accepted, 2026-11-26. Asked for by the founder in Malay on 2026-11-26. Decisions 1–3 are the founder's; the rest were Claude's draft, grilled with the founder the same day (two rounds, Q1–Q9), stress-tested for one definition per figure and no copied code (round 3, Q10–Q14), and settled as written. Code-traced against `ReportService`, `CustomerAnalyticsService`, `AffiliateEarningsService` and `Affiliate\OrderController` (read-only, no money is written).

## Context

**The ask (founder, 2026-11-26).** An Affiliate sees only its earnings balance, today's and this month's sales, its ledger and its order list. It cannot see the figures the admin Reports page shows: trend, best sellers, who its customers are. The founder wants a simple version of Reports in the partner portal so an Affiliate knows how its store sells and who buys from it.

**Not built before.** PRD §2 says an Affiliate "views own reports and analytics", but there is no RES/RPT requirement, ADR or §16 item for it, and no earlier attempt in the build logs.

**Production scale (read-only, 2026-11-26), paid non-test storefront orders:** PajoStore 418 orders / 244 customers / 12 games since 2026-11-10; OhahaStore (owned) 192 / 104 / 8; PekanGame (owned, primary) 199 / 105 / 17; FixFast Demo 4 / 2 / 1. Resellers, all channels: 83 orders in total (largest 54), every one through the WhatsApp bot.

**What exists (traced 2026-11-26).**
- `ReportService` (admin Reports, ADR-086/088/104/127): almost every method takes `?int $affiliateId` and scopes through `scopedOrders()` → `Order::scopeSoldByAffiliate()` (a wallet order is never a brand's), `paid_at` in KL days, money as `Order::netSalesSql()`. Profit comes from `order_profit` ledger rows, filed by recognition date (ADR-127 P1), split by `owner_type` into platform and affiliate.
- Its outputs are admin-shaped. Fields an Affiliate must never see (AGENTS.md "Platform cost structure is private"): `platform_profit` (in `summary()`, `dailyTrend()`, `gameBreakdown()`, `productBreakdown()`, and every `*Comparison()`), `margin_pct`, `market_rate_orders` (ADR-134), `reseller_rebates`, and `highlights().top_reseller`.
- `CustomerAnalyticsService` (ADR-049): one SQL aggregate grouped by `customer_email`. **Its segment, repeat flag and Source are computed from the customer's lifetime orders across every brand**; the Affiliate filter narrows only the period figures. Reused as is, a customer who spends at PekanGame would show as VIP on PajoStore's page — another brand's business leaking.
- `AffiliateEarningsService::dashboardStats()` sums `final_amount`; `ReportService` sums `netSalesSql()` = `final_amount − wallet refund`. For a storefront order the wallet refund is always 0 (`wallet_reseller_id` is null), so the two agree.
- An Affiliate's order detail already shows the customer's email, name and phone (`Affiliate\OrderController::show`).
- The portal has no chart library; the admin uses Recharts (ADR-104). Two admin files have no dependencies at all: `lib/date-range.ts` (the KL date presets; it has no Last month) and `components/reports/HorizontalBarList.tsx` (ranked bars).
- `AffiliateEarningsService::salesAggregate()` is a second, separate count of the dashboard's Sales today / this month.
- `CustomerFilters::withoutListFilters()` rebuilds the filter from its fields, so a new field is lost unless it is carried.
- `LedgerEntry::orderProfitDateSql()` is a `CASE`, so the profit queries cannot use an index on it (admin Reports has the same ceiling).

## Decision

1. **Every Affiliate gets the page**, owned brands included (founder). Wallet Resellers do not (decision 17).
2. **Top customers show the full email** (founder): the order detail already shows it.
3. **v1 scope (founder):** the five sections in decision 6.
4. **One seam, `AffiliateReportService`,** the only reader for these endpoints. It takes the `Affiliate` from `affiliate.context` (never a request parameter), calls `ReportService`/`CustomerAnalyticsService` with that id, and returns **an explicit whitelist** of fields per block (`Arr::only`), never a pass-through. A new admin field therefore never reaches the portal by accident.
5. **Brand-scoped customers.** `CustomerAnalyticsService` gains a brand scope: when set, the lifetime aggregate itself (segment, repeat, first order) is computed from that brand's orders only. The segment rule stays the one SQL `CASE` (ADR-049: "the only copy of the rule"); the admin page is unchanged (no scope set).
6. **Sections**, one date filter for the page (the admin presets; Compare with the previous period where the admin has it):
   - **A. Summary:** sales, orders, average order value, **my earnings** (the affiliate's `order_profit` rows, by recognition date, as in admin Reports), unique customers, repeat-customer %.
   - **B. Trend:** daily sales and orders; busy hours (24 h); highlights: best day, biggest order.
   - **C. Products:** best-selling games and products (sales, orders, my earnings).
   - **D. Customers:** new vs returning in the period; segment split (VIP, Frequent, Dormant, New, One-time) on brand-scoped figures; top 10 customers by spend (email, orders, spend); payment-method split.
   - **E. Order outcome:** delivered / failed / pending counts and success rate (`orderStatusFunnel()`).
7. **One endpoint:** read-only `GET /api/affiliate/reports?from=&to=` (a FormRequest; dates as `ReportService::dateRangeFromDates()`), returning every section at once, in the existing `account.type:affiliate` + `affiliate.context` group (reads stay open to a deactivated affiliate, as every other GET there).
8. **Portal page `/reports`**, built on the `components/ui` kit (ADR-038) and the ADR-104 tokens, styled after admin `/reports`. In the sidebar's Sales group after Orders; on a phone it sits in the More drawer (the ADR-112 phone bar is unchanged).
9. **Charts are plain CSS bars**, no chart library in the portal. Add Recharts only when a line chart or rich tooltip is actually needed.
10. **An owned brand (`is_owned`) never sees an earnings figure:** the My earnings card and the earnings columns are hidden (it has no markup, so they are always 0).
11. **Sales = what the customer paid** (`netSalesSql()`, transaction fee included), the same number as admin Reports and the portal dashboard's "Sales this month"; a tooltip says so.
12. **My earnings follow the ledger:** the affiliate's `order_profit` rows by recognition date (ADR-127), a correction on its own date, so they match the Earnings page and the monthly payout. A note says earnings count when the order is delivered, so an order paid on the last night of a month may earn in the next.
13. **Default range is This month**; the presets are the admin's, plus a new **Last month** added to the shared `date-range.ts`, so the admin gets it too.
14. **Compare with the previous period on the summary KPIs only** (sales, orders, average order value, earnings, customers); none for All time.
15. **A top customer links to `/orders` searched by that email;** no customer detail page in v1.
16. **Segments use the platform's thresholds** (VIP = lifetime spend ≥ `vip_spend_threshold_sen`, RM5,000 on prod; Frequent ≥ 20 orders; Dormant > 60 days; New ≤ 30 days; One-time), computed on the brand's own orders. VIP will usually be empty for now; each segment has a tooltip with its rule. A per-affiliate threshold waits until one asks.
17. **Resellers: not now.** 83 orders across all resellers, all via the bot; a wallet order's email is the reseller's own, so there are no customers to analyse; Billing/Activity/Rebate already cover their numbers. Revisit when a reseller passes ~300 orders a month or one asks. The seam is shaped so a reseller version adds a filter and a page, not a second calculation.
18. **Shared, not copied, frontend code:** `date-range.ts` and `HorizontalBarList.tsx` join `scripts/sync-shared-files.mjs` (ADR-128), edited in the admin only; CI's drift job guards the copies.
19. **One count of sales:** the portal dashboard's Sales today / this month read `ReportService::summary()` through the same seam, and `AffiliateEarningsService::salesAggregate()` is deleted.
20. **The server decides what is hidden:** for an owned brand the response carries `earnings: null` everywhere; the portal only hides nulls.
21. **The brand scope is a `CustomerFilters` field carried by `withoutListFilters()`,** so the stats are brand-scoped too (tested).

## Rationale

- Reusing `ReportService` keeps one definition of sales, profit dates and the wallet-order rule; a second calculation would drift from admin Reports.
- A whitelist is safer than a blacklist: `ReportService` grows with admin needs (ADR-134 added `market_rate_orders` without any portal in mind).
- The brand scope fixes a real leak in the reused segments, at the one place the rule lives.

## Consequence to track

- Tests: tenant isolation (affiliate A never sees B's numbers or customers); every response checked against a forbidden-key list (`platform_profit`, `margin_pct`, `market_rate_orders`, `reseller_rebates`, `top_reseller`, `cost*`); brand-scoped segment differs from the global one for a cross-brand customer; summary totals match the portal dashboard for the same day.
- Tests also walk the whole JSON, nested keys included, for the forbidden list; and the dashboard's Sales this month equals the Reports summary for This month.
- Performance: one request runs about 20 queries over the brand's paid orders (hundreds today). Same ceiling as admin Reports. Add a short per-affiliate cache when Pulse shows the endpoint over 500 ms (a `ponytail:` note in the seam).
