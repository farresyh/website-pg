# ADR-151: Storefront tracking redesign — one tracking module, a checkout funnel, server-side purchase for owned brands, Clarity on owned brands

> **Standing (2027-01-01):** In force. Revises [ADR-101](./ADR-101-security-hardening.md) decision 9 (the CSP vendor list gains Microsoft Clarity; the dead `seo_scripts` table is dropped) and the pixel-ID handling of [ADR-029](./ADR-029-seo-management.md) and [ADR-060](./ADR-060-multi-tenant-branded-storefront-custom-domain.md) (one shared ID rule for admin and portal). Purchase currency and value come from the order's charge (2026-12-14 addendum, ADR-154). The 2026-12-31 addendum sends a Malaysian order's hashed email and phone to Meta and TikTok, behind a switch per brand; the 2027-01-01 addendum confirms TikTok's phone format.

**Status:** Accepted, 2026-11-29. Asked for by the founder in Malay on 2026-11-29 ("review all the pixel code and redevelop it so it is maintainable, reliable, scalable, clean and not patched"). Grilled with the founder in three rounds (Q1–Q25), then stress-tested by three read-only forks (browser layer, server layer, vendor facts and privacy) whose top findings were verified against the code before the founder accepted the changes (S1–S9). The money trace for `value` and the Paid seam is in Context below.

## Context

**What existed.** SEO-7 (PRD §6.16) put three per-brand ID fields on `affiliate_seo_settings` (`ga_measurement_id`, `fb_pixel_id`, `tiktok_pixel_id`; ADR-029 decision 2). The admin edits the primary brand's row (`Admin\SeoController::updateSettings`); an Affiliate edits its own in the portal (ADR-060 PR-6). `GET /api/seo/settings` returns the resolved brand's own IDs with no fallback to the primary (`SeoController::settings`). The storefront root layout rendered GA through `@next/third-parties` and inline Meta/TikTok snippets that sent one page view on first load. ADR-101 decision 9 removed free-text scripts and left these three as the only third-party script hosts.

**What the review found (2026-11-29, read-only):**
1. No brand had ever had an ID set, so no tracking had run in production. GA4 was set up for PekanGame the same day (build-log 2026-11-29).
2. Meta and TikTok count only the first page: the storefront navigates client-side and nothing re-sends a page view.
3. There are two writers with different rules. The portal charset-gates IDs (`UpdateSeoRequest`); the admin only caps length (`UpdateSeoSettingsRequest`, `max:32`). `@next/third-parties` interpolates the GA ID straight into an inline script (`gtag('config', '${gaId}')`), so the layout comment that GA "was already safe" is wrong.
4. There were no funnel events and no tests for any of it.
5. CSP lets GA through (verified in a browser), but has no `www.facebook.com` in `img-src`/`connect-src` and no Clarity hosts.
6. The `seo_scripts` table and model are dead since ADR-101.

**Facts the design rests on.**
- **Checkout flow** (`OrderForm.tsx`): Player ID check → package → payment method → "Review & Pay" opens the Review Modal → "Confirm Pay" creates the order and redirects to CHIP. `CheckoutService` (around line 349) overrides CHIP's return URLs to `/order/status/{order_number}`. That page is also reached from WhatsApp receipts, from `/track-order` and from other devices.
- **Checkout is a cross-site `fetch`** from the storefront to `api.pekangame.space`, so storefront cookies (`_ga`, `_fbp`, `_ttp`) never reach Laravel. The real client IP does (`trustProxies` covers Cloudflare).
- **Paid seam:** every order writer of `payment_status = Paid` (CHIP webhook, reconciliation and settlement re-check through `OrderPaymentOutcomeService::applyPaid`, voucher-covered `CheckoutService::settleWithVoucher`, joki orders) goes through `OrderObserver::updated`, which fires `OrderStatusUpdated` after commit. ADR-084's `DispatchResellerOrderWebhook` already rides it. Reseller wallet orders are created Paid and are excluded. Membership payments are a separate model (`MembershipSubscriptionService::completePaidAttempt`) with no observer.
- **Sales definition:** Reports "sales" is `Order::netSalesSql()` = `final_amount − wallet refunds`. Storefront orders have no wallet refunds, so it is `final_amount`. That is the selling price for the order's basis (Standard, Member, Affiliate tier, Night Market, Joki), minus any voucher, plus the payment fee. A voucher compensation (`OrderSettlementService::settle`) is never subtracted from sales: the voucher is a liability, and its redemption lowers a later order's `final_amount`. Membership fees are not in Reports sales.
- **Scale (prod, last 30 days, storefront):** paid orders were PekanGame 245, OhahaStore 201, Affiliate 5 492. Failed or expired: PekanGame 74 (23%), OhahaStore 38, Affiliate 5 159. Server dispatch for the owned brands is about 45 jobs a day.
- **Vendor facts** (official docs, checked 2026-11-29):
  - Meta and TikTok deduplicate a browser event and a server event with the same event name and event ID (48-hour window).
  - GA4's de-duplication between a gtag purchase and a Measurement Protocol purchase is not documented.
  - Measurement Protocol needs `client_id` and `session_id` for attribution.
  - Meta CAPI website events require `client_user_agent` and `event_source_url`.
  - Clarity's Strict mode masks all page text; inputs are masked in every mode.
- **Privacy:** production privacy text names cookies, tracking pixels, the Meta Pixel and IP addresses. It does not name Google Analytics, TikTok, Clarity, server-to-server sharing, or transfer abroad. The PDPA 2024 amendment (Act A1727) and Guideline 3/2025 put overseas-transfer notice on the controller.

## Decision

**Vendors and modules**
1. **Four vendors in one design:** GA4, Meta Pixel, TikTok Pixel and Microsoft Clarity (Q1).
2. **One tracking module in the storefront.**
   - Components call one `track(event, data)` with a fixed domain event union. One adapter per vendor maps the event to that vendor's name and call.
   - The vendor loader snippets move out of `layout.tsx` into a `<Tracking>` component.
   - No component calls `gtag`, `fbq`, `ttq` or `clarity` directly. A test greps for it.
   - Once-per-visit guards and purchase markers live in the module, not in components (Q16).
3. **CSP comes from the same vendor registry as the adapters.** `next.config.ts` imports a plain module listing each vendor's script, connect and image hosts. A test fails if an adapter's host is missing from the policy. CSP allows every vendor host at all times; the per-brand IDs do not affect it. The final host list is confirmed in a real browser with real IDs: no CSP error, and hits arrive in GA DebugView / Meta Test Events / TikTok Test Events (Q17).
4. **One pixel-ID rule** (letters, digits, `.`, `_`, `-`, at most 64), used by both the admin and the portal request. The storefront's settings schema re-checks it and drops a failing ID. Vendor formats (`G-…`) are not checked (Q18).

**Events**

5. **The funnel**, using GA4's standard ecommerce names, in the order of the real flow (Q3, Q9):

   | Step | Event | Fires |
   | --- | --- | --- |
   | Any page, including client navigation | `page_view` | GA4 by its own enhanced-measurement history events (we do not send it, to avoid double counting); Meta and TikTok by the module on route change. The vendor snippets no longer send their own first page view |
   | Game page | `view_item` | Once per mount of `/order/[slug]`, with the game slug and name |
   | Player ID check | `player_check` | `handleVerify`, every attempt, `result` = valid / invalid / error. GA4 (and Clarity as a tag) only. Login games have no Player ID step, so they have no `player_check`. The public Game ID Checker never fires it |
   | Package chosen | `add_to_cart` | Once per page visit, on the first choice (later changes are not counted). Also once on mount when the package is preselected (Night Market card) |
   | "Review & Pay" | `begin_checkout` | Once per page visit, with the package, value and payment method |
   | "Confirm Pay" | `add_payment_info` | Only after the order is created (never on a failure, `checkout_closed` or an idempotent repeat), with the order number. The redirect to CHIP waits for vendor callbacks for at most 300 ms |
   | Payment confirmed | `purchase` | See decisions 7–9 |

   Meta and TikTok receive the five standard events: ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo, and Purchase. TikTok's purchase name (CompletePayment or Purchase) is confirmed in TikTok Test Events before release and used on both channels.
6. **Order types** (Q15):
   - Top-up and Night Market (tagged `night_market`) get the whole funnel.
   - Joki and Membership get `purchase` only, with `item_category` `joki` / `membership`.

**Purchase**

7. **Browser purchase is tied to the checkout browser (S1).**
   - "Confirm Pay" writes a local marker for the order.
   - `/order/status/{order_number}` sends `purchase` only when that marker exists in the same browser and the payment is `paid`. It then marks the order sent, so it fires once per order per browser (Q14).
   - A status page opened from a receipt link or another device never sends `purchase`.
   - Value and items come from the server's tracked-order payload (`final_amount`, game, package), never from form state.
   - Membership is handled the same way on its own return (`/membership?checkout=success`).
8. **Server purchase for owned brands (Q2, S2).**
   - A queued listener on `OrderStatusUpdated` (the ADR-084 pattern) dispatches `purchase` when the order is Paid, not a test, not a reseller wallet order, and its brand `is_owned`.
   - Membership is wired at `completePaidAttempt`.
   - GA4 goes by Measurement Protocol, Meta by Conversions API (`action_source=website`), and TikTok by Events API.
   - For each vendor, the server sends only when that brand has the vendor's API secret.
9. **Who sends which purchase (S2).**

   | Brand | GA4 purchase | Meta / TikTok purchase |
   | --- | --- | --- |
   | Owned brand with a GA4 API secret | Server only (the browser skips GA4 purchase; the settings endpoint tells it) | Browser and server, deduplicated by event ID = order number |
   | Affiliate | Browser only, through its own pixels | Browser only, through its own pixels |

   `transaction_id` / event ID is always the order number, never empty.
10. **No refund event in this version (S3, replaces Q11).** A compensated order stays in Reports sales, so a GA4 `refund` would make GA revenue lower than Reports. The rule is: GA revenue equals Reports sales, plus membership fees (tagged `membership`), which Reports shows on its own tab.

**Payload and data**

11. **Payload (Q4, S6).**
    - `value` is the amount the customer paid (`final_amount`, in RM) and `currency` is `MYR`. Value equals Reports sales for the same order by construction; a voucher-covered order has value 0.
    - Items carry the game and package. `coupon` carries the promo/KOL code only, never a voucher code (`VC-…` is bearer store credit). Promo codes are brand-scoped (`CampaignService`), so an Affiliate's pixel sees only its own campaigns' codes.
    - Never sent: cost, margin, email, phone, Player ID.
    - Meta Advanced Matching (hashed email) is parked with multi-currency/region.
12. **Attribution context (Q13, Q22, S4).**
    - At "Confirm Pay" (and on the membership subscribe request) the browser reads its first-party cookies and sends them as body fields: `ga_client_id`, `ga_session_id`, `fbp`, `fbc`, `ttp`, `ttclid` (kept from the landing URL), plus the page path without its query string.
    - They are validated with the ID charset rule and a length cap, and kept out of `CheckoutController::payloadHash` and out of every money field.
    - After the order transaction, they are stored best-effort, together with `$request->ip()` and `$request->userAgent()`, in a separate table keyed to the order or membership attempt. A failure there never fails checkout.
    - A daily named prune deletes rows older than 30 days (the `app:prune-player-validations` pattern, ADR-122 heartbeat).
    - They are sent only on the owned-brand server events.
    - Without a GA client ID, the server still sends `purchase` with a random one, so GA revenue stays complete with source "(not set)". Meta and TikTok go with IP and user agent only (Q25).
13. **Delivery is idempotent and isolated (Q12, Q24).**
    - A `tracking_deliveries` table is unique on (subject, vendor, event). Tries 5, exponential backoff, then status `failed` (the `ResellerWebhookDispatcher` / `DeliverResellerWebhook` pattern).
    - It runs on its own queue, so a vendor outage never delays orders. It never runs inside the payment transaction.
    - A daily named command emails all active admins through `BackupFailureAlerter` when any delivery failed in the last 24 hours.

**Settings, Clarity, privacy, tests**

14. **Where settings live (Q10, S7).**
    - Pixel IDs and the Clarity project ID stay on `affiliate_seo_settings` (Admin SEO for the primary; portal for an Affiliate's pixels).
    - The server-side secrets live on a **Tracking** page under `/middleware`, per owned brand: GA4 API secret, Meta CAPI access token, TikTok Events API token. They are stored with an `encrypted` cast, shown masked after saving, super_admin only, and written behind `mfa.stepup` (the pinned step-up route test is updated).
15. **Clarity (Q5, S5).**
    - Only on owned brands: `/api/seo/settings` returns `clarity_project_id` only when the resolved brand `is_owned`, and the storefront renders Clarity only when the field is present.
    - Masking is Balanced (the default; inputs are masked in every mode). Elements that display a Player ID, email or phone as text (Review Modal, order status, track order) carry `data-clarity-mask="true"`.
16. **Affiliate pixels receive the funnel (Q7).** The same events go to whichever brand is open, and only when that brand has set its own IDs. The portal's Branding tab gets one line naming the events sent.
17. **Consent (Q6, S9).**
    - No cookie banner.
    - Before the server-side sends are switched on, the admin-edited privacy text is updated to name Google Analytics, Meta, TikTok and Microsoft Clarity, server-to-server sharing of IP and user agent, and transfer abroad.
    - The wording questions go to the founder's lawyer with item 150's.
18. **The dead `seo_scripts` table and `SeoScript` model are dropped** (Q8), after a read-only check on production that the table has no rows anyone needs.
19. **Tests (Q19).**
    - Storefront unit tests: the event map, the once-per-visit and purchase-marker rules, the adapters (no cost or margin in any payload), and the CSP-registry check.
    - Backend: dispatch once per subject, vendor and event; the brand and test/wallet guards; encrypted secrets; the prune; the alert; payloads without cost.
    - E2E golden path: the ordered `dataLayer` pushes from `view_item` to `add_payment_info`, with vendor hosts aborted (zero network) and a fake server dispatcher under `APP_ENV=e2e`.
20. **Rollout (Q20).** Three PRs, one release:
    - PR 1: the module, page views, browser funnel and browser purchase, CSP, the shared ID rule, the `seo_scripts` drop.
    - PR 2: server purchase, secrets, attribution context, deliveries, prune, alert.
    - PR 3: Clarity.

    After release, the founder registers Meta, TikTok and Clarity, and each is verified in the browser and the vendor's test tool.

## Rationale

- **One seam per concern.** One `track()` for every event, one registry feeding adapters and CSP, one ID rule for both writers, `OrderStatusUpdated` for every Paid order. Each closes a gap the review found where two copies had drifted (admin vs portal rules) or where a concern was spread across a file (inline snippets in the layout).
- **Data the founder can trust.** GA revenue equals Reports sales by construction, so it never shows a second number for the same order. The purchase fires once per order (server unique key, browser marker, vendor event-ID dedupe), and only for the browser that actually checked out, which keeps attribution honest.
- **Server-side only where it pays.** Owned brands get it because ad optimisation needs every purchase and about a quarter of a browser audience blocks trackers. Affiliates do not, so we hold no third-party tokens of theirs.
- **Privacy by narrowing.** The payload has no PII, no cost and no voucher codes. Context rows are deleted after 30 days. Clarity runs on owned brands only, decided by the backend, and masks every input.

## Consequence to track

- TikTok's purchase event name: confirm in TikTok Test Events before release.
- The CSP host list for Meta, TikTok and Clarity: confirm with real IDs after the founder registers each; a host missing from the registry fails CI, but a host the vendor starts using later shows only as a console error.
- The privacy text update must land before the server-side sends are switched on (decision 17).
- If Google documents gtag-to-Measurement-Protocol de-duplication, decision 9 can let the browser send GA4 purchase too; until then, one source.
- A GA4 refund event, if ever wanted, would hang on `OrderSettlementService::settle`, and GA would then diverge from Reports by design.
- When multi-region opens (PRD §16 items 117 and 189), `currency` follows the region and Advanced Matching is reconsidered.

### 2026-11-29 addendum — PR 1 build settlements

Settled while building PR 1. None changes a decision above.

1. **The module loads every vendor itself.** That includes GA4: `@next/third-parties` is removed. Its `GoogleAnalytics` component splices the ID into script text; `lib/tracking/track.ts` passes each ID as a value (`gtag('config', id)`, `fbq('init', id)`, the TikTok `sdkid` URL-encoded). With the shared `PixelId` rule and the storefront's re-check, an ID can no longer reach a script as code.
2. **Events wait for the vendors.** A component's mount effect (`view_item`) can run before `<Tracking>` has configured the vendors, so `track()` holds events in a short queue (50) and flushes it on configure.
3. **One item ID across the funnel:** `{game slug}:{package name}`. The order status payload has no package ID, and GA4 item reports join `view_item` → `purchase` only on a shared ID.
4. **`add_to_cart` and `begin_checkout` are once per visit** through `useOncePerVisit()`, a guard on the order form's instance. A new visit is a new mount. A StrictMode re-run or a Review Modal remount does not count twice.
5. **`player_check` fires only where a Player ID is actually checked.** A game without a validator shows a plain Continue, like a login game, and sends none.
6. **Membership's marker carries the subscribe response's figures** (`subscription_number`, `total_charged_sen`, plan name). Its return URL has neither a reference nor an order payload. The marker key is fixed, so a new subscription replaces a sent one.
7. **TikTok's purchase name starts as `CompletePayment`.** It is one constant in `lib/tracking/vendors.ts`, still to be confirmed in TikTok Test Events (decision 5).
8. **CSP keeps `https://analytics.google.com` beside `https://*.analytics.google.com`,** because a wildcard does not cover the bare host the old policy allowed.
9. **E2E.**
   - `E2ESeeder` gives the primary brand `G-E2ETEST`.
   - `storefront-checkout.spec` aborts every vendor host and checks the five dataLayer events (`view_item`, `add_to_cart`, `begin_checkout`, `add_payment_info`, `purchase`) in order across the redirects. The E2E game has no validator, so there is no `player_check`.
   - The other specs also load gtag for that ID. They send no useful hit and assert nothing about tracking.

### 2026-11-29 addendum — PR 2 build settlements

Settled while building PR 2 (server-side purchase). None changes a decision above.

1. **Secrets live in their own table, `tracking_credentials`,** one row per owned brand, with `encrypted` casts and `$hidden`. They are not on `affiliate_seo_settings`, so the /middleware boundary is a table boundary too. On save, a key left out keeps its value and a key sent empty clears it. The screen shows only `set` and the last four characters.
2. **A bad `tracking` value is dropped before validation** (`TrackingContextRules::sanitize()` in `prepareForValidation()`), never answered with a 422. Analytics never fails a checkout.
3. **Context is stored only for owned brands** (`TrackingContextRecorder` returns early otherwise). An Affiliate's customers' IP and cookie IDs are never kept, since nothing would send them.
4. **Where secrets travel.**
   - The Meta token goes in the request body, not the URL, so it never lands in a URL log.
   - The GA4 API secret has to be a query parameter; Measurement Protocol only accepts it there.
   - The Meta Graph version is `META_CAPI_GRAPH_VERSION`, default `v24.0`, to be checked in Meta Test Events with the first token.
5. **The event is rebuilt from the order or attempt at send time.** A delivery whose brand, secret or pixel ID was removed after queueing ends `failed` without sending.
6. **Membership dispatches at the end of `completePaidAttempt()`.** That path runs unlocked, so the delivery's unique key is what stops a second send (tested by completing the same attempt twice).
7. **Its own Horizon lane:** `supervisor-tracking`, queue `tracking`, one process, tries 5.
8. **`ga4_server_purchase`** is a field on `/api/catalog/seo/settings`. It is true when the brand is owned and has both the GA4 ID and secret. Saving secrets forgets that brand's cached settings.
9. **Scheduled tasks:** `tracking-context-pruning` and `tracking-failure-alert`, daily, both ROUTINE. The alert reuses `BackupFailureAlerter` with area `Tracking` and stays silent on a clean day.

### 2026-11-29 addendum — PR 3 build settlements (Clarity)

1. **The Clarity ID is edited under Middleware → Tracking, not Admin → SEO.** Decision 14 put it beside the pixel IDs, and it is stored there (`affiliate_seo_settings.clarity_project_id`). But Admin → SEO edits only the primary brand, and Clarity is meant for every owned brand (OhahaStore included). The Tracking screen already lists each owned brand. The ID is not a secret and is shown in full; it is checked with the shared `PixelId` rule and saved behind the screen's step-up.
2. **The backend decides who gets Clarity.** `/api/catalog/seo/settings` returns `clarity_project_id` only when the resolved brand `is_owned`, and the storefront loads Clarity only when the field is present. A brand that stops being owned stops serving it, even with the ID still stored (tested).
3. **What Clarity receives.** Only the `player_check` result, as a `set` tag for filtering recordings. Funnel events and purchases never reach it: it records, it doesn't count.
4. **Masking.**
   - Balanced (the default) masks every input.
   - `data-clarity-mask="true"` covers the text that shows a Player ID or server ID (Order Summary, Review Modal, order status), the validated account nickname, and the masked name, email and phone on the order status page.
   - The E2E checkout checks that Clarity loaded and that the status page's Player ID carries the mask.
5. **CSP:** `https://*.clarity.ms` and `https://c.bing.com` in script, connect and image, from the same registry.

### 2026-12-14 addendum — purchase currency and value from the order's charge

By [ADR-154](./ADR-154-multi-region-storefront.md)'s 2026-12-14 4c addendum: `PurchaseEvent` carries the order's `Charge`, so Meta, TikTok and GA4 (server and browser) report the currency and value the customer paid, not a hard-coded MYR from `final_amount`.

### 2026-12-29 addendum: Meta's pixel posts a form, so the CSP allows it

**Context.** In Chrome 159 (pixel script 2.9.451, a clean profile, no ad blocker) none of the pixel's events left the page: not PageView, ViewContent nor Purchase. The script submits each one as a hidden form into a hidden iframe on `www.facebook.com`, and the policy named that host only for images and `fetch`. WebKit sends the same events by beacon, and the script sends images when the browser is Instagram's, so those got through. The 2026-11-29 check saw the calls being made in Chrome, not whether they were blocked.

**Decision.** The vendor registry gains `form`, used by Meta only, and `lib/csp.ts` puts it in both `form-action` and `frame-src`. Allowing the frame alone also works, by the script's fallback to `fetch`, but only after a blocked attempt for every event. Allowing the form alone does not work.

**Consequence.** A page can now frame `www.facebook.com` or post a form to it. Script sources are unchanged, and `csp.test.ts` pins both lists.

### 2026-12-31 addendum: hashed email and phone in the server purchase (item 216)

**Status of this addendum: Accepted, 2026-12-31** (founder, in chat): H1 to H4 and one required tick as the consent (H6). Revises decision 11 ("Never sent: email, phone" and the parked Advanced Matching) for the Meta and TikTok server purchase only.

**Context.** The founder runs paid ads, so item 216's trigger is met. Traced in code and on production, read-only, 2026-12-31:
- Only PekanGame has the Meta and TikTok tokens; OhahaStore and SabiqMarket have neither. In 30 days the server sent 401 orders and 16 memberships to each vendor, none failed.
- Every one of those 401 orders has an email and a canonical MSISDN (398 in Malaysia, 3 in Singapore). A membership attempt has an email and no phone.
- **The live Privacy Policy, section 8, says the purchase record "never contains your name, email address, phone number".** Sending either before that sentence changes would make the policy false. A hash is still personal data here: the vendor matches it to an account, which is its purpose.

**Decision.**
- **H1. Purchase only, from the server only.** The email and phone, hashed, go with the existing Meta and TikTok server purchase of an **order**. Not with a membership purchase (its form has no tick to agree to, H6; 16 against 401 orders in 30 days), not on any other event, not in the browser pixel (no `fbq('init', id, {em})`, no `ttq.identify`), never to GA4 or Clarity. Player ID and name stay never sent.
- **H2. One place makes the hash.** A `HashedContact` value object, built by `DeliverTrackingEvent` from the order at send time and passed to the vendor beside the event. A vendor says whether it takes one (`takesHashedContact()`), and the job hands it to no other, so GA4 never receives it; `PurchaseEvent` still carries no contact. The hash is never stored or logged.
  - SHA-256, lowercase hex. Email: trimmed, lowercased. Phone: the stored `customer_phone_msisdn`, never the raw number; when it is null, no phone is sent.
  - The two vendors hash a different phone string: Meta wants digits with the country code and no symbols (`60123456789`); TikTok wants E.164 with the plus (`+60123456789`). Meta's rule is from its parameter reference. TikTok's reference could not be read without its portal, so its rule comes from Segment's public TikTok integration and must be confirmed in TikTok Test Events before the switch goes on.
- **H3. Owned brands only, each with its own switch,** `tracking_credentials.hashed_contact_from`, null (off) by default, on Middleware → Tracking behind the same step-up. PekanGame first. An Affiliate's server purchase does not exist (decision 8), so nothing changes for one. The job reads the switch at send time, so turning it off also covers what is queued. It is a time, not a yes/no: only an order placed since then sends its contact, so a customer who ticked under the old policy and paid later is left out.
- **H4. The policy goes live before the switch goes on.** The switch is turned on by the founder after both the release and the policy, never by a migration.
- **H5. Malaysian orders only to start** (`region = 'MY'`). Singapore and the Philippines have their own data laws and gave 3 of 401 orders. Another region is one more value in the rule after its own check.
- **H6. The consent is the required checkout tick, and there is no opt-out list (founder).** The tick that already guards payment reads "I agree to the Terms & Conditions and Privacy Policy, and confirm…", with a link to each. It stays a check in the browser, as today: nothing new is stored on the order. The policy must not promise an opt-out by itself. Its section 7 already lets a customer withdraw consent; the first such request is answered by turning the switch off until a per-customer exclusion is built.

**Rejected.** Hashing in the browser (puts the contact in the page for every script to read, and ad blockers drop it); the vendors' automatic matching (reads form fields by itself, beyond the purchase); a hash column on `orders` (a second copy to delete); `external_id` and country (little gain once email and phone are there).

**Tests.** Each vendor's exact hash against a published example; no contact when the switch is off (a queued purchase too) the region is not MY, or the order is older than the switch; GA4's payload has no contact in any case; a null MSISDN sends the email alone; a membership sends none; a failed send leaves none in `last_error`.

**Stress test (2026-12-31).** Every writer and reader traced: one caller of `sendPurchase`, orders made only by `OrderFactory`; top-up, Joki and voucher-covered checkouts all go through `ReviewModal` and its tick; wallet, test and Affiliate orders never reach the dispatcher. It changed two things in the first build: the switch became a time, and GA4 is no longer handed the contact. A worker on the old code ignores the new column, and the new code reads a missing column as off, so the deploy order does not matter.

**Consequence to track.** The scores before: Meta 4.4/10 and TikTok 38 (2026-12-05). Read them again just before the switch and 7 and 28 days after. The browser's copy of the same purchase carries no contact and is deduplicated by event ID; if the score does not move, check which copy the vendor keeps. For the lawyer, with item 150's questions: whether one required tick is enough under the PDPA for advertising use, and buyers under 18.

### 2027-01-01 addendum: TikTok's phone format confirmed, without Test Events

H2 asked for a check in TikTok Test Events before the switch went on. That check cannot answer the question: the phone arrives as a hash, so TikTok cannot say whether the "+" was in it. TikTok's own Events API template for Google Tag Manager (`tiktok/gtm-template-eapi`) states the rule: the country code with "+", no spaces or dashes (its example is `+12133734253`); only country code 86 is left out. `HashedContact::$phoneE164` already does this.

The rest of H4's order was kept: the new sentence was live in the Privacy Policy, section 8, in all three regions before the founder turned PekanGame's switch on. If TikTok's score does not move, look at which copy of the purchase it keeps (see "Consequence to track" above), not at the phone format.
