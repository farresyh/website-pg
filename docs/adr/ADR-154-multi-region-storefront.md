# ADR-154: Multi-region storefront — Singapore and the Philippines in their own currency, priced from MYR through one daily quote, with the books in MYR

> **Standing (2027-01-01):** In force. The 2027-01-01 addendum: `{currency}` in SEO text, and a game page abroad never borrows the region's home text. Before it, the 2026-12-27 addendum: the rate is read through any working method, a foreign method that is down hides and returns by itself, and a region closes only when none works. Before it, the 2026-12-17 addendum: a plan is sold only where a method can pay it. Before it, the 2026-12-17 pre-launch addendum: the probe twice a day, off closes at once, 1:1 SGD plan prices, the founder approves the legal text. Revises [ADR-022](./ADR-022-multi-gateway-payment-strategy.md) decision 15 of the 2026-12-04 addendum (HitPay amounts are no longer MYR-only) and, by the 2026-12-13 quote addendum, its decision 3 (PayNow and QR Ph as national QR rails: since ADR-022's 2026-12-14 addendum, as our own QR, never HitPay's page), [ADR-116](./ADR-116-customer-order-notifications-over-whatsapp.md) decision 8 (a phone number is canonicalised once, with the order's region) and [ADR-068](./ADR-068-self-serve-membership-subscription-payment.md) (a membership plan has a price per currency). The daily quote is HitPay's own rate, read by a probe, priced at × 1.01 and valid for HitPay's day (2026-12-13 quote addendum, revising decisions 7–9 and 11). The money core is built in 4a/4b/4c; the MYR book is derived with `selling_price` as the remainder, correcting decision 13's identity; a foreign order takes no member price or voucher until PR 5 (2026-12-14 addendum). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line. PR 4c is three PRs (payment window, backend display, storefront), with money objects beside the old keys and one public price mapper (2026-12-14 4c addendum).

**Status:** Accepted (design), 2026-12-08. Grilled with the founder in Malay in seven rounds (Q1–Q31), then stress-tested and code-traced by four read-only forks (checkout and pricing; ledger, vouchers, membership and settlement; downstream readers; architecture and abuse). Their findings are folded in below. Opens PRD §16 item 117, parked on 2026-11-01. Build waits for item 212 (HitPay payout sync), which must carry the settlement-currency fields of decision 15.

## Context

The founder wants PekanGame to sell abroad the way Codashop does: a region per country, priced in the customer's currency, paid with the customer's own methods (item 117; the region popup was settled on 2026-11-29). Facts checked on 2026-12-08:

- **Everything is MYR and Malaysia today.** `orders` has no currency column; `CheckoutService`, `MembershipSubscriptionService` and `ResellerWalletTopupService` hard-code `country: 'MY'`; `HitPayGateway` refuses any currency but MYR (ADR-022 decision 15). The storefront has no i18n and formats "RM" inline in about 22 components.
- **Supply is already multi-region.** Active games for Indonesia (2, 273 packages), the Philippines (3, 72), Singapore (3, 124) and Global (3, 171) sit beside Malaysia's (6, 196). Their IDR cost is converted at the landed cost rate (ADR-134; +0.14% over market on 2026-12-08).
- **Gateways.** CHIP and Curlec take MYR only (Curlec's dashboard locks Payment Links to MYR and offers only "PayPal" under International payments; no international-card switch). DOKU needs an Indonesian bank account; Xendit has not approved us; QRIS is for Indonesian-registered businesses only. **HitPay** answered the founder by email on 2026-12-08: our Malaysian account can create API payment requests in **SGD** (PayNow `paynow_online`, S$0.50–S$5,000; cards) and **PHP** (QR Ph `qrph_netbank`, ₱20–₱65,000; GCash `gcash`; cards) at an amount we set; conversion to MYR is at the mid-market rate plus a 1% FX markup, refreshed daily at 06:00 SGT and **fixed on each charge when paid**, shown as `exchange_rate` and `home_currency_amount` on `GET /v1/charges/{id}`; no SGD/PHP balance can be held; fees for us: PayNow 0.9% (min S$0.20) below S$100 and 0.65% + S$0.30 from S$100, QR Ph 1% or ₱20 whichever is higher, GCash 2.3%, international cards 3% + RM1 plus 2% in a foreign currency.
- **The market rate is the mid rate.** open.er-api against the ECB reference on 2026-12-08: SGD −0.02%, PHP −0.02%, USD −0.01%. Selling at it would repeat ADR-134's lesson in reverse: HitPay pays us mid − 1%, so a price at mid loses at least 1% on every foreign order.
- **Phone numbers are Malaysian by construction.** `PhoneNumber::normalize()` turns a leading `0` into `60` and keeps anything else as if it carried a country code: a Singapore `91234567` reads as India (91), a Philippine `0917…` becomes `60917…`. It feeds WhatsApp sends, opt-in matching, voucher ownership and the KOL one-per-customer rule (15 call sites). The same fault reaches PekanClip's Indonesian sign-up (`0812…` → `60812…`).

## Decision

### Scope

1. **Phase 1 is Singapore (SGD) and the Philippines (PHP), through HitPay**: PayNow for SGD, QR Ph and GCash for PHP. All three are push payments, so phase 1 has no chargeback. **Phase 2 is a USD region by card** (Curlec, PayPal through Curlec, or HitPay cards), after Curlec's answers and the card grill (item 214); it ends the chargeback-free assumption and needs ADR-022's `charged_back` handling. **Indonesia waits** for a local IDR gateway (Q1, Q7).
2. **A region is switched on per brand by an admin** (`affiliates.regions`), owned brands first (PekanGame, OhahaStore, SabiqMarket). An affiliate may be switched on by an admin later; an affiliate never switches itself. Affiliate earnings stay MYR (Q2, Q8).
3. **English only** in every region for now; more languages follow PekanClip's pattern when Indonesia opens (Q5).
4. **Every game in every region**, in the order set in `/admin/games`; Joki and login top-up are hidden outside Malaysia, by product type (Q4, Q29).
5. **Resellers (portal, API, bot) and wallet top-ups stay MYR and Malaysia.** A wallet order can never carry a non-MYR currency (guard).

### A region and its quote

6. **`Region` is a code enum** (MY, SG, PH): currency, minor-unit exponent, phone country, rounding step. Facts that never change are not a table. What the founder tunes is panel config: `region_settings` (enabled, buffer in basis points, intraday breaker %).
7. **One daily FX quote per currency, published, never improvised.** A CRITICAL `TaskSchedule` task publishes an `fx_quotes` row (currency, mid, selling rate, buffer, source, fetched_at, published_at) at about 06:05 SGT, after HitPay's own refresh. It reads the live rate only, never `CurrencyRateService`'s silent fallback to an old stored rate. Catalog, preview and checkout all read the current quote, and the order stores its quote id. Publishing purges the catalog cache.
8. **The selling price formula** (Q10, Q11): `local = round_up_to_step( myr_sen ÷ (mid × 0.99) × (1 + buffer) )`. 0.99 is HitPay's 1% FX markup; the buffer (default 0.5%, per currency in Middleware) covers the gap to HitPay's own 06:00 snapshot. Steps: SGD 0.01, PHP ₱1. Rounding is always up.
9. **Foreign checkout closes rather than guess** (Q20, Q31): if the current quote is older than 48 hours, or today's live mid has moved more than 2% (panel setting) from the quote, SG and PH checkout show "temporarily unavailable" and the admin is emailed. Malaysia is unaffected. A customer mid-checkout when a new quote publishes keeps the previous quote for 30 minutes (looked up on the server, never sent by the client).

### Where conversion happens

10. **Prices are computed in MYR exactly as today, then converted once, then the customer's own money is applied in the local currency** (Q9, revised by the stress test): MYR candidates (Standard, Member, affiliate tier, Night Market, combo) from `OrderPricingResolver` → the KOL promo in MYR (`CampaignService::priced()`, cap and budget in MYR, Q16) → **convert** (one `Presentment` service, the only conversion in the app) → membership quota → voucher → payment fee, all in local minor units through the existing `CheckoutTotalService`, which is plain integer arithmetic. `previewTotal()` and `initiate()` use the same path, so the catalog, the preview and the order agree.
11. **Margins hold per basis.** Realised MYR ≈ price × (1 + buffer) × (HitPay mid ÷ our mid). With a 0.5% buffer and a 1% stale move, the thinnest bases keep about 1% (Night Market floor, cost + 1.5%) and 3.7% (Member 70%); a move over 2% closes checkout (decision 9). A property test proves `convert(p) × mid × 0.99 ≥ p` for every basis.

### The order's money

12. **Two sets of money on an order.** The existing MYR columns (`selling_price`, `voucher_discount`, `promo_discount_sen`, `transaction_fee`, `final_amount`) keep their meaning; 74 files read `selling_price` alone. A foreign order adds `region`, `currency`, `fx_quote_id`, `fx_rate`, and the customer's lines in local minor units: `charge_selling_minor`, `charge_promo_minor`, `charge_voucher_minor`, `charge_fee_minor`, `charge_amount_minor`, with a sum invariant like the MYR one. Every customer surface (receipt email, track page, WhatsApp status card, order page) reads the charge set; every book reads MYR.
13. **The MYR book is the local amount at the quote's mid** (Q26; MPERS 30.7 / IAS 21.21, the spot rate on the transaction date): each MYR column = round(local × mid), through one function, so the MYR identity `final_amount = selling_price − voucher − promo + fee` still holds to the sen. A campaign's budget is charged the booked promo, so budget and books agree. The buffer and the rounding are real revenue; HitPay's 1% and any rate drift are a cost of conversion, not of the order. Per-order profit therefore reads slightly above a Malaysian order's; the FX line (decision 15) carries the conversion cost.
14. **Payment confirmation compares in the charge currency.** `PaymentResponse` and `PaymentWebhookEvent` carry `(currency, amount_minor)`; `HitPayGateway` returns it for SGD and PHP; every comparer (`OrderPaymentOutcomeService::applyPaid()`, `PaymentEventRouter` for membership attempts, `PaymentReconciliationService`, the settlement match) checks it against one accessor, `Order::expectedCharge()` / `MembershipCheckoutAttempt::expectedCharge()`. No comparer branches on currency. `createPaymentFor()` sends the order's charge money and country.
15. **What HitPay really paid in MYR is recorded, and the difference is a named term.** `home_currency_amount` from `GET /v1/charges/{id}` is stored per charge in the settlement record as `settlement_currency` + `settlement_amount_minor` (not "home = MYR": an IDR region may one day settle in IDR). The FX difference (settled MYR − booked MYR) is a per-gateway **FX gain/loss** line built beside `paymentProcessingGainLoss`, dated by settlement like it (closed months untouched), and a named term in `CashPositionService` and the month-close proof, so a month with foreign orders closes with no gap note (Q23). This belongs to item 212's design.
16. **New money columns are `*_minor` with the currency's exponent**, never `*_sen` (IDR has no minor unit).

### Fees and limits

17. **A payment method row is per method and currency** (`paynow_online` SGD, `qrph_netbank` PHP, `gcash` PHP), with `currency`, fee **bands** (`from_minor`, percent, flat, minimum fee) and the method's `min_amount_minor` / `max_amount_minor`. The customer pays the fee, as today. The duplicate-active guard keys on (method_key, currency) (Q12, Q28).
18. **Limits are enforced on the server.** `initiate()` rejects a charge outside the method's range before an order row exists; the storefront hides such a method and, with none left, shows "minimum S$0.50" and disables Buy (51 of 1,291 active packages are below S$0.50 on 2026-12-08). A full voucher cover (total 0) never reaches a gateway and is exempt (Q21).
19. **The fee of each method is shown at selection**, so a small Philippine order picks GCash (2.3%) over QR Ph (₱20 minimum: about 5% on a median order, 10% at the 25th percentile) (Q28).

### Membership

20. **A membership plan has a listed price per currency** (`membership_plan_prices`: plan, currency, fee_minor, quota_minor), set by the founder in the admin, not converted: purchasing power, not the rate (Q13; e.g. Pass Sultan SG S$19.90 with an S$605 quota). Discount percent stays one per plan. PHP figures are set from a simulation on real data first. The admin form warns when a region's fee-to-quota ratio is below Malaysia's (Q30).
21. **Quota is held and spent in the membership's currency** (`memberships.quota_currency`, `membership_quota_debits` with currency). It is applied after conversion (decision 10), so no daily conversion moves it.
22. **A membership works only in the region it was bought in** (Q17), and one email holds one membership per brand (`unique(affiliate_id, email)` stays, Q27).

### Vouchers

23. **A voucher has a currency and is redeemed only in that currency** (Q14, Q18): a failed SGD order gives an SGD voucher of what was paid less the fee; an admin choosing a gift or marketing voucher picks its currency (ADR-153's envelope charge is in MYR at the quote's mid). Vouchers carry `currency` and `fx_rate`; every accounting reader takes the MYR value through one `Voucher::myrSen()`. Guards sit at the existing seams: `merge()` refuses mixed currencies, `redeem()` and `preview()` refuse a currency other than the order's, `refundInCash()` refuses non-MYR, so a customer abroad is compensated by voucher only (the Refund Policy says so). The difference between a voucher's issue rate and its redeeming order's rate posts to the FX line.

### Contacts, messages, tracking, storefront

24. **A phone number is canonicalised once, when written, with the region's country** (Q22): a new `customer_phone_msisdn` beside the raw `customer_phone` (kept, as ADR-116 decision 8 requires). Sends, opt-in matching, voucher ownership and promo customer matching read the canonical column. The checkout's phone field defaults to the region's country code. PekanClip passes the clipper's country.
25. **Money is formatted at one seam per layer.** The API returns `{minor, currency, display}`; the storefront uses one `formatMoney()` (a lint blocks new "RM" literals); customer messages use one `Money::format`; admin, accounting and partner screens stay MYR.
26. **Purchase tracking reports the region's currency and value** through `PurchaseEvent` (ADR-151 already says the currency follows the region).
27. **One storefront route tree.** `proxy.ts` rewrites `/sg/*` and `/ph/*` to the same routes and carries the region the way it carries the brand; Malaysia stays at the root (Q15). One `RegionLink` (lint on `next/link`) keeps the prefix; a region the brand hasn't switched on 404s; canonical, `hreflang` and the sitemap are per enabled region and brand. An order page always shows the order's currency, never the URL's. The region popup reads `x-vercel-ip-country` (never stored) and never redirects.
28. **Reports stay MYR**, with a region and currency filter on Reports, Orders and the export, and the foreign lines on admin order detail. The Report Assistant's view gains `region`, `currency` and the FX difference (Q23).
29. **Legal pages** (Terms, Privacy, Refund Policy) stay one English set under Malaysian law, with region clauses (local-currency prices, voucher-only refunds abroad, HitPay as processor), checked by the lawyer (Q25).

### Proof and rollout

30. **Tests, red first:** conversion property test per pricing basis and combo; catalog and checkout parity per region; an SGD order paid with the exact SGD amount becomes Paid, while the same digits in MYR or one cent off is a mismatch; the charge-set and MYR-set sum invariants; quota spent and restored round-trips in local units and never goes negative; a compensated SGD order's voucher equals its booked MYR to the sen; the month's FX line equals settled MYR minus booked MYR across a month end; SG and PH phone formats canonicalise correctly and an 8-digit SG number never becomes a +91 number.
31. **Rollout:** item 212 first; then build behind the per-brand switch, PekanGame SG first. The first real SGD payment is made by a trusted person in Singapore, and its `exchange_rate`, `home_currency_amount` and FX difference are recorded in the build-log (Q19). No standalone test charge: it would sit unmatched in the books (Q10).

## Rationale

ADR-134 fixed the cost side by pricing at what the company really pays for a unit; this applies the same rule to the revenue side: price at what the company really receives for a foreign unit (mid − 1%), with a buffer the founder tunes from data. Computing in MYR and converting once keeps every existing price rule, margin guard, ledger identity and report untouched; the stress test moved the conversion point one step earlier, before the customer's own money (quota, voucher, fee), because those live in the customer's currency. Two money sets per order (charge and book) keep the customer's receipt exact and the books in the company's functional currency, with every difference named in one FX line instead of hidden in profit or in a month-close gap. Each new concern has one seam (the quote, the conversion, the expected charge, the canonical phone, the formatter, the route), so a later region or gateway is data, not branches.

## Consequence to track

- **Item 212 must carry decision 15**: settlement currency and amount, and the FX line, in its own grill.
- **Indonesia** needs a local IDR gateway (and likely an Indonesian account) before it can open; decision 15's settlement currency is shaped for it.
- **Phase 2 (USD by card)** needs Curlec's answers (international cards, USD, PayPal fees, 3D Secure, chargeback liability) and item 214's grill; it adds the `charged_back` webhook.
- **PHP membership prices** need a simulation on real data before the founder sets them.
- **The FX line** should sit near HitPay's 1% minus the buffer; a persistent loss means raising the buffer from the panel.
- **PekanClip's Indonesian sign-up** has the phone fault today (no clipper yet: sign-ups are closed); decision 24's fix covers it.
- **The lawyer** reviews the region clauses before a region opens.

### 2026-12-10 addendum — decision 15's fields are built with this ADR, not item 212

Item 212's grill (ADR-022 2026-12-10 addendum, decision 9) adds only a MYR `currency` column to the settlement and refuses any other currency with an alert. `settlement_currency`, `settlement_amount_minor` and the FX gain/loss line of decision 15 are built with this ADR's own build (item 117), where the first foreign charge exists to test them against. This replaces "Item 212 must carry decision 15" under Consequence to track; the build still waits for item 212.

### 2026-12-13 addendum — decision 24 is built first, with a country selector

Decision 24 (a phone canonicalised once, when written, with its country) is built ahead of the rest of this ADR, as its own PR, because the Malaysia-only reading already misreads foreign customers today. The founder chose a country selector on every phone field rather than taking the country from the region alone: the region's country is the selector's default, and the customer can change it. The design is [ADR-116](./ADR-116-customer-order-notifications-over-whatsapp.md)'s 2026-12-13 second addendum; the column is `customer_phone_msisdn`, on vouchers as well as orders. What this ADR's build still adds: the region's country as the storefront selector's default (`DEFAULT_PHONE_COUNTRY` in `storefront/src/lib/phone.ts` today).

### 2026-12-13 addendum — the daily quote is HitPay's own rate; PayNow and QR Ph through HitPay's page

**Status of this addendum: Accepted.** Grilled with the founder in Malay (Q1–Q13, 2026-12-13) after two live probes and HitPay's written answers. Then three read-only forks stress-tested it, one per layer: quote and pricing; the HitPay probe and operations; architecture and hygiene. They traced the formula's direction, every price reader and cache, the webhook and the payout sync against the code. Their findings are folded in below. It revises decisions 7, 8, 9 and 11 and the Context line "the market rate is the mid rate", and it names an exception to [ADR-022](./ADR-022-multi-gateway-payment-strategy.md)'s 2026-12-04 decision 3.

**Context (checked 2026-12-13).**
- **Probe 1: Borderless QR.** We created an RM10.00 MYR payment request with `generate_qr`, read it, and deleted it at once. Nothing was paid.
  - It works on our MYR account for `paynow_online`, `qrph_netbank` and `gcash_qr`.
  - `qr_code_data.fx_rate` was SGD 0.3107596386 and PHP 15.3486689053 (the same for QR Ph and GCash). open.er-api at 00:02 UTC gave 0.310852 and 15.363269, a gap of −0.03% and −0.095%.
  - `qr_amount` is truncated (S$3.10, ₱153.48).
  - Cloudflare answers `error code: 1010` to Python's default User-Agent. Laravel's Guzzle agent is not blocked.
- **Probe 2: a request in the customer's currency.** All requests were deleted.
  - `currency=sgd` with `paynow_online`, and `currency=php` with `qrph_netbank` or `gcash`, all answered 201 with a hosted checkout `url`.
  - Direct link: GCash returns one. PayNow and QR Ph answer 400 "Specified method does not support direct link".
  - `generate_direct_link` needs `redirect_url`.
- **HitPay's email answers (2026-12-13).**
  - **Fees:** the online rates apply: PayNow 0.9% (min S$0.20) below S$100 and 0.65% + S$0.30 from S$100; QR Ph 1% or ₱20, whichever is higher; GCash 2.3% (`gcash_qr` 1.5%). The 1.5% in the Borderless QR docs is the in-person rate.
  - **Settlement:** a charge converts to MYR when paid, at HitPay's daily mid-market rate ÷ 1.01. The rate is refreshed each day from 06:00 SGT and kept for the rest of the day. On `GET /v1/charges/{id}`, `home_currency_amount` is the MYR after the markup and before the fee (the fee is in `fixed_fee` / `discount_fee`), and `exchange_rate` = `home_currency_amount` ÷ amount.
  - **No rate API.** The Borderless `fx_rate` comes from the same daily mid, quoted MYR → local and without the markup. Creating it makes a live QR. HitPay is checking with its team whether one create-and-delete each morning is acceptable.
  - **Refunds:** made in the charge currency. The MYR is taken at the refund day's rate. PayNow and GCash can be refunded; QR Ph is being confirmed. This changes nothing here: decision 23 compensates a customer abroad by voucher only.
- **Models weighed:**
  - **A**, this ADR: charge SGD/PHP at our rounded price.
  - **B**, Borderless QR: the order stays MYR and HitPay converts on the QR. QR only, and the customer sees an unrounded price.
  - **C**, Adaptive Pricing: HitPay's hosted page shows the local price. 2% fee. Eligibility for a Malaysian merchant is unconfirmed, and it may be account-wide.

**Decisions.**
1. **Model A stays (Q1).** The founder puts money accuracy before speed, after ADR-134's lesson. Releasing later is accepted.
2. **The quote's source is chosen per currency** (`region_settings.quote_source`: `hitpay_probe` or `open_er_api`). It is no longer always "the live rate" (revises decision 7).
   - `hitpay_probe` is the default, because it gives the exact mid HitPay settles at.
   - It is one method on `HitPayGateway`, never on the `PaymentGateway` interface. It uses the HitPay row's credentials and client, and creates one RM10.00 MYR request with the currency's method (`paynow_online` for SGD, `qrph_netbank` for PHP) and `generate_qr`. It reads `fx_rate` and deletes the request.
   - The reference starts `FXPROBE-`, `expires_after` is 5 minutes, and the QR payload is never stored or logged.
   - The probe ships **off**, behind a Middleware toggle. The founder turns it on once HitPay confirms the daily probe is acceptable (Q10, Q12).
   - If HitPay refuses, the source becomes `open_er_api` in the panel, with no code change (Q7). It publishes on the same schedule as the probe and has no intraday breaker: HitPay settles at the one rate it fixes from 06:00, so open.er-api's moves later in the day do not change what we receive, and repricing on them would move the price away from HitPay's rate. Decision 15's per-charge check (decision 11 below) alerts when HitPay's `exchange_rate` strays beyond the buffer. (Corrected while building PR 3; the grill's Q7 answer had kept decision 9's breaker for this source.)
3. **The rate's direction and the formula** (revises decision 8).
   - `fx_quotes.local_per_myr` stores the rate as HitPay returns it, as a decimal string: 1 MYR = X local, at mid, with no markup.
   - `local_minor = ceil_to_step(myr_sen × local_per_myr × 1.01 × (1 + buffer))`, converted to the currency's minor unit. 1.01 is HitPay's settlement divisor; decision 8's ÷ 0.99 is replaced.
   - Integer or bcmath arithmetic, never float: `convertToSenAt`'s float `ceil` can turn 310.0000001 into 311.
   - Worked example at today's rates, RM10.00 with a 0.5% buffer:
     - SGD 3.1544 → **S$3.16**, settles RM10.068.
     - PHP 155.80 → **₱156**, settles RM10.063.
4. **A quote is valid for a window that its source sets** (`valid_from`, `valid_until`) (revises decision 9).
   - For `hitpay_probe` the window is HitPay's day, 06:00 to 06:00 SGT (= MYT).
   - Checkout reads "the current valid quote". With none, SG and PH checkout are closed. That state is derived from the data and never written to `region_settings.enabled`, the founder's switch. The per-brand switch stays `affiliates.regions`.
   - Decision 9's 48-hour rule goes. Its intraday 2% breaker goes for both sources, because HitPay keeps one rate all day (Q4).
   - The 30-minute grace across 06:00 stays, covered by the buffer.
5. **One scheduled task, `fx-quote-publish`** (revises decision 7's single 06:05 run).
   - It runs every 15 minutes, is CRITICAL, uses the MYT timezone, runs inline and not queued, and has `withoutOverlapping`. Every run is idempotent.
   - It probes from 06:05 until 08:00, and writes a new row only when the rate changed or no quote exists for the day. It probes once more at 14:00 as a check. Outside these windows it does nothing.
   - `fx_quotes` has a unique key on (currency, `valid_from`).
   - A failed probe ends the run as Failed, so its heartbeat shows it.
   - A rate identical to yesterday's is still published: it is what HitPay settles at, and weekends repeat. It alerts only on a weekday (Q9).
   - A 14:00 rate that differs from the morning's is published as a new row and alerts.
6. **Cross-check (Q3, Q8).** Every probe rate is compared with open.er-api through a new public, no-fallback `CurrencyRateService::liveRate()`. Today's `rate()` caches for up to 24 hours and falls back to a stored rate.
   - A gap over 2%: nothing is published, checkout stays closed, and the admin is alerted.
   - open.er-api down: the HitPay rate is published with the cross-check marked skipped. It is compared with the previous quote instead, and a move over 3% is not published.
   - Alerts go through `BackupFailureAlerter`, once per currency per day.
7. **The buffer stays 0.5% (Q5).** With an exact rate it covers only the 06:00 crossing and HitPay's settlement rounding. The founder tunes it from the FX line.
8. **PayNow and QR Ph through HitPay's hosted page (Q11).** This is a named exception to ADR-022's 2026-12-04 decision 3.
   - A method with no direct link may use its gateway's page only when it is the region's national QR rail.
   - ShopeePay, cards and other QR-only methods stay out under ADR-022.
   - `HitPayGateway` gains a per-method mode (`direct_link` or `hosted`) in its method map, not a currency branch.
   - GCash goes by direct link at 2.3%. `gcash_qr` is not offered for now; it is one method row to add later if data asks for it (Q13).
9. **The money is converted after the cache** (refines decision 10).
   - `CatalogController`'s caches stay MYR only.
   - One `Presentment` is applied after the cache, where `withinQuota` runs today, and at checkout's pricing seam. It is the only conversion in the app.
   - Publishing a quote therefore purges no price cache.
10. **Probes can never be read as orders.** `PaymentWebhookController` acknowledges every non-paid HitPay event before routing, and the payout sync reads charges only. If a probe were ever paid, `PaymentEventRouter` would find no record for `FXPROBE-…` and log it.
11. **Decision 15 ships before the first real SG or PH order.** `HitPayPayoutSource` refuses any charge that is not MYR, so a payout carrying one would stop the payout sync.
    - The settlement fields read `home_currency_amount` and `exchange_rate`.
    - Each charge's `exchange_rate` is checked against the quote's rate ÷ 1.01, with an alert beyond the buffer.
    - The FX line should sit at about −0.99% of the booked foreign MYR, because the book uses the quote's mid (decision 13) and HitPay pays mid ÷ 1.01. A different figure means the quote and HitPay's rate disagree.
12. **Three FX tables, named apart.**
    - `currency_rates`: market mid, Price Sync.
    - `LandedCostRate`: cost, ADR-134.
    - `fx_quotes`: selling, shown in the UI as the "selling quote".
    Each class names the other two in its header.
13. **Placement.**
    - The `Region` enum lives at `App\Services\Region\Region`; the repo has no `app/Enums`.
    - Quote code lives under `App\Services\Currency\`.
    - `region_settings` and a "Today's quote" card (rate, source, cross-check gap, open or closed) go under `/middleware`, super_admin only, beside FX Rate History.

**Decision 11 restated.** With the quote equal to HitPay's rate, every pricing basis receives about `p × (1 + buffer)`: Standard, Member, affiliate tier, Night Market floor, combo and KOL promo. Only an order that crosses 06:00 carries a day's move. The property test asserts `local_minor ÷ local_per_myr ÷ 1.01 ≥ p` for each basis.

**Phase 2 note.** Curlec charges MYR only, so a USD region by card through Curlec would need no quote.

**Consequence to track** (adds to the list above):
- HitPay still to answer: whether the daily probe is acceptable (the toggle stays off until then), which currency `fixed_fee` / `discount_fee` are in for an SGD or PHP charge (needed for decision 15), and QR Ph refunds.
- PR 3 builds decisions 2–7, 12 and 13 with no customer-visible change. The hosted mode (decision 8) and the conversion after the cache (decision 9) come with the money core.

### 2026-12-14 addendum — the money core: build order, booking rule, and what waits for PR 5

**Status of this addendum: Accepted** (founder, 2026-12-14, Q1–Q6). Before PR 4 was built, four read-only forks traced the code, one per layer: checkout and pricing; payment confirmation, gateways and settlement; downstream readers; architecture and the PR split. Their top findings were then checked in the code. The addendum corrects decision 13, refines decisions 9, 10, 14, 16–19 and 25, and adds a corrected point to the 2026-12-13 quote addendum's decision 9.

**Findings (checked 2026-12-14).**
- **Decision 13's identity is wrong.** The KOL promo is already inside `selling_price` (`CheckoutService` R1, ADR-118 V7), so the real identity is `final_amount = selling_price − voucher_discount + transaction_fee`. `promo_discount_sen` is information only. Subtracting the promo again, as decision 13 wrote, would count it twice.
- **Rounding each line at mid breaks the identity.** At SGD 0.3107596386, S$3.00 books 965 sen and S$0.01 books 3 sen (968 together), but S$3.01 books 969.
- **Six amount comparers each compare MYR sen on their own:** order, membership attempt, wallet top-up attempt, reconciliation, settlement recheck, and settlement matching. `createPaymentFor` hard-codes `'MYR'` and `'MY'`. CHIP has no MYR guard; Curlec has one. `HitPayGateway` stores the fee as sen whatever its currency.
- **Settlement:** `SettlementReconciliationService` matches HitPay's gross against `final_amount`. A foreign charge settles about 0.99% lower (mid ÷ 1.01 against a book at mid), so every one would be a mismatch, and `HitPayPayoutSource` refuses non-MYR charges.
- **The member quota and the voucher are applied in MYR inside pricing, before conversion,** not after it as decision 10 wrote. `VoucherPreviewController` prices a package on its own, a third price path beside preview and initiate.
- **The storefront caches catalog reads for up to 5 minutes,** so a new quote must purge the Next.js `catalog` tag. The backend caches stay MYR.
- Customer surfaces that read order money: 8 backend sites (track and broadcast, the checkout responses, the receipt, the status card, the below-minimum message, purchase tracking) and 59 `toMinor()` calls in the storefront.

**Decisions.**
1. **Build order (Q1).** Every PR is safe on prod with every region closed:
   - **4a, the charge on the wire:**
     - one `Charge(currency, minor)` value and `expectedCharge()` on the order and on both attempts, with all six comparers routed through it and no currency branch
     - `PaymentRequest` and `PaymentWebhookEvent` carry the currency and minor amount; `createPaymentFor` sends the order's charge and country
     - HitPay accepts SGD/PHP, has a per-method `direct_link` / `hosted` mode, and records a fee in a currency other than MYR without casting it
     - CHIP refuses non-MYR
     - `OrderDraft` refuses a non-MYR reseller order (decision 5)
     - payment-method rows per currency (decision 4 below)
   - **4b, checkout:**
     - one `RegionPrice` built from (region, quote): it converts and it books
     - the order's charge columns, `fx_quote_id` and `fx_rate`
     - the booking rule (decision 2) with profit recomputed
     - preview, initiate and voucher preview through one path
     - the foreign-order guards (decision 3)
   - **4c, display:**
     - catalog conversion after the caches
     - the API's `{minor, currency, display}` and the storefront without `toMinor()`
     - `Order::chargeMoney()` with `Money::format` for the track page, receipt and status card
     - the purchase-tracking currency
     - the admin "Customer paid" card
     - the publisher's `catalog` purge
   - **Decision 15** (settlement fields and the FX line) is its own PR after 4a. It waits on HitPay's answer about the fee's currency.
   - Then PR 5 (vouchers and membership), PR 6 (filters) and PR 7 (routes).
2. **The MYR book is derived from the charge set at the quote's mid, with one remainder (Q2; corrects decision 13).**
   - `final_amount`, `voucher_discount` and `transaction_fee` are each `round(local × mid)`.
   - `selling_price = final_amount − transaction_fee + voucher_discount`, so the identity holds to the sen.
   - The fee is never the remainder: `transaction_fee` is unsigned, and a −1 sen fee fails on MySQL.
   - `platform_profit` and `affiliate_profit` are recomputed from the booked `selling_price`, never copied from the pricing before conversion.
   - `charge_promo_minor = charge(listed) − charge(after promo)`, for display only.
3. **A foreign order takes no member price and no voucher until PR 5 (Q3).** One guard in checkout. The routes open only in PR 7, after PR 5, so no customer meets it. Decisions 20–23 are built whole in PR 5.
4. **Payment methods per currency, with fee bands (Q4, Q6; refines decisions 16–19).**
   - Each foreign method is a row with its own `channel_code` and a `currency` column (default MYR).
   - The duplicate-active guard keys on (`method_key`, `currency`).
   - The public method list filters by currency and returns each method's fee.
   - `flat_fee_sen` and `min_order_sen` are renamed `*_minor` once (decision 16).
   - A row adds `min_fee_minor`, `max_order_minor` and optional fee bands. Bands are evaluated on the charged total, and the gross-up picks the consistent band.
   - Tests cover the PayNow S$100 boundary and the QR Ph ₱20 floor. Malaysian rows behave exactly as today.
5. **No 30-minute grace (Q5; replaces decision 9's grace).** A quote is valid for HitPay's whole day, and `initiate` always prices with the current quote. Only an order that crosses 06:00 or a 14:00 change sees a recomputed total on the payment page, as a Malaysian order does after a price sync. No quote id comes from the client.
6. **The quote addendum's decision 9 is corrected:** publishing a quote purges the storefront's Next.js `catalog` tag. The backend caches stay MYR and need no purge.

### 2026-12-14 addendum — PR 4b build notes: what the booking rule settles

**Status of this addendum: Accepted** (built in PR 4b; nothing customer-facing). Clarifies decisions 2 and 3 of the money-core addendum and corrects one line of decision 13.

1. **One seam, `RegionPrice`.** It is built from a region and its current quote (`FxQuote::current()`), converts (through `Presentment`) and books. Malaysia is the identity, so a Malaysian order is priced and booked exactly as before. A foreign region with no valid quote throws `RegionClosedException` before an order row exists. `CheckoutService::initiate()`, `previewTotal()` and the voucher Apply button (`VoucherPreviewController`, now a caller of `previewTotal()`) share one private pricing path.
2. **Who takes the booked difference.** `platform_profit` moves by exactly the booked selling price's difference from the MYR price (the buffer and the rounding, `PricingResolution::withBookedSellingPrice()`). `affiliate_profit` and the cost stay as priced, so an affiliate's earnings stay MYR (decision 2) and `selling = cost + platform + affiliate` still holds.
3. **The KOL promo stays MYR.** `promo_discount_sen` and the campaign's budget are the MYR the promo was computed on, its cap and budget being MYR (Q16). Decision 13's "a campaign's budget is charged the booked promo" is withdrawn: the booked promo would differ by the buffer, and the budget's check (`CampaignService::reserve()`) reads `promo_discount_sen`. The customer's saving is `charge_promo_minor`.
4. **"No member price abroad" prices a foreign order as a guest**; the order still binds to the member's email. A voucher code on a foreign order is refused as an invalid voucher. A payment method in another currency than the region's is a programming error (`LogicException`). `OrderDraft` refuses a charge on a reseller wallet order.
5. **A Malaysian order keeps every charge column null** (`region` MY, `currency` MYR by default). `Order::expectedCharge()` returns the charge set when there is one, else the MYR `final_amount`: the one place that tells the two apart.
6. **Every caller still passes Malaysia.** `CheckoutRequest::$region` and `previewTotal(region:)` default to MY; the region comes from the route in PR 7. The preview's amounts are named `*Minor` with a `currency`; the API keeps its `*_sen` keys until 4c.

### 2026-12-14 addendum — PR 4c: three PRs, money objects beside the old keys, one price mapper

**Status of this addendum: Accepted** (founder, 2026-12-14, R5, R6, R9). Refines the money-core addendum's decision 1 (4c). Stress-tested with [ADR-022](./ADR-022-multi-gateway-payment-strategy.md)'s 2026-12-14 second addendum, which holds the payment window and the QR decisions.

1. **4c is three PRs, each safe on prod with every region closed** (R9).
   - **4c-1a, the payment window for every gateway:** ADR-022's second addendum, decisions 1–5 and 9. It touches every gateway and Malaysian order, with every value still 30 minutes.
   - **4c-1b, the backend display:** the QR builder and image endpoint; the money objects; `App\Support\Money::format(Charge)` replacing the three "RM" formatters in customer messages (`CustomerNotificationService`, `OrderPaymentReceiptMessage`, `OrderStatusCard`) for order money, through `Order::chargeMoney()`; `PurchaseEvent` carrying a `Charge` (ADR-151's 2026-12-14 addendum); the price mapper; `FxQuotePublisher` calling `NextRevalidation::purge()`; `package_id` in the status payload.
   - **4c-2, the storefront:** the QR card, a `useOrderWatch` hook out of `OrderStatusTracker`, Try Again with the package, the help copy, every `toMinor()` replaced by the API's `display`, the stale "Reverb still deferred" comment.
   New code goes into new files (`App\Services\Order\CustomerOrderPayload` out of `TrackOrderController::customerSafePayload`, `App\Support\Money`, `PaymentQrCard.tsx`, `useOrderWatch`), not into the files already over 500 lines.
2. **Expand, then contract** (R5). The backend (Forge) and the storefront (Vercel) deploy separately, and cached pages may hold old shapes. 4c-1b adds a `{minor, currency, display}` object beside each `*_sen` key (status payload and broadcast, checkout response, preview, voucher preview). 4c-2 moves the storefront to the objects. A follow-up PR drops the old keys once 4c-2 is on `main` (PRD §16 item).
3. **One price mapper for every public price** (R6). `RegionPrice::money(myrSen)` gives `{minor, currency, display}` and is called by every public controller after its own cache: the package list, the catalog's `price_from_sen`, hero slides, game and package pages, checkout and its previews, the status payload. The backend caches stay MYR. Membership, voucher and PekanClip amounts stay MYR until PR 5.

### 2026-12-15 addendum — what building PR 4c-1b settled

**Status of this addendum: Accepted** (build notes on the 2026-12-14 4c addendum and ADR-022's 2026-12-14 second addendum, decisions 7–8).

1. **One formatter, `App\Support\Money`.** `format(Charge)` gives "RM1,234.50", "S$3.36", "₱100.00" (a thousands separator, as the emails already had; the storefront's `formatMoney()` has none, so a four-figure price gains a comma when 4c-2 reads `display`). `json(Charge)` is the API's `{minor, currency, display}`. The receipt email and the WhatsApp status card read `Order::chargeMoney()` / `expectedCharge()`; membership, voucher and PekanClip amounts stay MYR (`rm()` in `CustomerNotificationService`).
2. **The status shape is `CustomerOrderPayload::for()`**, moved out of `TrackOrderController`; the broadcast and the reseller bot read it too. It adds `package_id`, `payment_expires_at`, `payment_qr` and five `*_money` objects (selling after the promo, promo, voucher, fee, final). The checkout response adds `final_amount_money` and `payment_qr`; the checkout preview adds `*_money` beside every `*_sen`; the voucher preview adds `selling_price_money`, `discount_money` and `remaining_after_money`. The old keys go with PRD §16 item 226.
3. **`payment_qr` stays after the QR ends, with `payload` null**, while the order is Pending (refining ADR-022's decision 7, "else null"): the page needs to know a QR existed to say "QR expired" after a reload. It is null once the order leaves Pending, for a non-QR hand-off, and for an order with no window. A QR with no `qr_lifetime_seconds` on its row lives for the order's payment window. The image (`qr.svg`, bacon, already a dependency) is served only while `payload` is set; the public route list (`RouteAccessTest`) names it.
4. **Public prices: `RegionPrice::money()` / `withMoney()`** add `*_money` beside `price_from_sen` (game list, hero slides) and `selling_price_sen` / `member_price_sen` (packages), after each cache. Every caller passes `RegionPrice::malaysia()` until PR 7 reads the visitor's region.
5. **Tracking** (`PurchaseEvent::$value` is a `Charge`): Meta, TikTok and GA4 send its currency and `valueMajor()`. **A new quote** calls `NextRevalidation::purge()` once; an unchanged one does not.

**What building PR 4c-2 (the storefront) settled:**

6. **`toMinor()` is gone from every surface a customer abroad can see**: the status page, the game page (package cards, the price fact line, the summary, the mobile total), Review, the game list and the hero read `display` or sum `minor` in one currency. It stays only where the API still speaks ringgit for a Malaysia-only product (membership, joki, the reseller price list), until membership goes abroad (PR 5). The storefront's `formatMoney()` now groups thousands like `Money::format`, so a sum the page adds itself ("RM1,234.50") reads like the API's `display`.
7. **The QR image is fetched, not linked.** `qr.svg` is brand-scoped by the `X-Storefront-Host` header, which an `<img src>` cannot send; the page fetches it (`apiFetchText`) and shows a blob URL (CSP already allows `blob:`). Save QR draws that image onto a white canvas and downloads a PNG.
8. **Try Again** carries `?package=` and, for a Player ID game, `player_id` and `server_id`; `OrderForm` picks a `?package=` on its own, checked against the game's packages, and sends its `add_to_cart` as a preselected Night Market card does. A login game carries the package only (ADR-125); joki starts at `/joki`. A QR order's checkout returns a `QR_STRING` action with no URL, so the customer lands on our status page.
9. **Browser `purchase` carries the currency paid** (`currency` on the event, default MYR), matching the server's `PurchaseEvent`.

### 2026-12-14 addendum — decision 15 built: the MYR a gateway pays for a foreign charge, and the FX line

HitPay answered on 2026-12-14: on an SGD or PHP charge, `fixed_fee`, `discount_fee` and `net_amount` are MYR, the currency of `home_currency_amount`, on the charge and in a payout's charge list. That was the last open fact. The founder agreed seven points (Q1–Q7), then three read-only forks code-traced and stress-tested them (ingest and matching; the books and the close; architecture, alerts and scale). Two points changed after the stress test, with the founder's agreement (Q3, Q5).

1. **What a settled row keeps (Q1).** `amount_sen`, `fee_sen` and `net_amount_sen` stay the MYR the gateway settles, so the gain formula, the in-transit asset, `adjustment_sen` and the close read them unchanged. Each row adds `charge_currency` and `charge_amount_minor` (what the payer paid) and `local_charge_currency` / `local_charge_minor` (the matched record's `expectedCharge()` when the row was written). Existing rows are backfilled as MYR. This replaces the original wording `settlement_currency` / `settlement_amount_minor`: a gateway that settles in another currency would need foreign-currency assets and revaluation, a different design, and is refused (point 4).
2. **Reading the MYR (Q2, HitPay only).** `home_currency_amount` from the payout's charge list when it carries it, else `GET /v1/charges/{id}`. Missing, or `home_currency` not MYR → `UnrecordablePayoutException` (kept with its reason and alerted, never guessed). An HTTP failure or 429 → `RuntimeException`: the sync fails and retries. Every charge read one by one is stored in the payout's evidence JSON (`charge_details`), so the sha256 evidence reproduces each MYR figure.
3. **One amount check (Q4).** `SettledTransaction::hasGrossMismatch()` compares the stored expected charge with the charge paid, in the charge's currency. The ingest, the accountant's report and both admin settlement screens (`gross_mismatch`) read it; none compares amounts itself. Before this, five places compared MYR with MYR, which would have flagged every foreign row; `resolveMatch()` also loaded too few columns for `expectedCharge()` to see a foreign order.
4. **The seam's contract, for every gateway.** `ParsedSettlementTransaction::$charged` is a required `Charge`, never defaulted, so a source that forgets it fails instead of booking a foreign charge as MYR; the payout sync fills our reference with `withPaymentRef()`, keeping every field. Each `PayoutSource` hands MYR settled figures plus the charge, or refuses the payout. CHIP and Curlec charge MYR only and pass `Charge::myr`. A payout in another currency is refused by `GatewayPayoutSyncService` as before.
5. **One FX line (Q3, changed).** `foreign_exchange_gain_loss_sen` = Σ (`amount_sen` − `local_gross_sen`) over matched rows whose charge is not MYR, by `settled_on`. It is computed in the same query as payment processing, which loses exactly that amount, so the two always add up to the one figure before the split, per gateway and in total. One line, not one per gateway: only HitPay charges abroad, and the per-gateway detail is on the rows; per-gateway keys come when a second gateway charges abroad. An unmatched foreign row stays wholly in processing: the books never held it, so it has no book to convert from. Chart account 6020 "Foreign exchange (net)" (expense; MPERS 30.10, a realised exchange difference to profit or loss); the close journal, the accountant's cash flow (customers), the month-end pack label, the Monthly Summary and the Reports bridge carry it. Closed months are untouched: no foreign row exists before this, and a stored close without the key posts nothing.
   - Expect the line to run at about −1% of foreign sales: HitPay settles at mid ÷ 1.01, and `Presentment`'s × 1.01 put that 1% into the price, so it sits in sales.
   - Timing: HitPay fixes the MYR when the charge is paid; the difference is recognised when it settles, the same convention as the fee. A charge paid in a month's last day or two moves its FX into the next month. Immaterial; recorded here.
6. **The per-charge alert (Q5, changed; the quote addendum's decision 11).** For each matched foreign order, drift = `amount_sen` × 1.01 ÷ booked MYR − 1, the conversion once HitPay's markup is taken out. Beyond the buffer the order's quote was priced with (`fx_quotes.buffer_bps`, set per region in Middleware → Regions), one FX alert per settlement lists the orders, sent only if the settlement commits. Not a flat 2%: a healthy row already reads about −0.99% before the markup is taken out, and the buffer is exactly the rate room the price covers, so no second setting with the same meaning.
7. **Refunds abroad (Q6).** Not built. There is no refund to the payment method (ADR-004); a HitPay-dashboard refund of an SGD charge would show only as a short payout (variance) while the order's compensation voucher stays live, a double refund. Until PR 5 designs a foreign order's compensation, no foreign charge is refunded from the dashboard (PRD §16 item 227). No foreign order can exist before PR 7.
8. **Admin (Q7).** The settlement screens show a foreign row as "SGD 3.36 → RM10.69" and a mismatch as "ours … vs gateway …" in the charge's currency.

**Not changed:** the payout's own MYR check, the in-transit asset (the booked MYR), `adjustment_sen` (payout-level, stays processing), the close's equation. `HitPayGateway` still stores `gateway_fee_sen` only for a MYR charge, so `reported_fee_sen` is null on a foreign row until the webhook's fee is confirmed MYR too.

### 2026-12-15 addendum — PR 5: vouchers, compensation and membership in the region's currency

Three read-only forks code-traced decisions 20–23 and PRD §16 item 227 against the code after PR 4 (membership; vouchers, compensation and refunds; downstream readers). Decisions 20–23 were written before PR 4 and no longer match it: the member price, the quota check and the quota debit are MYR inside `OrderPricingResolver`, before `RegionPrice::convert()` (`CheckoutService::price()` converts only the selling price). Compensation (`OrderSettlementService::amounts()`), the voucher redeem at checkout (`voucher_discount`, the MYR book) and revenue (`Order::cashCompensationSen()`, `compensationAmountSen()`) read voucher amounts as MYR sen. The founder agreed Q1–Q10 in Malay on 2026-12-15. Three more forks then stress-tested the agreed design (money correctness; architecture and hygiene; accounting and scale), and points 2, 4, 7, 8 and 11 below are the stress-tested form.

**Status of this addendum: Accepted** (founder, 2026-12-15: Q1–Q10, then the stress test's revisions and point 12). It revises decisions 10 (for the quota), 20–23 and the settlement addendum's point 7.

**One money model, as on the order.** A voucher, a voucher use and a membership checkout attempt keep their existing columns as the MYR book and add the customer's money in `charge_*_minor` columns beside them, null for MYR (the rule `Order::expectedCharge()` already follows). Every accounting reader keeps reading the MYR columns it reads today; only the one writer and the customer-facing readers read the charge columns. A reader that forgets is shown ringgit, never booked wrong.

**Vouchers and compensation (decision 23, item 227)**

1. **A foreign order is compensated by a voucher in its charge currency (Q1):** the undelivered share of `charge_amount_minor − charge_fee_minor`, and the voucher it paid with restored in that voucher's units. Never cash: `refundInCash()` refuses non-MYR. `OrderSettlementService::amounts()` is the one place that computes it, for every compensation path (failed, partial, late failure, combo), and returns both the local amounts and their MYR book, the MYR being the same share of today's MYR figures.
2. **A voucher keeps its MYR book; no rate column** (revised). `vouchers.amount` / `remaining` stay MYR; `currency`, `charge_amount_minor` and `charge_remaining_minor` hold the voucher's own units. `voucher_redemptions.amount` / `restored_amount` stay MYR, beside `charge_amount_minor` / `charge_restored_minor`. `VoucherService` is the one writer:
   - **Issue:** the MYR is `amounts()`'s MYR share.
   - **Use:** the MYR is `round(used × remaining_myr ÷ remaining_local)`; the use that empties the voucher takes all of `remaining_myr`, so the liability reaches exactly 0.
   - **Restore:** the same share of that use's MYR.
   - **Merge:** sums both sets.
   A rate column was refused: a merged voucher of two rates has no single rate, and a rate-times-balance figure drifts by a sen from the stored flows, which `CloseJournal` refuses. MYR vouchers have no charge columns, so existing rows need no backfill.
3. **Same currency only (Q5).** One check in `VoucherService::assertUsable()`, which `preview()` and `redeem()` both reach, with the order's currency passed in. `merge()` refuses mixed currencies; revoke and expiry refuse a foreign voucher (only gifts expire, and gifts are MYR). Checkout redeems the voucher's own units (`charge_voucher_minor`). The blanket refusal in `CheckoutService::price()` (4b, decision 3) is replaced by that check.
4. **No voucher FX term; revenue takes the voucher's carrying MYR** (revised, Q3). A foreign voucher that cannot be refunded in cash is a right to goods, a non-monetary item kept at its historical MYR (IAS 21.16, MPERS 30), never revalued. When it pays for an order, that part of revenue is the MYR the use takes off the voucher (IFRIC 22: the rate of the day the prepayment was recognised). So `RegionPrice::book()` sets the order's `voucher_discount` to the use's MYR, and `selling_price` stays the remainder, so `final_amount = selling_price − voucher_discount + transaction_fee` holds. `redeem()` recomputes the use's MYR under the voucher's lock and refuses a difference (fail closed, as checkout already does). The Foreign exchange line keeps only decision 15's settled-row term; the Monthly Summary and `CloseJournal` do not change. This classification depends on no cash refund abroad: if one is ever allowed, the voucher becomes monetary and needs month-end revaluation. The accountant confirms the treatment.
5. **Admin-issued vouchers stay MYR (Q2).** Gift, marketing (ADR-153 envelope) and the maker-checker threshold are unchanged. Decision 23's "an admin picks its currency" waits until a promotion abroad needs it.
6. **A HitPay dashboard refund is not allowed (Q4).** A HitPay payout carrying an adjustment or a refunded charge raises the settlement alert, naming the charge. A manual "refunded at the gateway" action is built only if one ever happens. Whether HitPay's payout charge list shows a refund per charge is asked of HitPay.

**Membership (decisions 20–22)**

7. **The member price and the quota check stay MYR, in `OrderPricingResolver`** (revises decision 21's "applied after conversion"). The rounding pair lives in `RegionPrice` (formulas in `Presentment`): `quotaInMyr(localMinor)` reads a local quota into MYR by the inverse of `convert()`, rounded down, and `RegionPrice::book()` books the local quota debit once, on the order's own quote, as `orders.member_quota_minor`. The checkout's debit reads that column. `MembershipQuotaService::decrement()` takes a `maxShortfall` (the region's step: S$0.01, ₱1; 0 for MYR) and debits `min(amount, remaining)` only within it, under its lock; past it, it refuses as today, so two orders at once can never both spend one quota. Malaysia is the identity. A property test over random rates and exponents 0 and 2 pins `debit − available ≤ step`; a concurrency test pins one quota, two foreign orders.
8. **A membership has a region (Q6),** `memberships.region` (a plain string with a default: `llm_report_membership_fees` reads the table, `backend/AGENTS.md` gotcha 10). It is written only by `MembershipFeeService::recordFeePaid()`, inside its locked transaction, on create and reactivate. A paid fee for an active membership of another region applies nothing: the attempt becomes needs-review and the founder is alerted. `initiate()` also refuses a subscribe while a membership or a pending attempt of another region exists ("your membership is in Malaysia"); that is the customer's message, the writer is the guarantee. The region changes only on reactivation after expiry. A member price applies only on an order in the membership's region.
9. **A plan has a price per currency (decision 20)** in a new table `membership_plan_prices` (plan, currency, fee_minor, quota_minor; `membership_plans` itself unchanged), read through one `MembershipPlan::priceIn(currency)`; MYR returns today's columns. Every reader of `fee_sen` / `quota_sen` (refill, fee service, catalog anchor, admin, public plans, BuyerPromo, reminders) goes through it.
10. **Launch prices follow the rate (Q9)**, from the 2026-12-15 simulation on production data (1 MYR = S$0.3107 = ₱15.34, × 1.01 × 1.005): Pass Santai S$2.20 / S$105 quota, ₱109 / ₱5,200; Pass Sultan S$6.30 / S$190, ₱319 / ₱9,400. Each keeps at least Malaysia's fee-to-quota ratio. Purchasing-power prices wait for data from the region; the founder changes them in the admin.
11. **A membership checkout attempt keeps two money sets (Q7), through the order's code** (revised). One trait, `HasChargeSet` (`expectedCharge()`, `isForeign()` over `currency` and `charge_amount_minor`), serves `Order` and `MembershipCheckoutAttempt`; the attempt's set is booked by `RegionPrice::bookFee()` into the existing value object (`OrderCharge`), so the quote, mid and rounding stay in `RegionPrice`. `fee_sen` / `total_charged_sen` stay the MYR book, so the ledger fee, the settlement gross and the FX line read them unchanged; the settlement match carries the attempt's `fx_quote_id`, so the drift alert covers it. A subscribe in a region with no valid quote refuses, like `RegionClosedException`. A manual membership payment by an admin stays MYR (Q8).

**Night Market**

12. **Night Market stays Malaysia-only for now** (founder, 2026-12-15). Two forks found no guard against a foreign Night Market order. Its card is compared in MYR, so the price would not be wrong, but opening it abroad was never decided. One guard in checkout refuses a Night Market card on a foreign order. Opening it abroad is a decision of its own.

**Guards and tests**

- A column guard in the style of `GatewayUrlColumnsTest`: the voucher and attempt `charge_*` columns appear only in an allowlist (the writers, the models, the customer payloads and messages), so a new accounting reader cannot pick up local units.
- One parity test per seam (compensation, redeem, quota debit, fee booking): a Malaysian order or membership gives the same figures before and after.
- Invariants: the MYR of a voucher's uses sums to its MYR book exactly over random split sequences; a merged voucher's MYR equals its sources' remaining MYR; `RecognisedRevenue + compensationAmountSen == selling_price` for a foreign partial or combo order paid by a voucher; one email's quota currency never changes within a cycle.

**Build (Q10):** PR 5a vouchers, compensation and item 227; PR 5b membership backend; PR 5c the membership API and storefront as money objects (expand, then contract, as item 226). 5c lands before PR 7. Customer messages (`CustomerNotificationService`, the membership receipt and reminder jobs, `BuyerPromo`) take `Money::format` with the item's currency in the PR that makes the item foreign.

### 2026-12-15 addendum — PR 6: Reports and Orders by region (decision 28)

The founder agreed these points in Malay on 2026-12-15. A stress test against the code then revised points 3 and 4.

1. **One region filter, not two.** Each region has one currency today (Malaysia MYR, Singapore SGD, the Philippines PHP), so a single dropdown labelled "Singapore (SGD)" serves both. Its options come from the `Region` enum (`GET /api/reports/regions`), not a list in the admin, so a new region appears by itself. An unknown region in a request is refused (422), never ignored: an ignored filter would show company figures as if filtered.
2. **Reports figures stay in RM, narrowed to the region's own records:** orders by `orders.region`, profit through the ledger's join to orders, membership fees by `memberships.region`, outstanding store credit by the voucher's currency (a voucher's `amount` is its MYR book, so the sum never mixes currencies). For every narrowed figure, Malaysia + Singapore + the Philippines adds up to the unfiltered figure.
3. **The bridges and reseller rebates exist only unfiltered**, as they already did under an affiliate filter. They reconcile to the company's books, whose lines (bank transfer fees, supplier adjustments, the funded-cost difference) belong to no region; splitting them would need an allocation key, an assumption a bridge must not hide. A small note now stands where a bridge is hidden, for both filters (before, it vanished silently).
4. **The FX card (revised by the stress test).** Reports' profit is booked at each order's quote, so it never holds the FX difference. A card beside the profit bridge shows the books' FX line: each settled row in the range of its `settled_on`, narrowed by the row's charge currency. It is not filtered by order date or `orders.region`: those would not add up to the Monthly Summary's FX line, and would miss membership charges. It also counts the foreign orders paid in the range that no settlement has matched yet. It is null under an affiliate filter, because a settled row has no brand.
5. **One FX formula.** `SettledTransaction::FX_DIFFERENCE_SQL` and `scopeSettledIn()` are read by the Monthly Summary, the Reports card, the order detail and the export. The `llm_report_orders` view keeps a frozen copy, since a migration must not read app code; `LlmReportViewParityTest` holds the copy equal to the books for each region.
6. **One scope object.** `ReportScope` (affiliate, region) replaces `?int $affiliateId` in every `ReportService` method, so a later filter is one field.
7. **Orders, its export and the order detail.** The list and the export take the same region filter. The export gains Region, Charged, Settled (RM) and FX Difference (RM) at the end of the sheet, so existing columns keep their letters. A foreign order's detail shows its charge in the customer's currency, what the gateway paid and the FX difference (`SettledTransaction::forOrders()`).
8. **Report Assistant.** `llm_report_orders` gains `region`, `currency`, `charged_minor`, `settled_sen` and `fx_difference_sen`; the prompt says the FX difference is not in `platform_profit`.

No index is added on `orders.region`: production holds 2,567 orders (2026-12-15). Add one when orders reach about 100k.


### 2026-12-15 addendum — PR 7-prep: what a four-fork audit of PRs #1068–#1094 changed

Before PR 7, four read-only forks audited the region work on staging (quote, pricing and checkout; settlement, vouchers and membership; readers and display; architecture). Nothing booked was wrong, since no foreign order can exist yet. The founder agreed to fix every finding before PR 7 opens the routes (2026-12-15). **Status: Accepted.**

**Money**

1. **A voucher's local units outlive its last MYR sen.** A use rounds its MYR half up, so it can take the last sen while a few local units remain (₱12.05 carrying 79 sen, ₱12 used = 79 sen, ₱0.05 left at 0 sen). Spending those units books MYR 0: `RegionPrice::book()` now refuses only MYR without a voucher, not a voucher without MYR.
2. **A share below one local unit stays in revenue.** In `OrderSettlementService::amounts()`, a cash or voucher share that rounds to 0 local units has MYR 0 too, so the profit's kept revenue and `compensationAmountSen()` agree (before, 1–3 sen left revenue with no voucher holding them).
3. **The quote handover leaves no gap.** A quote is valid until the next 06:00 plus one run (15 minutes); the newer quote takes over the moment it is published. A source or buffer changed in Middleware is published on the next run.
4. **The fee is the least one that covers the gateway's cut** (ADR-024 2026-12-15 addendum).

**One seam per rule**

5. **One member-quota rule.** `RegionPrice::memberQuotaInMyr()` (null for a membership of another region) and `planQuotaInMyr()` (the visitor's anchor, through `priceIn()`) are read by `OrderPricingResolver` and `CatalogController` alike. The catalog no longer prices members by its own copy.
6. **A membership's quota is `*_minor` (decision 16).** `memberships.quota_remaining_minor`, `membership_quota_debits.amount_minor` and `restored_amount_minor`, by a plain rename in one migration. Not expand-contract: during the deploy, a request on the old release fails on the missing column; a second copy of the column could instead drift silently. Decision 21's `memberships.quota_currency` and the debit's currency column were never built: the currency is the membership's region's. The membership API keeps its `quota_remaining_sen` key until 5c step 2.
7. **The admin shows a membership's quota in its currency**, as money objects, against the plan's price there (`priceIn()`).
8. **A foreign member's receipt saving** is Standard converted at the order's own quote (`RegionPrice::ofOrder()`) less what was charged.
9. **BuyerPromo gives a foreign order nothing** (one check at the top of `forOrder()`): Night Market is Malaysia's (point 12), and the membership card waits for PR 7.
10. **Membership purchase tracking** reports `expectedCharge()`, the currency paid (decision 26).
11. **A currency's symbol and decimals live on `Region`** (`symbol()`, `exponent()`, `fromCurrency()`). `Money::format` and `Money::decimal` read them; HitPay's amount, tracking's value, the settlement recheck message and the payment-limit message go through `Money`. The storefront's `formatMoney()` keeps the same table by hand, with matching tests on both sides, and writes a negative amount with the backend's minus sign. An unknown currency shows its code, never ringgit.
12. **The regions come from the enum.** The plan-price route, the payment-method catalog's currency check and cache, and the admin's Prices abroad (from `GET /api/reports/regions`, which now carries `exponent`) no longer list SGD and PHP by hand.
13. **"Is this order foreign?" is `isForeign()`** in PHP everywhere (admin order detail, the orders workbook, checkout's voucher MYR, settlement); SQL keeps `currency <> 'MYR'`.
14. **`OrderCharge` checks its own sum** (amount = selling − voucher + fee) when built.
15. **Decision 20's ratio warning (Q30) is built:** Prices abroad warns when a fee buys more quota than Malaysia's plan does.

**Corrections to this file.** Decision 6's `region_settings` holds `quote_source` and `buffer_bps` only (the enabled switch is the source being off; the intraday breaker was dropped by the 2026-12-13 quote addendum). The PR 5 addendum's point 11 says `RegionPrice::bookFee()` books into `OrderCharge`; it returns the attempt's columns as an array.

**Left for PR 7 (PRD §16 item 117):** the region on every storefront path through one resolver, with no default to Malaysia; the catalog's `*_sen` keys, `priceRm` and the JSON-LD's MYR; the storefront member-quota line, which still turns money into ringgit and back.

### 2026-12-16 addendum — PR 7: the region on every storefront path

The founder settled four points (2026-12-15): only owned brands may switch a region on in PR 7; Night Market and Joki are hidden abroad (a direct visit says "Malaysia only"); with no valid quote the region's pages stay up without prices; the region popup works both ways. Three read-only forks then stress-tested the design (backend, storefront, customer surfaces) before any code; this addendum is the result. **Status: Accepted.**

**One region per request**

1. **`StorefrontRegion`** (request-scoped, beside `StorefrontBrand`) holds the region, whether it is open, and its `RegionPrice`. `ResolveStorefrontBrand` sets it from `X-Storefront-Region` after the brand, since the check needs the brand: a region the brand does not sell in is a coded 404 (`unknown_storefront_region`). No header is Malaysia. The quote is read once per request.
2. **`Affiliate::sellsIn(Region)`** is the one rule for a brand's regions: Malaysia always; a foreign region only for an owned brand that lists it in `affiliates.regions` (decision 2). The admin form validates the codes from `Region::foreign()`. A third-party affiliate's earnings were traced and stay correct (`withBookedSellingPrice()` keeps the MYR markup); the owned-only gate is a business choice.
3. **No silent Malaysia.** The region parameters that defaulted to `Region::MY` or `'MYR'` (`CheckoutRequest`, `previewTotal()`, the payment-method scopes and fee resolver, `ChargeablePaymentChannel`, `MembershipSubscriptionService::initiate()`, `MembershipFeeService::recordFeePaid()`, `OrderPricingResolver`) are required. Storefront callers pass `StorefrontRegion`; reseller and wallet callers pass Malaysia by name (decision 5). Anything after an order exists reads the record's region, never the request's.
4. **A closed region answers, never crashes.** `RegionClosedException` renders once as a 503 `region_closed`. The catalog and hero return `*_money: null` when the region is closed; the branding payload carries `region: {code, currency, open}` outside its cache, so a page reads it once.
5. **The payment-method list takes its currency from the region** for the storefront and membership surfaces, not from a `?currency=` the client picks, so the picker and checkout cannot disagree.
6. **The checkout's idempotency hash includes the region**, so a replayed key under another region is a payload mismatch.

**What a region sells**

7. **`Region::sells(Product)`**: Joki, login top-up, Night Market and the reseller price list are Malaysia's (decisions 4, 5; PR 5 point 12). Every gate asks it with the request's region: `BrandCapabilities::of()` (menu, home, sitemap, footer), `AffiliateGame::hiddenGameIdsFor()` (catalog, checkout, Game ID Checker, sitemap; login games join the hidden set abroad), `EnsureBrandJokiEnabled`, `NightMarketController` and `NightMarketCheckout::offer()`, which refuses a card abroad with "Night Market is available in Malaysia only." The brand-level `*EnabledEffective()` stays for jobs that have no request.
8. **Membership shows where a plan is priced:** `BrandCapabilities` reads `pricedPlans(currency)`, the same rule as the endpoints. `MembershipController::currency()` reads the region.
9. **BuyerPromo's membership card works on a foreign order**, built on the order: the member price through `RegionPrice::ofOrder()`, the plan through `priceIn(order currency)`, the threshold compared in MYR, amounts through `Money::format`.

**Addresses**

10. **The order status page has no region prefix** (decision 27 already makes it the order's currency), so an order opens after its region is switched off. The membership checkout return carries the attempt's region (`Region::path()`: '' or `/sg`), so a subscriber lands on their own plans.
11. **The storefront carries the region one way.** `proxy.ts` rewrites `/sg/*` and `/ph/*`, sets `x-storefront-region` on the request (and strips a client-sent one), checks the brand's regions for a prefixed path before rendering (a 404 otherwise), and matches SEO redirects with the prefix removed. The root layout passes the region to a context that SSR and the browser both read; `usePathname()` differs between them after a rewrite, so nothing renders from it. `apiFetch` sends `X-Storefront-Region` and a `__region` cache partition beside `__brand`. `/my/*` redirects (308) to the root.
12. **One link seam:** `RegionLink` and `useRegionRouter()` prefix internal paths, lint blocks `next/link` and `useRouter` elsewhere, and admin-entered links go through it too.
13. **SEO through `canonicalMetadata()`:** a canonical per region and `hreflang` (`en-MY` and `x-default` at the root, `en-SG`, `en-PH`) for the brand's regions only; one sitemap per brand listing each region's URLs.

**The customer's money on screen**

14. **A quota applies only in its own currency** (`applicableQuota(membership, currency)`): a Malaysian member on `/sg` sees standard prices and a line saying the membership is for Malaysia.
15. **Every ringgit shim goes**, including those PRD item 117 missed: pixel tracking's fixed MYR, the RM100 savings badge, the membership landing's calculator, the catalog and hero `*_sen` readers, `priceRm`, and Malaysia-only copy shown abroad (the SEO blurb, page titles, the FPX hint). Malaysia-only screens (Joki, Night Market, the reseller price list) keep theirs.
16. **The method picker follows decisions 18–19:** a method outside its minimum or maximum is hidden; with none left, "minimum S$0.50" and Buy is disabled; each method shows its fee in the region's currency.
17. **The phone field defaults to the region's country**; the popup reads `x-vercel-ip-country` after mount, never redirects, and remembers a dismissal.

**Gate before opening.** No brand switches a region on until the lawyer has checked the region clauses (decision 29): the legal pages are one text for every region today.

**Build:** PR 7a, backend (points 1–10); PR 7b, storefront (points 11–17). 7a alone changes nothing a customer sees: with no header every request is Malaysia.

### 2026-12-16 addendum — PR 7b: the storefront's region, stress-tested

Before any 7b code, three read-only forks traced the storefront (routing, proxy, cache and SEO; links and navigation; money on screen) against the PR 7 addendum's points 11–17. The design held; these points refine it. The founder settled points 15 and 16 (2026-12-16). **Status: Accepted.**

**Split.** 7b-1 carries the region through the storefront (points 1–10 here; no money on screen changes). 7b-2 carries the money (points 11–17). With a region switched on, 7b-1 alone would show ringgit on `/sg` (point 11), so both ship before any region opens; the lawyer gate already forces that.

**7b-1, the region on every path**

1. **One pure module, `lib/region.ts`**, shared by `proxy.ts`, `apiFetch`, the links and SEO: the prefix match is strict (`^/(sg|ph)(?=/|$)`, lower case), so `/sgame` or `/phone` never match; `/SG` is a 404. A prefixed path whose rest is not a page (`api`, `_next`, `sitemap.xml`, `robots.txt`, `llms.txt`, the icon) is a 404: a brand has one sitemap, robots and llms file, at the root.
2. **`apiFetch` sends the region on every read**, `X-Storefront-Region` plus a `__region` partition beside `__brand`. On the server it reads the header `proxy.ts` set; in the browser it reads `window.location.pathname` through the same module (a fetch, not a render). A read may name its region explicitly (the sitemap). The cached branding therefore partitions per region, which the region-aware capabilities need.
3. **The branding fallback keeps the request's region**, closed: a backend blip under `/sg` never renders Malaysian chrome.
4. **The order carries its region.** `CustomerOrderPayload` gains `region` from the record; the order status page has no prefix (point 10 of the PR 7 addendum), so Try Again and every link the status page builds use the order's region, never the URL's or the currency's.
5. **The region verdict is the host verdict's call**: `/api/catalog/storefront-status` with both headers, cached per host and region, telling the two coded 404s apart; primary hosts skip only the host part. A backend failure fails open, as the host check does: every API call refuses a region the brand does not sell anyway.
6. **Active state reads `useRegionPathname()`**, the path without its prefix, so the server and the browser agree after a rewrite. Lint blocks `next/link`, `useRouter` and `usePathname` outside the link seam (tracking keeps the real URL).
7. **`Button` renders `RegionLink`**, so admin-entered hrefs (hero slides) are prefixed without a second path. The prefixer skips external schemes, anchors, query-only links, an already-prefixed path and `/order/status/*`.
8. **A link never crosses regions softly.** The root layout's region may survive a client navigation across the rewrite; the only cross-region link (the popup, 7b-2) is a full load.
9. **The sitemap reads each of the brand's regions explicitly** and lists each region's own pages (login games are hidden abroad, Joki and Night Market are Malaysia's). `hreflang` lists only the regions where the page exists: the game payload gains `regions` from the backend's own rule, so `Region::sells` is never re-encoded in TypeScript.
10. **Absolute URLs go through one function** (canonical, `og:url`, the order page's JSON-LD). Root-only files stay unprefixed (llms, robots, the Organization's `url`, the WhatsApp host, the track-order return).

**7b-2, the money on screen**

11. **A missing price is no price.** The catalog and hero wire schemas drop every `*_sen` key and make `*_money` nullable, so a leftover reader is a type error. `moneyOr()`, `priceRm` and `memberPriceRm` are deleted; with no price the card shows none and Buy is disabled.
12. **`formatMoney()` takes its currency**, with no default; Malaysia-only screens (Joki, Night Market, the reseller price list) pass `MYR` by name.
13. **The member quota through `applicableQuota(membership, currency)`**, a `Money` or null; the `*Rm` props through the order form go.
14. **The method picker asks the server.** The total preview returns, per offered method, whether it fits and its fee as money, from the same `CheckoutTotalService` calculation as checkout; the storefront computes no fee or maximum (ORD-9). With none left it shows the region's smallest minimum and disables Buy.
15. **Thresholds are MYR, converted (founder).** The savings badge's RM100 is converted into the region's currency through `Presentment`, not "100 of any currency": PHP is worth less than MYR and SGD more. The same holds for Indonesia later.
16. **The membership calculator's spend picks are MYR, converted and rounded (founder, on Claude's recommendation)**: the backend converts the MYR picks through `Presentment` and rounds them to a readable step (an illustration, not a charge), so a new region needs no new numbers.
17. **Tracking, JSON-LD, BuyerPromo and the phone default read the money's own currency** or the region's country; pixel and `add_to_cart` values are the money in major units.

### 2026-12-16 addendum — PR 7b-2: what the build settled

Three refinements to the PR 7b addendum's points 13, 14 and 17, settled while building; none changes what a customer is charged. **Status: Accepted.**

1. **A quota applies in its membership's region, not its currency** (point 13). The membership payload names its `region`, and `applicableQuota(membership, region)` compares regions: two regions could one day share a currency, and the region is what the membership was bought for. A member elsewhere sees "Your membership is for Malaysia, so standard prices apply here".
2. **The picker reads the preview's `fits` only** (point 14). Each method's fee is returned, and the totals show the chosen method's fee as before; a fee on every tile is not built, as Malaysia's picker never showed one. A method the server says doesn't fit stays greyed with its minimum (decision 7 of the PayLater addendum), and with none fitting the picker names the smallest minimum; Buy stays disabled because no method can be picked.
3. **The popup asks a route, not the page** (point 17). `/api/region-hint` returns only `x-vercel-ip-country`, no-store and nothing kept, so no page renders per visitor and every page stays cacheable. It shows as a strip under the header, like the promo note, and covers nothing.

Until PR 7b-3 (per-region SEO text from the admin), the home page's SEO blurb names the page's own country.

### 2026-12-16 addendum — PR 7b-3: SEO text per region

The founder chose per-region SEO text set in the admin (option B over a `{country}` token alone or per-game text per region), then settled the grill (2026-12-16). Two read-only forks then stress-tested the plan against the backend, the admin and the storefront; their findings are folded in below. **Status: Accepted.**

1. **One set of SEO text per region, platform-wide.** The four text fields (default title and description, game title and description templates) are already central on the primary brand and every brand reads them (ADR-060 addendum); a region's set works the same way, for every brand that sells there. The OG image, pixel IDs and schema toggles stay per brand, as today.
2. **Malaysia's text stays where it is; a foreign region's lives in `seo_region_texts`** (one row per region). No column or row is added to `affiliate_seo_settings`: it holds one row per brand, and its tracking-ID readers rely on that. No production data moves.
3. **The backend picks the region's text; abroad a blank stays blank, never Malaysia's.** `/api/catalog/seo/settings` returns the same four keys for the request's region, cached per brand and region; a save clears every brand's and region's copy and purges the storefront. The storefront keeps one fallback chain.
4. **The storefront's built-in text is per language**: Malaysia's Malay set as today, and one English set for Singapore and the Philippines (`page-meta.ts`) for the home page, the four legal pages and Track Order (their bodies are already English), and for a game page's last fallback. No default names a payment method or a delivery time.
5. **`{country}` renders everywhere**, Malaysia included ("Malaysia", "Singapore", "the Philippines"). Tokens render in one pass, so a store name holding a token is left as typed (ADR-028 addendum decision 13).
6. **The per-game override is Malaysia's.** Abroad it is skipped; the game's summary stays as its description, because it describes the game and its account region, not the store's (founder). The summaries are Malay today: an English summary field waits until a region opens (PRD §16).
7. **Admin → SEO → Regions** lists Singapore and the Philippines always, so the text is ready before a brand switches a region on; the same validation rules as Malaysia's fields (`UpdateSeoSettingsRequest::textRules()`). The affiliate portal is unchanged.
8. **Out of scope:** per-game text per region; Malaysia's `<html lang>` (PRD §16).

### 2026-12-17 addendum — pre-launch hardening: a three-fork audit, HitPay's probe answer, and the founder's launch decisions

**Status: Accepted** (founder, 2026-12-17).

The founder asked for a check that the multi-region work is maintainable, reliable and not patched on patch. Three read-only forks audited `staging` at `fbb2063f`, one per layer: pricing and checkout; books, settlement and vouchers; readers and hygiene. They found no money booked wrong today, and nothing reachable, since no brand sells abroad. The main session verified each finding below in the code before fixing it. In the same session, HitPay answered the probe question and the founder settled the remaining launch decisions.

**Fixed.**

1. **Off means closed at once.**
   - The issue: `FxQuote::current()` read only `fx_quotes`, so switching a region's source to off in Middleware left its quote sellable until the next morning, up to about 20 hours.
   - The fix is in the read, not in the switch. `current()` returns no quote while the region's source is off, so every path (checkout, catalog, membership, the admin page) closes together. Switching back on restores the day's quote, still within HitPay's day.
   - The switch purges the storefront's cached prices.
2. **The publisher can no longer lock itself closed.**
   - With no cross-check (open.er-api down, or the `open_er_api` source itself), a rate is compared only with a quote from the last 48 hours. Before this, it was compared with the last quote ever published.
   - The failure this prevents: a region left off for weeks while the rate moved more than 3% could never publish again.
3. **The probe runs twice a day, on HitPay's answer (2026-12-17).**
   - HitPay confirmed that a daily create-and-delete MYR request with `generate_qr` is fine, and that once a day is enough. Its rate refreshes once, at 06:00 SGT, and holds until the next morning. One request per currency is needed: `paynow_online` for SGD, and `qrph_netbank` (or `gcash_qr`, the same rate) for PHP. Each request leaves an unpaid charge in HitPay, which nothing reads, because the payout sync reads only charges in a payout.
   - On the founder's choice, the probe now runs at 06:05 and once more at 14:00 as a check. A failed morning probe retries on every run until the day has a quote. Revises the 2026-12-13 quote addendum, decision 5, which probed every 15 minutes from 06:00 to 08:00: 9 probes a day per currency.
   - `fx-quote-publish` runs at :05, :20, :35 and :50, so the morning probe lands after HitPay's refresh. A quote's handover is two runs (30 minutes), covering the probe and one retry.
   - The "rate not refreshed" alert now fires when the day's first rate equals yesterday's, on a weekday. The 14:00 check publishes HitPay's refresh if it lands late.
   - HitPay's alternative, a real MYR request priced at pay time, is not taken. Decision 8 shows the customer's own currency on every page, before payment.
4. **"Covered by a voucher" is one rule, judged in the currency charged.**
   - The issue: checkout decided full cover in local units, but `requestPayment()`, `Order::fundingSource()` and the receipt read the MYR book (`final_amount === 0`). A charge of a few centavos books as MYR 0, so such an order would have skipped the gateway and hung at Pending.
   - The fix: `HasChargeSet::isCoveredByVoucher()` (`expectedCharge()->minor === 0`) is the one rule, and all four places read it.
5. **A foreign member's renewal links open their own region's page.** The WhatsApp final reminder and the reminder email add `regionEnum()->path()`, as `BuyerPromo` already did.
6. **A pending membership attempt is reused only within its region.**
   - The issue: the 15-minute reuse matched on brand and email and returned before the region check, so a subscribe from `/sg` could be handed an open RM link.
   - Now it matches the region too. A subscribe while another region's payment is still open is refused with its own message (PR 5 addendum, point 8). The earlier message wrongly said "your membership is in…".
7. **One reader for the member quota debit.** `Order::memberQuotaDebitMinor()` holds the "null charge column means Malaysia" rule, the same convention as `expectedCharge()`. Checkout no longer repeats `member_quota_minor ?? member_quota_sen`.
8. **One money wire schema and one region list in the storefront.**
   - `MoneyWireSchema` lives in `money.ts`, and six copies are removed.
   - The API enums read `CURRENCIES` and `REGION_CODES`, so adding a region is one edit.
   - In the backend, `RegionPrice::renameToMoney()` is the one `*_sen` → `*_money` rule for both an open and a closed region. The hero and payment-method controllers take `StorefrontRegion` by injection.
9. **The accountant's register names a foreign order's charge.** A foreign order row's `currency` and `amount_foreign` show what the payer was charged (for example, SGD 3.36), as a supplier transfer row does. Every `*_sen` column stays the MYR book.
10. **No GCash minimum.** Point 4 is the fix for the stranded order: a charge above zero now goes to HitPay. If HitPay refuses a tiny amount, the founder sets a minimum on the method in Middleware.
11. **Tests:**
    - Every basis a foreign order can be priced on (Standard, Member, Affiliate) balances the book with the cost and the affiliate's MYR unmoved. A member's debit is booked once in the region's units. Night Market and Fixed (joki) are Malaysia's, and a reseller wallet is never foreign.
    - A quote published between the preview and paying is the price charged.

**Kept on purpose.**
- `VoucherService::preview()` and `redeem()` keep their `MYR` default. Every live caller passes the currency, a wrong one fails closed (`assertUsable`), and requiring it would rewrite 64 test calls for no behaviour change.
- `SendMembershipReceiptJob`'s default keeps jobs queued before the field existed working.
- `orders.fx_quote_id` gets no foreign key. Quotes are never deleted, and a key on `orders` rebuilds the table under the `llm_report_*` views on the sqlite dev DB (backend gotcha 10).
- `CheckoutService`, `CheckoutController` and `CatalogController` were over about 500 lines before this work. The rule is to add nothing more to them, not to split them now.

**Founder's launch decisions (2026-12-17).**
- **Membership prices abroad are 1:1 in Singapore, not converted** (revises the PR 5 addendum, point 10). A Singapore player spends in S$ the figures a Malaysian spends in RM: Pass Santai S$6.90 with an S$335 quota, Pass Sultan S$19.90 with an S$605 quota, the same fee-to-quota ratio as Malaysia.
- **Membership prices in the Philippines are round prices** at or above Malaysia's ratio. ₱1 is about RM0.065 and Philippine price levels track the rate, so 1:1 would make a pass worth about RM0.45. The prices are Pass Santai ₱119 / ₱5,500 and Pass Sultan ₱349 / ₱10,000.
- The founder enters all four in Admin → Membership → Prices abroad.
- **The legal pages are approved by the founder, not a lawyer** (revises decision 29 and the PR 7 addendum's gate).
  - The region clauses were benchmarked against SEAGM and Joytify's published terms; Codashop's could not be read.
  - Malaysian law and courts, one English set, and a carve-out for the buyer's mandatory consumer rights are common practice there.
  - The founder pastes the agreed text into the admin's legal pages before a region opens. No PR is needed.
- **Refunds abroad are a voucher by default; in certain cases we verify, an unused balance may be paid out by bank transfer** (clause wording, founder).
  - The code still refuses a cash refund of a foreign voucher (`VoucherService::refundInCash()`). The payout is built only if a verified case ever needs it, as with a HitPay dashboard refund (PR 5 addendum, point 6).
  - The voucher stays a non-monetary item because the customer holds no right to cash.
- **The accountant confirmed the voucher treatment** (PR 5 addendum, point 4: non-monetary, used at its carrying MYR, IFRIC 22).
- **QR Ph refunds: closed.** No refund goes through HitPay.

**Rationale.** Each fix moves a rule to where every reader already routes: the quote read, the charge set, the order, and the money module. None adds a second path beside an old one. The decisions that are the founder's (prices, the legal gate, the refund wording) are recorded here so the code and the clauses say the same thing.

**Consequence to track.**
- Only non-code gates remain before a region opens: plan prices entered, the legal text pasted, the probe switched on, a brand's region switched on, and a first real SGD payment by a trusted payer.
- The English game summary field (PR 7b-3 addendum, point 6) is the one remaining build. Later the same day, a GEO audit proposed widening it to summary, About and FAQ, and a technical SEO audit added a fixes PR; both are open in PRD §16 item 117.

### 2026-12-17 addendum — PR A: English game content

**Status: Accepted** (founder, 2026-12-17). Game content is kept per locale (ADR-140 2026-12-17 addendum): Singapore and the Philippines show the English summary, About and FAQ, and nothing when the English set is blank or a draft. This supersedes the PR 7b-3 addendum's point 6: abroad the game's summary is the English one, and without it the meta description is the region's SEO text. The region-to-locale mapping lives on `Region` (`locale()`), beside its currency and phone country.

### 2026-12-17 addendum — sold in: a plan shows only where it can be paid

**Status: Accepted** (founder, 2026-12-17). Revises the 2026-12-16 PR 7 addendum, point 8 ("Membership shows where a plan is priced in the region's currency").

**Context.** Before opening Singapore, the founder chose to open Membership abroad too. Every storefront reader of "which plans are sold here" read `MembershipPlan::pricedIn()`: the brand's capabilities (the Pass tab, `/membership`, the sitemap, `llms.txt`), the catalog's anchor plan (the member badge and member price on every package card), the plan list, the offer page, the subscribe screen and the buyer promo. A price was the whole test. Singapore's only method is PayNow, a QR, and a QR is offered on the storefront only ([ADR-022](./ADR-022-multi-gateway-payment-strategy.md) 2026-12-14 second addendum, decision 9; enforced in `PaymentMethod::scopeShowableOn()`). With Singapore's prices entered (pre-launch addendum), opening it would have shown the badge and the Pass with no way to pay; `lowestChargeMinor()` hid the gap by falling back to the bare fee.

**Decision.**
1. **A plan is sold in a currency when it has a price there and at least one method offered on Membership in that currency takes its fee** (the order-limit check of ADR-022's 2026-12-11 PayLater addendum, decision 8). `SellableMembershipPlans::in()` is the one answer; every reader above reads it. `pricedIn()` stays as the price filter inside it. `lowestChargeMinor()` reads the same channels (`payableChannels()`), so the shown "from" price and the sale can't disagree.
2. **A Middleware change to a payment method changes the answer at once.** Every switch already goes through `PaymentMethodCatalogController::forgetCache()`, which now also flushes the membership lists and member prices (`forgetPackagesCacheForMembership()`, which purges the storefront).
3. **At launch, Singapore opens without Membership; the Philippines opens with it through GCash.** The SGD prices stay entered. When a QR can be shown on the Membership page (PRD §16 item 228), Singapore's Pass opens by itself, with no change to this rule.

**Rationale.** The fix sits where all seven readers already route, and reuses the existing payability rule instead of writing a second one. A region, method or QR screen added later needs no change here. Malaysia is unchanged: prod has four active MYR methods on Membership.

**Consequence to track.** A plan priced in a currency whose methods are all off now disappears from that region's storefront without an error; the admin's Prices abroad page still lists it. Item 228 is the follow-up for Singapore.

### 2026-12-27 addendum — a region closes only when none of its methods works

**Status: Accepted** (founder, 2026-12-27: check QR Ph and GCash every day, close the one that is down, and never lose the Philippine prices while either works).

**Context.** QR Ph's partner bank went into emergency maintenance on the evening of 26 December, for every HitPay merchant. The day's rate was read through QR Ph alone, so from 06:30 on the 27th the whole Philippine checkout closed, GCash included, though GCash still worked. HitPay suggested reading the rate through `gcash_qr`: it has one MYR to PHP rate, whatever the method, and our own probe of 2026-12-13 had read the same figure through both. Two questions had been tied together: what the rate is, and which method works.

**Decision.**
1. **The rate is read through any method that gives it** (`HitPayGateway::PROBE_METHODS`): PHP is `qrph_netbank`, then `gcash_qr`; SGD stays `paynow_online` alone, the only SGD method tested for a rate. The next is asked only when one fails. Revises the 2026-12-13 quote addendum, decision 2 (one method per currency).
2. **Whether a method works is checked on the method itself** (`PaymentMethodHealth`), with the request a customer's payment makes, created and removed. The rate probe can't answer it: it uses a different HitPay product (`gcash_qr`, where customers pay with `gcash`).
3. **When it is checked:** once a day from 06:05; every 15 minutes while the last check failed; and at the next run after a customer's payment could not start, since a daily check alone would have left QR Ph on sale all that evening. A normal day adds one unpaid request per method.
4. **Two failures in a row hide a method, one success shows it again**, with an email each time. A customer's failed start counts as one of the two. A single blip, or one customer's own problem, hides nothing.
5. **What the system finds is kept apart from the founder's switch.** `payment_methods.down_since` is the system's, `is_active` the founder's, and a method is offered only when both allow it (`PaymentMethod::scopeUsable()`), on every surface. So the system never switches on what the founder switched off. The Middleware Test runs the same check, now in the method's own currency (it always asked for MYR, which a foreign method refuses).
6. **With no HitPay rate but a method that works, open.er-api's rate is published**, with an email, and HitPay's replaces it as soon as a probe works. The guard for a quote with no cross-check stays (3% from a quote of the last 48 hours). A rate HitPay did give that fails the 2% cross-check is still not published: it is what HitPay would settle at. A failed probe never removes a quote the day already has.
7. **With every method down, the region can't be paid.** The page says so, and the alert too.
8. **Watched: active methods of a foreign region that is on.** A new country is covered by its rows. Malaysia's methods are not: some of their gateways can't remove a test request.

**Rationale.** The market rate has stayed within 0.25% of HitPay's on the quotes checked, inside the 0.5% buffer, so a day on it costs less than a closed region. Hiding by writing `is_active` would have been smaller, but nothing could then tell the founder's off from the system's.

**Consequence to track.** While a method is down its state shows on Middleware → Payment Methods. A gateway that starts a payment but fails later, inside the wallet, is not seen by this check.

### 2027-01-01 addendum — the English built-in game title, and `{currency}`

Points 4 and 5 of the 2026-12-16 PR 7b-3 addendum change with [ADR-140](./ADR-140-seo-meta-strategy-and-game-content.md)'s 2027-01-01 addendum: a game page's last fallback abroad is "{game_name} Top Up, Pay in {currency} | {store_name}", never the region's home text, and `{currency}` renders wherever `{country}` does.
