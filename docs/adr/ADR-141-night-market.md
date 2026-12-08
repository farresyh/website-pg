# ADR-141: Night Market — a weekly, per-customer set of discounted package cards that gives customers a reason to come back

> **Standing (2026-11-29):** In force — opt-ins move to the shared subscription store with one STOP and one brand resolver (2026-11-29 addendum, with ADR-068). Accepted (design only) by the 2026-11-27 addendum: owned brands only, email-OTP identity, a new NightMarket pricing basis, cut 60–90% of markup with a 1.5%-of-cost floor, no weekly budget. Extends [ADR-027](./ADR-027-vip-membership.md) (identity, member price) and [ADR-118](./ADR-118-marketing-campaigns.md) (no stacking); refines [ADR-116](./ADR-116-customer-order-notifications-over-whatsapp.md) (marketing consent, one email exception) and [ADR-123](./ADR-123-public-game-id-checker.md) (bottom nav). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Proposed, 2026-11-14. PRD §16 item 187 (group E: a new feature, after the backlog). Discussed with the founder in Malay on 2026-11-14. Decisions 1–4 are the founder's. Decisions 5–20 are Claude's draft and are open. The founder chose to record the idea now and build it only after PRD §16 groups A and B are cleared (decision 1 of the founder's 2026-10-08 rule). Before Accepted it needs AGENTS.md lifecycle step 2 in full: the grill, then the money code trace (the checklist under Consequences), then a simulation through the real pricing seam on production orders.

## Context

**Where the idea came from.** Two references the founder shared:
1. A short on Panera's coffee subscription. The video claims subscribers visited 8× as often as the average customer and about 30% also bought food. Its lesson: the cheapest product doesn't have to make money; its job is to bring the customer back, and the profit comes from other products. (The 8× and 30% are the video's claims, not checked.)
2. A video explaining VALORANT's Night Market: six hidden cards per player, each a random discounted skin (10–49% off). The top-tier skins never appear, each player gets at least two premium cards, and no weapon appears twice. It runs once per Act (roughly every two months) for 12 days to over 4 weeks, announced about a week ahead. Players wait for it because it is rare and predictable, and they share what they got. The video also says it has gone stale: purely random cards disappoint ("a skin for a gun I never use"). The fixes players ask for are a reroll, a wishlist, and cards based on what the player actually uses. How Riot picks each player's cards is not public.

**The business goal (founder, 2026-11-14).** For the next two to three months the priority is a large customer base. Breaking even is acceptable; profit can wait.

**Production, read-only, 2026-11-14** (delivered storefront orders, reseller wallet excluded):
- 201 distinct customer emails since September; **138 (69%) bought once**. November so far: 301 orders from 193 customers.
- Repeat buying is mostly same-day: of 119 repeat gaps since 2026-10-05, 79 were under a day, 36 were 1–8 days and 4 were over 8 days. The data covers six weeks, so a monthly rhythm can't be seen yet.
- The "coffee and food" shape exists. Orders under RM10 are 43% of orders and 6% of profit. Orders of RM60 or more are 14% of orders and 64% of profit.
- Best sellers: PUBG 325 UC, MLBB MY 112 Diamonds, 14 Diamonds, First Topup 50+50. The Weekly Diamond Pass is bought again and again by the same customers (MY: 9 orders from 3 customers).
- Busiest hour is 16:00 MYT (MLBB events usually drop at 4 pm on Friday). There is a second peak from 19:00 to 23:00. Friday has about twice the orders of any other day.
- Brands: OhahaStore 125 orders, **PajoStore (third-party) 125**, PekanGame 70. Half the storefront volume is on a brand with no consumer Membership (ADR-061).
- Membership: Tier 1 RM6.90 (quota RM335, 50% off the markup), Tier 2 RM19.90 (quota RM605, 70% off the markup). 4 active members, 6 member orders in total.
- Package markup is 15% almost everywhere. PajoStore prices at wholesale tier 8% on cost plus its own 6% markup.

**How price works today** (`OrderPricingResolver`, `PricingService`, `MembershipPricingService`):
- Guest on an owned brand: `cost × (1 + markup%)`.
- Member: `cost × (1 + markup% × (1 − discount%))`. Member price overrides every other basis, and `affiliate_profit` is 0. The quota is debited at the member price; if it doesn't cover the order, the order falls back to the normal price without blocking checkout.
- Third-party affiliate: `cost × (1 + tier%) × (1 + affiliate markup%)`. Platform profit is the tier part; the affiliate's is its markup.
- A campaign promo code applies only to the Standard price, never to Member (CAMP-3). So the codebase already refuses to stack discounts.

## Decision

### Founder decisions (2026-11-14)

1. **Cards are unique per customer.** No two customers are meant to see the same set.
2. **Everyone can see the Night Market**, not only members.
3. **Third-party affiliate brands should be able to run it too.** How the discount is shared is decision 15, still open.
4. **Weekly, on Friday**, rather than every two days. The founder leaned to Friday and asked about a two-day cycle. The recommendation was weekly (decision 6), and the grill confirms it.

### Draft for the grill (Claude, 2026-11-14)

**When**

5. **It opens Friday 20:00 MYT and closes Sunday 23:59 MYT.** Not at 16:00. At 16:00 on an MLBB event Friday, customers already arrive to buy at full price, so a discount then would only give away margin on orders we would get anyway. Instead, a banner during the 16:00 rush says "Night Market opens at 8 pm tonight", so the same visitor comes back a second time. 20:00 sits inside the evening peak, and three nights give customers who aren't paid on Friday a chance too.
6. **Weekly, not more often.** Rarity is what makes customers wait. VALORANT's runs every two months and still went stale. A discount that is almost always on teaches customers never to pay full price, and pulling it back later feels like a price rise. The repeat data and the Weekly Pass already follow a weekly rhythm. At about 200 customers a month, two schedules can't be A/B tested, so pick one and measure (decision 20). Reasons to come back between Fridays belong to member pricing on small packs (decision 19), not to a more frequent Night Market.

**What each customer gets**

7. **Identity.** On an owned brand, the member's email (OTP, ADR-027). On a third-party brand, which has no membership, a verified phone or email. How it is verified is open.
8. **Cards are deterministic per identity and week.** A seed from the identity and the ISO week picks the cards, so reloading shows the same cards. New cards come only with the next Friday.
9. **The card pool comes from what the customer actually buys:** the games they bought, packs around their usual size, and one size above it to nudge a bigger order. A customer with no history picks a game first (VALORANT's wishlist idea), and the cards come from that game's best sellers.
10. **Guards on the pool:** at least one card is a big pack (the RM60+ band that carries the profit); no package twice; packages whose markup is too small for the discount to mean anything are left out (14 Diamonds makes RM0.11); combo packages and joki are out unless the code trace shows they are safe.
11. **The discount is a cut of the markup, never of the price**, the same shape as member pricing. The price can't go below cost by construction. Each card draws its cut at random from a range the admin sets in the panel (for example 60–90% of the markup). The customer sees ringgit saved ("Jimat RM5.38"), not a percentage, as campaigns already do (CAMP-3).
12. **Reroll.** Possibly one free reroll a week. **Never a paid reroll:** paying for a random chance is close to gambling (Malaysian law, CHIP's terms).

**Who can buy, and at what price**

13. **On an owned brand, everyone sees their cards, but only a member can buy.** The Night Market becomes the door into Membership. This one is still open: the founder leaned to "for everyone" for viewing; whether buying is member-only goes to the grill.
14. **Discounts never stack.** A member pays the lower of the member price and the card's price, never both. A card is worth showing only if its cut is deeper than the member's tier (Tier 1 50%, Tier 2 70%). A promo code is refused on a Night Market price, as it already is on Member (CAMP-3). Store credit (a voucher) is payment, not a discount, so it is still allowed.
15. **On a third-party brand, the cut is shared in proportion.** The same markup-cut percentage applies to our tier markup and to the affiliate's own markup. Worked example: 112 Diamonds, cost about RM7.61, a 50% cut. PajoStore's price goes from RM8.71 to RM8.15: our share falls from RM0.61 to RM0.30 and PajoStore's from RM0.49 to RM0.24. The affiliate opts in from the portal, because it cuts their earnings. The portal shows only "Night Market cuts your markup by X%", never our tier percentage (AGENTS.md: platform cost structure is private). Considered and not preferred: we fund the whole cut (most of our margin on another brand's sale), or the affiliate funds it alone (they won't join).
16. **Limits.** Each card can be bought once per identity per week, in place of the member quota. Whether a member's Night Market order also debits the member quota is open. A third-party brand, where anyone can get an identity, also has a weekly ringgit budget using ADR-118's campaign budget mechanism. When it runs out, the cards show as sold out.

**Spreading the word and measuring**

17. **Announce it ahead.** VALORANT's is announced about a week early. For us: PekanGame's TikTok and Instagram (the `pekangame-video` skill), email to members, and WhatsApp only to customers who opted in (ADR-116: no cold reachout).
18. **The reveal is part of the product.** Cards flip one by one, and a result can be shared to social media.
19. **The "coffee" is separate and stays member pricing:** the Weekly Pass and small packs near cost for members. This proposal doesn't change member pricing; any change there is its own ADR-027 addendum.
20. **The first four to six weeks are an experiment.** Measured weekly: customers who came back during the Night Market, members who joined from it, total discount given against the extra profit it brought, and the share of Night Market orders that would have been bought at full price anyway. Whether to change the schedule is decided only after that.

## Rationale

- **The problem it targets is real and measured:** 69% of customers buy once. The Panera lesson is about visits, and the Night Market gives a weekly reason to visit.
- **It sells the "food".** The deepest card is always a big pack, where 64% of our profit is.
- **Rare and predictable beats frequent.** That is what makes customers wait for VALORANT's, and frequency is what wore it down.
- **Cards from purchase history fix what went stale in VALORANT's.** We have the history and Riot's design ignores it.
- **A cut of the markup reuses the member pricing shape**, so it can't go below cost, and one rule explains it on every brand.
- **No stacking follows the codebase's existing stance** (CAMP-3, member price overrides).

## Consequence to track

- **Money code trace before Accepted** (AGENTS.md lifecycle step 2). Every writer and reader of:
  - `selling_price`, `platform_profit`, `affiliate_profit` and `pricing_basis` (a new basis, or Member/Standard with a flag?);
  - every recompute path: resend (ADR-105, which freezes the member markup), combo residual (ADR-107), real cost at delivery (ADR-111), partial delivery (ADR-094);
  - the affiliate ledger split (ADR-060), the member quota debit, the ADR-118 campaign budget and margin floor;
  - reports, the Monthly Summary (does a Night Market discount get its own line, like "KOL promo discounts"?), analytics, and the affiliate portal.

  Each margin claim is checked per pricing basis: Standard, Member, Affiliate tier, Affiliate-lapsed.
- **Simulation:** the weekly discount bill at November's volume through the real `OrderPricingResolver`, against the founder's break-even budget (profit since October is about RM1,000).
- **Guest checkout (ADR-011) is unchanged.** Identity is the member's email or a verified contact for this feature only, not a customer account.
- **A sore point to accept knowingly:** a customer may see a friend get the same pack cheaper. The page has to say that every customer gets different cards.
- **Load:** a Friday-evening burst on the card endpoint. ADR-014 and ADR-077 caching apply; cards are computed once per identity and week and then cached.

### 2026-11-27 addendum — grilled, stress-tested and simulated; Accepted (design only)

**Status:** Accepted (design only), 2026-11-27. Grilled with the founder in Malay in five rounds (Q1–Q32), then stress-tested against the real code in three parallel read-only passes (checkout and pricing; ledger, fulfillment and compensation; downstream readers, identity and storefront), the top findings re-verified by hand, then simulated through the real pricing seam on production orders. This addendum overrides decisions 5–20 above wherever they differ. Build is PRD §16 item 187 (moves to group A as a buildable, settled design).

**Input that shaped it.** A competitor comparison on mobile (rapspoint.com: 61 running CSS animations on its homepage against our 1; a real-time purchase ticker; a live flash-sale countdown; a labelled centre "Menu" button) and two short marketing-psychology carousels the founder shared (bundle "free" framing, honest scarcity, gain framing, "the customer is the hero"). Each idea was kept only where it can be true for us.

#### Who, where, when
1. **Every owned brand, current and future** (`affiliates.is_owned`; today PekanGame and OhahaStore). The gate reads the flag, never a list of brands, so a new owned brand gets Night Market by turning its brand switch on, with no code change. Not third-party affiliates such as PajoStore: there the affiliate keeps its own markup, so the platform would fund the whole discount. Replaces decisions 3 and 15. Night Market is an advantage of being an owned brand.
2. **Identity is the existing email + OTP token** (ADR-027's 2026-08-29 addendum: Plunk OTP, 30-day token scoped to the brand), opened to everyone, not only members. No password, no `Customer` table: ADR-011 stands. The OTP routes move behind a neutral "verified email" seam gated on *Membership OR Night Market enabled* (today they sit behind `membership.enabled`). At checkout the server **overwrites** `customer_email` with the token's email (as ADR-068 decision 16 does), never trusting the client's.
3. **The gate copies Joki's:** global switch AND brand flag AND `is_owned` (`jokiEnabledEffective()`), exposed to the storefront as one `nightMarketEnabled` flag next to `membershipEnabled`.
4. **Weekly, Friday 20:00 to Sunday 23:59 Malaysia time** (decision 5 confirmed). Every window and week key goes through `App\Support\MalaysiaTime`; the week key is the Friday of that window.
5. **Anyone verified can buy** (decision 13 resolved: not member-only; four active members today).

#### The cards
6. **Four cards a week, one free reroll.** The reroll replaces every card not yet bought; bought cards stay. Never a paid reroll (decision 12).
7. **Cards are stored, not regenerated from a seed** (replaces decision 8). They are generated and saved in a `night_market_cards` table on the first open of the week: brand, customer identity, week, package, cut (‰), reveal and reroll state, and a reservation (`reserved_order_id` + status). Stored rows survive mid-week catalog changes, carry the reroll and the lock, and record shown / revealed / bought for measurement.
8. **The pool follows purchase share** over the last 90 days: e.g. 70% MLBB and 30% PUBG gives three MLBB cards and one PUBG card, at least one card per game bought, at most four games. Purchase history counts **across the owned brands**; card sets are **per brand** (the token is per brand). A customer with no history picks a game first and gets that game's best sellers.
9. **One "upsize" card:** one size above the customer's usual pack (not a forced RM60 pack). It invites a bigger order; its ringgit saving is naturally the largest.
10. **Excluded:** joki, login top-up, and any package whose saving at the maximum cut is under **RM0.50** (panel setting). **Combo is included** with a lower maximum cut (decision 13 below). A package whose margin is 1.5% of cost or less is excluded by the same RM0.50 rule, with no extra code.
11. **Each card can be bought once, quantity 1**, by the identity it was dealt to. The identity for this limit, and for "a deep cut needs one Delivered order", is the campaign's `PromoCustomer` (email OR phone OR player account in the same game family), not email alone, so five emails on one MLBB account still get one card per package. A card with no Delivered order behind the identity is dealt only from the shallow half of the range.

#### Money
12. **The card stores its cut, never a ringgit price.** The price is computed at checkout from the package's current `cost_price` and `standard_selling_price` (cost moves during a weekend: price sync, combo recompute, landed FX). The card page shows the same live calculation, so "Jimat RMx" can move slightly within a weekend. The order then freezes it at creation (ORD-9).
13. **One formula, in sen, in one pure method.** `margin = standard_selling_price − cost_price` (the stored figures, which already cover combo and `combo_override_price`; owned brands price exactly like Standard via `storefrontPriceTerms()`). `cut = intdiv(margin × cut‰, 1000)` (rounds in our favour, as the promo code does). `floor = ceil(cost × night_market_min_profit_pct_of_cost)`. `price = cost + max(floor, margin − cut)`. Panel settings, all on `PlatformSettings` and named for Night Market (not the campaign's floor, which is a percent of price): cut range **60–90% of markup**, combo maximum **80%**, minimum profit **1.5% of cost** (founder: keep 1–2%, never sell at cost), minimum saving **RM0.50**, alert threshold. The stricter of range and floor wins. Invariant test: price ≥ cost + floor for every basis, combo and override.
14. **A new `PricingBasis::NightMarket`**, not "Standard plus a flag". The promo refusal is `basis !== Standard` (`CampaignService.php:282`, verified), so a flag would let a KOL code stack on a card. The card is decided only inside `OrderPricingResolver::resolveStorefront` (an optional card argument; refused when a tier applies, i.e. a third-party brand): the lower of the member price (or Standard when not a member) and the card price wins. When the card wins, `membershipId` is null, so the quota is never debited (decision 16 resolved: no quota debit). `membership_id` and `member_discount_percent` stay null on a Night Market order; `normal_selling_price` holds the Standard counterfactual. That reuse is safe because both readers of it filter on `membership_id` (`Admin/MembershipController.php:163-170`) or `pricing_basis = member` (`ReportService.php:876-886`) — verified; its documentation (`PricingResolution`, `ReportAssistantService`, `OrdersWorkbook`) changes to "Standard counterfactual for a discounted basis", with an invariant test that a Night Market order never carries `membership_id`. `affiliate_profit` is 0 on owned brands (prod: every owned-brand order since 1 Nov), asserted in a test.
15. **The card is a fourth checkout instrument** beside voucher, member quota and promo, with the same lifecycle and no new call sites: claimed under a row lock in `CheckoutService::reserveAll`, released in `OrderPaymentOutcomeService::applyFailed` (failed or expired payment) and in `OrderSettlementService::settle` (compensation), committed in `OrderFulfillmentService::commitInstruments`. A `NightMarketCardService` with reserve / commit / restore, shaped like `CampaignService`. Two tabs paying the same card: the second fails closed, as a voucher does. `card_id` is in the validated request, so the idempotency payload hash covers it; validity is judged at order creation, not again at reservation.
16. **Release after failure:** the card returns only on a **full** failure (undelivered share = 1, full voucher), and can be bought again only before Sunday 23:59. A partial delivery keeps the card claimed. Resend and failover keep the same order, so the card stays claimed.
17. **No stacking:** a promo code is refused (by the basis); a voucher is allowed (it is payment, reducing `final_amount`, not the price). When a card and a promo code both reach checkout, the server answers a coded 422; the storefront hides the promo field on a card checkout.
18. **No weekly budget** (founder; replaces decision 16's budget for this scope). The cost is bounded per card by the floor and per identity by "four cards, once each". In its place: a **kill switch**, and a weekly **email alert** to the founder when the week's total saving passes a panel threshold (it informs, it never stops sales). No "Sold out" or "Almost gone" labels exist, because nothing runs out.
19. **"Never at a loss" is "rarely and slightly at a loss".** Since 1 Nov, 15 storefront orders had a real cost above their checkout cost (largest RM2.67, largest relative 25.7% of cost). The floor absorbs a rise up to 1.5% of cost; above that a Night Market order loses `rise − floor`, already reported by `app:alert-order-losses` (which must report the Night Market basis separately, not tell the founder to build wallet `max_price`). The gateway fee cannot cause a loss: `transaction_fee` is charged to the customer on top (average RM0.48 charged against RM0.49 recorded since 2 Nov), and the compensation voucher excludes it.
20. **Accepted consequence: fewer automatic failovers.** Failover needs the sibling's residual profit ≥ the storefront floor (`OrderFailoverService.php:110-114`). At about 1.5% margin, a sibling costing more rarely qualifies, so more failed Night Market orders end Failed + voucher instead of rescued, and an admin resend to a dearer package asks for an override reason more often (`ResendImpact::overrideRequired`). Resend, combo retry, real-cost reconciliation and partial settlement otherwise behave exactly as for any order: every one is a residual on the frozen `selling_price` and never re-prices (verified). The `PricingBasis` docblock that still says resend recomputes via the pricing services is corrected in the build.
21. **No new accounting line.** A card price is the transaction price (as a member price is), so revenue at `selling_price` is correct and the Monthly Summary's "Less: KOL promo" has no Night Market counterpart. Management reports get a Night Market line: the Membership tab's `membershipBreakdown()` (which matches `member` / `standard` exactly) gains a Night Market bucket.

#### Experience
22. **Display:** the struck-through normal price, the Night Market price and "Jimat RMx" — ringgit, never a percentage. Copy puts the customer first ("Kad pilihan untuk kau minggu ni", "Sebab kau selalu top up MLBB"). The "free item" bundle card ("112 Diamonds + 14 PERCUMA") is phase 2, and only when the free part's normal price is covered by the real saving. Rejected: "660 UC + 660 UC PERCUMA" for a combo — prod confirms a combo is exactly the sum of its legs (1320 UC RM84.34 = 2 × RM42.17), so the claim would be a misleading price indication (Consumer Protection Act 1999).
23. **Honest scarcity only:** a countdown to Sunday 23:59 and "four cards, once each".
24. **The reveal:** the four cards flip one by one on the week's first open, then show directly; off under `prefers-reduced-motion`. **Share** through the phone's native share sheet with a link (a generated card image is phase 2).
25. **When closed:** the page shows a countdown and four face-down cards; a visitor can verify their email early. When open and not verified: "Sahkan email untuk buka kad kau". On Friday the 16:00 banner says "Night Market buka jam 8 malam".
26. **Notifications, opt-in:** one message when it opens (Friday 20:00), by email and, for those who opt in, WhatsApp. WhatsApp marketing needs a **separate consent** from receipts (PDPA: a different purpose; `WhatsappContact` models receipt consent), recorded with time and source; `STOP` revokes both. Sends go through `CustomerNotificationService` and the paced `WhatsAppOutbox` lane, never a burst at 20:00 (OpenWA is an unofficial session). The email goes through `PlunkMailer` with an unsubscribe link, the second email exception after membership (the customer is identified by email), which refines ADR-116's "never email" for this one purpose.
27. **Admin order view:** a "Night Market" tag (today any unknown basis falls through to "Standard" at `OrderDetailCards.tsx:129`), a price breakdown like the member block (normal price, Night Market saving, cut % of markup, whether the floor set the price, profit), the card's week and reference, and a Night Market filter if the order list filters by basis. A test fails if a basis has no label.
28. **Endpoints:** the cards endpoint is a client-side fetch with the bearer token (like `/membership/me`), cached in Redis per (brand, identity, week) and invalidated on reroll and purchase; never through Next's server data cache, which could serve one person's cards to another.

#### Measurement (decision 20, made concrete)
29. **Baseline** (owned brands, Delivered, no wallet, Friday 20:00–Sunday): 27–33 orders and 20–25 customers a week (2–22 Nov); 29% of the 218 customers since September bought more than once. **After six weeks it worked if** unique customers in the window rise ≥ 50% (about 35+ a week), the repeat rate rises above 29%, and the window's net profit (after savings) is not below baseline. Otherwise change it or stop it. The funnel (dealt, revealed, bought, opted in) comes from the card table and the consent rows; failed-order and failover rates of Night Market orders are watched too (decision 20).

#### Simulation through the real seam (production, read-only, 2026-11-27)
`OrderPricingResolver::resolveStorefront` reproduced `selling_price` exactly for **302 of 302** standard, no-promo, Delivered owned-brand orders since 2 Nov. Applying decision 13 to each: **80%** of orders' packages qualify (saving ≥ RM0.50 at the maximum cut). If *every* qualifying order in the window had used a card — an upper bound, since a card covers only four specific packages per customer:

| Week | Window orders | Qualifying | Window margin | Saving at 75% cut | Saving at max cut | Profit left at max cut |
| --- | --- | --- | --- | --- | --- | --- |
| 2 Nov | 26 | 16 | RM133.76 | RM97.71 | RM105.10 | RM28.66 |
| 9 Nov | 21 | 17 | RM59.75 | RM44.32 | RM53.21 | RM6.54 |
| 16 Nov | 24 | 21 | RM155.02 | RM115.59 | RM138.76 | RM16.26 |

So the worst case gives away most of the weekend's margin and never goes below the floor in aggregate, which is the founder's stated trade for the next two to three months (customer base first, break-even acceptable). The alert threshold should start around RM100 a week.

#### Storefront changes decided in the same grill
30. **Bottom nav** on an owned brand: Home · Membership · [Night Market] · Menu · Support. Track Order leaves the bar (it is the header's primary button) and joins the Menu grid. Until Night Market ships, the centre stays Menu with a visible label. A third-party brand keeps Home · [Menu] · Support. Recorded in [ADR-123](./ADR-123-public-game-id-checker.md)'s 2026-11-27 addendum.
31. **The Menu drawer becomes a three-column grid of boxes** (icon above label) in PekanGame's own style (ink border, neo shadow, Phosphor icon in the primary colour), not the competitors' dark neon.
32. **The Membership tab stands out without renaming it:** always coloured (not the muted inactive grey), a small badge, and a one-time shine on load, off under `prefers-reduced-motion`. No continuous pulse.
33. **Quick Top-Up is removed on mobile** (it duplicated the first six Popular Picks directly below it); desktop keeps it until the Night Market card takes that slot beside the hero. The admin also reorders games so Popular Picks doesn't open with four MLBB tiles.
34. **A recent-purchases ticker** under the mobile banner: real Delivered orders only, showing game, package and minutes ago — no name, phone or email. Scoped to the brand with `forStorefrontBrand` plus `wallet_reseller_id IS NULL` and `is_test = false` (wallet orders carry the primary's `affiliate_id`, so reseller bulk buys would otherwise show), cached per brand with a short TTL, hidden when there has been no order for some hours. Never invented entries.
35. **Desktop:** a "Night Market" link in the header (a dot while open) and the Night Market card in Quick Top-Up's place beside the hero.

### 2026-11-27 addendum — the recent-purchases ticker at build (item 187 PR 2)

Revises decision 34. Founder, 2026-11-27, after a side-by-side prototype of three versions on a phone frame.
- **No age cut-off.** The ticker always shows the brand's latest Delivered orders, each with its real age ("6 hours ago", "2 days ago"), until newer ones arrive. It is hidden only when the brand has no Delivered order at all. Decision 34's "hidden when there has been no order for some hours" is dropped. Production, 7 days to 2026-11-27, for scale: PekanGame 109 Delivered orders, PajoStore 130, OhahaStore 33.
- **A one-line marquee of the 10 latest**, scrolling like the testimonial strip, so a long package name is never cut. A one-at-a-time rotation truncated long names, and a two-line version took too much height. Holding a finger on it pauses it. Under `prefers-reduced-motion` it stands still on the latest order.
- **A switch in Settings → Platform** (`platform_settings.recent_purchases_ticker_enabled`, on by default), read before the backend's 60 s cache so turning it off takes effect at once, and purging the storefront's Data Cache on change.
- Unchanged from decision 34: real orders only, game, package and time, no name, phone, email, player ID or order number; scoped with `forStorefrontBrand` plus `wallet_reseller_id IS NULL` and `is_test = false`; mobile only, under the banner.

### 2026-11-27 addendum — Night Market pricing core at build (item 187 PR 3a)

Founder, 2026-11-27, approving the plan in Malay: PR 3 is split into 3a (pricing core and checkout), 3b (card dealing, gate and endpoints) and 3c (admin view, reports, alerts), each safe to merge on its own because the global switch is off by default. Settled at build, none of which changes a decision above:
- **Defaults the founder accepted:** a card's cut is drawn in 5% steps across the range (only the shallow half for an identity with no Delivered order, decision 11); the upsize card is the next package by price in the same game above the customer's most-bought one (decision 9); the weekly alert starts at RM100 (decision 18); the global switch stays off until the founder opens it after PR 4.
- **Storage:** the cut is stored as permille of markup and the profit floor as basis points of cost (`night_market_min_profit_bps`, 150 = 1.5%), so the formula stays in integers. The basis value is `night-market`.
- **The resolver refuses a card** on any brand with a wholesale tier **or** its own markup, not only a tier: the card formula prices from the Standard price, which a third-party brand's markup would skew (decision 1 makes such a brand ineligible anyway; this fails loud if one ever reached it).
- **Settings live on their own endpoint behind MFA step-up** (`PUT /api/settings/night-market-policy`, Settings → Night Market), like the Purchase Balance and Reseller Inactivity policies, since they set money floors. The profit floor cannot be saved as 0, and a combo's maximum cut cannot be below the lowest cut (the clamp would otherwise lift a combo above its own cap).
- **The one-card-per-player-identity rule (decision 11) is enforced when the card is reserved**, by locking every card of that brand, week and package in id order and comparing the paying orders with `PromoCustomer::sameAs`. Proven in two real processes (`NightMarketCardReserveConcurrencyTest`).
- **A partial delivery commits the card at compensation** (`OrderSettlementService::settle`), so a card that delivered part of its order is never dealt back.

### 2026-11-27 addendum — card dealing, gate and endpoints at build (item 187 PR 3b)

Settled at build, none of which changes a decision above:
- **Dealing (`NightMarketDealer`).** History is the verified email's Delivered retail orders on every owned brand over 90 days (no wallet, test or joki order). Games: one card each first (at most four), then each next card to the game with the highest orders per card already given (70/30 gives 3 and 1). Inside a game: the customer's own most-bought products, then the owned brands' best sellers over 90 days, then the cheapest. The upsize card is in the top game, the next listed package by price above the customer's most-bought one; no upsize without a usual pack. **Variety (founder, 2026-11-27, so similar customers rarely share a set):** when the top game has room for two more cards beside the upsize, one is a "try this" card, drawn at random from that game's four best sellers the customer never bought; a newcomer's four cards are drawn at random from the picked game's eight best sellers, not always its top four. Neither touches the price. A card is only ever the package the storefront lists for its product (the catalog's own cutoff-then-price pick), never a hidden game, joki, a login top-up, an inactive package or one whose saving at the highest cut this email can get is under the minimum.
- **"A Delivered order" for the deep half (decision 11) is judged by email at dealing time.** The phone and player account are not known until checkout; an email with none gets 60–75% (the shallow half), never more. The cross-email limit stays at reservation (3a).
- **No history:** `GET /api/night-market/cards` answers `pick_game` with the games a card can be dealt for; `POST /api/night-market/cards {game_id}` deals that game's best sellers. A week already dealt is never dealt again.
- **Reroll (`POST /api/night-market/cards/reroll`):** replaces every `available` card (a reserved or bought card stays), avoids the replaced products while others are left, and keeps an upsize only when none was kept. "Used" is recorded by the replaced rows themselves, so no new column. A second reroll answers 422.
- **Reveal:** the first answer after dealing (or a reroll) says `revealed: false` and marks the cards revealed, so they flip once.
- **Cache (decision 28):** the answer is cached in Redis 120 s per brand, email and week, and forgotten after commit whenever `NightMarketCardService` reserves, commits or restores a card, and on a reroll. Dealing and rerolling hold a per-email lock, so two tabs deal one set.
- **Gate:** `NightMarketController` answers 403 unless `nightMarketEnabledEffective()`; closed, `{state: closed, opens_at}` for anyone; open, the membership OTP token for this brand, else 401. `BrandCapabilities` gains `night_market` (the storefront's `nightMarketEnabled`). The OTP send and verify routes move from `membership.enabled` to a new `verified-email.enabled` gate (Membership OR Night Market, decision 2), pinned after the brand resolver and before the throttle; the rest of `/membership` keeps its own gate. The OTP email's wording was already neutral.
- **Brand switch:** `affiliates.night_market_enabled` joins the owned-brand switches in the admin's brand form (forced off on a third-party brand); a change purges the storefront's Data Cache.

### 2026-11-27 addendum — admin view, reports and alerts at build (item 187 PR 3c)

Settled at build, none of which changes a decision above:
- **Labels (decision 27):** the admin order screen takes its basis tag from one `PRICING_BASIS_TAGS` Record over the admin's `PricingBasis` type, so tsc fails on a basis with no label, and `PricingBasisLabelsTest` (backend) fails when a `PricingBasis` case is missing from that type. Joki (`fixed`), which also fell through to "Standard", now shows "Joki".
- **The Night Market block** shows the normal price, the saving, the cut of markup actually given (saving ÷ the order's frozen `standard_selling_price − cost_price`) beside the card's dealt cut, "Price set by the profit floor" when the given cut is clearly below the dealt one, and the card's id, week and upsize flag (`Order::nightMarketCard()`). The floor is inferred, not stored: no new column.
- **No Night Market filter on the order list:** the list does not filter by basis at all, so decision 27's "if the order list filters by basis" does not apply.
- **Reports (decision 21):** `membershipBreakdown()` adds `night_market_sales`, `night_market_orders_count` and `night_market_saving`; the Membership tab shows a Night Market bar and a saving row, and its shares are taken over member + standard + Night Market.
- **Weekly alert (decision 18):** `app:night-market-weekly-alert`, Monday 00:00 UTC (08:00 Malaysia), sums the closed window's paid, non-test Night Market orders by `created_at`; above `night_market_alert_saving_sen` it emails every admin (orders, customers, saving, expected profit, cards dealt and bought) through the shared admin alerter, and says Night Market keeps selling. Routine tier.
- **Loss digest (decision 19):** `app:alert-order-losses` still lists a Night Market loss, but totals Night Market losses on their own line and leaves them out of item 169's `max_price` trigger.

### 2026-11-28 addendum — the Night Market page at build (item 187 PR 4a)

Founder, 2026-11-28, after a local prototype of three layouts (a 2×2 grid, a swipe deck, a ticket list) and the chosen grid drawn on both owned brands' presets:
- **Layout: the 2×2 grid.** Four cards on one screen, a dark hero with a moon and the countdown, the swap button and the rules under the grid.
- **Language: English**, like the rest of the storefront's interface. This replaces decision 22's Malay examples. The founder approved the full copy, with **"Swap cards (1 free swap)"** for the reroll and **"Bigger pack"** for the upsize badge. "Try this" marks the try-this card. The reasons are "One size up from your usual", "Because you often top up {game}" and "Popular this week".
- **PR 4 is split** into 4a (the page, the nav and header, the Friday banner, checkout) and 4b (the Friday 20:00 notifications with their separate WhatsApp consent, decision 26). Each can merge alone, because the switch is off.
- **Preset tokens only.** The page uses the brand's tokens, never fixed colours, so it follows each owned brand's preset: `primary-on-surface` for the card price (a yellow `primary` such as Cyber Bumblebee's is 1.6:1 on white), `primary`/`on-primary` for the card back and the centre button, `warning`/`on-warning` for Buy. Checked on Digital Architect (PekanGame) and Cyber Bumblebee (OhahaStore), the two presets owned brands use (production, 2026-11-28). The other presets' known issues stay with the planned overall preset review.
- **Why a card was dealt is stored** (`night_market_cards.kind`: upsize, try, usual, popular) so the page can say it. Cards dealt before the column read as upsize or popular.
- **Checkout:** Buy opens the game's order page with the card and its package (`?nm_card=&package=`). The package is preselected, a note says the card is on it and that its price shows in Order Review, picking another package drops the card, the promo field is replaced by "Promo codes can't be used with a Night Market card.", Order Review shows "Night Market card −RMx", and the membership upsell is hidden beside a card. The server still judges the card at order creation (3a).
- **The page is `noindex`** (personal cards behind an email check) and returns 404 on a brand without Night Market, from `branding.capabilities.nightMarket`.

### 2026-11-28 addendum — the Friday notifications at build (item 187 PR 4b)

Refines decision 26. Founder, 2026-11-28:
- **WhatsApp opt-in is a message the customer sends first.** The page's "WhatsApp me when Night Market opens" button opens WhatsApp to the CS number with "NIGHT MARKET ON <store host>" typed in. Sending it records the consent (`night_market_alerts`: brand, channel, address, source, opted-in time) and gets a reply. So we never message a number that did not write to us: the shared, unofficial session's ban risk stays where ADR-116 decision 5 put it, and the consent is the customer's own message (PDPA). The host names the brand (a primary host or an active custom domain). An unknown host, or a brand without Night Market, records nothing. Rejected: a checkbox with a phone field, which would message numbers that never wrote to us.
- **STOP ends the Night Market messages with the receipts**; START brings back receipts only.
- **Email opt-in** is a switch for the verified email on the page (`GET`/`PUT /api/night-market/alerts`). It works while Night Market is closed, so a customer can sign up early. The email (`emails.night-market-open`, through `PlunkMailer`, one queued job each) carries a signed one-click unsubscribe link (`/night-market/unsubscribe/{alert}` on the API host).
- **Friday 20:00 Malaysia** (`app:night-market-open-notify`, 12:00 UTC, routine tier): one message per active opt-in on every brand with Night Market on. WhatsApp goes through `CustomerNotificationService` (events `nm_opt_in`, `nm_open`, deduplicated per brand, address and week) and the paced outbox. Email claims the week on the opt-in row first (`last_sent_week`), so a rerun sends nothing twice.


### 2026-11-29 addendum — Night Market opt-ins move to the shared subscription store (refines decision 26 and the 2026-11-28 addendum)

Decided with item 85 ([ADR-068](./ADR-068-self-serve-membership-subscription-payment.md) 2026-11-29 addendum, decisions 5, 9–14, 17–18), which holds the reasons:
- `night_market_alerts` becomes `message_subscriptions` (`purpose = night_market`, `subject_id = 0`), by expand–contract keeping each row's `id`, so the signed unsubscribe links stay valid. WhatsApp rows reference `whatsapp_contacts.id`, so STOP matches the person whether a message carries the phone or the `@lid`.
- The host in "NIGHT MARKET ON <host>" is resolved by the one shared host→brand resolver, which also rejects a deactivated brand. An unknown host, or a brand without Night Market, now gets one short reply (at most one per sender per day) instead of silence.
- The button goes to the OpenWA number only, through one shared storefront helper, hidden when that number is unset.
- `nm_open` is re-checked at send time: a STOP or opt-out after queueing is not sent.
- The STOP footer is the shared one: "Reply STOP to stop all messages from us."

### 2026-12-08 addendum — Night Market shown to Standard-price buyers

The order status page and both receipts now point a Standard-price buyer to Night Market (opening time, or open now). The decision and its rules are in [ADR-055](./ADR-055-membership-upsell-promo-card.md)'s 2026-12-08 addendum; nothing about the cards or their prices changes here.
