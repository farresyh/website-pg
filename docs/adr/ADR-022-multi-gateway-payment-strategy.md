# ADR-022: Multi-gateway payment strategy — each payment method names its gateway (CHIP, HitPay, Curlec, Fiuu)

> **Standing (2026-12-29):** In force. No customer cancel or change of method: a new order instead (2026-12-29 addendum). Current decision: each payment method names its gateway, and every gateway plugs in through shared seams, with settlement per gateway (2026-12-04 addendum). CHIP takes FPX and DuitNow QR; HitPay takes Touch 'n Go, straight to the wallet (2026-12-04 and 2026-12-05 addenda). A started payment keeps its gateway (2026-11-14). A HitPay payout is recorded when `paid` and booked on the bank statement's date: `arrival_date`, or the date the founder confirms near a month end (2026-12-10 addendum). Curlec takes Touch 'n Go, GrabPay and Boost through S2S Redirect and our own hand-off, beside HitPay as the fallback (2026-12-11 Curlec addendum). Grab PayLater on HitPay, built off until HitPay confirms game credits and that the merchant bears no default; per-method order limits on the fee base; one category seam; marks by `method_key` (2026-12-11 PayLater addendum). PayLater has no maximum and waits on dispute recording; a payout is late after two working days (2026-12-12 addendum). A dispute is recorded by hand, closes only its order's store credit, books to 4040 and offsets the payout; PayLater holds through the December close, then a PekanGame-only pilot (2026-12-12 dispute addendum). Reversed or superseded: the Xendit decisions (2026-09-01 addendum) and the payout framing ([ADR-059](./ADR-059-reseller-portal.md) decision 6). The original title said "CHIP for Malaysia-local, Xendit retained for international + split-payment". A HitPay request may be in SGD or PHP and its amount is read in that currency ([ADR-154](./ADR-154-multi-region-storefront.md), revising decision 15 of the 2026-12-04 addendum). PayNow and QR Ph, the national QR rails of ADR-154's regions, may use HitPay's hosted page: an exception to decision 3 (2026-12-13 addendum). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line. PayNow and QR Ph abroad are shown as our own QR, never HitPay's page (2026-12-14 addendum, replacing the 2026-12-13 hosted-page exception). The payment window is set per method and kept on the order; a gateway that never reports expiry is expired by reconciliation at that window; a QR is shown on the order status page for any gateway (2026-12-14 second addendum, revising decision 8 of the 2026-12-04 addendum and the Curlec addendum's decision 10). Fiuu takes Touch 'n Go and GrabPay through Seamless, run by our own script on the hand-off page, replacing Curlec's rows (kept as the fallback); a second Paid with a different transaction id raises an alert for every gateway (2026-12-19 addendum). Touch 'n Go is back on Curlec until Fiuu settles; DuitNow QR stays on CHIP's page (2026-12-24 addendum).

**Status:** Accepted — 2026-07-30 (grilled with the founder one decision at a time via `/mattpocock-skills:grilling`, following primary-source research on CHIP and HitPay). **Superseded in part by this ADR's own 2026-09-01 addendum: decision 4 (retain Xendit) is reversed and decision 3 (CHIP scope) narrowed — the system is now CHIP-only, Xendit deleted. The seam and the rest of the 2026-08-03 addendum stand.** **Decision 2's "split-payment / payout API" framing is superseded by [ADR-059](./ADR-059-reseller-portal.md) decision 6:** reseller payout is a plain manual bank transfer (WTH-1..5), no CHIP Send / Disbursement integration.

**Context:** ADR-001 chose Xendit for the MVP with `xenPlatform` (OWNED sub-accounts) deferred to Phase 2 for reseller payout splitting — a design decision never actually exercised, since real third-party reseller onboarding has stayed out of scope (`docs/prd.md` §4.2) and the `Reseller` table's only row today is the platform owner (ADR-013). Two things changed this session:

1. While correcting `payment_methods`' seeded fee defaults against Xendit's real published rate card (`xendit.co/en/pricing`, see this doc's own prd.md §14 2026-07-30 entry), the founder confirmed Xendit's real Malaysia fees are materially higher than assumed — e.g. e-wallets 1.80%–2.50% (not the 1.9% blanket placeholder previously seeded), international cards 3.80%.
2. The founder stated, when grilled directly, that **real third-party reseller onboarding is now genuinely near-term**, not a hypothetical Phase 2 "someday" — which makes gateway-level split-payment/payout capability a live requirement, not a deferred one.

This prompted researching two candidate gateways — **CHIP** (`chip-in.asia`) and **HitPay** — against their own primary docs (full findings in `docs/archive/research-payment-gateways-2026-07-30.md`), then grilling the founder through the tradeoffs.

**Decision:**

1. **Split-payment/payout capability is a mandatory criterion today**, per the founder's explicit, non-negotiable call — reseller onboarding is near-term, not speculative.

2. **But gateway-level fund *segregation* is not itself mandatory.** Grilled directly: does the platform need the gateway to hold reseller funds in a separate pool (what `xenPlatform` OWNED does), or does it only need (a) a way to programmatically pay a reseller's computed share to their bank account, and (b) the reseller never learning who the underlying processor is? The founder agreed `ledger_entries`/`ledger_accounts` (ADR-002, lock-guarded, concurrency-proven, real-subprocess-tested) is already a sufficient source of truth for "who is owed what" — a gateway-side balance ledger would be a second, redundant safety net, not a load-bearing requirement. This reframes "split-payment capability" from "needs xenPlatform specifically" to "needs any payout API the platform can call on the reseller's behalf, invisible to the reseller" — which both `xenPlatform` **and** CHIP Send (a flat merchant-payout API, no sub-merchant concept) can satisfy mechanically the same way Phase 2 already planned for Xendit Disbursement (ADR-001's own consequence note: "the platform must supply the destination bank account on every Disbursement API call" — never automatic at the gateway either).

3. **Adopt CHIP as an additional gateway, scoped to Malaysia-local channels only** (FPX first). Decisive, confirmed-not-guessed reason: Xendit's real FPX rate is **also flat** (RM2.10 personal / RM2.90 business, `xendit.co/en/pricing`), so CHIP's flat RM1 (B2C) / RM2 (B2B1) FPX fee (`chip-in.asia/collect`) is an **unconditional per-transaction saving** — RM1.10/txn — with no breakeven or basket-size dependency, unlike an initial (wrong) draft of this analysis that assumed Xendit's FPX was percentage-based. Accepted tradeoff: CHIP's webhook verification is RSA PKCS#1 v1.5 (`X-Signature` + public-key fetch/cache), a genuinely more expensive integration than Xendit's plain-token compare — judged worth it for the FPX saving alone.

4. **Retain Xendit as the gateway for (a) international/cross-border customer-facing payment acceptance and (b) split-payment/reseller payout**, both roles, unchanged from today. Reasoning, per-role:
   - **International channel coverage:** the founder's named requirement is accepting each customer's own local method — Indonesia (GoPay/DANA/OVO/BCA), Philippines (GCash/Maya), Singapore (PayNow). Verified directly (not assumed): Xendit publishes GoPay/OVO/DANA/ShopeePay/QRIS/Virtual Accounts for Indonesia, GCash/Maya for Philippines (`xendit.co/en/products/all-payment-methods/`), and PayNow QR for Singapore (`docs.xendit.co/docs/payment-channel-page-push-14`) — full coverage of every named method. HitPay was evaluated and found weaker on this axis specifically for Indonesia: its own `availability-by-market` docs list Indonesia only via a generic cross-border QRIS scan, not named GoPay/DANA/OVO/BCA channels (Indonesia isn't a HitPay "core market" the way Philippines/Singapore/Malaysia are). The founder correctly pointed out QRIS alone can reach those same wallets since it's Bank Indonesia's interoperable standard — but since **Xendit also supports QRIS** for Indonesia in addition to the named channels, this narrows the gap without reversing it; Xendit remains at least as capable, at zero incremental integration cost.
   - **Split-payment safety:** Xendit's `xenPlatform` OWNED shape is **confirmed** (ADR-001, 2026-07-24 addendum) to satisfy the founder's non-negotiable "reseller must never know who the underlying processor is" requirement. HitPay's comparable feature ("Platforms", `X-PLATFORM-KEY`) is real but its OWNED-vs-MANAGED shape is **unverified** in HitPay's own docs — and a specific red flag was found, not just an absence of information: `docs.hitpayapp.com/apis/guide/platform-apis` describes sub-merchant integration via "direct API key access **or OAuth token authentication**," and the feature is not linked from HitPay's main API overview/nav at all (reachable only by direct URL or emailing `support@hit-pay.com` to enable). OAuth-based sub-merchant integration is the signature of a MANAGED shape (the sub-merchant authorizes their own connected account), the opposite of what the founder requires. **Decision: treat HitPay as disqualified for the split-payment role until/unless HitPay support confirms an OWNED-equivalent shape in writing** — not pursued further this session.
   - Net effect: HitPay is **not adopted in any role** this round. Its genuine strengths (widest channel breadth generally, cheapest webhook integration — HMAC-SHA256 vs CHIP's RSA) didn't move the decision because the two criteria that mattered most this session (Indonesia-specific coverage, split-payment safety) both favor the status quo (Xendit) once checked against primary sources.

5. **Sequencing for the CHIP adapter build:**
   - Start CHIP merchant registration now (business info + bank details, ~1–3 business day approval per `blog.chip-in.asia`'s own registration guide) — low-cost, doesn't block anything else.
   - **Whether CHIP issues test-mode API keys before that approval completes is genuinely unconfirmed** — checked directly against CHIP's authentication page, introduction page, and registration blog post; none state it either way. Unlike Xendit's history, don't assume pre-approval test access is available — confirm directly (registration itself, or asking `support@chip-in.asia`) rather than blocking adapter work on an assumption.
   - In parallel, build the `ChipGateway` adapter foundation (implementing the existing `PaymentGateway` interface — `createPayment()`/`getPayment()`/`verifyWebhookSignature()`/`parseWebhookEvent()`) directly from CHIP's published OpenAPI spec (`docs.chip-in.asia/openapi/chip-collect.yaml`), with `Http::fake()`-based unit tests matching the documented request/response shapes — the same seam-extension discipline this codebase already applies to `SupplierAdapter`/`PaymentGateway` (ADR-001, ADR-006: extend an implementation, don't reshape the interface). This can proceed without a live CHIP account.
   - **Do not mark the adapter "verified" or flip any `payment_methods.gateway` row to `'chip'` for a live channel until a real smoke-test command** (`app:chip-smoke-test`, mirroring the existing `app:xendit-smoke-test`/`app:gamevion-smoke-test`) proves it end-to-end against a real CHIP test or live account. This project has been bitten twice by undocumented API quirks only live testing caught — Xendit's mandatory `customer`/`customer_id` object (ADR-001, 2026-07-25 addendum) and Gamevion's `telp`-format bug (ADR-006) — docs-only confidence has already proven insufficient twice here, not a hypothetical risk.

**Rationale:** Every sub-decision above traces back to the same two moves: (a) recognizing that `ledger_entries`/`ledger_accounts` (ADR-002) already carries the load `xenPlatform` was originally chosen to help with, which reframed "split-payment capability" from a gateway-shape requirement into a much smaller, easier-to-satisfy "payout API + processor invisibility" requirement — and (b) insisting on primary-source verification over both the founder's and this assistant's own initial assumptions at three separate points (Xendit's FPX being flat not percentage-based, Xendit's Indonesia/Philippines/Singapore channel coverage, and HitPay's Platforms shape) before letting any of them settle the decision, matching this codebase's established "don't guess, verify against real docs" discipline (ADR-001, ADR-006, ADR-019, ADR-021).

**Consequence to track:**
- HitPay is not permanently ruled out — only disqualified for lack of a confirmed-safe split-payment shape today. Revisit if `support@hit-pay.com` confirms Platforms is OWNED-equivalent in writing.
- Xendit's Singapore PayNow activation may require its own Singapore business KYC (ACRA/UEN, director ID, SG corporate bank account per `xendit.co/en-sg`'s own onboarding requirements) distinct from the existing Malaysia-registered Xendit account — **not confirmed this session whether the existing account can simply add PayNow, or whether a parallel SG entity/KYC is needed.** Resolve before counting on PayNow specifically.
- CHIP's card channel (`CARDS`-equivalent) real-world tiering (debit/credit/international) and Boost support remain unverified per the research doc — relevant only once/if CHIP's card channels are activated, not blocking the FPX-first rollout.
- Whether CHIP issues test keys pre-approval is unconfirmed — resolve by actually registering, don't assume either way.
- This ADR is design/decision only: no adapter code written, no CHIP account registered, nothing purchased. Building `ChipGateway` and starting CHIP registration are the concrete next actions — update `docs/prd.md` §14/§15 as they ship, per this doc's own convention.

**Addendum — reconciliation gateway-routing gap closed, payment-method identity pinned, storefront live-wiring scoped, 2026-08-03 (grilled with the founder one decision at a time via `/mattpocock-skills:grilling`, before any `ChipGateway` code):** planning the actual `ChipGateway` build (decision #5 above) surfaced a real latent bug this ADR itself had already flagged but not resolved: `ReconcilePendingPaymentsCommand` resolves `PaymentGateway` via the **default container binding**, not `PaymentGatewayFactory`, because `Order` has never persisted which channel/gateway it checked out with — silently correct only because Xendit is the only gateway that has ever existed. The moment a CHIP-paid order goes stale, this job would misroute it to `XenditGateway::getPayment()` instead of CHIP's — a silent money-status bug, not a hypothetical. Founder's explicit brief: prefer the solid, multi-step fix over the minimal one. Decisions, in order:

1. **`orders.payment_gateway` and `orders.channel_code` — denormalized snapshot columns, not an FK to `payment_methods`.** `payment_methods` rows are mutable admin config (fee/status edits already happen; nothing structurally prevents a future edit to `gateway`/`channel_code` either), so an FK would let historical orders' resolved gateway silently change if the row it points to is ever edited — the same reasoning this codebase already applies to pricing (ORD-9: `Order.cost_price`/`selling_price` snapshot at creation rather than following a live `Package` FK). Both columns are stamped in `CheckoutService::initiate()` at `Order::create()` time, using the `PaymentMethod` row `CheckoutController::store()` already resolves before calling in (confirmed: it's fully in hand at that point, nothing new to fetch). `channel_code` is snapshotted alongside `payment_gateway` even though reconciliation only strictly needs the latter — cheap to add now, and useful for support/reporting (which specific channel a stuck order used) independent of which gateway processed it.
2. **Backfill existing orders:** `payment_gateway = 'xendit'` for every existing row with a non-null `payment_ref` (every real order to date genuinely did go through Xendit — CHIP didn't exist yet, so this is fact, not a guess), `channel_code` left `NULL` for pre-existing rows (unrecoverable retroactively, and not needed for reconciliation's gateway-resolution logic, only for future orders' diagnostics). This keeps `ReconcilePendingPaymentsCommand`'s new `PaymentGatewayFactory::make($order->payment_gateway)` call from needing a NULL-handling special case for every order that predates this fix.
3. **Genuine-NULL edge case (should be near-impossible post-fix, but not assumed away):** if `payment_gateway` is still `NULL` when the job goes to reconcile an order, **skip that order and `Log::error()`** (not `Log::warning()`) with an explicit message pointing at `CheckoutService` as the place to investigate — deliberately never guess/fall back to `'xendit'`, which would silently reintroduce the exact misrouting bug this fix closes. The severity is escalated above the job's own pre-existing `flagIfStale()` warning (which fires for a *genuinely* ambiguous non-terminal gateway status — a normal, expected outcome) because a NULL `payment_gateway` here means the checkout path itself failed to do its job, a code bug signal, not routine payment ambiguity.
4. **`payment_methods.method_key`** — a new column identifying "the real-world payment method" independent of gateway (e.g. `tng`, `fpx_maybank2u`, `grabpay`), distinct from `channel_code` (gateway-specific, already unique) and from the existing coarse `category` (fpx/ewallet/card/virtual_account — too broad, since a category legitimately holds several simultaneously-active *different* real methods, e.g. TnG and GrabPay both active under `ewallet`). Surfaced by walking through the founder's intended storefront UI (one button per real payment brand, gateway never customer-visible — confirmed `PaymentMethod` has no `$hidden` but the storefront never fetches `gateway` today regardless, see #5) and asking directly what happens if, say, a Xendit-TNG row and a CHIP-TNG row are both `is_active` at once: since nothing today prevents two rows sharing a customer-facing identity from both being active, the storefront's existing one-button-per-`channel_code` rendering would show two visually-identical buttons for the same real payment method, with the customer unable to tell (or care) which processor either one uses — confirmed a real bug, not a theoretical one, since the founder's actual end-state (see the multi-region note below) is regional gateway *replacement* per method, never simultaneous dual-offering of the same method to the same customer. Fix: `PaymentMethodController::updateStatus()` gains an **app-level check** (not a DB-level constraint) blocking activation of a row whose `method_key` already has another `is_active` row, with a clear error message. App-level only was judged sufficient — unlike the automated, unattended Price Sync job that justified a real unique-index guard (ADR-015), this is a manual, low-frequency, single-admin action with no realistic concurrent-race exposure.
5. **Storefront payment-method rendering is not actually live today, for either gateway — a separate, pre-existing gap this session's UI walkthrough surfaced.** `storefront/src/lib/placeholder-data.ts`'s `PLACEHOLDER_PAYMENT_CHANNELS` is a hand-maintained, hardcoded list of channel buttons; no public endpoint returning `payment_methods` exists at all (`PaymentMethodController::index` is admin-only, behind `auth:sanctum`). The list only "works" today because whoever edited it manually kept it in sync with real active Xendit rows — the file's own doc comment already admits this ("accurate today even though the checkout call itself will 422 until an admin activates a matching row"). Left as-is, activating a CHIP row in `/middleware/payment-methods` would have **zero customer-facing effect** — CHIP would be fully built and smoke-tested but practically invisible, the same failure class as the CORS/redirect gaps this project has hit before (backend correct, unreachable from the browser). Decision: build one gateway-agnostic public endpoint returning active `payment_methods` (customer-safe fields only — `label`/`channel_code`/`category`; `gateway` and `method_key` stay backend-only, never serialized to the storefront), wire the storefront to it, and delete `PLACEHOLDER_PAYMENT_CHANNELS` once wired. Scoped into this same body of work rather than deferred, since it closes the pre-existing Xendit gap and is what makes CHIP reachable by a real customer at all — not multi-gateway-specific work.
6. **Build order, decided explicitly rather than left open:** (1) the `Order` snapshot columns + `ReconcilePendingPaymentsCommand` fix, shipped and fully tested standalone — deliberately *before* any `ChipGateway` code, since it's a real fix to today's Xendit-only reconciliation path and isolating it keeps any test failure attributable to one change, not a mixed batch; (2) `method_key` + the `updateStatus()` guard; (3) the public payment-methods endpoint + storefront wiring; (4) `ChipGateway` + config/env scaffolding + the `payment-gateway.chip` binding; (5) `ChipWebhookController` (RSA PKCS#1 v1.5 verification, per this ADR's own decision #3); (6) `PaymentMethodSeeder` gains the CHIP FPX row(s), `is_active=false`; (7) `app:chip-smoke-test`.
7. **Recorded here as an addendum, not a new ADR number** — every decision above is a direct consequence of adopting CHIP (closing a gap this ADR's own decision #5 sequencing implicitly required, and a UI/identity question that only exists because a second gateway now exists), not an independent architectural choice.

**Out of scope, deliberately not decided here:** the founder's longer-term intent is **country-based gateway routing** — Malaysia-detected customers pay via CHIP, other countries via Xendit, automatically, with no dual-offering of the same method to the same market. This is explicitly a future phase, blocked on multi-currency/multi-country storefront architecture that doesn't exist yet (geo-IP detection, per-country channel sets, currency-conversion implications on `PricingService`), and deserves its own grilled ADR when that work is actually planned — not decided or built as part of this addendum. `method_key` (decision #4) is deliberately shaped to stay compatible with that future direction (a stable per-method identity a future router could pick one active gateway-row for, per country) without needing rework, but no routing logic itself exists yet.

**Addendum — CHIP-only cutover, Xendit removed entirely, 2026-09-01 (grilled with the founder two rounds via `/mattpocock-skills:grilling`, before any code):** this addendum **reverses decision 4** (retain Xendit for international acceptance + split-payment) and **narrows decision 3** (CHIP scoped to FPX-first → CHIP is now the *only* gateway, covering whatever CHIP Collect methods the account activates). The multi-gateway framing of this ADR's title no longer describes the system: there is one gateway, CHIP.

**Context — what changed since 2026-08-04:**
- **The Soloz partnership did not close.** ADR-022's decision 4 rationale rested on the founder's 2026-07-30 statement that "real third-party reseller onboarding is now genuinely near-term." That has not materialised — [ADR-056..061](./ADR-056-reseller-wholesale-pricing-subscription-tiers.md) built the reseller *platform* but real external resellers remain unsigned, and revised volume expectations are ~RM100k/month (peak RM200–300k), down from the RM2M/month the larger-server and multi-gateway posture assumed.
- **Xendit's international-acceptance role was never actually wired.** Verified in-code this session, not assumed: `CheckoutService::requestPayment()` hardcodes `currency: 'MYR'` and `country: 'MY'` — the storefront has no multi-currency path, no geo-IP, no per-country channel set. The Indonesia/Philippines/Singapore local-method coverage decision 4 preserved was always a *future option*, never a live capability. Dropping Xendit removes zero working functionality.
- **Xendit's split-payment/payout role is already dead.** [ADR-059](./ADR-059-reseller-portal.md) decision 6 made reseller payout a manual bank transfer (WTH-1..5) — no CHIP Send, no Xendit Disbursement, no `xenPlatform`. `Reseller.xendit_subaccount_id` is a nullable column that has never held a value ([ADR-001](./ADR-001-payment-gateway.md) addendum's Phase 2 plan, superseded). RES-2 confirms all money — platform brands and `is_owned` reseller brands alike — lands in one company CHIP account.
- **CHIP does more than decision 3 assumed.** CHIP Collect's own account portal (`portal.chip-in.asia`, checked live this session) offers FPX (B2C + B2B1), DuitNow QR, e-wallets, ShopeePay, local + international cards, Atome / SPayLater BNPL, Google Pay, and cross-border QR from Singapore / Thailand / Indonesia. The "no API to report which channels are enabled" claim in `PaymentMethodSeeder`'s doc comment is **wrong for CHIP** — `GET /payment_methods/?brand_id=…&currency=MYR` returns `available_payment_methods` for the account (test/live keyed by the API key used). The cross-border QR support also means the Indonesia/PH/SG reach decision 4 wanted is partly recoverable through CHIP itself if it ever becomes real.

**Decision:**

1. **Delete the Xendit integration outright** — `App\Services\Payment\Xendit\XenditGateway`, `XenditWebhookController`, the `/webhooks/xendit` route, `XenditSmokeTest`, the `config/services.php` `xendit` block, the `payment-gateway.xendit` container binding, `Reseller.xendit_subaccount_id` (drop-column migration), and all Xendit-specific tests. `PaymentGateway::class`'s default container binding moves from Xendit to CHIP.

2. **Keep the seam** — the `PaymentGateway` interface, `PaymentGatewayFactory`, `payment-gateway.<name>` binding convention, and the `orders.payment_gateway` / `orders.channel_code` snapshot columns all stay exactly as they are. They are already gateway-agnostic; a future multi-region ADR that re-introduces a second gateway wants them back, and removing then re-adding the factory is pure churn. `ChipWebhookController` and `ReconcilePendingPaymentsCommand` keep resolving through the factory. Historical orders keep their `payment_gateway = 'xendit'` snapshot value (it is true — those orders did go through Xendit).

3. **CHIP is the only gateway; it covers whatever CHIP methods the account activates.** `ChipGateway` already passes `payment_method_whitelist: [channelCode]` straight through — supporting a new CHIP method is a `PaymentMethodSeeder` row plus admin activation, no adapter change. No adapter rewrite is done pre-emptively; real request/response shapes are verified against the live API via `app:chip-smoke-test` and patched from what the real responses show, per this ADR's own decision 5 discipline (which stands).

4. **Launch scope: FPX B2C + DuitNow QR active, FPX B2B1 seeded inactive.** These are the two methods the founder has requested on the CHIP account (both `Pending` review as of 2026-09-01); B2B1 (corporate-client FPX) is seeded but left inactive — a top-up storefront serves individuals, flip it on only if corporate demand appears. E-wallets, cards, and BNPL each need their own CHIP `Request` + approval (cards additionally need underwriting, and carry chargeback exposure + tiered debit/credit/international rates ADR-022's consequence list already flags as unverified) — each is its own follow-up: request → approve → seeder row → smoke-test → activate. Cards specifically get a short ADR note on chargeback/fee handling before activation.

5. **DuitNow QR redirect-model risk, resolved at build time.** FPX redirects the customer to CHIP's hosted page. If CHIP renders the DuitNow QR on that same hosted page (redirect model), `ChipGateway`'s existing `actions: [{type: REDIRECT, …}]` normalisation is sufficient. If CHIP instead returns a raw QR payload the storefront must render itself, that is a storefront change and DuitNow QR is deferred — launch FPX-only, add DuitNow QR when it can be verified end-to-end. The smoke test settles which.

6. **Webhook model resolved at build time, not grilled.** CHIP has two webhook mechanisms — portal-configured webhooks (each with its own key pair) vs a Purchase-level `success_callback` verified against the account key from `GET /public_key/` (what `ChipGateway::verifyWebhookSignature()` assumes today). The assistant resolves which to use against CHIP's current docs during the build and configures it; the founder is told only if it carries a cost or decision implication.

7. **This-session deliverable vs staging.** CHIP methods are `Pending` (not yet approved), so this session ships: `ChipGateway` verified as far as a pending test account allows, Xendit deleted, archive branch + tag, this addendum, `.env` wired (test key + `brand_id`), `app:chip-smoke-test` run and its result documented (a "method not active" failure is expected and acceptable — the `Http::fake`-based `ChipGatewayTest` still proves adapter correctness). Real end-to-end (a live test payment through the hosted page + a real webhook delivery) is done on staging after CHIP approves FPX. **Launch gate: ≥1 CHIP method smoke-tested green and live — not "all methods approved."**

8. **Archival:** branch `archive/xendit-gateway` (pushed to origin, never deleted) + tag `xendit-archive-2026-09-01`, both pointing at the pre-removal `staging` HEAD, so the full Xendit integration stays recoverable without leaving dead code in the tree.

**Rationale:** decision 4 of the original ADR was explicitly contingent on near-term reseller onboarding and international selling, both of which the founder confirmed this session are not happening on the relevant horizon. With those gone, retaining Xendit means carrying a second, un-smoke-tested gateway integration (config, binding, webhook route, ~500 lines + tests) purely to keep a future option open — an option that a future multi-region ADR would re-open anyway by adding whatever gateway fits *that* market, behind the seam decision 2 preserves. The cost of deletion is one archive branch; the cost of keeping is ongoing maintenance of a code path nothing exercises. CHIP's flat FPX fee (RM1 B2C / RM2 B2B1 vs Xendit's RM2.10 / RM2.90) was already the reason CHIP was adopted; making it the sole gateway just removes the half of ADR-022 that time has invalidated.

**Consequence to track:**
- **International acceptance is now genuinely gone, not merely dormant.** If cross-border selling becomes real, it needs its own grilled ADR — CHIP's cross-border QR (SG/TH/ID) is the first thing to evaluate before re-adding any second gateway.
- The multi-region routing note in the founder's backlog is reframed: "add a gateway when multi-region selling is actually planned," not "keep Xendit idle for it."
- `ChipGateway` correctness beyond FPX (e-wallet redirect shapes, card 3DS/tiering, DuitNow QR rendering) stays unverified until each method is approved and smoke-tested — do not activate a CHIP method on the strength of `Http::fake` tests alone (decision 5 of the original ADR, unchanged).
- The `PaymentMethodSeeder` doc comment claiming "neither gateway has an API to report which channels are actually enabled" is corrected for CHIP. A future "sync CHIP methods from `GET /payment_methods/`" feature (a mini Price Sync) is deliberately **not** built here — it is real scope and gets its own ADR if wanted; activation stays manual per decision 5.
- `docs/prd.md` §14/§15 updated as this ships.

**Smoke-test result, 2026-09-01 (same day):** `app:chip-smoke-test` run against the real CHIP API with the JW CORE VENTURE test-mode key — **`createPayment` and `getPayment` both succeeded**, despite FPX being `Pending` review (CHIP's test mode created the purchase anyway, `payment_method_whitelist: ['fpx']` accepted). Confirmed live, not assumed: Bearer auth, the `POST /purchases/` request body shape (`brand_id` / `reference` / `client` / `purchase.products` / `purchase.currency` / `payment_method_whitelist`), `GET /purchases/{id}/`, and that CHIP returns a bare `checkout_url` string which `normalizePurchase()` turns into the `actions: [{type: REDIRECT, descriptor: WEB_URL, value}]` array the storefront already consumes. Real request/response shapes match `ChipGatewayTest`'s `Http::fake` assumptions — `ChipGateway::createPayment()`/`getPayment()` are now **verified** per decision 5. **Still unverified:** the webhook path (RSA `X-Signature` verification, `parseWebhookEvent()`) and the `paid`-status flow — these need a real test payment carried through CHIP's hosted page plus a real webhook delivery, done on staging once it has a public URL and CHIP approves FPX. No `payment_methods` row is flipped `is_active` until both of those land.

**Webhook-model resolution — per-purchase `success_callback`, 2026-09-02 (the 2026-09-01 addendum's decision 6 deferred this to build time; FPX is now approved, so it is resolved here — grilled with the founder via `/mattpocock-skills:grilling`, 3 rounds, since it is the money path).**

**Context:** the 2026-09-01 addendum's decision 6 left "portal-registered webhook vs per-purchase `success_callback`" for the assistant to settle at build time. CHIP FPX approval unblocked the real end-to-end test, forcing the choice. Facts confirmed from CHIP's live OpenAPI spec + docs (`docs.chip-in.asia/openapi/chip-collect.yaml`, `/chip-collect/overview/webhook-signatures`), not assumed:
- **`success_callback`** (a URL on `POST /purchases/`) delivers a signed, JSON-encoded Purchase + an `event_type` field **only when a purchase is successfully paid** (or captured, for `skip_capture=true` — this adapter never sets that). Verified against the account key from `GET /public_key/` — exactly what `ChipGateway::verifyWebhookSignature()` already does, and the payload shape `ChipGatewayTest`/`ChipWebhookControllerTest` already assume.
- **Registered webhooks** (portal- or API-created) carry a **per-webhook** `public_key`, subscribe to 27 typed events (`purchase.payment_failure`, `purchase.cancelled`, `payment.charged_back`, `payout.*`, …), and are portal state that can drift (deleted, wrong URL, wrong event set, key regenerated).

**Decision:**

1. **Use the per-purchase `success_callback`.** `ChipGateway::createPayment()` now sends `success_callback` = `config('services.chip.callback_url')` (a new key, default `rtrim(APP_URL,'/').'/api/webhooks/chip'`, env override `CHIP_CALLBACK_URL` only for pointing a local tunnel at it during go-live testing). No portal webhook is registered. `verifyWebhookSignature()` is unchanged in mechanism (account key from `GET /public_key/`).

2. **Non-paid outcomes (failure / cancel) are handled by `ReconcilePendingPaymentsCommand` (PAY-3), not the webhook.** `success_callback` never fires for them; grilled and accepted — the customer already saw the failure on CHIP's hosted page and was returned to `failure_redirect`, so the only server-side work outstanding is flipping the order to `Failed` and restoring any reserved voucher, which the 15-min poll does. The controller's existing non-paid branch stays (it costs nothing and covers a hypothetical future event source).

3. **Typed-event model deliberately not adopted.** Its consumers are all out of scope: refunds (ADR-004 — none, ever), chargebacks (FPX/DuitNow QR are bank-debit, effectively none; cards deferred with their own ADR note per the 2026-09-01 addendum decision 4), payout automation (ADR-059 decision 6 — manual bank transfer). If any becomes real, that ADR adds a registered webhook then — the same way this ADR keeps the `PaymentGateway` seam for a future gateway.

4. **Key-rotation resilience.** A cached account key that stops verifying a genuinely-signed delivery is what a CHIP-side rotation looks like. `verifyWebhookSignature()` now re-fetches once and retries against a genuinely-different key before rejecting, rate-limited to one live `GET /public_key/` per 60 s so a forged-signature flood can't hammer CHIP. A still-rejected delivery falls through to PAY-3 (the order still gets delivered, just on the 15-min poll instead of instantly). 24 h happy-path TTL unchanged.

5. **Go-live test sequence** (no separately-deployed staging server exists — AGENTS.md): **(a)** local backend + a temporary public tunnel (`cloudflared`) + `CHIP_CALLBACK_URL` pointed at it + CHIP **test-mode** key — create a purchase, mark it paid in CHIP's test tools, confirm the real signed `success_callback` verifies, parses, flips `payment_status=Paid`, and dispatches `FulfillOrderJob` (delivery completes against **Gamevion sandbox**, which is functional per ADR-006 — zero real money, and the sandbox flag never touches a production Supplier row). **(b)** production, CHIP **live** key, one real RM1 FPX payment through a temporarily-promoted cheap Gamevion package — proves the live key + real bank redirect + live callback signature; delivery may land in `NeedsReview` (supplier balance is Rp 0) and is cleared by hand, since the fulfilment path itself was already proven in (a). **(c)** flip the `fpx` `payment_methods` row `is_active`. **(d)** DuitNow QR is a separate phase — same `success_callback` (channel-agnostic), but its hosted-page-vs-raw-QR render model still needs the check the 2026-09-01 addendum decision 5 describes.

**Consequence to track:**
- `success_callback` gives no server-side signal for a failed/cancelled payment — a stuck `pending` order waits up to 15 min for PAY-3 to resolve it and restore its voucher. Acceptable per decision 2; revisit only if that window proves too long in practice.
- The webhook route is now named `webhooks.chip`; `config('services.chip.callback_url')` is the single source for the URL CHIP is told.
- Chargeback exposure stays zero only while the active channels are FPX / DuitNow QR. Activating cards (its own ADR) must add a registered webhook for `payment.charged_back` at that point.

**Executed — 2026-09-02→03.** Both go-live steps done. **(a)** `scripts/chip-webhook-tunnel-test.sh` (a `/wizard`-style runner around a new `app:chip-webhook-smoke-test` command) ran against the real CHIP API with a test key + `cloudflared` tunnel — a real signed `success_callback` verified against the live `GET /public_key/`, parsed, and flipped a real Order to `Paid`. **(b)** the founder made a **real RM1.94 FPX payment on production with the live CHIP key** (money genuinely debited from their bank; order `PG-PYAYMRYNUYV0`, a member checkout): CHIP hosted page → `success_callback` to `https://api.pekangame.space/api/webhooks/chip` → signature verified → `payment_status = Paid`. **(c)** the `fpx` `payment_methods` row is active in production (RM1.00 flat fee). Payment + webhook are proven end-to-end in production with real money. Delivery failed (both suppliers are Rp 0 — a supplier-funding matter, not CHIP); `/admin/reports` correctly shows Sales RM1.94 / Owner Profit RM0.00 (profit is ledger-sourced and only booked on a delivered order). One quirk found: `/middleware/payment-methods` "Test This Channel" for `fpx` returns a spurious HTTP 400 (the `PaymentMethodController::test()` probe payload; real checkout works) — a non-blocking follow-up. DuitNow QR / FPX B2B1 stay inactive.

### 2026-10-28 addendum — DuitNow QR's CHIP code is `dnqr`; the Test action verifies the code

**Found.** The DuitNow QR row was seeded with `channel_code = duitnow_qr`, a guess the seeder itself flagged as unconfirmed. CHIP's real list (`GET /payment_methods/`, live account, 2026-10-28) is `fpx`, `fpx_b2b1`, `dnqr`. CHIP stores an unknown `payment_method_whitelist` value as-is without an error, shows "Allowed Payment Methods" empty, and sends the customer to its card form; our account has no card terminal, so the first real DuitNow order (`PG-F2NXPXAEMQHX`) ended `Cancelled`, "No matching terminal". The Test action could not catch it: it sent no `client.email`, so CHIP answered HTTP 400 for every channel, FPX included.

**Decision.**
1. `channel_code` is `dnqr` (category and `method_key` unchanged, so the storefront grouping and fees are untouched). A migration renames the row and any wallet top-up / membership attempt rows; `orders.channel_code` stays as history.
2. The Test probe sends an email and passes `verifyChannel`: `ChipGateway` checks the code against `GET /payment_methods/` (with `amount`, since CHIP hides FPX without it) before creating the probe purchase. It is not on customer checkout, which makes no extra call.
3. `failureFrom` reads CHIP's `{"field": [{"message"}]}` error bodies instead of showing only "HTTP 400".

**Consequence to track:** every future channel code (e-wallet, card) must pass Test before it is activated. A channel CHIP lists but whose account terminal is not approved (cards) still fails only at payment; its first real payment is the proof.


### 2026-11-14 addendum — a started payment keeps its gateway; one lookup by channel; what a second gateway needs

**Context.** PRD §16 item 180 named 11 inline `PaymentMethod` lookups by `channel_code`. A stress test with the founder (a second gateway taking only some methods: CHIP for FPX and DuitNow QR, HitPay or Fiuu for e-wallets and cards) found that the repeated lookups were a symptom. An `Order` stamps `payment_gateway` when its payment starts (2026-08-03 addendum) and reconciles through it, but a wallet top-up attempt and a membership checkout attempt did not. Each re-check, cancel, resume and reconcile looked the gateway up again from the current `payment_methods` row. That is correct today only because a row's `gateway` never changes: the admin can edit `is_active` and the fees, not `gateway`. Nothing enforced it.

**Decisions.**
1. **A payment that has started is bound to the gateway it started on.** `wallet_topup_attempts.gateway` and `membership_checkout_attempts.gateway` (not null, no default) are stamped from the method row when the attempt is created. Every later call reads the attempt's own `gateway`, exactly as an order reads `payment_gateway`. A storefront checkout replay continues on its order's `payment_gateway`. Existing attempts were backfilled with `chip` (production on 2026-11-14: 26 attempts, all on CHIP channels).
2. **One lookup by channel, in two forms, on `PaymentMethod`:** `chargeableForChannel()` (active only) for a new charge, used by checkout, wallet top-up and membership subscribe, the fee resolver, and through the `ChargeablePaymentChannel` validation rule by the four FormRequests that accept a channel; `forChannel()` (active or not) for a payment already made (a wallet receipt's label).
3. **A guard test** (`PaymentMethodFeeResolverTest`) fails CI when code under `app/` looks a payment method up by `channel_code`, validates `exists('payment_methods'…)`, or reads a gateway through a channel lookup, anywhere outside `PaymentMethod`.

**What a second gateway needs (recorded, not built: the real gateway's codes and settlement format are unknown until it is chosen):**
- **`method_key` values carry the gateway** on production (`fpx_chip`, `fpx_chip_b2b1`, `duitnow_qr_chip`), so decision 4's guard would not stop a Fiuu FPX row being active beside CHIP's. They become the real method (`fpx`, `duitnow_qr`), with the admin re-checking the checkout buttons.
- **`channel_code` is unique across gateways** and is the gateway's own code; two gateways can use the same code. Uniqueness moves to `(gateway, channel_code)`, which decision 1 makes safe because every started payment carries both.
- `wallet_topup_attempts.chip_payment_ref` is renamed to the gateway-neutral `payment_ref` that membership attempts already use.
- Each gateway gets its own webhook controller into the same paid seams. Settlement import, re-check and the cash position are CHIP-only today (`SettlementReconciliationService`, `SettlementRecheckService`, `CashPositionService`'s unsettled line), and each needs the second gateway's version. That is the largest part of the work.
- Moving a method from one gateway to another means activating the new row and switching the old one off. Payments already started on the old gateway finish there (decision 1).

**Rationale.** Stamping removes the five gateway lookups instead of hiding them behind a new factory method; reading the gateway again from a mutable row is the bug class decision 1 closes. One definition of "chargeable" serves validation and the charge. The guard keeps a new inline lookup from coming back.

### 2026-12-03 addendum — Curlec approved as the second gateway; what it offers, the founder's routing, and the open question that blocks the design

**Status of this addendum: Proposed, waiting on Curlec support.** Its flow decision depends on Curlec's answer about server-to-server payments (below). The prerequisites recorded in the 2026-11-14 addendum are built now because they hold whatever the answer is.

**Context.**
- Of the founder's three applications (stated 2026-11-26 as Fiuu, Xendit and HitPay), the approval came from **Curlec** (Razorpay's Malaysian arm, `curlec.com`), Basic plan, account LWF GROUP SDN. BHD. The founder first called it Fiuu; it is not Fiuu. This is not a Xendit return, so the 2026-09-01 reversal stands.
- **What the live account offers.** Read on 2026-12-03 from `GET /v1/methods` with the live key ID:
  - on: cards (Visa and Mastercard; credit, debit, prepaid), FPX (every retail bank and the `_C` corporate banks), and the wallets `touchngo`, `boost` and `grabpay`;
  - off: DuitNow and DuitNow QR, ShopeePay, Atome, Amex.
  - The Curlec dashboard's Payment methods page shows Cards only, which is misleading; the API is the source.
- **API facts.**
  - Base `https://api.razorpay.com/v1`, Basic auth (key ID and secret). `/v1/methods` takes the key ID alone.
  - Amounts are integer sen.
  - Orders are `POST /v1/orders`. A payment is captured automatically by default; an authorised payment not captured in 3 days is refunded.
  - The `fee` field on a payment includes its tax and is null until capture.
  - Webhooks carry `X-Razorpay-Signature` (HMAC-SHA256 of the raw body with the webhook secret) and `x-razorpay-event-id` for dedupe. Events include `payment.captured`, `payment.failed`, `order.paid` and `payment_link.*`.
  - Settlement is T+2 working days from capture per the docs; the founder expects the same. The API has `GET /v1/settlements` and a monthly `GET /v1/settlements/recon/combined`, whose item fields the docs do not list.
- **Pricing (Basic, from the pricing page).** FPX is 1.5% or RM1 per transaction, *whichever is greater* (that is `max(1.5% × amount, RM1)`). Touch 'n Go, Boost and GrabPay are 1.5%, cards 2.4% (foreign cards 3.3%), with no fixed part. The page's "18% GST" is not ours: the founder says no GST or SST applies. Against CHIP's flat RM1 FPX, Curlec's FPX costs the same up to RM66.67 and more above it. CHIP declined e-wallets and cards on 2026-11-05.
- **Live tests (2026-12-03, run by the founder).**
  - `POST /v1/payments/create/json` (server-to-server, `method=wallet`, `wallet=touchngo`) answered "The requested URL was not found on the server". Server-to-server payments are not enabled on the account; the docs show them only for cards (Apple Pay) and say Curlec must enable them.
  - A Payment Link (`plink_U7XIdh105125FU`, RM1, unpaid) restricted with `options.checkout.method` = wallet only **still offered FPX**, asked for mobile and email first, then went through Wallet → Touch 'n Go → Touch 'n Go's web login: four steps on Curlec's page. The founder rejected that flow.

**Decisions (founder, 2026-12-03).**
1. **Routing.**
   - CHIP keeps FPX and DuitNow QR: it is cheaper (FPX RM1 flat, DuitNow 1%), proven with real money, and Curlec has no DuitNow.
   - Curlec takes what CHIP lacks: Touch 'n Go, Boost, GrabPay and domestic cards. Curlec's FPX stays off (a fallback only).
2. **The customer pays the fee** on every method, as with CHIP today: 1.5% on a wallet, 2.4% on a card. The fee resolver's gross-up applies, because the gateway takes its percentage of what the customer pays.
3. **Where each method appears.**
   - Storefront checkout and Membership: every method, CHIP's and Curlec's.
   - A reseller's wallet top-up: FPX (CHIP) only.
   - Every storefront brand gets them, as with CHIP.
4. **The customer goes straight to the method**: tapping Touch 'n Go lands on Touch 'n Go, with no Curlec page in between, as FPX bank-direct does on CHIP (ADR-130). One button per method.
5. **Domestic cards only.** International payments stay off on the account, so a foreign card is declined (its 3.3% would exceed the 2.4% we charge).

**Open, blocking the flow design.** Decision 4 needs Curlec to enable server-to-server payments for wallets, cards and FPX with a bank code. The founder sent the question to Curlec support on 2026-12-03, with the order and link IDs above. The question also asks:
- the right key to hide FPX on a Payment Link;
- whether prefilled contact details skip that step;
- whether card server-to-server needs PCI DSS;
- the recon API's fields;
- per-wallet limits.

Answers:
- **If yes:** a live RM1 server-to-server test for each method, then this addendum's design (gateway class, webhook, settlement import), grilled, before any code.
- **If no:** the fallback is Checkout.js on our page, configured to one method with the contact prefilled. That is one Curlec step and needs a grill of its own, because it brings a third-party script onto every storefront (ADR-101's CSP).
- **Payment Links are not used either way:** the method restriction leaked FPX, which would let a customer charged a wallet's fee pay by a dearer method.

**Prerequisites (revises the 2026-11-14 addendum's list).**
- **Built:** `payment_methods.method_key` becomes the real method (`fpx`, `fpx_b2b1`, `duitnow_qr`), not the gateway's. So the one-active-row-per-method guard (decision 4 of the 2026-08-03 addendum) stops a Curlec FPX row from going live beside CHIP's. It is a data migration of three rows, idempotent.
- **Not built: `channel_code` stays unique across gateways.** The 2026-11-14 note would let two gateways share a code. A code trace on 2026-12-03 found that `channel_code` is what the storefront sends and what an order, an attempt and a receipt label carry; `forChannel()`, `chargeableForChannel()` and `labelsForChannels()` all look it up alone. A shared code would make those lookups ambiguous, so the change would add risk rather than remove it.
  - Curlec's codes (`touchngo`, `boost`, `grabpay`, `card`) do not collide with CHIP's (`fpx`, `fpx_b2b1`, `dnqr`).
  - If a Curlec FPX row is ever added, it takes the code `fpx_curlec`, and the Curlec adapter sends `fpx` to its API.
- **Not built: `payment_ref` on wallet top-ups is not renamed.** Top-ups stay on CHIP (decision 3).

**Consequence to track.**
- Curlec support's answer gates everything after the prerequisites.
- The founder regenerates the live API key, because its secret appeared in a terminal error on 2026-12-03.
- The settlement import is the largest part of the build, and it must ship before any Curlec method is switched on, or the month-end cash position shows a gap.

### 2026-12-04 addendum — HitPay takes Touch 'n Go now, straight to the wallet; every gateway plugs in per method; settlement becomes per gateway

**Status of this addendum: Accepted** (grilled with the founder Q1–Q35 in Malay on 2026-12-04, live-tested on the HitPay account, then stress-tested by three reviewers, one per layer: checkout and payment lifecycle; ledger, settlement and accounting; downstream readers). It revises the 2026-12-03 addendum's decision 1 for Touch 'n Go only; Curlec stays the plan for Boost and cards, still waiting on its server-to-server answer.

**Context.**
- **HitPay approved** the live account (LWF GROUP SDN. BHD.). Active methods on 2026-12-04: Touch 'n Go & DuitNow (one switch), plus cross-border PayNow, UPI International, QRPH and Korean methods (switched on by HitPay, unused). Cards and FPX, GrabPay, ShopeePay and Atome are off. Boost is not offered at all.
- **HitPay Malaysia pricing** (`hitpayapp.com/my/pricing`, read 2026-12-04; marketing page, not a signed agreement): Touch 'n Go 1.9%, GrabPay 2%, ShopeePay 2.2%, DuitNow 1.2%, FPX RM2.50 flat, domestic cards 1.2% + RM1, no monthly fee, SST not stated. Curlec is cheaper on wallets (1.5%) but has no server-to-server flow yet; CHIP stays cheaper on FPX (RM1) and DuitNow (1%).
- **Payout:** the dashboard's Touch 'n Go page says "Payout after 2 days"; HitPay's pricing page says FPX and cards T+1, DuitNow and e-wallets T+2 business days. Payouts go automatically to the company Maybank account. CHIP pays out the next day.
- **Live tests (2026-12-04, no customer involved).** The sandbox could not answer the question: HitPay's docs list `touch_n_go`, `duitnow`, `fpx` and `card` as not testable in sandbox for Malaysia. All tests ran on live with RM1.00 requests.
  1. `POST /v1/payment-requests` with `payment_methods[]=touch_n_go` and `generate_direct_link=true` returned `direct_link.direct_link_url` on `m.tngdigital.com.my/s/cashier/…` (HTML-escaped `&amp;`), `direct_link_app_url` null and `expiry_time` null.
     - On a phone the link opened Touch 'n Go's own "Confirm Payment" screen (merchant "LWF GROUP SDN BHD", payment details = the request's `purpose`). No HitPay page.
     - On a desktop browser the same link opened Touch 'n Go's own PC page with a QR and the amount. No HitPay page.
  2. `generate_qr=true` returned a `qr.tngdigital.com.my` URL for Touch 'n Go and an EMV DuitNow payload for `duitnow` (not used, see decision 3).
  3. `GET /v1/payment-requests/{id}` does **not** return `direct_link`; only the create response carries it.
  4. `DELETE /v1/payment-requests/{id}` answered 200, after which `GET` answered **404** `model_not_found`: the request is gone, not `canceled`.
  5. **The Touch 'n Go link of the deleted request still took a payment.** The founder paid it 57 minutes after the request was created. HitPay recorded charge `a360ab6e-f07f-…` Succeeded, MYR 1.00, fee MYR 0.01, net 0.99, Touch 'n Go provider reference = the cashier's `bizNo`, **payment request ID "-"**, and **order ID = our `reference_number`**.
  6. The API key in the dashboard field is shown masked; copying the field copies asterisks. Use the field's copy button.

**Decisions (founder, 2026-12-04).**
1. **Routing.** HitPay takes **Touch 'n Go only** for now. CHIP keeps FPX and DuitNow QR. GrabPay can be added later as one more method row after it is switched on and tested; ShopeePay is QR-only and is not planned. When Curlec answers, moving Touch 'n Go to Curlec (1.5%) is a separate decision, made by switching method rows, with no new code.
2. **Where it is offered:** storefront checkout and Membership, on every brand. Reseller Purchase Balance top-ups (portal and the WhatsApp bot) stay FPX on CHIP. Enforced by decision 14.
3. **Straight to the method, on every device, through the direct link only.** No gateway page, ever, for any gateway: this is decision 4 of the 2026-12-03 addendum made general. HitPay's QR payload is not used and no QR page is built. The adapter maps the direct link to the existing `REDIRECT / WEB_URL` action.
4. **Customer pays the fee by the existing gross-up**, as with CHIP: `percentage_rate` 1.90, `flat_fee_sen` 0, set in the panel. HitPay rounded the RM1 fee down to MYR 0.01; any rounding sen lands in payment-processing gain/loss.
5. **No cards for now.** HitPay cards only run on its hosted page or drop-in, which breaks decision 3.
6. **Text the customer sees in Touch 'n Go:** payment details = `{brand} {order or subscription number}` through a neutral customer-facing reference field on `PaymentRequest` (each adapter formats it; CHIP's line item is unchanged). The merchant line is always the company name; the founder accepts that on affiliate brands too.
7. **A new method ships off.** The founder switches it on in Middleware after one real RM1 payment through the storefront has been followed end to end (webhook, order Paid, fee read back, the customer's "back" behaviour in Touch 'n Go, payout, settlement matched).
8. **Payable window:** `expires_after` = the one payable-minutes config value (30), read by every adapter, the top-up expiry and the sweep (today four separate places).
9. **Cancel never uses DELETE for a customer payment.** Test 5 proved the wallet keeps taking money after HitPay forgets the request. `cancelPayment` for HitPay reports failure, so ADR-135 / ADR-118 V8 never release a held voucher or promo early; a held code comes back when the request reaches its 30 minutes, as with CHIP (decision 28). DELETE is used only to clean up the Middleware Test request.
10. **Webhook:** HitPay's event webhook (registered once, `Hitpay-Signature` = HMAC-SHA256 of the raw body with that webhook's salt) on its own route `POST /api/webhooks/hitpay`. The legacy per-request `webhook` parameter (deprecated, `hmac` field) is not used. The HitPay webhook acts on Paid only; failures come from the 15-minute poll, as CHIP's do. Unknown objects answer 200 "ignored".
11. **Status mapping (adapter only):** request `completed` → Paid; `expired`, `canceled`, `inactive` → Failed with `failure_is_final` (and `ended_by_expiry` for `expired`); request or payment `failed` → **still Pending**, because the customer can retry in the wallet; a 404 after our own DELETE is never read as Failed by the generic path.
12. **Matching key (decision 35):** `reference_number` is our own unique, permanent reference (order number, subscription number or top-up reference). Webhook routing, settlement import and Re-check match HitPay on `(gateway, our reference)` and check amount and currency; `payment_request_id` is kept as `payment_ref` for API calls, never as the only key (test 5: it can be blank on the charge).
13. **One shared `PaymentEventRouter`.** Order, membership attempt and top-up attempt are routed in one place by `(gateway, reference)`; `ChipWebhookController` and the new HitPay controller become thin (verify, parse, route). Today's order match by `payment_ref` has no gateway check; the router adds it, so one gateway can never mark another gateway's record paid.
14. **Surfaces (decision 26):** each payment method gets an editable set of surfaces it is offered on (storefront, Membership, reseller top-up). `offered()`, `chargeableForChannel()` and the catalog take the surface; the portal and the bot ask for the top-up surface. Without it the bot's `.topupbaki` default (`offered()->first()`, ordered by category) would become Touch 'n Go the moment it is switched on.
15. **Amounts:** the adapter returns an amount only when the currency is MYR and converts HitPay's decimal strings to sen without floats; any other currency reads as an amount mismatch (review), never as RM.
16. **Membership:** the attempt row is locked and `payment_ref`/`checkout_url` re-checked before a create, as orders already do, because HitPay does not dedupe `reference_number`. The single HitPay `redirect_url` is the "confirm with the server" return, never the success page.
17. **The HitPay page is never a fallback.** No `direct_link_url` in the create response = the create fails. The adapter stores the direct link with the request (durable, not cache) and returns it from `getPayment()`, because the checkout response is built from `getPayment()` (`CheckoutController::buildCheckoutResponse`) and `GET` has no direct link.
18. **Credentials per adapter:** HitPay's `api_key`, webhook `salt` and `api_url` live in `payment_gateways` (encrypted, Middleware, Super Admin + MFA) with `.env` fallback. Each adapter declares its fields, which are secret, and its connection probe; the controller only calls them, masks every secret and answers 404 for a gateway key with no binding.
19. **Middleware Test for HitPay:** create an RM1 Touch 'n Go request with a direct link, check `direct_link_url` is present, then DELETE it; write `last_tested_at`.
20. **Names (decision 31):** `gateway = hitpay`, `method_key = tng`, `category = ewallet`, label "Touch 'n Go eWallet", and a **neutral `channel_code`** (for example `tng_a`; Curlec's would be `tng_b`), because the code travels in the public catalog payload and ADR-001 keeps the processor from resellers. The one-active-per-`method_key` guard keeps one live. Labels and icons never name a gateway; the icon is chosen by `method_key`.
21. **Checkout trust strip and brand marks (decisions 17, 20, 30):** CHIP sets no branding requirement, so every "Powered by CHIP" / `/images/chip/*` mark becomes neutral text: checkout picker, homepage "Trusted Payment Methods", footer on every page and brand, ReviewModal, Membership landing, the affiliate theme preview, the portal balance page. The homepage section becomes data-driven: only categories with an active method, no "Activating" badge, descriptions built from active labels.
22. **No gateway refunds (decisions 18, 27):** no `refund()` on the interface; a refund made in the HitPay dashboard is not allowed, because it cuts a payout with nothing booked. Cash refunds stay ADR-004's voucher → bank transfer. The 2026-12-04 RM1 test charge is the one recorded exception.
23. **HitPay account is API-only (decision 28):** no Payment Links, Static QR or POS on it, and Adaptive Pricing is never switched on (other currencies would break decision 15; multi-region pricing is its own ADR). An unmatched HitPay charge raises the decision 25 alert.
24. **Settlement per gateway (decision 19).** One model for every gateway:
    - `payment_settlements` and the settlement-row table get a `gateway` column and a separate `payment_ref` (our match key; for CHIP backfilled from `transaction_id`), expand → migrate → contract from `chip_settled_transactions`. Row uniqueness becomes `(gateway, transaction_id)`.
    - CHIP keeps its `.xlsx` upload. HitPay is read by a daily job from `GET /v1/payouts` (status `paid`) and `GET /v1/payouts/{id}/charges`: one payout = one settlement dated by `arrival_date`; rows = its charges, matched by decision 12; `fee_sen = fixed_fee + discount_fee`, with `all_inclusive_fee` kept in the stored raw JSON; `payout.amount` fills the bank figure automatically; payout ≠ Σ(charge − fee) → variance (decision 23), never auto-corrected. Each payout's raw JSON is stored with its sha256 as the evidence file; unique `(gateway, external payout id)` makes a refetch a skip.
    - `unsettled()`, `paidButNotSettledBefore()`, matching and Re-check filter by gateway for orders, memberships and top-ups (fixing today's membership/top-up gap), and Re-check asks the record's own gateway.
    - The cash position carries one asset line per gateway. Frozen month-close keys are never renamed: `chip_unsettled_net_sen` stays, `hitpay_unsettled_net_sen` is added beside it; the admin Cash Equation table renders assets from the payload with backend labels. Payment-processing gain/loss keeps its total key, with a per-gateway breakdown as new keys. The month-end pack gets a per-gateway folder.
    - The "paid, not settled" balance is a receivable from the payment processor (a basic financial instrument, MPERS Section 11 / IFRS 9), measured as gross less the fee the customer paid; the real fee's difference lands in payment-processing gain/loss in the settlement's month, the same treatment as ADR-083's 2026-11-01 addendum.
    - The register and workbook label the funding source by the record's gateway (voucher-covered orders as voucher) and carry a gateway transaction id on every row type.
    - A guard test fails CI on a new quoted `'chip'` literal in `app/` outside `Services/Payment/Chip/` and the allow-listed binding and smoke commands.
25. **Late-payout alert (decision 22), not a payout lag:** the books need no payout-lag field, because a payment is "paid, not settled" until its settlement row exists, whatever the date. Each gateway gets a panel setting "alert if not settled after N days" (CHIP 3, HitPay 5); a payment past it, or an unmatched charge, raises a health chip and an email.
26. **Month close waits for the HitPay sync (decision 29):** the close is refused until the HitPay payout sync has succeeded after the month's last Malaysia day; a payout dated in a closed month is refused like a CHIP file (ADR-083 2026-11-25 decision 8).
27. **Tests before acceptance (decision 24):** a HitPay flow in FinancialScenario (paid on the 31st, paid out on the 2nd, month close) keeps `test_the_cash_equation_closes_with_no_gap` green; a HitPay payment never appears as CHIP unsettled; after release, one real RM1 payment followed to a matched settlement. The founder asks the accountant whether the per-gateway pack is fine, with PRD §16 item 206's questions.
28. **A late payment (decision 34).** A held voucher, promo or Night Market card comes back at 30 minutes, as with CHIP; a payment that lands after that (possible because the wallet link outlives the request, test 5) goes to NeedsReview through the existing Paid-after-Failed path, with an alert, and the founder decides. The founder asks HitPay support whether `expires_after` can reach Touch 'n Go's own order timeout; if it can, this risk closes.
29. **Customer cancel / change method (decision 21):** not in this build. Today no storefront flow offers it (only reseller top-ups, ADR-135); it touches held promos and the single `payment_ref` for CHIP too, so it is its own backlog item and grill.

**Build order (decision 32), each a PR into `staging`:**
1. **PR 1a: gateway-neutral payment seams** (decisions 8, 13, 14, 16, 18). No change to CHIP behaviour.
2. **PR 1b: gateway-neutral accounting** (decisions 24, 25's CHIP half). Proof on prod, read only, before and after: `CashPositionService` lines for the latest closed month and the current month are identical, and `COUNT`, `SUM(fee_sen)` and `SUM(local_fee_sen)` of the settlement rows are unchanged.
3. **PR 2: `HitPayGateway`** (decisions 3, 6, 9–12, 15, 17, 19, 20), webhook, Middleware credentials and Test, the Touch 'n Go row off.
4. **PR 3: HitPay payout import** (decisions 24–27), alert, close guard, FinancialScenario flow.
5. **PR 4: storefront and portal** (decision 21).
Then decision 7's real RM1 test, then the founder switches Touch 'n Go on.

**Rationale.**
- Touch 'n Go is the one wallet proven to go straight to the wallet on HitPay today; Curlec, though cheaper, cannot yet.
- Every gateway-specific fact lives in its adapter (direct link storage, status mapping, credentials, probe, settlement source), and every gateway-neutral rule lives once in a shared seam (event router, surfaces, payable minutes, settlement model, cash position). That is what makes a method movable between gateways by switching rows, with no copied code.
- The stress test found the places where a one-site build would have put money wrong silently: the checkout response rebuilt from `GET` (customers on HitPay's page), a charge id used as the settlement key (HitPay "unsettled" forever, a gap every month), the bot's default method, `failed` read as final (a voucher used twice), and DELETE trusted as a cancel (a promo given away while the wallet still takes money).

**Consequence to track.**
- HitPay support: does `expires_after` reach Touch 'n Go's order timeout (decision 28)? Does a charge on an expired (not deleted) request keep its `payment_request_id`? Which fee field is authoritative (decision 24; the first payout settles it)?
- The first real payment checks fee rounding against the gross-up and SST; adjust the panel rate if they differ, no code change.
- Curlec's server-to-server answer still decides Boost and cards, and whether Touch 'n Go moves.
- Customer cancel / change method (decision 29) is a backlog item.

### 2026-12-04 addendum — Curlec's reply: S2S Redirect for wallets and FPX on request, cards need PCI DSS

**Status of this addendum: Accepted (facts and next step); the gateway choice for Touch 'n Go stays open until a live test.**

**Curlec support's answers (received by the founder 2026-12-04).**
- Server-to-server is enabled on request for wallets, cards and FPX with a bank code.
- **Card S2S needs PCI DSS certification** (tokenisation is supported but still under PCI).
- Fees are the Basic plan's and **exclude SST/GST**; settlement is **T+2 business days**; no minimum or maximum per transaction; S2S payments send `payment.captured`, `payment.failed` and `order.paid`; test mode covers wallets and S2S; international cards stay disabled unless asked for.
- Still unanswered: reconciliation API fields, whether SST is added per transaction, and their Payment Link and contact-step questions (no longer needed: Payment Links are not used).

**From Curlec's docs (read 2026-12-04).** The page they linked (S2S JSON v2) covers cards only. Wallets and FPX are on the **S2S Redirect API**, `POST /v1/payments/create/redirect` with `method` = `wallet` (+ `wallet` code) or `fpx` (+ `bank` code, sample `ARBK`), the customer's real `ip`, `user_agent` and `referrer`. Its response is **an HTML page** (not a URL) to open in the customer's browser, which loads `api.razorpay.com/v1/payments/{id}/authenticate` ("Loading Bank page…") and posts on to the bank or wallet. The docs list no wallet codes and no full bank-code list, and say FPX on S2S needs no PCI.

**Decisions (founder, 2026-12-04).**
1. The founder asks Curlec to enable **S2S Redirect for `fpx` and `wallet` only**, in test and live, not card S2S; and for the wallet codes, the FPX bank codes, whether `/authenticate` shows any Curlec page before the wallet, the reconciliation API's fields, and how SST is charged.
2. **Touch 'n Go's gateway is decided by a live RM1 test**, as HitPay's was: if Curlec's S2S Redirect lands straight on Touch 'n Go, PR 2 of the 2026-12-04 HitPay addendum is built as `CurlecGateway` (1.5% + any SST, and Boost and GrabPay too); if not, it stays `HitPayGateway`, already proven. PR 1a and PR 1b are gateway-neutral and go ahead either way.
3. A Curlec adapter would need two things the HitPay design does not: a hand-off endpoint on our own domain that serves the gateway's HTML once (the storefront still redirects to one URL), and the customer's real IP and user agent as neutral `PaymentRequest` fields. Both get a short grill when Curlec is chosen (CSP, ADR-101; the HTML's lifetime).
4. **Cards are not ruled out.** Decision 5 of the HitPay addendum ("no cards for now") rested on reading the gateway's card form as a gateway page. For a card, the gateway's card form *is* the method, as Touch 'n Go's screen is for Touch 'n Go, so cards through a hosted or embedded card form (Curlec Checkout, HitPay drop-in), which needs no PCI DSS, become their own backlog item with their own grill (third-party script and CSP, fee per gateway, chargebacks, card fraud). Card S2S stays off.

**Consequence to track.** Curlec's enablement and codes; the RM1 test; PRD §16 items 189, 212 and 214.

### 2026-12-05 addendum — HitPay support's answers, and what building PR 1a settled

**Status of this addendum: Accepted** (founder, 2026-12-05, after reading HitPay's two replies; the build points were found while tracing PR 1a against real code).

**HitPay support's answers (Activation, two replies on the 2026-12-04 thread).**
- **Expiry does not stop a Touch 'n Go payment.** `DELETE` and `expires_after` / `expiry_date` are documented only for the payment request; neither is said to cancel the Touch 'n Go order behind the direct link. HitPay names `direct_link.expiry_time` as the guide to how long the link stays payable, but live test 1 returned it **null**. Their advice: never rely on delete or expiry, fulfil only on a paid webhook, match `charge.created` with `payment_request_id`, re-check with `GET /v1/payment-requests/{id}`. Our test case (paid after the DELETE) went to their team.
- **Fee:** use `all_inclusive_fee` as the total fee; when it is null, `fixed_fee + discount_fee`. The fee on the charge is what was charged.
- **SST is not added** to HitPay's transaction fees in Malaysia.
- **Payouts:** `GET /v1/payouts` and `GET /v1/payouts/{id}/charges` (same shape as `GET /v1/charges`; `GET /v1/charges` also filters by `payout_id`) is the intended flow. **Refunds and chargebacks come out of the HitPay balance, which holds a Reserve for them, so they lower what is paid out, and refund lines may not appear in a payout's charges.** Card funds sit in a separate Card Balance with their own payouts.
- Still open with HitPay (founder's follow-up, 2026-12-05): what a null `expiry_time` means and whether `expires_after` changes it; whether our account holds a Reserve, its size and release, and its API; an endpoint listing every balance movement behind a payout; whether dashboard refunds can be switched off or limited by role; which webhooks a late direct-link payment sends and whether `charge.created` carries our `reference_number`.

**Decisions.**
1. **Decision 24's fee field is revised:** `fee_sen = all_inclusive_fee`, falling back to `fixed_fee + discount_fee` when it is null; the raw charge JSON is still stored.
2. **Decision 22 stands.** HitPay suggested refunding a payment that lands on a cancelled order through its API; we do not. A refund in HitPay cuts a payout with nothing booked; the customer's money goes back by ADR-004's voucher → bank transfer.
3. **Decision 28 stays open.** With `expiry_time` null there is no known end to the wallet link, so a late payment still goes to NeedsReview with an alert. The risk closes only if HitPay's answer gives the link a real end we can set.
4. **A payout below Σ(charge − fee) is a variance, as decision 24 says, never auto-corrected.** If the account holds a standing Reserve, PR 3 needs a way to book it before the import goes live; the founder checks the HitPay dashboard for a Reserve balance before PR 3.
5. **SST:** the panel rate stays 1.90% with no SST on top.

**What building PR 1a settled (decisions 8, 13, 14, 16, 18).**
6. **Router match rules (decision 13).** An order is matched on `(payment_gateway, order_number)` **and** only once its `payment_ref` exists, which must equal the event's payment id whenever the event carries one. That keeps today's strict CHIP match: an order whose link never committed has no voucher or quota reserved (`CheckoutService::reserveOrClose()`), so paying it would hand the discount out unreserved. A blank payment id (HitPay test 5) matches on our reference. A membership or top-up attempt is matched on `(gateway, our reference)` alone, as before: a second create for the same attempt leaves its stored id naming the other purchase, and the customer's real payment must still land. Before the build, production held only `chip` records (1,755 orders with a `payment_ref`, 33 membership and 21 top-up attempts; read-only, 2026-12-05).
7. **Surfaces (decision 14) are three switches per method** (`offered_storefront`, `offered_membership`, `offered_reseller_topup`), defaulting on, so every existing row (and every raw insert in seeders and tests) stays offered everywhere. `offered()` and `chargeableForChannel()` require a surface, so no caller can forget one. The public catalog takes `?surface=` (storefront when absent; anything else answers 422). A new method's own migration sets its switches: the Touch 'n Go row in PR 2 has reseller top-up off.
8. **Payable window (decision 8)** is `services.payment.payable_minutes` (30). The order and membership sweeps start asking the gateway once it has passed. The top-up sweep's 5-minute start is a different setting (when to begin polling inside the window) and stays.
9. **Membership lock (decision 16)** re-checks the condition `ensureCheckoutUrl()` already read, `checkout_url` and status, under the row lock, not `payment_ref`: a CHIP attempt with an id but no URL must still be able to ask again. A failed gateway call fails the attempt under the same lock.
10. **Credentials (decision 18)** are declared through one interface per adapter (`gatewayKey`, `fields`, `probe`), tagged in the container; the Middleware screen reads the fields from the API, so a new gateway's form appears with its adapter.

### 2026-12-05 addendum — what building PR 1b settled, and HitPay's third reply

PR 1b built decision 24 and the CHIP half of decision 25 of the 2026-12-04 addendum. These are the rules it settled where that text left a choice, plus one deliberate change to it.

1. **The settlement-row table keeps its name.** Decision 24 said expand, migrate, contract from `chip_settled_transactions`. Instead the table and its model (`ChipSettledTransaction`) stay, and gain `gateway` and `payment_ref`. Every gateway's rows live there, unique on `(gateway, transaction_id)`, indexed on `(gateway, payment_ref)`. A rename during Forge's zero-downtime deploy would break the release still serving requests, and it has no effect anyone can see (the reasoning ADR-062 §5 uses for the repo name). `payment_settlements` gets `gateway` too. Every existing row was CHIP's, backfilled `chip`, with `payment_ref = transaction_id` (CHIP's match key is its purchase id).
2. **Matching is per gateway for all three record kinds.** Matching a row, "paid, not settled" and the unsettled list now filter orders, membership attempts and top-up attempts by the record's own gateway. Memberships and top-ups had no gateway filter before. A CHIP row never matches another gateway's record, even with the same id.
3. **Re-check asks the record's own gateway** with the record's own payment id: `payment_ref` for orders and memberships, `chip_payment_ref` for top-ups.
4. **The list of gateways is the tagged credential declarations** (`PaymentGatewayFactory::keys()`, decision 18). One call gives the accounting every gateway, so adding one needs no list edited by hand.
5. **Cash position.** There is one asset per gateway, `{gateway}_unsettled_net_sen`. CHIP's frozen key is unchanged, so with CHIP alone the assets are exactly what they were. `chip_unsettled_count` stays because it is frozen in every close; `unsettled_counts` holds every gateway's count. The month-close payload carries `asset_labels` (from `MonthEndPackLabels`), and the admin Cash Equation table renders whatever assets the payload has.
6. **Payment-processing gain/loss** keeps `payment_processing_gain_loss_sen`, and adds `payment_processing_gain_loss_<gateway>_sen` beside it. These are information only: not part of operating profit, not on the Monthly Summary screen, and listed in the pack as "of which CHIP". The total also counts a row whose gateway is no longer declared, so it never drops money.
7. **Register and orders workbook.** `Order::fundingSource()` is the one rule: `reseller_wallet`, then `voucher` (the voucher covered the whole charge), otherwise the order's gateway. On prod (read-only, 2026-12-05) that relabels 25 voucher-covered orders from `chip` to `voucher`; every other real order stays `chip`. Membership and top-up rows carry their gateway. Every row has `gateway_transaction_id`, which replaces `chip_transaction_id`; the CSV column becomes "Gateway transaction". Packs already built keep their old CSVs.
8. **The month-end pack** writes one `06-<gateway>/` folder per gateway; CHIP's stays `06-chip`.
9. **The `'chip'` literal guard** is a unit test that tokenises `app/` (comments don't count). It fails on a quoted `'chip'` anywhere except CHIP's adapter folder and the smoke and testing commands.
10. **The late-settlement alert is measured from the last day a gateway's settlements cover, not from today.** CHIP's files are uploaded by hand. Prod uploads are 1 to 15 days apart, and 156 payments were more than 3 days old and unsettled on 2026-12-05, so an alert counted from today would measure the upload habit. A payment is overdue when it was made more than N days before the latest `date_to` of that gateway's settlements and is in none of them. On prod that is 0 today. A gateway with no settlement yet has nothing to measure against.
    - N is `payment_gateways.settlement_alert_days`, set on the Payment Gateways screen. An empty value reads as 3. It is a threshold, not a credential, so it needs no MFA step-up. Saving it for a gateway with no credentials creates the row with an empty `api_config`; the CHIP resolver still falls back to `.env` field by field.
    - The Dashboard shows a "Not settled" item. A daily check at 09:00 KL emails the list through the existing alerter.
    - **For PR 3:** a HitPay payout that never comes (a Reserve hold) would freeze HitPay's latest `date_to`, so nothing would alert. PR 3 must count HitPay's coverage from its last successful import run, and set HitPay's row to 5 days. The unmatched-charge alert (decision 23) is also PR 3's, since it reads HitPay's charges.

**HitPay's third reply (2026-12-05).** The founder asked whether it was a support agent's automatic answer; it does answer the follow-up questions.
- The Reserve can be read with `GET /v1/balances` as well as on the dashboard, so PR 3 can show it beside the payouts.
- The balance-transactions endpoint is Singapore-only. Charges carry `refunded_amount` and `refunded_at`, which PR 3 reads to catch a refund made in the dashboard (decision 22: not allowed, because it cuts a payout with nothing booked).
- Refund rights follow the staff role: Owner and Admin can refund, Manager can refund API transactions, and Cashier has "Restrict refund". The founder keeps Owner and Admin to the minimum and does not use the Manager role.
- `charge.created` has no top-level `reference_number`; `payment_request.completed` has it. In PR 2, a read-only `GET` of the 2026-12-04 test charge (`a360ab6e-f07f-4a54-bf1e-956e4842d661`) shows where our reference sits on a charge. If it is nowhere, a late charge falls to the unmatched alert.

### 2026-12-05 addendum — PR 2 builds HitPay without waiting for Curlec; what building it settled; HitPay pays out only from RM5

**The founder's call (2026-12-05).** Curlec's server-to-server answer may take one to two weeks, so Touch 'n Go goes live on HitPay now. The RM1 Curlec test stays the way to decide, later, whether Touch 'n Go moves to Curlec (decision 1: a row switch, no new code). The founder's wider plan is several gateways at once by region: HitPay for the Philippines and Singapore, Curlec for Malaysia and Singapore, DOKU (to apply) for Indonesia. That multi-region design is its own ADR. This build is the first test of two gateways running side by side.

**What PR 2 settled.**
1. **A charge carries our reference as `order_reference_number`.** A read-only `GET /v1/charges/{id}` of the 2026-12-04 test charge showed top-level `reference_number` null, `order_reference_number` = our reference, and `payment_request_id` filled. The dashboard's "-" is a display gap, not the data. The webhook therefore routes a succeeded charge by `order_reference_number`, and a completed payment request by its `reference_number`.
2. **Request format, proven live.** `HITPAY_API_URL` is the host (`https://api.hit-pay.com`); paths carry `/v1`. The create is form-encoded, with headers `X-BUSINESS-API-KEY` and `X-Requested-With`. `expires_after` is sent as `"30 mins"` (the payable minutes). A live probe (create, then delete; nothing paid) answered 201 with a direct link on `m.tngdigital.com.my` and an amount of 100 sen; the DELETE answered 200. The direct link comes HTML-escaped and is decoded before use.
3. **Where the link lives.** The direct link is kept in `hitpay_direct_links` (one row per request id) and returned by `getPayment()` (decision 17). The Middleware Test (decision 19) deletes its own request and keeps no link.
4. **The neutral channel code** `tng_a` is mapped to HitPay's `touch_n_go` inside the adapter. The row ships off; the migration adds it only where `payment_methods` already has rows (production), so fresh test and e2e databases are unchanged.
5. **Which salt signs the webhook is not settled by HitPay's docs.** The events page says the webhook endpoint's own salt, while the online-payments guide says the dashboard salt. The founder registers the webhook and enters that endpoint's salt. The first real payment proves it. If the signature fails, the order is still paid by the poll, which asks the order's own gateway.
6. **Display name** "HitPay" (not "HITPAY") everywhere a gateway is written for people (`MonthEndPackLabels::gatewayName()`).
7. **Storefront, ahead of PR 4.** The payment picker shows Touch 'n Go's own mark, and its "Secured & Powered by CHIP" strip becomes a neutral security note, because a Touch 'n Go payment is not CHIP's. The footer, homepage and review-modal marks stay for PR 4.

**HitPay pays out only when the available balance reaches RM5** (founder, from HitPay, 2026-12-05). On 2026-12-05 the account held RM0.99 pending (the 2026-12-04 test, net of its 1 sen fee) and no reserve (`GET /v1/balances`: available 0, pending 0.99, reserve 0, as support confirmed). Consequences:
- One RM1 test can never be followed to a payout. Decision 7's "payout, settlement matched" can only be checked once real payments push the balance past RM5. The proposal to the founder is to switch Touch 'n Go on after the RM1 test proves the webhook, the order turning Paid, the fee read back and the customer's return, and to check the payout and the settlement match afterwards.
- PR 3's late-settlement measure for HitPay must not flag a payment held only because the balance is below RM5.

### 2026-12-05 addendum — Touch 'n Go switched on; the webhook salt proven

- **The salt is the webhook endpoint's own salt** (Developers → Webhook Endpoints → the endpoint; 80 characters), not the API Keys salt (64 characters). With the API Keys salt saved, every delivery for order PG-TQ5NCD1RT9R7 was rejected: `payment_request` and `charge` at 08:15:42 UTC, and HitPay's retries at 08:16 and 08:18. The order was still paid, by the lookup when the customer came back to the order page. With the endpoint salt saved (08:27:41 UTC), order PG-AYUKHL3M6MCX was paid 12 seconds after it was placed, and no rejection was logged. This answers the PR 2 addendum's point 5. HitPay does retry failed deliveries.
- **Decision 7 relaxed (founder, 2026-12-05).** The founder switched Touch 'n Go on after the RM1 test showed that the order is paid, delivered and charged the right fee (RM1.07 + 2 sen; `gateway_fee_sen` 2), without waiting for a payout. HitPay pays out only from RM5. The payout and the settlement match are checked once real payments take the balance past RM5, through PR 3's import.

### 2026-12-05 addendum — Multi-gateway review: PR 3 corrected, PR 4–5 scoped (Accepted after a two-round grill)

**Why.** The founder asked for a stress test of the whole multi-gateway design (maintainable, reliable, scalable, no patching) before PR 3. Three read-only reviews ran in parallel, one per layer (payment; ledger and settlement; downstream readers), and the top findings were verified by hand.

**Verified on production (read-only), 2026-12-05.**
- HitPay honours `expires_after`. The unpaid Touch 'n Go order PG-T1WJHOUWQ7TC's request went `expired` exactly 30 minutes after creation (16:49:40 → 17:19:40 MYT), and `getPayment()` reads it as a final failure. The review's candidate P0 (an abandoned TNG order stuck Pending forever) does not happen. No order-side age cap is added.
- Three real customer orders went through Touch 'n Go within an hour of switch-on. Two were paid, one expired. No membership attempt has used it yet.

**Corrections to the 2026-12-04 addendum.**
1. **Decision 12 is corrected for settlement.** A settled HitPay row's `payment_ref` is the charge's `payment_request_id`, because that is what an order, membership attempt and top-up store as their payment ref, and what `unsettled()` and `resolveMatch()` compare. Our own reference is a fallback only, for a charge without a request id. `transaction_id` is the charge id. `ParsedSettlementTransaction` gains a `paymentRef`, which CHIP fills with its transaction id.
2. **The settlement-row table keeps its name** (PR 1b's decision 1 stands: a rename breaks the release Forge is still serving during a zero-downtime deploy). Only the names people read change.

**PR 3 rules found by the review.**
- One settlement core, `record(gateway, ParsedSettlementFile, evidence, admin)`, owning the duplicate check, the closed-month refusal, matching, inserts and status. Two sources feed it: CHIP's `.xlsx` upload and the HitPay payout sync.
- `payment_settlements` gains `external_id` with unique `(gateway, external_id)`. The sync skips a payout it already holds before calling the core, so a daily run never throws.
- `payout.amount` goes to `file_net_sen`. `actual_bank_amount_sen` stays the founder's own bank figure.
- The core marks `variance` when `file_net ≠ file_gross − file_fee` (a payout fee, if HitPay has one, is never silently lost).
- A negative line (a dashboard refund) raises an alert and a variance note. It is never inserted, and it never crashes the sync.
- A payout dated in a closed month is recorded as refused, with an alert, once.
- The HitPay late alert counts from the last successful sync (`last_synced_at` on `payment_gateways`). It fires only when a payment is older than N days (HitPay default 5) **and** `GET /v1/balances` reports available ≥ RM5, which is HitPay's own payout condition.

**Decisions from the grill (founder, 2026-12-05).**
1. **One "Payment Settlements" page with a tab per gateway.** CHIP's tab has the upload; HitPay's tab shows "last synced" and Sync now.
2. **The table and `chip_payment_ref` keep their names; the PHP classes are renamed.** `ChipSettledTransaction`, `ChipReconciliationReport` and `ChipTransactionMatchType` get neutral names, with the model still on `chip_settled_transactions`. This is safe during a deploy, because `matched_type` stores `'order'` / `'membership_checkout_attempt'` / `'wallet_topup_attempt'`, not class names.
3. **The HitPay sync runs on three triggers, one idempotent function:**
   - the Payout Created webhook;
   - a daily job;
   - a Sync now button.
4. **The bank figure stays the founder's own entry.**
5. **A payout short of Σ(charge − fee) is variance for review, never booked automatically**, until HitPay confirms whether it charges a payout fee.
6. **HitPay late alert:** default 5 days, plus available ≥ RM5, counted from the last successful sync.
7. **Each gateway's credentials declaration also declares `displayName()` and its settlement source (upload or sync).** The admin reads names, tabs and labels from it, and `MonthEndPackLabels::gatewayName()` reads it too.
8. **Membership:**
   - `PaymentRequest` gains one neutral `returnUrl`. CHIP uses it for both of its redirects, HitPay for its one.
   - The membership page treats every return as "ask the server", and that return poll asks the gateway early, as an order's status page does.
   - The membership sweep stays daily.
9. **Build order: PR 4, then PR 3 (before the December close), then PR 5.**
10. **PR 5 merges the webhook controllers into one `POST /webhooks/{gateway}`**, limited to the factory's keys. The URLs are unchanged, so nothing is registered again.
11. **No processor name on any page.** The secure-payment note is neutral on the storefront (footer, review modal, Membership landing, homepage, picker) and in the Affiliate storefront preview. The processors are named in each brand's Privacy Policy (the founder's task).
12. **The homepage "Trusted Payment Methods" shows active methods only, from the same catalog as the picker:**
    - FPX with our own bank logos (`images/banks/`);
    - DuitNow QR with PayNet's mark;
    - e-wallets with the active wallets' marks and labels.
    The card tile is hidden until a card method is active. Every `/images/chip/*` asset goes.
13. **The admin order detail shows the gateway's name and "Payment Ref ({name})"**, with no link to the gateway's dashboard.
14. **No Touch 'n Go mark in the partner portal** until a top-up is offered through an e-wallet.

**Defaults the founder did not contest:**
- CHIP's evidence files stay in their existing folder, and HitPay payouts get their own folder.
- The month-end pack checklist lists every gateway.
- The Payout webhook's payload is confirmed against a real one when PR 3 is built.

**Founder's tasks:**
- Check every brand's Privacy and Terms text for a second processor.
- Ask HitPay whether a payout carries a fee.

### 2026-12-05 addendum — PR 3 is split: the settlement core now, the HitPay payout sync after the first real payout

**Found on production (read-only), 2026-12-05.**
- HitPay has made no payout yet. `GET /v1/payouts` is empty; `GET /v1/balances` reads available RM0, pending RM342.72, reserve RM0. The first payout is expected around 2026-12-08 to 12-09 (T+2 business days, from RM5).
- A real charge from `GET /v1/charges` carries `id`, `amount`, `fixed_fee`, `discount_fee`, `net_amount`, `admin_fee`, `payment_request_id`, `status` and `created_at`. It has **no** `payout_id`, `all_inclusive_fee` or `refunded_amount`, which decision 24 and the second 2026-12-05 addendum assumed. `per_page` accepts only 10, 15, 20, 25, 40, 50, 75 or 99, and the list pages by cursor.

**Decision (founder, 2026-12-05).** PR 3 is split.
- **PR 3a, now:** the shared settlement core `record(gateway, parsed, evidence, admin)` (duplicate check per gateway, closed-month refusal, matching on the row's `paymentRef`, inserts, status, all in one transaction), which CHIP's upload now goes through; `variance` when a settlement's net is not its gross less its fee (every CHIP file on production adds up, 11 of 11); `ParsedSettlementTransaction::paymentRef`; the class renames (decision 2); `settlementSource()` on each gateway's credentials declaration (decision 7); one Payment Settlements page with a tab per gateway (decision 1).
- **PR 3b, after the first real payout:** `external_id` and `last_synced_at` (both used only by the sync), the HitPay payout sync and its three triggers, negative lines, the closed-month refusal recorded once, the late alert with the RM5 condition, the month-close guard and the FinancialScenario flow. The payout's fields, its charges' fee field and how a charge names its payout are read from the real payout first.

**Rationale.** The core and the page do not depend on what a payout looks like; the sync does, and the documented fields already proved wrong once. Building the sync on them would mean patching it after the first payout. Both halves still land before the December close.


### 2026-12-10 addendum — PR 3b designed from four real payouts: the book date is the bank's date

**Status of this addendum: Accepted** (grilled with the founder in Malay, Q1–Q7, 2026-12-08 to 12-10; stress-tested against four real payouts and code-traced the same day; the founder left the boundary confirmation to Claude; then a three-layer stress test, whose fixes the founder accepted the same day). It revises the 2026-12-04 addendum's decisions 24 (settlement dated by `arrival_date`) and 26 (the close guard), the first 2026-12-05 addendum's decision 3 (three sync triggers) and the second 2026-12-05 addendum's PR 3b list, and ADR-083 decision 7's dating of payment-processing gain/loss (decision 13).

**Found on production (read-only API, 2026-12-08 to 12-10).**

| Payout | Charges (MYT sales day) | Created | `arrival_date` | Maybank statement | `paid` since |
| --- | --- | --- | --- | --- | --- |
| a366847d, RM424.51 | 11, 12-04 and 12-05 | 12-07 09:30 | 12-08 | 12-08 18:37 | 12-09 15:06 |
| a3688770, RM1,697.15 | 25, 12-06 | 12-08 09:30 | 12-09 | 12-09 21:51 | 12-10 12:56 |
| a36a8a6d, RM1,622.42 | 20, 12-07 | 12-09 09:30 | 12-10 | **12-09 21:51** | 12-10 12:59 |
| a36c8d68, RM1,016.21 | 20, 12-08 | 12-10 09:30 | 12-11 | — | `request_pending` |

- Each payout reaches Maybank as its own IBG line for exactly its amount, with no bank fee (founder). Payouts 2 and 3 carry the same statement time and turned `paid` three minutes apart: HitPay sent them together, so payout 3 was on the statement a day **before** its `arrival_date`. The founder did not see payout 2 in the app up to 00:00 on 12-10; the statement still dates it 12-09.
- A payout's fields: `id`, `status`, `balance_type`, `currency`, `amount`, `source_currency`, `source_amount`, `bank_name`, `bank_account`, `remark`, `reference`, `arrival_date`, `created_at`, `updated_at`. There is **no field for the bank date**; `reference` stays null after `paid`; `remark` ("HitPay balance payouts for 2026-12-09") names the creation day, not the sales day.
- The arrived status is `paid`, and it turns about a day after the money is on the statement (15 to 20 hours).
- Every payout equals Σ(`amount` − `fixed_fee` − `discount_fee`) of its charges to the sen, except payout 1: RM0.85 above, the waived fee on the account's first five transactions, which the charges' own `net_amount` does not show. All 75 order charges match an order on `payment_request_id` = `payment_ref`; the one unmatched charge is the 2026-12-04 RM1 probe.
- `GET /v1/payouts/{id}/charges` ignores `page`: it pages only by `meta.next_cursor` (tested with `per_page=10`: 10 + 10 + 5, all distinct; `page=2` returned page 1 again).
- CHIP's `Settled On (MYT)` is the date the money is on the Maybank statement (founder, 2026-12-10).

**Why the date matters.** The month close takes cash from the bank statement (ADR-083 2026-12-09 addendum, decision 14) and holds every payment not yet settled as "Payments in transit" (`paidButNotSettledBefore()`, by `settled_on`). The cash equation closes only if a settlement's date is the statement's date. A payout on the statement in one month and in the books in the other is counted twice or not at all. Neither date HitPay gives is the statement's: `paid` is always a day late, and `arrival_date` was a day early once. December's first HitPay close meets it at once: sales on 12-29 give a payout with `arrival_date` 2027-01-01, a public holiday.

**Decisions** (revised after the stress test below, founder, 2026-12-10).
1. **A payout is recorded once and never moved.** It is recorded through the existing `record()` core, with every row's `settled_on` and the settlement's `date_from` = `date_to` set to its book date. No later write changes those dates.
2. **The book date is the day the money is on the bank statement** (Q6). Outside decision 3's window it is `arrival_date`, and the payout is recorded by the sync once its status is `paid` (Q1). CHIP needs none of this: its `Settled On` is already the statement date.
3. **Near a month end the founder records it.** A payout created on or before the last day of month M whose `arrival_date` is on or after the last day of M minus 2 is not recorded by the sync. It waits as "Confirm bank date"; the founder's Confirm, with the statement date, re-reads the payout and its charges from the API and calls `record()` once, even while HitPay still says `request_pending` (payout 3 was on the statement a day before `paid`; the statement is the stronger evidence). The settlement stores `bank_credited_on` and keeps `arrival_date` for the pack. Which payouts need this comes from the gateway's declaration (a sync source means the date is the gateway's estimate), with the window as one constant beside it, never from a gateway-name branch.
4. **The month close of M is refused** while (a) a payout created on or before the last day of M is not recorded, or (b) a settlement dated in M is `variance` and not accepted (every gateway, CHIP included). Before checking, the close runs the sync itself; if the API fails, the close is refused with that reason, so a forgotten Sync now or a silently failing job cannot reach the books. This replaces 2026-12-04 decision 26.
5. **Two triggers:** the daily job and Sync now, which dispatches the same job, made unique so two runs never overlap. The Payout Created webhook is dropped (it fires at creation, which is never recorded); the founder's task of ticking it is cancelled. The sync fails loudly (FAILURE, visible on the Dashboard's task heartbeat) on any API error.
6. **Every HitPay list follows `meta.next_cursor`**, never `page`: the payouts list (25 a page) as well as each payout's charges. The sync walks payouts back past the oldest open month. The payout's and every charge page's raw JSON, with its sha256, is the evidence file (`original_filename` names the payout), in the HitPay payouts folder. `external_id` is written by `record()` itself, unique `(gateway, external_id)`.
7. **A payout that does not add up is `variance`, never corrected** (Q2, Q3). The settlement stores `adjustment_sen` = payout − Σ(matched gross − fee), so an unmatched charge's net is in it too. The founder's Accept, with a note, sets a new status `accepted`; `paymentProcessingGainLoss()` adds the accepted adjustments of settlements dated in the month to that gateway's line, its one reader, so the journal, the pack and the Overview inherit it. The 2026-12-04 RM1 probe (net RM0.98) is booked there with its note: immaterial, once, and an unmatched charge is otherwise forbidden on this API-only account (2026-12-04 decision 23).
8. **Accept** (Q5): the same role as CHIP's upload, a note required, audited, listed in the month-end pack, refused in a closed month, undone only by a Super Admin after reopening.
9. **Currency** (Q4): `payment_settlements.currency` is the payout's currency, MYR to Maybank. A charge in another currency is refused with an alert until item 117, which adds only the per-row charge currency and amount and the FX line (ADR-154 2026-12-10 addendum).
10. **Alerts go through the existing `CheckLateSettlementsCommand` email**, no new mechanism. "Paid, not settled after N days" is the existing alert, measured for a sync gateway from its last successful sync, not from its last settlement. Two lines are added: a payout not `paid` two days after its `arrival_date`; a recorded payout whose status leaves `paid` (alert only, never reversed).
11. **Pending payouts are shown read-only** on the HitPay tab (Q7), with their `arrival_date`.
12. **Where the founder confirms.** On Payment Settlements → HitPay, a payout in decision 3's window carries "Confirm bank date": a dialog with its amount and the date prefilled from `arrival_date`; the founder confirms or changes it, then confirms. The month close lists every payout still to confirm, each linked, as its own list beside the blocker (the `proof_gaps` pattern); the Overview's Needs attention shows the count.
13. **Payment-processing gain/loss is dated by each row's `settled_on`**, not by its settlement's `date_to`. A CHIP file across a month end booked its rows' fee difference in the later month while the rows left in-transit in the earlier one. On production two files cross (#7, 2026-10-31..11-01: 1 sen; #11, 2026-11-26..12-02: 0 sen); the closed-month watch will report October −1 sen and November +1 sen once, left as history.

**Stress test (2026-12-10).** Three read-only reviews, one per layer (the sync and settlement core; the books and the month close; downstream readers and operations), checked against code and production by Claude. What they changed:
- Moving a recorded payout's dates (the first draft's `confirmBankDate()`) made a second writer of `settled_on` / `date_to`; recording a boundary payout only at Confirm keeps one writer (decisions 1, 3).
- The first draft let the month close pass while a payout on the statement was not yet `paid`: the typed cash and Payments in transit would both hold it (+RM1,622.42 had December closed on 12-09). Decisions 3 and 4 close it.
- `adjustment_sen` had no reader, so an Accept changed nothing in the books (decision 7); an unaccepted variance could never be accepted after the close (decision 4b).
- The late alert measured from the last settlement, so it went silent when the sync broke (decisions 4, 5, 10).
- Build list for PR 3b: the payouts list's cursor; a fallback match on our own reference when a charge has no `payment_request_id` (2026-12-05 correction 1); a payout with no positive charge is alert-only, never `record()`; a string-content variant of `AccountingFileStore::storeThen()`; the settlement detail page's attach-original block and wording gated on `settlement_source === 'upload'`; `SettlementReconciliationReport` and the pack showing the payout's own amount (`file_net_sen`), `arrival_date` and the bank date; the `'chip'` literal guard extended to `'hitpay'`.

**Rationale.** HitPay's payouts are cleaner than CHIP's files: one sales day, one payout, one bank line, exact to the sen. Only the date is loose, by a day, in both directions, and the API holds no bank date. Taking the statement's date only where it can change the month keeps the books exact with a few confirmations a month, and recording at that moment keeps every date written once.

**Consequence to track.**
- A payout late by more than about two days at a month end is outside decision 3's window; the close's cash equation would show it as a gap, and the window constant widens if that happens.
- If HitPay adds a bank or paid date to the payout, decision 3 can read it instead.
- A third gateway with a sync source gets decisions 3 and 4 from its declaration.

### 2026-12-10 addendum — what building PR 3b-1 settled

**Status: Accepted** (found while building the backend half of PR 3b, the founder having split it into 3b-1, backend and books, and 3b-2, the admin screens). It fills details of the previous addendum; no decision there is reversed.

1. **The payouts are mirrored in `gateway_payouts`**, one row per payout as the gateway last reported it, unique `(gateway, external_id)`, linked to its settlement once, in the same transaction that records it (the row is locked, so two runs never record it twice). Pending payouts, the bank-date confirmations, the close guard and the alerts read this table, never the API on a page view. It replaces decision 6's `external_id` column on `payment_settlements`.
2. **Gain/loss per row** (decision 13) is `(amount − fee) − (our gross − our fee)`: a matched row at its own gross is `our fee − gateway fee`, as before; an unmatched row, never held in transit, is its whole net (it used to count only its fee, as a loss, leaving its net as a gap); a gross mismatch is counted too. **`adjustment_sen` = net − (gross − fee) of the settlement's own totals** (decision 7), which for a CHIP file is unaffected by rows another file reconciled first. Both enter the books when recorded, accepted or not: decision 4b makes every settlement in a closed month accepted, so the Accept is the record of who looked and why, and the close's gate, never a switch on the figures.
3. **The late alert's RM5 condition reads what HitPay holds, available plus pending.** `available` is 0 right after each daily payout (read on production), so "available ≥ RM5" would have kept the alert silent.
4. **HitPay's page sizes differ per list** (production, 2026-12-10): payouts 5, 10, 20, 25, 50, 100 or 1000 (the sync uses 100); charges 10, 15, 20, 25, 40, 50, 75 or 99 (99). A charge's `payment_method` is an object; its `name` (`touch_n_go`) is the row's acquirer. The source was run read-only on production against the four real payouts: every charge read, every order charge matched, payout 1's +RM0.85 and the RM1 probe found.
5. **Sync now runs in the request**, under the same cache lock as the daily task (18:00 KL, ROUTINE: payouts turn `paid` in the early afternoon); the close runs it too, before its checks. The preview reads the last sync.
6. **A confirmed bank date** must fall between the payout's creation day and its `arrival_date` plus seven days.

### 2026-12-11 addendum — GrabPay on HitPay, as the 2026-12-04 addendum's decision 1 foresaw

**Context.** The founder asked to add GrabPay (2026-12-11). In the HitPay dashboard, GrabPay and ShopeePay are now switched on. A live probe the same day (build-log 2026-12-11) created and at once deleted an RM10 request for each method, with `generate_direct_link`. `grabpay_direct` returned a direct link on `partner-api.grab.com` with no app deep link. `shopee_pay` answered "Specified method does not support direct link". HitPay's Malaysia pricing page (read 2026-12-11, "Rates checked 1 Dec 2026") lists GrabPay at 2% online and "Paylater by Grab" at 6.5%. It does not mention SST.

**Decisions (founder, 2026-12-11).**
1. **GrabPay goes on HitPay with the same flow as Touch 'n Go.** Every decision of the 2026-12-04 addendum applies unchanged, since nothing in the adapter, webhook, router or settlement is specific to a method. The names follow decision 20: `channel_code = grab_a`, `method_key = grabpay`, `category = ewallet`, label "GrabPay", `percentage_rate` 2.00. It is offered on the storefront and Membership, never on reseller top-up. It ships off (decision 7).
2. **The checks that do not carry over from Touch 'n Go** are made on the first real payment before the method stays on. Decision 7's end-to-end list applies, plus:
   - the link on a phone (opens Grab?) and on a desktop (a QR page?);
   - the customer's "back" path;
   - whether a deleted request's Grab link still takes a payment (Touch 'n Go's test 5; cancel stays unsupported either way);
   - the fee HitPay reports;
   - the method name on the payout charge.
3. **The storefront mark** is GrabPay's own green mark, cut from the existing e-wallet lockup. That lockup also carries Touch 'n Go, ShopeePay and "Pay with CHIP" artwork, so it must never stand for a single method.
4. **ShopeePay stays not planned** (the API offers it as QR only, and decision 3 rules out a QR page or the HitPay page). **Paylater by Grab is not added:** at 6.5% the customer's fee is about RM1.72 on a median RM26.48 order. Revisiting it needs its own grill (fee, refunds and disputes, policy text).
5. **Admin Orders and the Sales report name the method that took the payment** (founder, 2026-12-11). Orders store only the category in `payment_method` (`ewallet`), so before this change Touch 'n Go and GrabPay would have read the same. Every order also stores its `channel_code`.
   - **The rule lives in one place:** `PaymentMethod::paidThroughLabel()`. It returns the method row's Middleware label, but only when the order's category is that channel's own category. A full voucher cover keeps the channel picked at checkout and stays "voucher". A wallet order, or an order with no channel code, keeps its category.
   - **The Sales report splits a category only when it has more than one method.** Production has one old DuitNow order with `channel_code = duitnow_qr` beside 1,315 `dnqr` orders, and it must stay in the same row.
   - **No new column, and money is untouched.**

### 2026-12-11 addendum — Curlec takes Touch 'n Go, GrabPay and Boost through S2S Redirect

**Status of this addendum: Accepted** (grilled with the founder Q1–Q22 in Malay, 2026-12-11; live-probed on the Curlec account for all three wallets, nothing paid; stress-tested by three reviewers, one per layer, whose top findings were re-checked in code). It reuses every decision of the 2026-12-04 HitPay addendum unless a decision below says otherwise. It revises the second 2026-12-04 addendum's decision 3: we never serve Curlec's HTML.

**Context.**
- **Account (2026-12-11).** Curlec enabled S2S. Doing so switched off cards at account level, and the founder chose S2S for FPX and wallets only (option 1). `GET /v1/methods?key_id=…`: FPX (42 banks), Boost, GrabPay and Touch 'n Go on; cards off; `duitnow_qr` false despite Curlec's email.
- **Pricing (Basic plan, pricing page):** Touch 'n Go, GrabPay and Boost 1.5%. Fees "exclude SST" (Curlec, 2026-12-03); the rate is unconfirmed. Premium (TNG and Boost 1.30%, RM999 set-up) pays back only after about RM500,000 of those wallets.
- **Live probes, nothing paid (build-log 2026-12-11).**
  - `POST /v1/payments/create/json`: 200, then a `pg_router/…/authenticate` URL. That page showed "Payment failed" on iPhone and Mac, and the payment stayed `created` with no error. Asked of Curlec.
  - `POST /v1/payments/create/redirect` (order first, then `method=wallet`, `wallet`, `email`, `contact`, `ip`, `user_agent`, `referer`): 200 with an HTML page, in one of two shapes.
    - Touch 'n Go: a 0-second `meta refresh` to `m.tngdigital.com.my/s/cashier/…`. It opened TNG's cashier and app (merchant LWF GROUP SDN BHD, payment details = Curlec's payment id).
    - GrabPay and Boost: one form, `POST` to `https://securepay.e-ghl.com/IPG/Payment.aspx`, hidden fields only (`Amount`, `CurrencyCode`, `HashValue`, `IssuingBank`, `MerchantReturnURL`, `MerchantCallBackURL`, `PaymentID`, `ServiceID` …), sent by `document.form1.submit()`. The script adds a risk token first only when `window.RazorpayShield` exists, and no page loads that script. GrabPay landed on Grab's own login (`weblogin.grab.com`), with no Curlec or e-GHL page.
- **Docs (curlec.com/docs, read 2026-12-11):**
  - Auto-capture is the account default.
  - An unanswered payment turns `failed` after 10 minutes, but Curlec asks the bank for 3 days and may later mark it `authorized` ("late authorisation").
  - No cancel API for a payment or an order. Orders do not expire.
  - An order's `receipt` is unique and acts as an idempotency key. The docs disagree on whether an order takes more than one attempt.
  - Webhooks: `payment.captured`, `payment.failed`, `order.paid`; `X-Razorpay-Signature` = HMAC-SHA256 of the raw body with the webhook secret; `x-razorpay-event-id`; at-least-once, in any order; a 5 s timeout; retried for 24 h, then the webhook is disabled.
  - `callback_url` receives a `POST`, and Curlec says it is not a status source.
  - `fee` includes `tax`, in sen.
  - Settlement is T+2 working days, one `utr` per settlement. `GET /v1/settlements` and `/v1/settlements/recon/combined` list each item's `fee`, `tax`, `settlement_id` and `order_receipt`.

**Decisions (founder, 2026-12-11).**

*Routing and offer*
1. **Rows.** Curlec gets one row each for Touch 'n Go, GrabPay and Boost (`tng_b`, `grab_b`, `boost_b`; `gateway = curlec`; `category = ewallet`; the same `method_key` as the HitPay rows). All ship off. Every channel code keeps its method prefix, because the storefront picks the icon by prefix; Boost gets its own mark. HitPay stays as the fallback. CHIP is untouched: FPX and DuitNow QR stay on it while it is the cheapest.
2. **Surfaces:** storefront and Membership, never reseller top-up (2026-12-04 decisions 2 and 14).
3. **Switching a method's gateway is one action** (Q17): "use this row for its method" turns the sibling rows off and this one on in one transaction, so checkout never lacks the method. It generalises the one-active-per-`method_key` guard. A started payment keeps its own gateway.
4. **Admin labels name the gateway** (Q18): admin Orders and Reports → Sales show "Touch 'n Go eWallet · Curlec", so the founder can compare gateways. A customer, reseller, the bot and docs-site never see a gateway name (ADR-001).
5. **Affiliate domains** (Q21): live as on CHIP and HitPay (merchant of record LWF GROUP). The founder asks Curlec whether payments from affiliate domains are allowed; a "no" gets its own per-brand rule.

*Payment flow (`CurlecGateway`)*
6. **Order, then S2S Redirect.** One Curlec order per payment attempt, then one `POST /v1/payments/create/redirect`. The JSON flow is not used.
   - `receipt` is a per-attempt key (at most 40 characters). On "Duplicate request" the adapter fetches that order and carries on from it: it creates the payment if none exists, and returns the stored hand-off if one does. It never mints a second receipt for the same attempt.
   - Our reference goes in `notes` on the order and on the payment; it is the webhook's routing key.
   - **`payment_ref` = the Curlec order id**, everywhere: the record, `getPayment()` (`GET /v1/orders/{id}/payments`), the webhook's `paymentRequestId` (`payment.entity.order_id`), and the settlement row's `payment_ref`.
7. **Required customer fields.**
   - `PaymentRequest` gains nullable, gateway-neutral `clientIp` and `userAgent`. Checkout and Membership fill them from the customer's request (`$request->ip()` is the real IP behind Cloudflare's trusted proxies). The Middleware Test fills them from the admin's request. The Curlec adapter fails a create that lacks either.
   - `contact`: checkout's phone, normalised through `App\Support\PhoneNumber`. Membership has no phone field, so it sends the company's fixed contact number (Q16); the wallet uses the customer's own login. An invalid contact fails the create clearly.
8. **Straight to the wallet, through our own hand-off** (Q14).
   - The adapter accepts only two shapes of Curlec's HTML:
     - a `meta refresh` to an allow-listed wallet host (`m.tngdigital.com.my`);
     - one `POST` form to an allow-listed host (`securepay.e-ghl.com`) with hidden inputs only.
   - Anything else fails the create. There is no gateway page, ever (2026-12-04 decision 17), and Curlec says not to hardcode its responses, so a change of shape fails loudly instead of misrouting.
   - **One gateway-neutral hand-off store** (Q19) replaces `hitpay_direct_links`. Each row holds: gateway, `payment_ref`, kind (`url` or `form`), target, fields, and when it expires. HitPay moves onto it in the same PR; its existing links are copied by the migration.
   - The checkout and Membership get a `REDIRECT / WEB_URL` to one hand-off endpoint on the API (a random token of at least 128 bits, never the order number). It answers:
     - a 302 for a URL target;
     - for a form target, a page we render with only the hidden form, one submit and a `<noscript>` button. Curlec's scripts are never served. The page carries `Content-Security-Policy: default-src 'none'; form-action <that host>; script-src` with a hash, `frame-ancestors 'none'`, `Cache-Control: no-store`, `Referrer-Policy: no-referrer` and `X-Robots-Tag: noindex`. The API origin carries the admin session cookie; serving only our own markup is what keeps that safe.
   - A hand-off is reusable (reload, back) until the payment is final. `getPayment()` returns the same hand-off URL every time.
9. **Return** (Q8). `callback_url` = `/api/payments/curlec/return/{token}` on the API routes (not `web.php`, whose CSRF would answer 419). It accepts Curlec's `POST`, never reads the body, and answers 303 to the return URL stored with that token: the order's status page on its own brand, or Membership's return page. An unknown token goes to the platform home page.
10. **Status (adapter only).**
    - Payment `captured` or order `paid` → Paid.
    - `authorized` → Pending (auto-capture follows). An `authorized` payment older than a few hours raises an alert, because then capture is broken; an uncaptured payment is refunded by Curlec after 3 days and must never be booked as paid.
    - `created` or `failed` while the payment is younger than `payable_minutes` → Pending. Curlec turns a payment `failed` at 10 minutes, and the customer may still be in the wallet.
    - `created` or `failed` once the payment is older than `payable_minutes` → Failed, with `failure_is_final` and `ended_by_expiry`. Curlec never reports an expiry, so the adapter decides it from the payment's `created_at`. Without this an abandoned attempt would stay Pending forever and never return a held voucher, promo or Night Market card.
    - A capture after that (Curlec's late authorisation, up to 3 days) takes the existing Paid-after-Failed → NeedsReview path (2026-12-04 decision 28; ADR-135). The founder decides. Revenue is recognised only at delivery, so the risk is a discount given twice, not mis-booked revenue.
    - Auto-capture stays on. Curlec never refunds on our behalf (ADR-004), and no refund is made in its dashboard (2026-12-04 decision 22).
11. **No cancel** (2026-12-04 decision 9): Curlec has no cancel API. `cancelPayment` reports failure, and a held code comes back at the payable window.
12. **Amounts:** integer sen, MYR only; any other currency reads as an amount mismatch (2026-12-04 decision 15).

*Webhook*
13. **`POST /api/webhooks/curlec`**, through the shared controller and `PaymentEventRouter`. Verification: `X-Razorpay-Signature` = HMAC-SHA256 of the raw body with the webhook secret (not the API key secret); `x-razorpay-event-id` dedupes. It acts on Paid only (`payment.captured`, `order.paid`); `payment.authorized` and `payment.failed` are left to the poll.
14. **A gateway that disables its webhook after failures is always answered 2xx once the signature is valid** (Q15). Curlec retries any non-2xx for 24 hours, then switches the webhook off for the whole account. So for a gateway that declares this behaviour (Curlec), "no matching record" and "amount mismatch" answer 2xx and raise the existing unmatched-payment alert (2026-12-04 decision 25). Only an invalid signature answers non-2xx. CHIP and HitPay keep today's answers, because their retries cover a webhook that arrives before our commit. A secret rotation is done by adding the new secret before Curlec switches, since retries of older events still carry the old one.
15. **Webhook silence is watched for every gateway** (Q22). Each Paid records whether it came from the webhook or the poll. A health line and an email fire when a gateway's Paid records for a Malaysia day all came from the poll.

*Money and books*
16. **Fee:** `percentage_rate` 1.62 (1.5% plus an assumed 8% SST), set in the panel. The gateway fee is read from Curlec's `fee` field only, which already includes `tax`; `tax` stays in the raw evidence, so SST is never counted twice. Whatever the customer paid above Curlec's real fee is payment-processing gain in the settlement's month (ADR-083 decision 7 as revised by the 2026-12-10 addendum). The first captured payment's `fee` and `tax`, or Curlec's answer, sets the panel rate; no code change.
17. **Settlement** (`CurlecPayoutSource`, PR B) follows the 2026-12-10 addendum:
    - a Curlec settlement (`status = processed`, one `utr`) is a payout;
    - its date is the settlement's `created_at` as a Malaysia date, proven against the first 2–3 settlements watched reaching Maybank, with the same boundary confirmation near a month end;
    - its rows come from `GET /v1/settlements/recon/combined`:
      - `transaction_id` = the item's `entity_id`;
      - `payment_ref` = its `order_id`, falling back to the record found by `order_receipt`;
      - `fee` = its `fee`;
    - a `refund`, `adjustment` or `transfer` item makes the payout unrecordable, which blocks the close until the founder looks.
18. **The HitPay-shaped rules become per-source.** The RM5 payout minimum that mutes the late-settlement alert moves onto `PayoutSource` (HitPay 500 sen, Curlec 0). A balance that cannot be read means "unknown, alert normally", never 0.
19. **The close guard is general** (Q20). A month cannot close while a gateway that took a Paid payment in it has no settlement source able to record its settlements ("Curlec settlements cannot be read yet"). A health line shows the same. This replaces "PR B before the December close" as a rule held in memory.

*Operations*
20. **Middleware:** Key ID, Key Secret and Webhook Secret, encrypted, with `.env` fallback (2026-12-04 decision 18). The Test creates a real RM1 Touch 'n Go order and payment, checks that the HTML parses to an allowed shape, writes no hand-off row, and leaves the payment to fail by itself after 10 minutes (there is no delete API). Decision 14 covers a paid Test.
21. **Plan:** Basic. Premium is revisited when Touch 'n Go and Boost volume nears its payback (about RM500,000).
22. **Hygiene.**
    - The gateway-literal guard test loops over every gateway key and its adapter folder, so `'curlec'` is allowed only under `Services/Payment/Curlec/`.
    - Under `APP_ENV=e2e` Curlec binds the existing fake gateway.
    - `backend/AGENTS.md`, `foundation-security.md` §5 (signature, event-id dedupe) and PRD §15 name the new gateway.
23. **Go live as HitPay did** (2026-12-04 decision 7): ship off; the founder registers the webhook in Curlec's dashboard and switches a method on; the first real payment is followed end to end (webhook, Paid, `fee` and `tax` read back, the return to the status page, settlement). The questions to Curlec (SST, the JSON failure, DuitNow QR, affiliate domains) do not block.

**Build order.**
- **PR A:** decisions 1–16 and 18–23. That covers the adapter, the neutral hand-off store with HitPay moved onto it, the return and webhook endpoints, the rows, the one-action switch, the admin labels, the webhook-silence watch, the general close guard and Middleware. Test-first for status, parsing and the webhook answers. HitPay's live Touch 'n Go and GrabPay links are re-checked after the hand-off move.
- **PR B:** `CurlecPayoutSource` (decision 17), after 2–3 real settlements have been watched; decision 19 blocks a close until it exists.

**Rationale.**
- Curlec is 0.4–0.5 points cheaper than HitPay on these wallets, and it adds Boost.
- Every wallet was proven to land straight in the wallet without a payment.
- The stress test found that nearly every seam the HitPay build made gateway-neutral takes Curlec unchanged: router, surfaces, Re-check, cash position, pack, journal, register and `PayoutSource`. What is new is either genuinely Curlec's (two-step create, HTML shapes, POST return, webhook disabling, required IP and contact) or a HitPay-only rule made general now (hand-off store, payout minimum, close guard, webhook-silence watch, one-action switch), so a fourth gateway repeats none of it.
- It also found where a literal reuse would have put money wrong silently:
  - an attempt that never ends (holds never released);
  - `authorized` read as paid;
  - two different Curlec ids for the same payment (unsettled forever);
  - `fee + tax` (SST twice);
  - a 404 that switches Curlec's webhook off for every customer;
  - a close that passes with Curlec money unrecorded.

**Consequence to track.**
- Curlec's answers: SST, why S2S JSON fails, `duitnow_qr` still false, affiliate domains.
- The first real payment's `fee` and `tax` against 1.62%.
- The gap between a settlement's `created_at` and its Maybank line (PR B).
- Whether e-GHL or TNG change the HTML shape (the create fails loudly; HitPay is one action away).

### 2026-12-11 addendum — Curlec PR A: how four decisions were built

**Status of this addendum: Accepted** (build notes for the Curlec addendum above; no decision reversed).

- **Decision 9:** the return route is gateway-neutral, `GET|POST /api/payments/return/{token}`, beside `/api/payments/handoff/{token}`. Any gateway with a hand-off can use it; the token is the hand-off's own, made before the payment so Curlec's `callback_url` can carry it.
- **Decision 7:** Membership's and the Middleware Test's contact is a Middleware field on Curlec ("Contact for payments without a phone", `.env` `CURLEC_DEFAULT_CONTACT`), not a hardcoded number.
- **Decision 10's alert:** an `authorized` payment never captured stays Pending, and the daily 09:00 check now emails every order still Pending past `flag_after_hours` (any gateway; 0 on prod 2026-12-11). That email ("Payments need attention") also carries decision 15's lines.
- **Decision 15:** each gateway keeps `last_paid_webhook_at`, stamped when a webhook's Paid is applied. A Malaysia day with paid orders and no stamp that day is "silent". A per-record "paid by webhook or poll" flag was not added: the stamp answers the same question without touching the money paths.
- **Decision 13's dedupe:** no event-id table. A repeated delivery re-applies a Paid that is already applied, which changes nothing.

### 2026-12-11 addendum — Curlec charges no SST: the rate is 1.5%

**Status of this addendum: Accepted** (Curlec support, 2026-12-11 13:57).

- Curlec: "Razorpay Curlec does not impose any GST or SST on our transaction fees". No 8% on top of 1.5%, and the payment's `tax` field stays 0.
- Revises decision 16's 1.62%: the Curlec rows ship at **1.50%**, so the customer's fee equals Curlec's and no payment-processing gain is expected. The adapter is unchanged (it reads `fee` only).
- Curlec's other answers that day: the S2S JSON payments failed because "the payment was not completed on the customer's end" (no cause given; JSON stays unused). Whether S2S Redirect is the supported route is still being checked by Curlec; it does not block.


### 2026-12-11 addendum — Grab PayLater on HitPay, with per-method order limits and one category seam

**Status of this addendum: Accepted** (grilled with the founder Q1–Q15 in Malay, 2026-12-11; stress-tested by three read-only reviewers, one per layer, whose top findings were re-checked in code). It revises the GrabPay addendum's decision 4 ("Paylater by Grab is not added") and decision 5 of the multi-gateway review addendum (`method_key` stays internal). Switching it on waits on HitPay's written answers (decision 1).

**Context.**
- The founder asked for Grab PayLater (2026-12-11). HitPay's probe the same day returned a direct link for `grabpay_paylater`, the same flow, webhooks and T+2 as GrabPay. The pricing page lists it at 6.5%.
- HitPay's answer (2026-12-11): RM0.50 minimum a payment, no practical maximum on their side (up to RM999,999), and the customer's own PayLater limit with Grab applies. Still being checked by HitPay: approval time and webhook, whether Grab accepts our store-credit policy, whether 6.5% includes SST, the wording, logo and terms required at checkout, and point 4 (settlement, default risk, disputes, game credits).
- The wallets moved to Curlec on 2026-12-11 (HitPay's rows off, the fallback). PayLater exists only on HitPay, so it has no sibling row.
- HitPay rounds its cut down; the surcharge follows each gateway's rounding since ADR-024's 2026-12-11 addendum.

**Decisions (founder, 2026-12-11).**
1. **Build now, ship off** (Q1). The row is switched on only after HitPay confirms in writing that (a) game credits may be sold with PayLater and (b) **the merchant does not bear the customer's default**. If we bear the default, PayLater is not switched on.
2. **The customer pays the 6.5%**, grossed up like every method (Q2): about RM1.84 on the RM26.48 median order. HitPay's rounding (down) applies with no PayLater code.
3. **Storefront only** (Q3), affiliate brands included under the existing payments-approval rule (ADR-131). Not Membership, not wallet top-up (`offered_*` flags off).
4. **Its own checkout group, "PayLater"** (Q4): category `paylater`, label "PayLater by Grab" until HitPay's display terms say otherwise, channel code `paylater_grab_a`, `method_key = grab_paylater`, HitPay method `grabpay_paylater`.
5. **A failed order becomes a store-credit voucher** (Q5, ADR-004), as for every method; the checkout says so. If Grab does not accept this, it is reopened.
6. **Per-method order limits** (Q6, Q8, Q14). `payment_methods` gets `min_order_sen` (0 = none). It is per row, like the fee: the one-action switch shows both rows' fee and limits, since switching a method's gateway brings the other row's limits. PayLater ships with RM20, editable in Middleware → Payment Methods. `max_order_sen` (Q10) is built only if HitPay says disputes come back to the merchant; then it ships at RM100.
7. **The amount a limit is compared with is the fee base** (Q7, Q13): the price after every discount (voucher, KOL promo, member price, Night Market card), before the fee. An order whose fee base is 0 (a full voucher cover, ADR-024 decision 5) is always allowed.
8. **One rule, one seam.** The limits ride on `PaymentMethodFeeConfig` (filled by `PaymentMethodFeeResolver`, which checkout, its preview, Membership and wallet top-up already use) with one predicate, `allowsAmount(feeBase)`. `CheckoutTotalService::calculate()` refuses through it; listings that pick or price a method (Membership's `lowestChargeSen`, the bot's top-up pick) filter with it. The reseller top-up's own `MIN_AMOUNT_SEN` is a surface rule and stays separate.
9. **Below the limit the method is shown greyed with "Minimum RM20"** (Q6), never hidden and never an error at Pay. The preview answers without a channel (fee 0) and returns `fee_base_sen`; the catalog returns each method's limits; one predicate in the shared picker greys tiles and clears a selection that falls out of range (Q7: a voucher that takes the total under the limit clears PayLater with a note; the voucher is never refused). The backend refuses regardless.
10. **One seam for categories** (Q11). The backend owns category → label and group order; the catalog returns them. The storefront's `CHANNEL_GROUPS`, the admin's two label maps and its hardcoded filter list go. The track page and the WhatsApp status card name the channel through `PaymentMethod::paidThroughLabel()`, like the email receipt (they printed the raw category, e.g. "EWALLET"). A new category is then one backend case.
11. **Marks by `method_key`** (Q12). The catalog returns `method_key`, and the storefront and portal map it to a mark. This replaces guessing from the channel code's prefix, and channel codes no longer need the method prefix (revising the Curlec addendum's decision 1 rule).
12. **Saving limits clears the public catalog cache**, as switching a method on and changing surfaces do; limits are validated by their own FormRequest (integers ≥ 0).
13. **A late approval** (Q9) uses the existing rule: after the 30-minute payable window, the held voucher, promo or Night Market card comes back, and a payment that lands later goes to NeedsReview with an alert (decision 28). A per-method window, if Grab's approval proves slow, means a payable deadline stored on each order and read by the adapter and the sweeps, not a config value.
14. **A Grab decline holds the customer's voucher for the window** (Q15): HitPay's `failed` stays Pending so the customer can retry, and there is no change of method until §16 item 213. Accepted for launch.

**Rationale.**
- Every money path is already method-neutral: compensation, profit (`final_amount − transaction_fee`), HitPay payout sync (`acquirer` per charge), settlement matching, cash position and the close guard. PayLater is one more HitPay charge.
- The four patch risks the stress test found all came from rules copied per caller: categories in six places, marks guessed from code prefixes, a client unable to see the amount a limit compares against, and a minimum checked in some callers only. Each now lives once.

**Consequence to track.**
- Before switching on: HitPay's written answers (decision 1), plus whether PayLater may be collected on third-party affiliate domains (PajoStore); the brands' refund-policy pages updated (each brand's own admin content); HitPay's required wording and mark.
- The first PayLater payments: the fee against 6.5% on `final_amount`. If the 6.5% excludes SST and HitPay rounds twice, extend `FeeRounding`, never a PayLater special case.
- How many PayLater orders end in NeedsReview (late approval), before considering decision 13's stored deadline.

### 2026-12-12 addendum — PayLater on HitPay's word, no maximum; payout alerts count working days

**Status:** Accepted, 2026-12-12. Agreed with the founder in Malay after HitPay's written answers. PRD §16 item 221.

**HitPay's answers (2026-12-12, in writing).**
- Settlement: the full amount less the fee, into the HitPay balance, paid out on the usual schedule. The customer repays Grab or Shopee, who carry the repayment and default risk.
- Disputes: the customer disputes with Grab or Shopee, who investigate through HitPay. A dispute decided for the customer is deducted from our HitPay balance. Grab may still ask for a refund when the customer refuses store credit.
- Game credits: reviewed case by case by Grab and Shopee, and by HitPay's risk team. Grab can switch PayLater off for a merchant it sees used for cash-out or resale of credits.
- Approval happens in the Grab app before the payment completes. There is no pending state, and `payment_request.completed` comes only on success. A refund is possible from the HitPay dashboard or API about 2 days after the payment.
- Partner storefronts on their own domains (PajoStore) may take PayLater through our account: we pay their commission, so they are our concern, not HitPay's.
- Display terms: HitPay is asking Grab for brand guidelines and logo files.

**Decision.**
1. **HitPay's switch-on is the approval** (revises the PayLater addendum's decision 1(a)). Game credits are not waited on from Grab: the account goes through HitPay, so a Grab objection reaches us through HitPay, and the row is switched off then. Decision 1(b) is met: the merchant does not bear the default.
2. **The fee is 6.5% flat.** HitPay charges no SST on it (the founder, from HitPay's earlier answer).
3. **No maximum order** (revises decision 6). A PayLater buyer spreads a larger purchase: 343 of 1,896 paid orders in the 90 days to 2026-12-12 were above RM100, the largest RM684. A cap would turn away the buyers PayLater is for. `max_order_sen` is not built. The exposure per stolen-account dispute is one order.
4. **PayLater stays off until a dispute can be recorded.** It is the first method with chargebacks (the 2026-09-01 addendum's line 112: such a method adds dispute handling first). The realistic case is a failed order (66 of 1,896 in the same 90 days, 3.5%): the buyer has a store-credit voucher and can still win a refund from Grab, so the voucher must be closed and the deduction recorded, or we pay twice and the HitPay payout falls short of what settlement expects. A `customer_cash` voucher cannot be revoked today. The design gets its own grill and money code trace.
5. **A payout is late two working days after its arrival date**, not two calendar days (revises the 2026-12-04 addendum's decision 10 alert line). Banks pay out on working days: HitPay's payouts due Friday 2026-12-11 (a Selangor holiday) and Saturday 2026-12-12 were still `request_pending`. A weekday public holiday can still raise an early alert; no holiday calendar is kept.

**Curlec settlement, read from its dashboard (2026-12-12).** T+2 working days at 1 PM from capture; bank holidays are not working days. Its merchant email ("Payment successful", one per payment) goes to the address in Notification settings → Email, with no per-event switch. Open: whether Curlec also emails the customer a confirmation under the brand "LWF GROUP SDN BHD" (Branding lists a Transaction Confirmation Email), as CHIP did until 2026-12-08.

**Consequence to track.**
- The dispute design (decision 4), then the brands' refund-policy pages and Grab's display terms, then PayLater on and one real payment.
- Whether Curlec emails customers; if it does, ask Curlec to switch it off.

### 2026-12-12 addendum — recording a PayLater dispute; hold, then a PekanGame pilot

**Status:** Accepted (design), 2026-12-12. Grilled with the founder in Malay (Q1–Q14), then stress-tested by three read-only reviewers (checkout and pricing; ledger, fulfilment and compensation; reports and accounting), whose eight gaps are folded in below. Not built. PRD §16 items 221 and 222.

**Context.** The previous addendum's decision 4 keeps PayLater off until a dispute can be recorded. A Grab dispute that goes the buyer's way is deducted from our HitPay balance. The order behind it may be delivered (a stolen account, a buyer who denies the purchase) or failed (the buyer already holds a `customer_cash` store-credit voucher). Nothing today records the deduction, closes the voucher, or stops the order being compensated again.

**Decision.**
1. **Recorded by hand.** HitPay sends no dispute webhook we rely on. An admin opens the order and presses **Record dispute**. A dispute has three states, in plain words:
   - **Disputed – under review**;
   - **Refunded to payer by Grab** (button **Payer refunded**), with HitPay's deducted amount, capped at the order's `final_amount`;
   - **Dispute rejected – no refund**.
2. **A refunded order counts as compensated.** "Has a Payer-refunded dispute" is folded into `Order::isAlreadyCompensated()` and its two query mirrors. Settle, resend, retry, manual delivery, late reopen and a late paid webhook then all refuse it through the one seam they already share.
3. **An open dispute holds the order's store credit.** The hold is derived from the voucher's `sourceOrderIds()` (merge chains included) having an open dispute, never stored. It is checked in `assertUsable()` (the dispute message only after the owner match, so it reveals nothing to another customer), `merge()` and `refundInCash()`. The voucher's status stays `active`.
4. **Payer refunded closes only that order's share.** The voucher loses `min(remaining, that order's compensation)`, stored as `voucher_closed_sen` on the dispute, and `Voucher::balanceAsOf()` subtracts it, so Cash Position's liability follows. It uses the same late-supplier-result guard as `refundInCash()`.
5. **Its own ledger write.** For a delivered order the affiliate's commission `c` is reversed and the platform carries the rest (`A − c`), with the reason "Order X: refunded to the payer after a dispute". `LedgerService` takes the reason as a parameter rather than reusing the reopen text. A negative affiliate balance is accepted, as in ADR-102. A partly delivered order is split between its delivered and failed parts.
6. **Account 4040 "Sales refunds – payment disputes"**, contra-revenue like 4030 Reseller rebates, wired the same way: profit lines, sign map, `CloseJournal`, the accountant's statements and a Profit Bridge row. Booked in the month the payer is refunded, with no restatement (MPERS s.23). Bridge tests cover a delivered and a failed order.
7. **The deduction in settlement.** A Payer-refunded dispute not yet matched to a payout counts as a negative in-transit row in `paidButNotSettledBefore`, and `overdueByGateway` skips it. Matching it to a payout inserts a `SettledTransaction` for −deduction and adds it back to `adjustment_sen`, so processing gain/loss stays 0. Link rows (dispute, settlement, amount) allow one deduction across payouts. A closed month refuses the write (`refuseClosedMonths`).
8. **A `paylater` category is storefront-only**, enforced in code, not only by the Middleware surface switches. PayLater is Grab only.
9. **Locking:** the order first, then its vouchers, `lockForUpdate`, with a concurrency test.

**Launch plan (the founder's call, delegated to us and agreed).** Prod, 90 days to 2026-12-12: margin 8.55%; orders above RM100 are 18% of orders and 58% of profit; 3.5% of orders failed or part-failed; 44 `customer_cash` vouchers.
- **Hold through the December close.** Curlec's payout sync (item 220 PR B) comes first.
- **Build the dispute recording in early January** (item 222), then the refund-policy pages and Grab's display terms.
- **A 4-week pilot on PekanGame only.** Watch PayLater orders and value; whether they are new sales or moved from another method; disputes on delivered orders; new customers whose first order is large.
- **Stop** on a warning from Grab through HitPay, or more than a few disputes on delivered orders in a month.
- **Then the affiliates' storefronts.**

**Consequence to track.** Item 222 builds decisions 1–9; PayLater stays off until it is released and one real payment passes.

### 2026-12-13 addendum — a national QR rail abroad may use HitPay's page

**Status of this addendum: Accepted** (founder, 2026-12-13, Q11 and Q13 of [ADR-154](./ADR-154-multi-region-storefront.md)'s 2026-12-13 quote addendum, where the probe results and HitPay's answers are recorded).

**Context.** For ADR-154's Singapore and Philippine regions, HitPay accepts payment requests in SGD and PHP from our Malaysian account. GCash returns a direct link. PayNow (`paynow_online`) and QR Ph (`qrph_netbank`) answer "Specified method does not support direct link": they run only on HitPay's hosted page, which shows the QR. Decision 3 of the 2026-12-04 addendum allows the direct link only, with no gateway page and no QR page. Under that rule Singapore would have no method at all.

**Decision.**
1. **Exception to decision 3.** A payment method with no direct link may send the customer to its gateway's hosted page, but only when the method is the region's national QR rail: PayNow for Singapore, QR Ph for the Philippines. In those countries, paying by QR is the norm, even on a phone. The page is the QR itself, so it adds no step that decision 3 avoided.
2. **Everything else under decision 3 stands.** Malaysian methods, ShopeePay, cards (decision 5) and any other QR-only method stay direct-link only. GCash uses its direct link. `gcash_qr` (1.5%, QR only) is not offered for now and can be added later as one method row.
3. **How it is built.** `HitPayGateway` gains a per-method mode (`direct_link` or `hosted`) in its method map. A `hosted` method sends `redirect_url` (the order's status page, as decision 16 requires) and maps HitPay's `url` to the existing `REDIRECT / WEB_URL` action. The mode is not a currency branch.

### 2026-12-14 addendum — PayNow and QR Ph as our own QR, never HitPay's page

**Status of this addendum: Accepted** (founder, 2026-12-14). Replaces decisions 1 and 3 of the 2026-12-13 addendum ("a national QR rail abroad may use HitPay's page"); its decision 2 stands.

**Context.** The founder does not want the customer sent to any gateway's checkout page: the same principle as FPX bank-direct (ADR-130), where the customer goes from our page straight to the bank. Three probes on 2026-12-14 (unpaid requests, left to expire; build-log 2026-12-14):
- HitPay's page for a PayNow or QR Ph request asks for an email address even when the request carries one (it shows it pre-filled), under HitPay's own branding.
- `generate_qr=true` on a request **in SGD** (`paynow_online`) or **in PHP** (`qrph_netbank`) returns `qr_code_data.qr_code`, the EMV payload (`SG.PAYNOW`, `ph.ppmi.p2m`). `qr_code_expiry` is empty.
- **HitPay's `GET` never returns the QR**, neither at once nor after four minutes.
- **Lifetimes, confirmed by HitPay in writing (2026-12-14).** A PayNow QR is payable for about **500 seconds** from when it is generated (its payload carries the time, tag 26 sub-tag 04), fixed, whatever the request's `expires_after`. A QR Ph code is payable for **5 minutes** (`05 = 300` under tag 28). After that the code cannot be paid, though the request stays pending. HitPay cannot regenerate a QR for a request: a new QR is a new request, and the old one can be deleted. (A first reading of the probe took PayNow's QR to last the whole request; that was the probe's 10-minute request, not the rule.)

**Decision.**
1. **PayNow and QR Ph are shown as a QR on our own page.** `HitPayGateway`'s method mode for `paynow_a` and `qrph_a` is `qr` (not `hosted`): the request asks `generate_qr`, the payload is kept in `PaymentHandoff` (kind `qr`, since the `GET` never returns it), and the payment's action is `PRESENT_TO_CUSTOMER / QR_STRING`. A request with no QR fails the create. No customer is ever sent to `checkout.hit-pay.com`.
2. **Our QR page** (built with ADR-154's display PR, 4c): the QR, the amount in its currency, a countdown to the QR's expiry, and the payment status updating by itself. On a phone, a "Save QR" button and short steps (open your bank app, scan from the gallery).
3. **An expired QR ends the order; "Get a new QR" starts a new order** through today's Try Again path (ADR-110 2026-10-29 addendum: one attempt per order). The expired QR cannot be paid. The customer's details are filled in again. So the order does not wait 30 minutes behind a dead QR, a `qr` method's request expires a little after its QR (4c): PayNow 10 minutes, QR Ph 6 minutes. The countdown on our page is the QR's own (about 8 and 5 minutes).
4. **Decision 3 of the 2026-12-04 addendum is read as "no gateway page"**: a QR drawn by us is not a gateway page. ShopeePay (QR only in Malaysia) stays off for its own reasons (no app-to-app); reopening it is its own decision.
5. **CHIP's DuitNow QR**, which today goes through CHIP's page, is reviewed against the same rule as its own item (PRD §16 item 225): whether CHIP's API gives the QR itself.

**Consequence to track.** A customer slow to scan (over about 8 minutes for PayNow, 5 for QR Ph) gets a new order; count how often in the first weeks. GCash (direct link) is the alternative shown beside QR Ph.


### 2026-12-14 second addendum — the payment window per method, and our own QR on the order status page

**Status of this addendum: Accepted** (founder, 2026-12-14; grilled in Malay, Q1–Q10 and R1–R9, then stress-tested by three read-only forks, one per layer: backend payment window and gateways; customer surface; architecture, panel and hygiene). The founder's rule for it: built for every gateway, not for HitPay alone. It revises the 2026-12-04 addendum's decision 8 (one payable window), the Curlec addendum's decision 10 (expiry from the newest attempt), the PayLater addendum's late-approval line (instruments return after the 30-minute window) and this file's 2026-12-14 QR addendum, decisions 2–3. Built as ADR-154 PR 4c-1a, 4c-1b and 4c-2.

**Context (traced 2026-12-14).**
- One config value, `services.payment.payable_minutes` (30), is read on its own by `ChipGateway` (`due`), `HitPayGateway` (`expires_after`), `CurlecGateway` (works out "expired" at read time, since Curlec never reports one), `ResellerWalletTopupService` (`expires_at`) and the order and membership sweeps (`created_at` + 30, every 15 minutes). PayNow's request needs 10 minutes and QR Ph's 6 (the QR addendum).
- `PaymentWebhookController` ignores non-paid events for HitPay (`webhookActsOnPaidOnly`). Expiry is learned only by asking the gateway: the sweep, or `TrackOrderController::checkPayment` when the status page opens, which applies a final failure, expiry included.
- A QR's payload lives only in `PaymentHandoff` and goes out only in the `POST /checkout` response. The status page `/order/status/{n}` never sees it, so a reload or another device loses it. HitPay's `GET` never returns it.
- The status page polls for 6 minutes (ADR-071 decision 9). Reverb has been live since 2026-09-04 (build-log-archive; the "still deferred" comment in `OrderStatusTracker` predates it and is stale). Reverb pushes a change in our database; it cannot push an expiry nobody has asked the gateway about.
- Reverb's default message limit is 10,000 bytes, and the status payload is also the broadcast payload.
- Membership and the reseller top-up follow a redirect URL only; a QR method there would fail with "Could not start the payment".
- Try Again restores the contact from `localStorage` only. `?player_id=&server_id=` already prefill (ADR-123 decision 5); `?package=` is read only with a Night Market card, and the status payload has no `package_id`.

**Decisions.**
1. **A payment window per method** (Q1, R7). `payment_methods.payable_minutes` (5–120, default 30) and `qr_lifetime_seconds` (60–1800, below the window; null = not a QR method), set in Middleware → Payment Methods (`UpdatePaymentMethodFeeRequest`, the cross-field rule in the controller). Every existing row stays 30 minutes. PayNow 10 minutes / 480 s, QR Ph 6 minutes / 300 s (480 s is below HitPay's ~500 s, so our countdown never outlives the QR). The public method list carries neither.
2. **The caller sets the window once** (Q2, R4). `PaymentRequest::$payableUntil` is required, with no default, so a caller that forgets fails in tests rather than falling back to 30. It is set where the request is created (`createPaymentFor()`, and the membership, wallet and Middleware Test callers), from the method row looked up by channel and currency without the active filter (a resume after the row was switched off still finds it), else the config value. Every adapter sends it as its own expiry (CHIP `due`; HitPay `expires_after` in whole minutes, at least 1); no adapter reads the config. A wallet top-up sends its attempt's `expires_at`, so the gateway's clock and ours agree.
3. **The record keeps it** (Q3). `orders.payment_expires_at` and `membership_checkout_attempts.payment_expires_at` (plain nullable columns, an index with `payment_status`); a wallet attempt already has `expires_at`. The sweeps select by it. A migration backfills `created_at + payable_minutes` on every Pending row, and a test proves an old row is still swept.
4. **A gateway that never reports expiry** (R1). The gateway declares `reportsExpiry() = false` beside `webhookActsOnPaidOnly()`. `PaymentReconciliationService` applies expiry for it once `payment_expires_at` has passed and the gateway still says not paid and not in progress (Curlec's `authorized`, whose capture follows). Curlec is the first; the adapter stops working out expiry itself.
5. **Expiry is still learned by asking the gateway** (Q8, ADR-021's rule). No expiry webhook is acted on. The sweep stays the safety net for a closed page.
6. **The status page watches until the window ends** (Q7). While the order is Pending it polls with today's backoff, paused in a background tab, until `payment_expires_at`, then calls `checkPayment` once. Reverb pushes Paid at once; polling is its backup. A paid order keeps today's 6-minute watch.
7. **Our QR on the order status page, for any gateway** (Q5, Q6, R3). One builder returns `payment_qr {payload, method, amount, expires_at}` for a Pending order with a live `KIND_QR` hand-off, else null. `expires_at` = the hand-off's `created_at` + the row's `qr_lifetime_seconds`, unless the gateway returns its own expiry. It feeds the status payload (and so the public `order.{n}` broadcast) and the checkout response, so a replay never hands back a dead QR. Anyone with the order number sees it, as with a payment link today: it pays only that order, to us, for a fixed amount. The image is drawn by the backend (`bacon/bacon-qr-code`, already used for admin MFA) at a brand-scoped `GET /track-order/{n}/qr.svg`, live only while the QR is; it never rides the broadcast.
8. **The QR card** sits where the "You're all set" banner sits, above the reference card. It holds the amount, the QR, a countdown from the server's `expires_at`, and on a phone "Save QR" (SVG drawn to a canvas, exported as PNG; "or press and hold the QR" for iOS). While the QR is live the help text reads "Scan the QR to pay"; after it, "QR expired", with "Paid just before it expired? Don't pay again: this page turns to Paid within a few minutes", until `payment_expires_at` settles the order (Q9).
9. **A QR method is offered on the storefront only** (R2), enforced where a method is saved (a row with `qr_lifetime_seconds` cannot be offered for Membership or the reseller top-up), with a test. Their QR screens are built when one is needed.
10. **Try Again carries the order** (Q10, R8). The status payload gains `package_id`; `OrderForm` reads `?package=` on its own, checked against the game's packages. With ADR-123's `?player_id=&server_id=`, Try Again lands on the game page with the package and player filled in, and the customer reviews again at today's price. Login games never carry an identifier in a URL (ADR-125); joki goes to `/joki`; a Night Market card is not carried.

**Consequence to track.**
- A held voucher, member quota, promo or Night Market card now returns at the method's window, not after 30 minutes (sooner for PayNow and QR Ph).
- Count expired QRs per method in the first weeks (the QR addendum's consequence); `qr_lifetime_seconds` is the lever.

### 2026-12-15 addendum — what building the payment window (ADR-154 PR 4c-1a) settled

**Status of this addendum: Accepted** (build notes on the 2026-12-14 second addendum; nothing in its decisions changes).

1. **The storefront-only QR rule is read, not written** (decision 9). `PaymentMethod::scopeShowableOn()` drops a row with `qr_lifetime_seconds` from every surface but the storefront, inside both `offered()` and `chargeableForChannel()`. No switch, seeder or raw insert can offer a QR method elsewhere (backend AGENTS.md: an invariant lives in the read or the one write path). The Middleware screen greys those switches with "QR: storefront only".
2. **The window has its own endpoint**, `PATCH /api/middleware/payment-methods/{id}/window` (`UpdatePaymentMethodWindowRequest`: 5–120 minutes; QR 60–1800 s and below the window), not the fee request, so saving a fee never touches the window.
3. **`PaymentGatewayFactory::lookup(gateway, ref, payableUntil)`** is the one read of a gateway's answer for a record. It applies `PaymentResponse::expiredAfter()` when the gateway's credentials declare `reportsExpiry()` false. The order reconcile (sweep, `checkPayment`, the admin check), membership's reconcile and resume, and the wallet top-up's resume, cancel and sweep go through it. The settlement recheck and the checkout response's actions still call `getPayment()`: neither acts on an ended payment. Curlec now reports `in_progress` for an authorized payment and never ends one itself.
4. **A record with no `payment_expires_at`** (written before the column, or by a raw insert) is swept at `created_at` + the config value (`HasPaymentWindow::scopePastPaymentWindow()`), beside the backfill. `services.payment.payable_minutes` is now only that fallback and the window of a channel with no row.

### 2026-12-15 second addendum — decision 7's `payment_qr` after the QR ends

By [ADR-154](./ADR-154-multi-region-storefront.md)'s 2026-12-15 addendum, point 3: while the order is still Pending, `payment_qr` stays after the QR ends, with `payload` null, so the status page can say "QR expired" after a reload (decision 8). It is null once the order leaves Pending and for an order with no QR.

### 2026-12-19 addendum — Fiuu takes Touch 'n Go and GrabPay through Seamless, run by our own hand-off script

**Status of this addendum: Accepted** (grilled with the founder Q1–Q11 and D1–D6 in Malay, 2026-12-19; live-probed on the Fiuu account, nothing paid; stress-tested by three reviewers, one per layer, whose top findings were re-checked in code). It reuses every decision of the 2026-12-11 Curlec addendum unless a decision below says otherwise. Curlec stays built and configured; only its wallet rows are switched off.

**Context.**
- **Why Fiuu.** Fiuu (formerly Razer Merchant Services) opens Indonesia and the Philippines to a Malaysian company, but only after 6 months of transaction history counted from the first Fiuu transaction (Fiuu support, 2026-12-17 and 2026-12-18). The motive is starting that clock; fees are close to Curlec's.
- **Account.** Merchant `pekangame`, active since 2026-12-14. Fees exclude SST because Fiuu is SST-exempt: Touch 'n Go 1.5%, GrabPay and Boost 1.4%, ShopeePay 1.3%, DuitNow QR 1.05%, FPX 1% (min RM1.20, max RM2). T+2 MYR settlement. RM2,000 per transaction by default.
- **What Fiuu offers for a no-gateway-page flow.**
  - The hosted page and `/RMS/pay/pekangame/{CHANNEL}.php` both show Fiuu's page with a Pay button: they fail decision 17 of the 2026-12-04 addendum.
  - The Direct Server API needs our PCI DSS AoC (Fiuu, 2026-12-18), which we do not have.
  - Seamless (Fiuu's JavaScript plugin on a registered domain) is the remaining route.
- **Live probes, nothing paid (build-log 2026-12-19).**
  - Seamless is one browser `POST` to `https://www.onlinepayment.com.my/MOLPay/API/seamless/index.php` (`mps*` form fields). Fiuu answers JSON `{"status":true,"gateURL":…,"redirect":…}`, and the plugin only navigates to `gateURL`.
  - The same `POST` from our own few-line script, with no jQuery, no plugin and no device fingerprint, gets the same answer.
  - It needs the **Extended VCode**, `md5(amount + merchantID + orderid + verify_key + currency)`. The basic formula answers P03.
  - A changed amount with the original vcode answers P03.
  - An unregistered origin answers P07. `api.pekangame.space` was accepted while its Website entry was still Pending, with `Referrer-Policy: no-referrer`.
  - Per wallet:
    - Touch 'n Go: `gateURL` on `m.tngdigital.com.my`, TNG's own cashier ("Payment To: LWF GROUP SDN. BHD.").
    - GrabPay: `gateURL` on `partner-api.grab.com` plus a `redirect` object of OAuth parameters, which lands on Grab's login.
    - ShopeePay: `gateURL` on Fiuu's own domain, which shows Fiuu's QR page ("Powered by Fiuu"), on an iPhone too (`app_url: null`).
    - Boost: no `gateURL`, only `queryURL` and `redirect:false`. The plugin does nothing.
  - A second `POST` with the same `orderid` before payment creates a second Fiuu transaction. P09 only stops a second capture of the same `orderid` and amount.
- **Spec (API spec v13.97, 2026-09-25):**
  - Three server calls, each URL sent per request and registered per domain:
    - Return URL, a browser `POST`.
    - Notification URL, `nbcb=2`.
    - Callback URL, `nbcb=1`, for a late status. It must answer the body `CBTOKEN:MPSTATOK`.
  - All are form-encoded. Status `00` is paid, `11` failed, `22` pending.
  - `skey = md5(paydate + merchantID + md5(tranID + orderid + status + merchantID + amount + currency) + appcode + secret_key)`. The secret key is not the verify key.
  - Status requery: `q_by_oid` (7 days, 10/s), `q_by_tid` (180 days).
  - The Settlement Report API (`api.fiuu.com/RMS/API/settlement/report.php`, token `md5(merchantID + verify_key + date)`) lists each batch (net, commission, batch reference, date, bank account) with its transactions and the refund and chargeback records it excludes.
  - The reconciliation API carries `TransactionGatewayFee`. The notification carries no fee.

**Decisions (founder, 2026-12-19).**

*Routing and offer*
1. **Rows.** Fiuu gets a Touch 'n Go and a GrabPay row (`gateway = fiuu`, `category = ewallet`, the same `method_key` as the Curlec and HitPay rows, channel codes keeping their method prefix). Through the one-action switch (Curlec decision 3), they replace Curlec's rows, which stay as the fallback. Curlec's code, credentials and Middleware screen stay. Boost stays on Curlec. ShopeePay is out of this addendum (PRD §16 item 233).
2. **Surfaces:** storefront, every affiliate domain and Membership, never reseller top-up (Curlec decision 2).
3. **Order limit:** RM2,000 on each Fiuu row, through the per-method order limits (2026-12-11 PayLater addendum), so a larger order is never offered a method Fiuu would refuse.

*Payment flow (`FiuuGateway`)*
4. **The browser creates the Fiuu transaction, through our own script.**
   - `createPayment()` makes no call to Fiuu. It computes the Extended VCode server-side and stores a hand-off of a new kind, `seamless`, holding the form fields.
   - The verify key and secret key never leave the server. The page carries only the vcode, which is good for one `orderid` at one amount.
   - Fiuu's plugin is never loaded. If Fiuu ever refuses our script, its plugin is the fallback, on a page outside the API origin.
5. **The `seamless` hand-off page** is served by the existing `/api/payments/handoff/{token}`, in its own branch of `PaymentHandoffController::go()`, which switches on the kind explicitly.
   - The fields sit in a non-executing `<script type="application/json">` block.
   - One inline script, allowed by its hash, `POST`s them and checks the answer: `status === true` and a `gateURL` on an allow-listed host (`m.tngdigital.com.my`, `partner-api.grab.com`). Grab's `redirect` object becomes the query string of its `gateURL`. Then it calls `location.replace()`.
   - Anything else shows a plain "this payment method is unavailable, go back and choose another" with a link to the order status page. Fiuu's error code is logged; nothing is guessed.
   - Its CSP is `default-src 'none'; script-src 'sha256-…'; connect-src https://www.onlinepayment.com.my; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`, with `no-store`, `no-referrer` and `noindex` as today.
   - Only our own hashed markup runs on the API origin, which carries the admin session cookie (Curlec decision 8).
   - The page refuses once the record's `payment_expires_at` has passed and sends the customer to the status page. This rule is for every kind.
6. **`orderid` = our reference** (`order_number` or `subscription_number`), and **`payment_ref` = the same value.** `PaymentEventRouter::matchByKey()` already routes on it, and Fiuu's settlement rows carry it. The 40-character limit is checked at create.
   - Fiuu's `tranID` arrives with the notification. It is kept with the payment's evidence, so a settlement row can match on either key and a re-check older than 7 days can use `q_by_tid`. No `tranID` column is added to `orders`.
7. **Required customer fields.** Checkout sends name, email and the normalised phone. Membership has no phone, so it sends the Middleware contact for payments without a phone (Curlec PR A notes); Fiuu P04 blocks fake numbers. A create missing either fails clearly.
8. **Return.** `returnurl` = the neutral `/api/payments/return/{token}` (Curlec PR A notes). It reads no body and answers 303 to the brand's order status or Membership page. Fiuu's Cancel URL points at the same route.
9. **Status (adapter only):**
   - `00` → Paid. `11` → Failed only once the payment window has passed. `22`, or "no such order yet" from `q_by_oid`, → Pending.
   - A browser that never reached Fiuu leaves no Fiuu transaction. That must read Pending, never a failed lookup, so the window ends it and every held voucher, member quota, promo or Night Market card comes back.
   - `reportsExpiry()` is false. `PaymentGatewayFactory::lookup()` ends a Pending attempt at its window (2026-12-15 addendum, point 3).
   - A late `00` after that takes the existing Paid-after-Failed → NeedsReview path.
   - `getPayment()` always returns the stored hand-off as its action, whatever Fiuu says. The checkout response calls it before Fiuu has heard of the payment.
10. **A second Paid with a different transaction id raises the unmatched-payment alert, for every gateway.** Two tabs, or a reload, can make two Fiuu transactions for one order, and today a second Paid is "already processed" in silence. The router compares the incoming transaction id with the one already applied.
11. **No cancel** (2026-12-04 decision 9): `cancelPayment()` reports failure. Fiuu's "Void Pending Non-Cash API" is checked at build time; if it voids a pending wallet transaction, it is used so holds return early (ADR-135).
12. **Amounts:** integer sen. One shared `Money::minor(string)` turns `"1.10"` into 110 for Fiuu, HitPay and `CurlecPayoutSource`, replacing two private copies. MYR only; any other currency is an amount mismatch.

*Webhook*
13. **`POST /api/webhooks/fiuu`, through the shared controller and `PaymentEventRouter`**, for both the notification and the callback.
    - The controller reads a form body when the request is not JSON, which is one gateway-neutral line. Without it every Fiuu notification would parse as empty and be dropped.
    - `skey` is checked from the posted strings as sent, never re-formatted.
    - Acts on Paid only; the poll (`q_by_oid`) does the rest.
14. **A gateway may shape its acknowledgement.** The controller returns a `Response`, and `PaymentGatewayCredentials` gains an optional acknowledgement hook that passes today's JSON through by default. Fiuu answers `CBTOKEN:MPSTATOK` to `nbcb=1`. The `treq=1` back-post IPN is not used.
15. **Fiuu declares that it may disable its webhook after failures** (Curlec decision 14). Once `skey` is valid, "no matching record" and "amount mismatch" answer 2xx and raise the existing alert. Only a bad `skey` answers 401. Fiuu's own retry rule was asked on 2026-12-19; the answer can only make this stricter, never looser.

*Money and books*
16. **Fee:** the panel rate per row (1.5 for Touch 'n Go, 1.4 for GrabPay; no SST). `feeRounding()` declares Up until the first settlement's real fees show Fiuu's rule; correcting it is one line (the #1056 gap). The notification carries no fee. Until the settlement is read, an order's gateway fee is null, as for Curlec. The difference to what the customer paid is payment-processing gain in the settlement's month (ADR-083 decision 7, as revised by the 2026-12-10 addendum).
17. **Settlement (`FiuuPayoutSource`, PR B)** follows Curlec decision 17:
    - one batch (`BatchReferenceNumber`) is a payout;
    - its rows come from the Settlement Report API;
    - the fee is the row's, falling back to the reconciliation API's `TransactionGatewayFee`;
    - rows match on `orderid`, falling back to `tranID`;
    - a refund or chargeback record makes the payout unrecordable, which blocks the close.
    - Its date is proven against the first 2–3 batches reaching Maybank.
18. **Go-live in December** (founder, D3). Touch 'n Go has orders every day, so 2–3 settlements arrive within days. The general close guard (Curlec decision 19) blocks the December close until PR B can read Fiuu's settlements, so a late PR B delays the close and never books wrong numbers.
19. **Curlec's credentials stay until its last settlement is recorded.** Removing them early makes its payout source unconfigured, which blocks the close.

*Operations*
20. **Middleware:** Merchant ID, Verify Key and Secret Key, encrypted, with `.env` fallback.
    - The Test checks that the keys are present and that `q_by_oid` answers with them. A server cannot create a Seamless transaction.
    - A second button opens a real RM1 Touch 'n Go hand-off in a new tab, for an eye check without paying.
21. **Fiuu's portal:** `api.pekangame.space` is registered as Website (Pending, asked 2026-12-19) and as Return, Notify, Callback and Cancel URL (all allowed). Affiliate domains need no entry: Fiuu only ever sees the API domain. `pekangame.com` stays registered; `127.0.0.1.nip.io` is revoked.
22. **Hygiene.**
    - `fiuu` is a gateway key with its own adapter folder, guarded by `NoChipLiteralOutsideItsAdapterTest`.
    - Under `APP_ENV=e2e` it binds the fake gateway.
    - `backend/AGENTS.md` (checked by `check-docs.mjs`), `foundation-security.md` §5 (`skey`, the hand-off script, its CSP) and PRD §15 name it.
23. **Go live as Curlec did** (Curlec decision 23).
    - Ship off.
    - Once Fiuu allows the Website entry, the founder makes one real Touch 'n Go payment, followed end to end: notification, Paid, the return, the status page, then the settlement.
    - Then the one-action switch moves Touch 'n Go and GrabPay to Fiuu.
    - The questions sent to Fiuu on 2026-12-19 (Website approval, ShopeePay Jump App, Boost on Seamless, FX markup, whether the 6 months count from any channel, fee rounding, notification retries) do not block, except the Website approval.

**Build notes (PR A, 2026-12-19).** Found while building; each keeps a decision's intent.
- **Touch 'n Go on a phone goes through Fiuu's intermediate page** (decision 5). For a phone browser Fiuu answers Touch 'n Go with a `gateURL` on `pay.fiuu.com/RMS/tng/intermediate_eTNG-EWALLET.php` and a `redirect` object to be `POST`ed there; on a computer it answers TNG's cashier directly. Fiuu's own plugin does the same (read from its unpacked source; it `POST`s the object for every channel but a short GET list that includes GrabPay). That page shows "Do not close or refresh", a countdown and "Open Touch 'N Go App" ("Powered by Fiuu"), and opens TNG's own landing page in a new tab. A page cannot change the browser identity it sends, so this is the phone flow. The allow-list is therefore host and path (`m.tngdigital.com.my/`, `partner-api.grab.com/`, `pay.fiuu.com/RMS/tng/`), never all of `pay.fiuu.com`, so Fiuu's other pages (the ShopeePay QR page, the hosted page) still fail to the fallback. The page's `form-action` is the allow-listed hosts. Decision 23's real payment is made on an iPhone, since Safari may block the new tab; the page's button is the way through then.
- **The transaction id has its own column** (decisions 6 and 10): `payment_transaction_id` on `orders` and `membership_checkout_attempts`, plain and nullable (backend gotcha 10). Decision 10 needs the applied id to compare with, and no evidence row exists at Paid time. The router claims it with one conditional update, so two racing answers leave one owner and one alert. Fiuu (`tranID`) and Curlec (the payment id, since one Curlec order can carry several payment attempts) send it; CHIP and HitPay, whose record is paid once by design, send none. Only the webhook claims; a Paid applied by the poll is claimed when its own webhook arrives.
- **Order ids are at most 32 characters**, not 40: the status queries take 32 (`MS-` + 10 and `PG-` + 12 fit).
- **No cancel** (decision 11): Fiuu's Void Pending Non-Cash API is for orders made by its Direct Server API.
- **Go-live does not wait for the Website approval** (founder, 2026-12-19, revising decision 23). Fiuu already accepts `api.pekangame.space` while its entry is Pending, and the Return, Notify, Callback and Cancel URLs are allowed. If Fiuu later refuses the domain, the hand-off shows its fallback and the one-action switch returns the wallets to Curlec. The first real payment is a real order on an iPhone, watched end to end.
- **The Middleware Test** makes a status query for a made-up order: "not found" proves the Merchant ID and Verify Key. Fiuu's status API answers with the Verify Key, so the Secret Key is proven only by the first signed notification.

**Build order.**
- **PR A:** decisions 1–16 and 18–23: adapter, `seamless` hand-off, the form-body and acknowledgement changes to the shared controller, the second-Paid alert, `Money::minor`, the rows, Middleware, docs. Test-first for vcode, status, `skey`, a mismatched amount that never delivers, the keys never appearing in a hand-off response, and the webhook answers.
- **PR B:** `FiuuPayoutSource` (decision 17), after 2–3 real settlements and before the December close.

**Rationale.**
- It is the only way Fiuu offers to reach the wallet with no Fiuu page and no PCI scope. It is proven on the live account for the two wallets it covers.
- Our own script on the existing hand-off keeps three rules intact: no third-party script, no gateway page, and nothing but our markup on the admin cookie's origin. Fiuu's plugin would need `'unsafe-eval'`, a new origin, and a registration for every affiliate domain.
- The stress test found that the seams the HitPay and Curlec builds made gateway-neutral take Fiuu unchanged: router, outcome service, `lookup()`, close guard, webhook-silence watch, labels and pack.
- It also found three places where a literal reuse would have gone wrong silently: a form-encoded webhook read as empty, a callback never acknowledged, and a browser that never reached Fiuu left Pending forever with its holds. One new general rule came out of it: alert on a second Paid.

**Consequence to track.**
- The endpoint our script calls is the plugin's, not a documented API. If Fiuu changes its answer, the hand-off fails loudly and the one-action switch returns the wallets to Curlec. Fiuu was not asked about the script (founder, Q8).
- Fiuu's answers: Website approval, ShopeePay Jump App (item 233), Boost on Seamless, the FX markup, whether the 6 months count from any channel, fee rounding, notification retries.
- The first real payment and the first 2–3 settlements: the fee against the panel rate, the rounding rule, and the batch date against Maybank.
- Cross-border channels (Indonesia, the Philippines, Singapore) need their own addendum once Fiuu reviews the account after 6 months.

### 2026-12-24 addendum — Touch 'n Go goes back to Curlec until Fiuu settles; DuitNow QR stays on CHIP's page

**Context.**
- Fiuu took 71 paid Touch 'n Go orders from 2026-12-19 to 23 (RM2,644.14). Its term is T+2 and nothing has been settled; its Settlement Report API answers "No records found". The founder suspects the RM10,000 cap that banks put on DuitNow and instant transfers on 2026-12-19. That is unconfirmed: our payouts are far below it, and IBG is not capped.
- Curlec's six settlements recorded since 2026-12-15 each reached us about two working days after the payments, the ones of 2026-12-21 and 22, after the cap began, included.
- PRD §16 item 225 asked whether CHIP can return the DuitNow QR itself. Its API reference and its DuitNow QR direct-post page give only `checkout_url`; `?preferred=dnqr` skips the method list but the QR is still CHIP's page.

**Decision (founder, 2026-12-24).**
1. **Curlec takes Touch 'n Go again** (`tng_b` on, `tng_f` off), so no more money waits at Fiuu, and its payouts are watched for a delay. Fiuu's rows stay built. This revises the 2026-12-19 addendum's choice of gateway, not its design.
2. **Fiuu is not switched on again before it has settled what it holds** and given a written reason. PR B still needs 2–3 real settlements, and the close guard (decision 18) holds the December close until they can be read.
3. **DuitNow QR stays on CHIP's page.** CHIP's documented API does not return the QR, and the founder leaves it as it is rather than ask CHIP further (item 225 closed). We do not read the QR out of CHIP's page: a change on their side would silently break our largest method, and it risks the account.

**Rationale.** DuitNow QR on CHIP is the cheapest (1%) and fails less often than FPX (22% against 31% of attempts since 2026-11-24), so nothing shows its page loses customers. Moving it to HitPay costs 0.2 points more; Curlec returns QR data but has not enabled the method for us.

**Consequence to track.** Fiuu's answer and first settlement; the December close; each Curlec payout against two working days.

### 2026-12-29 addendum — a customer does not cancel a payment or change its method; they start a new order

**Context.** Decision 29 of the first 2026-12-04 addendum left customer cancel and change of method to a backlog item (PRD §16 item 213), and decision 14 of the 2026-12-11 PayLater addendum accepted a held voucher "until item 213". The storefront has no cancel button. An expired QR offers "Get a new QR" and a failed payment offers "Try Again"; both start a new order.

**Decision (founder, 2026-12-29).** It will not be built. The flow today is enough. This closes item 213 and settles both decisions above: no later change of method is planned.

**Accepted limit.** A voucher, promo code or Night Market card held by an unpaid order comes back only when that payment is final: it failed, or its payable window ended. One exception stands (ADR-118 V8): a customer who checks out again with the same promo code and the same email, phone and player account has the old checkout cancelled first, where the gateway confirms the cancel (CHIP). HitPay, Curlec and Fiuu never cancel early.

**Rationale.** A cancel races a payment that may already be on its way, and most gateways here cannot confirm one. A new order needs none of that.

**Consequence to track.** None.

### 2026-12-29 addendum — a settlement across a month end can be accepted, and a payment settled twice is not a match

**Status of this addendum:** Accepted by the founder (2026-12-29). Revises the 2026-12-10 addendum's decision 8.

**Context.** The Accounting gap analysis ([ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) second 2026-12-29 addendum) reproduced two faults, neither yet seen in production. (a) A settlement dated 28 September to 5 October, recorded after September closed, could not be accepted because its first day is in a closed month, while October would not close until it was. (b) One order settled twice read `matched` both times: the bank had the money, and nothing said whose it was.

**Decision.**
1. **An Accept, and its undo, belong to the settlement's last month.** Both ask whether `date_to` is in an open month. The close's own rule is unchanged: a month waits for every unaccepted difference whose dates touch it, so September still cannot close over one. An Accept moves no money; the rows' own guard (a row settled in a closed month is refused) stands.
2. **A record settled more than once is a difference.** A settlement holding a row whose order, membership or top-up already has another settled row is a `variance`, also when both rows are in one file. The page tags the row "settled twice". The row keeps its match, so it is never counted as profit; the extra money shows as an unexplained difference until it is returned.

**Rejected.** Making the month close look only at `date_to`: September could then close over rows of its own that nobody had looked at. Treating the second row as unmatched: its whole amount would become a gain. An automatic refund: no refund is made from a gateway in code (ADR-004).
