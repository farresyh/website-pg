# PRODUCT REQUIREMENTS DOCUMENT (PRD)

## Game Top-Up Reseller Platform

**STATUS: LIVING DOCUMENT** (originally DRAFT FINAL v0.3, hardened 2026-07-23; the current build state is §14–15)

| | |
| --- | --- |
| **Product Name** | Game Top-Up Reseller Platform |
| **Document Version** | Living document — originally v0.3 (Security & Financial-Integrity Hardening Pass, 2026-07-23) |
| **Prepared by** | Bubududu (System Analysis) — original v0.2 |
| **Reviewed & Hardened by** | Founder + Claude, foundation audit session, 2026-07-23 |
| **Related Documents** | [`adr.md`](./adr.md) — foundation decision log (the *why*); [`foundation-security.md`](./foundation-security.md) — security/financial-integrity checklist (the *guardrails*); [`legacy-reference-notes.md`](./legacy-reference-notes.md) — legacy system walkthrough (admin.keroxshop.com, manage.keroxshop.com), UI/UX reference only, never a source of project facts; supplier API research (Gamevion, MLBB-validator sample store) |

> Foundation decisions (payment gateway, ledger model, tenant strategy, refund policy, frontend stack, etc.) are recorded with full rationale in **[`adr.md`](./adr.md)**, not duplicated here. This document assumes those decisions and specifies the product built on top of them.

---

# 1. Product Overview

Game top-up reseller platforms currently exist as fragmented systems with separate admin panels (business operations) and supplier middleware (technical integration). These systems are tightly coupled to specific suppliers and lack modularity, scalability, and proper separation of concerns. Pain points include manual price syncing, lack of automated supplier failover, no clear audit trails, and difficulty onboarding new resellers.

The proposed system is a **greenfield multi-tenant-ready game top-up platform** built with modular architecture. It comprises four main layers: **(1) Supplier Middleware** — technical layer that handles all supplier API communication (product matching, price sync, player validation where available, order delivery, response normalization); **(2) Core API / Admin Backend** — business logic layer managing games, packages, pricing rules, resellers, orders, and payouts on a ledger-based financial model; **(3) Admin Panel** — web SPA for super admins to oversee operations; and **(4) Storefront** — customer-facing app, operated by the platform owner in MVP, with branded Affiliate storefronts on the same schema (live, ADR-056..061).

**MVP framing:** build and prove the platform as a single-owner operation first (all profit, all risk, one storefront) on top of a tenant-ready schema. Onboard real third-party resellers — with their own markup and ledger-settled withdrawal (manual bank transfer, no xenPlatform) — once the core money-handling logic (pricing, ledger, order lifecycle, fraud controls) has been validated in production with real transactions. That phase is live: Affiliate (whitelabel) and Reseller (prepaid wallet) channels both run in production (ADR-056..061, 072..076).

---

# 2. Goals & Objectives

- **Centralize game credit operations** — single platform handling supplier integration, order processing, and financial reporting.
- **Automate supplier price synchronization** — eliminate manual price updates with scheduled sync, automatic resale once a supplier lists a package again, and exchange rate management.
- **Provide transparent multi-tier pricing, computed server-side only** — cost price (from supplier), system markup, and affiliate markup ([ADR-056](./adr/ADR-056-reseller-wholesale-pricing-subscription-tiers.md)/[ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md)), recomputed at order time from stored config — never trusted from client input.
- **Reduce order failures** — real-time supplier balance monitoring, automated retry on failure, circuit-breaking on repeated supplier failure, and clear escalation workflows for stuck orders.
- **Protect customer money and supplier balance from manipulation** — every requirement in this document that touches price, balance, or delivery must be read with the assumption that a hostile actor will try to exploit it.
- **Deliver actionable business intelligence** — live dashboards, conversion funnel analysis, and drill-down reports.
- **(Live) Enable rapid partner onboarding** — branded storefronts with custom domains; the platform collects all retail into one company account and the ledger splits it (no xenPlatform — [ADR-059](./adr/ADR-059-reseller-portal.md)). Affiliate payout: the platform opens one withdrawal ticket per affiliate on the 1st and the admin transfers it by the 7th (WTH-6, [ADR-132](./adr/ADR-132-affiliate-monthly-auto-payout.md)).

---

# 3. Users & Roles

- **Super Admin :** Full system access — manages games, packages, suppliers, admin users, all orders, withdrawals, vouchers, blacklist, settings, and developer tools. Only role that can approve withdrawals above the maker-checker threshold, and the only role that can create a voucher above its own threshold (see WTH-5, VCH-6 — these are no longer the same mechanism, see VCH-6's own row for why).
- **Admin :** Operational access — manages orders, reports, reviews, withdrawals (below threshold), vouchers (below threshold), and customer analytics. Cannot modify system settings, supplier credentials, or blacklist rules.
- **Affiliate (live, renamed from "Reseller" by ADR-072):** Owns a branded storefront with custom domain. Sets own markup within limits, manages own orders, views own reports and analytics, and is paid out monthly: the platform opens one withdrawal ticket per affiliate on the 1st, settled against the ledger by manual bank transfer (WTH-1..6, ADR-132 — no xenPlatform).
- **Reseller (live, ADR-072):** Prepaid-wallet account (shown to resellers as "Purchase Balance", ADR-131), not a storefront owner. Places wholesale orders against a deposited balance through the portal, the REST API (ADR-074) or the WhatsApp bot (ADR-075). Never withdraws: the only money it receives is a refund or a rebate, both credited to Purchase Balance (§13 "`Reseller` (wallet)").
- **Customer :** End user who browses games, purchases top-up credits, provides player ID, and leaves reviews after purchase.

---

# 4. Scope

## 4.1 In Scope (MVP)

- Supplier Middleware — product matching, price sync, player validation **where supplier/game supports it**, order creation with idempotency, response normalization (Adapter layer), request logging, reconciliation polling.
- Admin Panel — dashboard, games & packages management, supplier management, orders management, reports, withdrawals (ledger-based), vouchers, reviews, backups, settings, profile, developer tools, **blacklist management**.
- Fraud & Integrity Controls — internal blacklist, webhook/callback signature verification where supported, idempotent order creation, maker-checker on large withdrawals/vouchers, checkout rate limiting.
- Customer Analytics — segmentation, spending patterns, repeat rate analysis.
- Storefront — single platform-owner-operated game catalog, top-up checkout, order tracking, reviews. Every Affiliate brand is `Host`-resolved on the same catalog (ADR-060).

## 4.2 Out of Scope / Future Phases (Phase 2+)

- ~~Reseller self-service onboarding, branded storefronts, custom domains, reseller theme system.~~ **All shipped** — onboarding/storefronts/domains via ADR-056..061 + ADR-078 (§15's Affiliates row); the theme system shipped as a **curated fixed-preset picker** (ADR-081, 2026-09-09 — colour tokens only; the THM-1/3/4 custom-colour/permissions/bulk-assign system is dropped, not deferred).
- ~~Xendit xenPlatform sub-account fund-splitting~~ — dropped, not deferred (ADR-059). The ledger does the split; affiliate payout is a bank transfer of the monthly ticket (WTH-6, ADR-132).
- ~~The API / H2H "pull supply" channel + prepaid deposit wallet + top-up flow~~ — **shipped as the `Reseller` (prepaid wallet) system** (ADR-072..076: wallet + REST API keys + WhatsApp bot).
- Mobile native apps, loyalty/rewards program, affiliate marketing module, cross-affiliate inventory sharing. (The automated customer-support assistant moved into scope as ADR-136.)
- Automated refund decisions for **retail** orders — a failed retail order's voucher or retry is an admin decision (ADR-004). A failed **wallet** order is refunded automatically since [ADR-139](./adr/ADR-139-reseller-milestone-rebate.md) (decisions 26–29, a one-minute sweep through `OrderSettlementService::settle()`); a partially delivered one stays an admin decision. ~~Automated reactivation decisions~~ — **shipped**: a package off at supplier resells by itself at the first sync that sees it sellable ([ADR-147](./adr/ADR-147-supplier-cutoff-and-price-sync-revamp.md), which superseded ADR-100's auto-approver) plus the two 2026-09-24 addenda that made a dependent combo's own reactivation cascade automatically too (ADR-094 for single-package reactivation call sites, ADR-046 for the supplier bulk toggle).

---

# 5. Assumptions & Constraints

- **Technology stack**: Laravel REST API for backend (proven pattern from legacy system). Frontends are a **unified Next.js (React) stack** (ADR-009, superseding the earlier Vue/Next split in ADR-008) for admin, storefront and the partner portal, plus an Astro public API docs site (ADR-084): **Admin Panel = Next.js in client-rendered/SPA mode** — calls the Laravel API directly from the browser with a Sanctum cookie session (ADR-121), no SSR needed behind auth. **Storefront = Next.js**, using SSR/React Server Components where it genuinely benefits SEO-relevant public pages (§6.16).
- **Database** assumed to be relational (MySQL/PostgreSQL). All data models in Chapter 8 reflect this assumption, including the ledger table.
- **Hosting:** the backend runs on a Laravel Forge-managed DigitalOcean droplet behind Cloudflare, and the four frontends on Vercel (ADR-066, ADR-114).
- **Multi-tenant architecture**: schema tenant-aware (`affiliate_id`, `reseller_id` before ADR-072) from day 1 per ADR-003; the ORM global scope it promised was actually built in [ADR-057](./adr/ADR-057-tenant-isolation-mechanism.md) (2026-08-30). Every storefront — ours and third-party — is an `Affiliate` row ([ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md), superseding ADR-013's platform-owner special-case).
- **Supplier APIs**: assumed RESTful/JSON, but **must not be assumed to have a uniform response shape, auth style, or validation capability.** Confirmed by direct research (Gamevion API, MLBB-validator sample store) that these vary per supplier and even per game. All supplier calls go through a normalizing Adapter layer (see 6.21) — no business logic touches raw supplier response shapes.
- **Payment gateways: CHIP, Curlec and HitPay, chosen per payment method** ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md), 2026-12-04 addendum: every gateway plugs in per method through `PaymentGatewayFactory`; Xendit was deleted by its 2026-09-01 addendum). CHIP takes FPX and DuitNow QR; Curlec takes Touch 'n Go and GrabPay (since 2026-12-11; Boost built, off; §16 item 220); HitPay has the same two wallets, off, as the fallback; Fiuu has them too, built and off until its first real payment (§16 item 232). Switching a method on turns its other gateway's row off in the same step. Which methods are switched on: §14. One company account per gateway; the platform collects 100% of every payment (including affiliate storefronts) and the ledger does the split. A branded affiliate domain takes no CHIP payment until an admin approves it (ADR-131 decisions 19–21, CHIP's condition 5). **xenPlatform dropped entirely** — not deferred ([ADR-059](./adr/ADR-059-reseller-portal.md) decision 6, superseding ADR-001's addendum).
- **Currency** assumed MYR as base, with dynamic exchange rate support for foreign-currency suppliers.
- **Auth** Role middleware on the backend — frontend routing is convenience, not security. Admins use a Sanctum cookie session with opt-in MFA (AUTH-7, ADR-121); affiliate/reseller-portal users use bearer tokens.
- **Refund policy**: no cash refunds (ADR-004). On 2026-10-22 the published Refund Policy (`/refund-policy`) was worded to offer a refund to the original payment method, for CHIP's merchant review; the founder withdrew that on 2026-11-01 (ADR-004 addendum): a failed storefront order resolves by retry-delivery or voucher only. The published text was changed to voucher-only on 2026-11-01 (§16 item 129, closed).
- **Balance/financials**: ledger-based (ADR-002). No entity may expose or rely on a directly-mutated `balance` column as the source of truth.

---

# 6. Functional Requirements

## 6.1 System — Authentication & Authorization

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **AUTH-1** | System provides login page for Super Admin and Admin with email + password | **MVP** |
| **AUTH-2** | System supports Sanctum authentication with role-based middleware on the backend: a cookie session with CSRF for the admin (ADR-121), bearer tokens for the partner portal, API keys for the Reseller API | **MVP** |
| **AUTH-3** | System provides role-based route guards on the frontend | **MVP** |
| **AUTH-4** | Super Admin can manage admin users (create, edit, activate, deactivate) | **MVP** |
| **AUTH-5** | Super Admin can manage API keys for system integration | **Phase 2** |
| **AUTH-6** | System displays profile page with edit personal info and change password | **MVP** |
| **AUTH-7** | Admin MFA (TOTP), opt-in per account (set by an admin in Admin Users); without it, the dangerous actions are refused (CHIP credentials, supplier credentials, manual reseller wallet credit, withdrawal approval, admin account changes; plus revealing or replacing a customer's game login and the Customer Login Policy, ADR-124), and with it they ask for a fresh code | **MVP** (ADR-121) |

## 6.2 Admin — Dashboard

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **DASH-1** | One period filter for the page (Today, Last 7 days, Last 30 days, Custom; always opens on Today) drives KPI cards for Sales, Owner profit, Orders and Margin. Each is compared with the previous period up to the same time, with a summary sentence above them. Figures come from `/reports/*` (ADR-104 2026-10-15) | **MVP** |
| **DASH-2** | Status strip ("N need action" or "All systems OK"): each item links to its screen. System details shows supplier status, balances and drift, OpenWA sessions, scheduled tasks, stuck orders, pending payments, queue, and reseller wallets vs supplier balance | **MVP** |
| **DASH-3** | Sales trend (daily sales and owner profit; the last 14 days for a period under 7 days) and sales by channel (Own brand / Reseller wallet / External affiliate) | **MVP** |
| **DASH-4** | Top 5 games by paid sales, each with its change vs the previous period | **MVP** |
| **DASH-5** | Busy hours: paid orders per hour of day, summed over the period, with the peak window named. Highlights: best day (with an all-time-record mark), top reseller, biggest order | **MVP** |
| **DASH-6** | The status strip and System details refresh every 60 seconds; period figures refresh on a period change or Refresh | **Important** |

## 6.3 Admin — Games & Packages Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **GAME-1** | System displays game list in card layout: image, name, category badge, status badge, package count | **MVP** |
| **GAME-2** | System provides game filters: All/Active/Inactive/Not Found at Supplier, plus search by name or supplier ID | **MVP** |
| **GAME-3** | Admin can edit game: name, slug, category, image, supplier mappings, validation rules, SEO fields | **MVP** |
| **GAME-4** | Admin can activate/deactivate game | **MVP** |
| **GAME-5** | Admin can delete game with confirmation | **MVP** |
| **GAME-6** | Admin can reorder games via drag-and-drop | **Important** |
| **GAME-7** | Admin can manage packages per game: add, edit, delete — each package has name, `markup_percent` (admin-set input; `standard_selling_price` is computed and stored from it, never typed directly — revised 2026-07-25, matches the legacy reference system's own Markup %/Base Price pattern; renamed from `reseller_cost_price` 2026-08-29, [ADR-027](./adr/ADR-027-vip-membership.md) — it was never actually reseller-specific), `cost_price` (supplier wholesale, sourced from supplier sync for API suppliers; agreed cost edited and audited by admin for manual packages per ADR-125), supplier reference | **MVP** |
| **GAME-8** | System displays platform profit margin per package (`standard_selling_price − cost_price`) — this is the platform's own margin, not the final customer-facing selling price (see §8 Package/Order for the full 3-tier breakdown) | **MVP** |
| **GAME-9** | Admin can sync input fields (pull field schema from supplier) per game or bulk | **MVP** |
| **GAME-10** | Admin can sync prices (pull latest pricing from supplier) per game or bulk | **MVP** |
| **GAME-11** | Admin can perform bulk price update (apply system markup to all packages) | **Important** |
| ~~**GAME-12**~~ | ~~Each supplier mapping on a Game stores its own `supports_validation` flag~~ — **❌ Dropped, 2026-09-13.** Neither supplier integrated then (Gamevion, Digiflazz) exposed player-validation via its own API — both `validatePlayer()` unconditionally throw `ValidationNotSupportedException` (ADR-005's own "validation happens implicitly at order time"), and no code path anywhere ever read the flag this row described. Not a capability to build an admin toggle for. Gamevion's v2 API (ADR-137) has `/api/validate`, unused because the adapter interface carries no game code; player validation is supplier-independent (MID-8). | — |

## 6.4 Admin — Price Sync Center

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **SYNC-1** | System displays stats: total games, active packages, packages off at supplier, held price changes, last sync status & timestamp | **MVP** |
| **SYNC-2** | System displays last sync details: games total/success/failed, packages created/updated/deactivated, duration | **MVP** |
| **SYNC-3** | System displays currency exchange rate with history and manual refresh | **MVP** |
| **SYNC-4** | Admin can trigger Sync All Prices Now (full sync from all suppliers) | **MVP** |
| **SYNC-5** | Admin can review packages **off at supplier**: package, game, reason, time off, the supplier's status and cutoff, with Dismiss to keep one off. A package resells by itself at the first sync that sees it active again, so there is no Approve (ADR-147, replacing ADR-100's Pending Reactivation queue; §7.3) | **MVP** |
| **SYNC-6** | Admin can bulk dismiss packages off at supplier (bulk approve retired with the queue, ADR-147) | **MVP** |

## 6.5 Admin — Supplier Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **SUPP-1** | System displays supplier cards with logo, connection status, balance display, refresh balance button | **MVP** |
| **SUPP-2** | System displays supplier game catalog: list of available games from supplier APIs with product ID per supplier | **MVP** |
| **SUPP-3** | Admin can add game from supplier catalog to local games list | **MVP** |
| **SUPP-4** | Admin can search games in supplier catalog | **MVP** |
| **SUPP-5** | Supplier credentials (`api_config`) are encrypted at rest, never returned in full via any API response or shown unmasked in Developer Tools | **MVP** |

## 6.6 Admin — Image Gallery

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **IMG-1** | System provides image upload (drag-drop or file picker) for game assets | **MVP** |
| **IMG-2** | System displays grid/list view with search, preview, copy URL, and delete | **MVP** |

## 6.7 Admin — Affiliates Management (Phase 2)

**Renamed from "Resellers" to "Affiliates" — ADR-072 PR-A, 2026-09-04, zero behaviour change.** `Reseller`/`resellers` (this whitelabel-storefront-partner entity — branding, custom domain, subscription tiers, earnings ledger, portal login) is now `Affiliate`/`affiliates`, vacating the `Reseller` name for a new prepaid-wallet entity (ADR-073..075, later PRs). Every ID below (`RES-1..6`) keeps its historical numbering — only the entity name changed.

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **RES-1** | System displays affiliate table: business name, contact, markup %, active tier + subscription status, earnings balance, orders count, domains, status, actions | ADR-058 58b |
| **RES-2** | Admin can add affiliate with business info, markup % + max markup %, domains, an initial wholesale tier, the first portal user (set-password invite), and an **"Our own brand" flag** (`is_owned`, ADR-061) — when set, the brand has no markup and no wholesale tier (markup forced 0 and a tier refused, ADR-061 2026-10-30 addendum) and a per-brand consumer-Membership toggle is shown. **No xenPlatform sub-account** — dropped entirely (ADR-059 decision 6); all money lands in the one company CHIP account | ADR-058 58b; `is_owned` + Membership toggle ADR-061 |
| **RES-3** | Admin can edit affiliate details + change tier (writes an `affiliate_tier_changes` audit row; refused for an owned brand) and every markup change (an `affiliate_markup_changes` row); can toggle `is_owned` / per-brand `membership_enabled` (ADR-061) | ADR-058 58b; flags ADR-061 |
| **RES-4** | Admin can impersonate affiliate — mints a short-lived `affiliate`-guard Sanctum token scoped with an `impersonate` ability, audited in `affiliate_impersonation_sessions` (real admin identity, portal identity, token id, IP, start/end). The persistent "impersonating" banner is the portal's job (ADR-059 59c, `reseller/src/components/ImpersonationBanner.tsx`). 58b owns the mint/end endpoints, the audit table, and auto-ends sessions on affiliate deactivate/delete | backend + admin UI ADR-058 58b; portal entry + banner ADR-059 59c |
| **RES-5** | Admin can activate/deactivate affiliate (deactivate ends any live impersonation; ADR-060 storefront 503 + Cloudflare suspend is ADR-060) | ADR-058 58b |
| **RES-6** | Admin can delete affiliate — **soft-delete only**, blocked unless earnings balance = 0 and no pending/approved withdrawal; the **`is_primary`** row cannot be deleted (ADR-061 — was "platform-owner row") | ADR-058 58b; `is_primary` guard ADR-061 |

**Since ADR-061** every storefront is an `Affiliate`, told apart by `is_owned` / `is_primary`, and consumer Membership is per-brand. The admin screens are `/admin/affiliates` (`/admin/resellers` is the wallet Reseller screen since ADR-072 PR-A), and the portal app keeps its `reseller/` name on purpose (ADR-072 decision 3). The branded `Host`-resolved storefront, per-brand pricing and ledger split, custom domains and the portal Storefront screen are ADR-060. Build and live status: §15's Affiliates row.

## 6.8 Admin — Orders Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **ORD-1** | System displays order table: order #, customer, game, package, price, fee, profit, status, delivery status, date | **MVP** |
| **ORD-2** | System provides status filters: Need Action, Processing, Completed, Today, All | **MVP** |
| **ORD-3** | System provides advanced filters: Needs Resolution, Pending Delivery, Failed Delivery, date range, game | **MVP** |
| **ORD-4** | System provides pagination with configurable per-page (10/25/50/100) | **MVP** |
| **ORD-5** | Admin can export orders to CSV and Excel | **MVP** |
| **ORD-6** | Admin can view order details: customer info, game/package, payment info, delivery attempts, supplier responses, status history timeline | **MVP** |
| **ORD-7** | Admin can resolve an order via retry-delivery or voucher issuance only — never a refund to the original payment method (ADR-004). A Super Admin may pay a failed order's voucher balance out by bank transfer, which closes the voucher (ADR-004 2026-11-12 addendum) | **MVP** |
| **ORD-8** | Every order generates a unique `reference_number` **before** the first supplier API call, and this same reference is reused on any retry of that same order — never regenerated | **MVP** |
| **ORD-9** | Every monetary field (`cost_price`, `standard_selling_price`, `selling_price`, `transaction_fee`, `final_amount`, `platform_profit`, `affiliate_profit`) is always computed server-side at order-creation time from stored Package/Affiliate/Settings config, then snapshotted onto the Order — the system never accepts a client-submitted value for any of these fields. `transaction_fee` is computed on `selling_price − voucher_discount` (fee is charged on the post-voucher amount, not the original selling price). Renamed from `reseller_cost_price` 2026-08-29 ([ADR-027](./adr/ADR-027-vip-membership.md)) — the field is the platform owner's own guest/standard price, never reseller-specific; a real affiliate's own wholesale price comes from `affiliate_membership_tiers` instead (`PricingService::calculateForAffiliate()`, [ADR-056](./adr/ADR-056-reseller-wholesale-pricing-subscription-tiers.md); live in checkout via [ADR-060](./adr/ADR-060-multi-tenant-branded-storefront-custom-domain.md)) | **MVP** |
| **ORD-10** | A scheduled reconciliation job polls supplier `check-status`-equivalent endpoints for any order left in an ambiguous/pending state beyond a threshold — the system never relies solely on a supplier webhook/callback for final order state | **MVP** |
| **ORD-11** | `delivery_status` may only transition out of `not_started` (i.e. a supplier order-creation call may only be attempted) when `payment_status == paid`. This guard applies to every delivery attempt, including retries — never just the first one. Enforced in code (not just process/UI), since this is the single most direct path to giving away free game credits without confirmed payment | **MVP** |

## 6.9 Admin — Reports

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **RPT-1** | System displays live stats: total sales, orders count, owner profit, margin %, latest order with time ago | **MVP** |
| **RPT-2** | System displays a sales and profit trend chart that follows the page's date-range filter (ADR-088). ADR-104's 2026-10-08 addendum adds Daily/Weekly/Monthly buckets and makes "All time" span real history | **MVP** |
| **RPT-3** | System provides one date-range filter (presets + custom, ADR-088), an affiliate filter, and export (CSV/PDF) | **Important** |
| **RPT-4** | Reports redesign (ADR-104 2026-10-08 addendum): Paid sales with a Bridge to Accounting, Failed & compensated + outstanding store credit, Compare period, sales by channel, 7 tabs | **Important** |

## 6.10 Admin — Withdrawal Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **WTH-1** | System displays stats cards: Pending/Approved/Completed/Rejected with count + total amount | **MVP** |
| **WTH-2** | System displays withdrawal table: date, amount, bank details, status, actions | **MVP** |
| **WTH-3** | Admin can approve, reject, or mark as completed withdrawal requests | **MVP** |
| **WTH-4** | Admin can view withdrawal details (full history), sourced from the ledger, not a cached balance field | **MVP** |
| **WTH-5** | Withdrawals above a configurable threshold require **Super Admin** approval (maker-checker) — an Admin who created/initiated a withdrawal request cannot also be its sole approver | **MVP** |
| **WTH-6** | The platform opens one withdrawal ticket per Affiliate per Malaysia month (ADR-132): balance at the 1st 00:00 MYT cut-off minus the tier fee still to come, minimum RM10, bank details required; the admin transfers within the 1st to 7th. The Affiliate can no longer request one | **MVP** |

Tickets are opened by the platform each month, not requested by Affiliates (ADR-132, was ADR-059 59c). The platform owner no longer requests a withdrawal here: since [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md)'s 2026-10-10 addendum (decision 17), money leaving to a director is an Envelope Ledger repayment or dividend.

## 6.11 Admin — Voucher Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **VCH-1** | System displays stats: active/total issued/total used/expired vouchers with amounts | **MVP** |
| **VCH-2** | System displays voucher table: code, customer email, amount, remaining, status, created/expiry dates | **MVP** |
| **VCH-3** | Admin can create voucher (customer email, amount, expiry date, reason) | **MVP** |
| **VCH-4** | Admin can revoke active voucher, unless an order is still using it (ADR-036 2026-11-07 addendum) | **MVP** |
| **VCH-5** | Voucher redemption decrements `remaining` via an atomic, row-locked operation — concurrent redemption attempts on the same voucher cannot both succeed against an insufficient remaining balance. **Implemented**: unlike the Ledger (ADR-002 addendum), a Voucher row always exists before it can be redeemed, so `lockForUpdate()` on the voucher row itself is sufficient — no separate lock-anchor table needed. Proven with a real two-OS-process test (`tests/Concurrency/VoucherRedeemConcurrencyTest.php`) | **MVP** |
| **VCH-6** | Vouchers above a configurable amount can only be created by a Super Admin. **Deliberately not** the same two-person maker-checker as WTH-5 — this is a single-step role gate (no separate "different approver" check), decided 2026-07-24 because voucher issuance is store credit, never cash-out (ADR-004), judged lower-stakes than an actual withdrawal. `foundation-security.md` §1 was updated to match — if this rule ever tightens to match WTH-5, update both together. | **Important** |

## 6.12 Admin — Customer Analytics

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **ANL-1** | System displays stats: total customers, avg order value, repeat rate, top spender | **MVP** |
| **ANL-2** | System provides customer segmentation: VIP (≥ threshold), Frequent (20+ orders), Dormant (last order > 60 days ago), New (first order < 30 days ago), One-time, first match wins (ADR-049 decision 4) | **MVP** |
| **ANL-3** | System displays customer table: email, name, segment, orders count, total spent, last order date | **MVP** |
| **ANL-4** | Admin can filter by date range (the Reports presets), Affiliate, Reseller and segment, search by email, sort, page through the list, and export CSV (ADR-049 2026-10-15 addendum) | **MVP** |
| **ANL-5** | Admin can drill into one customer's full detail: stats, profit-reconciliation breakdown, monthly spend trend, top packages/affiliates, and full order history (added post-launch, ADR-050) | **MVP** |

## 6.13 Admin — Review Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **REV-1** | System displays stats: pending/approved/rejected count, total reviews, average rating | **MVP** |
| **REV-2** | System displays review table: rating, comment, customer, game, package, status, date | **MVP** |
| **REV-3** | Admin can approve or reject individual review | **MVP** |
| **REV-4** | Admin can bulk approve all pending reviews | **MVP** |
| **REV-5** | System provides filters: status, rating, game, "with comment only" | **MVP** |

## 6.14 Admin — Backups

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **BAK-1** | System displays backup stats: total count, total size, and the latest run of each source | **MVP** |
| **BAK-2** | System displays backup table: source, filename, type (automatic/manual), size, created date, created by; filterable by source | **MVP** |
| **BAK-3** | Admin can create manual backup | **MVP** |
| **BAK-4** | Admin can download or delete backup files | **MVP** |
| **BAK-5** | System supports automatic backup schedule (Daily/Weekly/Monthly) with retention period | **MVP** |
| **BAK-6** | System backs up the OpenWA gateway's data (SQLite, WhatsApp session keys, its `.env`) daily, keeps 14 days, restore-tests every run, and an admin can run it before an OpenWA upgrade (ADR-039 2026-10-22 addendum) | **MVP** |

## 6.15 Admin — Store Themes

**Resolved 2026-09-09 by [ADR-081](./adr/ADR-081-affiliate-storefront-theme-presets.md).** Decision: a **curated fixed set of 5 theme presets** (`affiliate_branding.theme_preset`), an affiliate picks one in the portal "Theme" tab (live preview), the storefront injects the preset's Material-3 **colour** tokens only — structure/typography unchanged. Adding a preset is a code change, not an admin operation. The heavier THM-1..4 vision below is **dropped, not deferred** — re-argue only against real sized demand. (One of the 5, `default`/Digital Architect, was later retired from the affiliate-pickable set — see ADR-113; 4 are affiliate-selectable today.)

**Extended 2026-09-11 (ADR-090) and 2026-09-24 (ADR-113).** Presets carry background and ink tokens as well as accents, each affiliate has a fixed Site Mode (light or dark, not a viewer toggle), and dark palettes ship for all 4 affiliate-selectable presets (Cyber Bumblebee, Red Giants Edition, Cyber Emerald, Hyper Cobalt). Digital Architect (`default`) is PekanGame's own identity and is no longer offered to affiliates. Design-system reference: `storefront/DESIGN.md`. Detail: [ADR-090](./adr/ADR-090-theme-preset-background-ink-tokens-a-per.md), [ADR-113](./adr/ADR-113-affiliate-theme-preset-dark-mode-for-all-4.md).

**Revised 2026-11-28 ([ADR-150](./adr/ADR-150-storefront-theme-token-system.md)).** One flat list of complete themes (`affiliate_branding.theme`), each light or dark on its own, replaces preset + Site Mode; every theme sets every colour role (Material 3 names), the stroke and shadow colours included, and passes a contrast test. Red Giants, Emerald and Cobalt dark are removed, and Cyber Bumblebee dark is replaced by three standalone dark themes (Black Gold, Midnight Cobalt, Crimson Night). Digital Architect stays owned brands only.

| ID | Original Phase-2 requirement | Decided in |
| --- | --- | --- |
| **THM-1** | Theme list (cards/grid) with preview, status badge, usage count | **Reduced** (ADR-081) — a fixed preset picker with live preview; no admin CRUD, no usage count |
| **THM-2** | Admin creates/edits a theme: colour scheme, fonts, radii, backgrounds, header/button styles, logo | ❌ **Dropped** (ADR-081) — presets are code-defined; per-brand custom colour/typography is not built |
| **THM-3** | Reseller theme *permissions* table | ❌ **Dropped** (ADR-081) — every affiliate may pick any theme in the list except Digital Architect, which is owned brands only (ADR-113; since ADR-150, five light and three dark themes, seven of them affiliate-selectable) |
| **THM-4** | Bulk update reseller theme assignments | ❌ **Dropped** (ADR-081) |

## 6.16 Admin — SEO Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **SEO-1** | System displays SEO Overview dashboard: overall score, games SEO coverage, recent issues | **MVP** |
| **SEO-2** | Admin can configure Global SEO settings: default meta tags, OG defaults | **MVP** |
| **SEO-3** | Admin can configure Meta Templates reusable per page type | **Important** |
| **SEO-4** | Admin can edit per-game SEO: title (EN/local), description (EN/local), keywords, OG image | **MVP** |
| **SEO-5** | Admin can manage URL redirects (301/302) | **Important** |
| **SEO-6** | Admin can manage custom scripts (head, body-end) — analytics pixels, tracking codes | **MVP** |
| **SEO-7** | System supports Google Analytics, Facebook Pixel, TikTok Pixel integration | **MVP** |

## 6.17 Admin — Settings

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **SET-1** | Admin can configure platform info: name, support email, phone, currency, description | **MVP** |
| **SET-2** | Admin can configure system markup percentage and apply to all packages | **MVP** |
| **SET-3** | Admin can configure affiliate settings: default markup, max markup, auto-approve toggle | **Phase 2** |
| **SET-4** | Admin can configure backup schedule and retention period | **MVP** |
| **SET-5** | Admin can configure store contact links (WhatsApp/Telegram) | **MVP** |
| **SET-6** | Admin can toggle maintenance mode with custom message | **MVP** |
| **SET-7** | Admin can toggle payment gateway with custom disabled message | **MVP** |
| **SET-8** | ~~Admin can configure notification settings (email toggles)~~ | **❌ Dropped, 2026-10-12** (YAGNI, ADR-116 decision 10). No per-email toggles. The switches that exist are `whatsapp_notifications_enabled` (ADR-116) and, since the ADR-116 2026-12-06 addendum, `payment_receipt_email_enabled` (the order payment receipt email, Settings → Platform) |
| **SET-9** | ~~Admin can configure Telegram bot integration~~ | **Dropped 2026-10-10** (ADR-028 addendum) — no sender was ever built; ops alerts go by email |
| **SET-10** | Admin can configure footer content and social media links, and the four legal pages (Terms, Privacy, About Us, Refund Policy) | **MVP** |
| **SET-11** | Admin can configure transaction fee rate (percentage + flat component) per payment method, matching the gateway's current published rates (e.g. FPX/DuitNow ≈ flat-only; Cards/e-wallets ≈ percentage + flat) — never hardcoded in application code. Written against Xendit's rate card; the gateway is CHIP since ADR-022's 2026-09-01 cutover, `payment_methods` table unchanged | **MVP** |

## 6.18 Admin — Developer Tools

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **DEV-1** | System provides supplier API tester: check balance, test validate player, test create order with dry-run toggle | **MVP** |
| **DEV-2** | Each supplier tester provides raw JSON editor and response viewer, with credentials always masked | **MVP** |

## 6.19 Supplier Middleware — Product Management

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **MID-1** | Middleware provides product sync from all connected suppliers | **MVP** |
| **MID-2** | Middleware provides product matching: identify and link same products across suppliers | **MVP** |
| **MID-3** | System displays product table with status: Matched, Supplier A Only, Supplier B Only | **MVP** |
| **MID-4** | Admin can edit product mappings (link/unlink supplier IDs) | **MVP** |
| **MID-5** | Admin can add matched product to games catalog | **MVP** |
| **MID-6** | Middleware provides price sync from suppliers: scheduled and manual | **MVP** |
| **MID-7** | Middleware provides currency exchange rate management | **MVP** |
| **MID-8** | Player validation runs through a supplier-independent validator profile (`PlayerValidatorProfile`: isan and UniPlay for MLBB, RedxGame for the rest) when the game has one enabled (`games.player_validator_enabled`, ADR-005 + its 2026-10-16 addenda) — otherwise validation occurs implicitly at order time and the fallback flow (7.1) applies | **MVP** |
| **MID-9** | Middleware provides order creation endpoint (test orders), always passing through the idempotent reference-number pattern (ORD-8) | **MVP** |
| **MID-10** | Middleware logs all API requests to suppliers in request logs, with credentials/PII redacted | **MVP** |
| **MID-11** | Admin can filter and search request logs (date, supplier, endpoint, status) | **MVP** |
| **MID-12** | Middleware provides region-based validators: map country codes to game variants | **Important** |
| **MID-13** | Middleware provides full game catalog (150+ games from supplier data) | **MVP** |

## 6.20 Supplier Middleware — UI Pages

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **MUI-1** | Dashboard: supplier status cards, quick actions, recent API calls, circuit-breaker state | **MVP** |
| **MUI-2** | Price List: supplier prices in base and foreign currencies with exchange rate | **MVP** |
| **MUI-3** | Product Manager: product table with filters and bulk actions | **MVP** |
| **MUI-4** | Games: full game catalog with edit and export | **MVP** |
| **MUI-5** | Validators: CRUD interface for region-based game routing rules | **Important** |
| **MUI-6** | Price Sync: sync status, manual trigger, history | **MVP** |
| **MUI-7** | Validate Player: game selector, player ID input, validation result (shows "not supported for this game" state where applicable) | **MVP** |
| **MUI-8** | Orders: test order creation with game/package/player selectors, dry-run enforced outside production credentials | **MVP** |
| **MUI-9** | Request Logs: full log viewer with filters and search, redacted secrets | **MVP** |
| **MUI-10** | Settings: API key management, supplier credentials (encrypted, masked), sync schedule | **MVP** |
| **MUI-11** | Developer: raw API tester per supplier | **MVP** |

MUI-11 is the same screen as DEV-1/2 (§6.18 Admin — Developer Tools) — both describe a per-supplier raw API tester with masked credentials. Build one screen, not two; see §15's Middleware Panel row for build status.

**MUI-4 was grilled and dropped, 2026-08-28 — see [ADR-052](./adr/ADR-052-middleware-panel-closure-batch.md).** No concrete export use-case was ever established, and `/admin/games` + `/middleware/product-manager` already cover the real catalog+edit workflow this row describes. **MUI-1 and MUI-7 were grilled the same session and kept at reduced scope** (MUI-1 as a thin `/middleware` landing page reusing three existing data sources; MUI-7 merged onto `/middleware/validators` rather than a standalone screen) — see the same ADR and §15's Middleware Panel row.

## 6.21 Supplier Middleware — Adapter / Normalization Layer (pulled forward from Phase 2, per ADR-006)

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **ADAPT-1** | Every supplier integration is implemented behind a common internal interface (e.g. `checkBalance()`, `listProducts()`, `createOrder()`, `checkStatus()`, `validatePlayer()`) — business logic never reads a raw supplier response directly | **MVP** |
| **ADAPT-2** | Each adapter normalizes its supplier's response into one canonical internal shape (e.g. `{success: bool, data, errorCode, errorMessage}`), regardless of how inconsistent the source supplier's own envelope is (confirmed varies: boolean `error` flag vs. string-or-absent `error` key, different success/failure schemas) | **MVP** |
| **ADAPT-3** | Adding a new supplier requires implementing the adapter interface only — no changes to order/pricing/validation business logic | **MVP** |
| **ADAPT-4** | Each adapter also normalizes the **outgoing request**, not just the response: our canonical `reference_number` is transformed into whatever field name/format/charset a given supplier's API expects (e.g. Gamevion's `client_ref`, Digiflazz's `ref_id`) — business logic generates one canonical reference and never constructs a supplier-specific request shape itself | **MVP** |

## 6.22 Fraud Prevention & Blacklist (new, per ADR-007)

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **FRAUD-1** | System maintains an internal blacklist of player IDs and/or customer contacts (email/phone), independent of any supplier-provided blacklist | **MVP** |
| **FRAUD-2** | Every order creation checks the customer/player against the internal blacklist before proceeding to payment or supplier submission | **MVP** |
| **FRAUD-3** | Admin can add/remove blacklist entries with a required reason, and view history of orders blocked by a given entry | **MVP** |
| **FRAUD-4** | Checkout endpoint applies rate limiting / velocity checks (e.g. max attempts per IP/device per minute) distinct from general API rate limiting, to reduce card-testing (carding) abuse | **MVP** |

## 6.23 Payment & Webhook Integrity (new)

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **PAY-1** | All payment gateway webhook/callback payloads are verified (token/signature check per the gateway's own verification mechanism) before being trusted — an unverified callback is logged and discarded, never actioned. `PaymentWebhookController` (`POST /api/webhooks/{gateway}`) has each gateway verify its own signature: CHIP an RSA signature, HitPay an HMAC with its webhook salt | **MVP** |
| **PAY-2** | Payment confirmation is idempotent — receiving the same webhook/callback event more than once must not create duplicate orders or duplicate credit delivery | **MVP** |
| **PAY-3** | A scheduled reconciliation job cross-checks the payment gateway's transaction records against local orders to catch any missed or lost webhook deliveries. Settlement reconciliation runs per gateway: CHIP's settlement import (ADR-110 PR-B) and HitPay's payouts (§16 item 212) | **MVP** |
| **PAY-4** | The system never touches raw card data directly — card entry happens only via the gateway's hosted fields/redirect, keeping the platform out of PCI-DSS scope. CHIP's hosted checkout and HitPay's wallet redirect both satisfy this | **MVP** |

## 6.24 Login Top-up & Manual Suppliers (per [ADR-124](./adr/ADR-124-customer-account-credentials.md), [ADR-125](./adr/ADR-125-login-top-up-manual-supplier.md))

For games where the supplier tops up through the customer's own login, not a UID (Roblox and eFootball first). Sold on PekanGame and Affiliate storefronts, never through a Reseller channel. An external supplier with no API does the top-up and is paid in RM outside the system.

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **LOGIN-1** | A game is a **login game** or a **UID game**, never both. It is a login game when it has a credential schema (`validation_rules.credential_fields`: key, label, type `text`/`email`/`password`/`select`, required, secret, identifier). Exactly one non-secret field is the identifier: it fills `player_id`, validated by its own type. A `password` field is always secret. A login game has no `reseller_code` (no Reseller channel), no player validator, no instant delivery, and must have a delivery subtext. The kind cannot switch while packages of the other kind exist. Login games and their schema are created and edited in `/admin/games` | **Important** |
| **LOGIN-2** | Every game has a member-pricing switch (`member_pricing_enabled`). Off means no member price and no member quota at checkout, on the public price and in the savings badge. The order still binds to the member's email | **Important** |
| **LOGIN-3** | Checkout for a login game renders the schema's fields on every brand, and requires a consent checkbox. The consent text comes from the Customer Login Policy and is snapshotted on the order. The server sets `player_id` from the identifier and refuses a client-sent `player_id`/`server_id`, so the blacklist (FRAUD-2) checks the real identifier. The order and its credentials are written in one transaction, before any gateway call | **Critical** |
| **LOGIN-4** | Credentials live in their own table (`order_credentials`), never on `orders`. `Order` has no relation to it. Secret fields are one encrypted JSON (`APP_KEY`, rotation via `previous_keys`). The table is left out of the DB dump. Secrets never enter the idempotency hash, a log line, an exception context or a notification | **Critical** |
| **LOGIN-5** | Only a `super_admin`, behind MFA step-up (ADR-121), can reveal a secret field (shown 30 s, `no-store`) or replace one on an open order. Reveals are rate-limited per admin (default 20 an hour). Every reveal, replace and identifier change writes a `credential_reveals` row (actor, order, field, action, IP), kept for one year | **Critical** |
| **LOGIN-6** | A sweep every 15 minutes wipes secret fields by one rule set: closed (Delivered or compensated) for **G** hours (default 24); unpaid **H** hours after creation (default 24); and a hard ceiling stored on each login (`secrets_expire_at`): the game's own "keep login at most" days if set (Edit Game, a login game only; joki 30), else **D** days (default 14), counted from when the secrets were last set, whatever the status. A Failed order inside its ceiling keeps its login for a retry. Changing D or a game's days moves the ceiling of every unwiped login it governs. G, H, D, the consent text and the reveal limit are set in Admin → Settings → Customer Login Policy (`super_admin`, step-up) | **Critical** |
| **LOGIN-7** | Every public surface masks the identifier: Track Order, the realtime status push, the WhatsApp status card and the Affiliate portal. Customer and admin copy uses the schema's identifier label, not "Player ID", and promises no minutes. The Delivered banner and message say the login will be wiped within G hours and ask the customer to change their password | **Important** |
| **MSUP-1** | A **manual supplier** is a supplier with `driver = manual`, a free unique slug, MYR currency and a funding mode: `prepaid` (we hold a balance; low-balance applies) or `pay_after` (we owe after delivery; shows "Owed: RM X"). It is created in Middleware → Suppliers and starts inactive. It cannot be activated without a linked WhatsApp group. Switching it off takes its packages off sale, and switching it on restores exactly those. The order is: create, link group, activate, add packages | **Important** |
| **MSUP-2** | An admin creates manual packages for a login game with an **agreed supplier cost** (`> 0`) and a markup. Standard, Member and Affiliate pricing is unchanged. A cost edit is written to the package's price history with the admin's name. A combo cannot use a manual supplier | **Important** |
| **MSUP-3** | The **Manual Queue** (`/admin/manual-queue`, any admin) lists paid orders waiting on a manual supplier. Delivered asks for the real cost, which defaults to the agreed cost; a different value needs a reason. Delivered, Failed and the supplier's own replies all go through one confirmation path (`finalizePendingDelivery`), which records real cost, profit, voucher commit and the supplier drawdown. A second confirmation is refused. Every confirmation names the supplier it acts for (the admin sends the one on screen, the bot the group's), and the confirmation is refused, writing nothing, if the locked order is on another supplier. A wrong Failed on a manual order may be corrected to Delivered, with a reason, if no compensation was issued. A Failed order goes to Need Action as in §7.2 | **Critical** |
| **MSUP-4** | Once an order is Pending on a manual supplier, the bot posts it to that supplier's WhatsApp group: order number, game, package, the non-secret login fields, and a short link `https://<api host>/s/<token>`. GET on the link shows only the summary. The secret fields come only from a POST, which is rate-limited, audited (actor = supplier) and works only while the order is Pending on that supplier with that reference (for a joki order, the same assignment) and the login is not wiped; it expires with the login's ceiling. The link is minted at send time and never stored in the message. One post per attempt and supplier (and per joki assignment): a retry posts again, labelled RETRY, and an order moved to another supplier posts to that supplier's group while the old queued post is dropped | **Critical** |
| **MSUP-5** | Supplier commands in its group: `.done PG-…`, `.gagal PG-… <reason>` (a reason is required) `.pending` (order, game, package, age; never a login field) and, for a joki order, `.progress PG-… <rank>` (JOKI-6). They act only on that supplier's own Pending orders. The WhatsApp sender is recorded as `confirmed_by`. The bot's own messages are never parsed. Rate-limited per supplier | **Important** |
| **MSUP-6** | Each manual supplier has a reply SLA (`api_config.manual.reply_sla_minutes`, default 30, 5–4320). A manual Pending order is never polled or auto-escalated. Its SLA runs from `orders.manual_activity_at` (stamped when the post reaches the group, and by a joki assignment or progress update), not from any touch of the order. Past its SLA, the 15-minute reconciler posts one reminder per attempt and supplier into the group. The Dashboard counts orders not posted to their supplier, active manual suppliers with no group, and Delivered manual orders with no drawdown | **Important** |
| **MSUP-7** | Admin → Partners → Suppliers (`super_admin`) manages each manual supplier's group (link from the shared pending-group list, unlink), reply SLA and active switch. A group has one owner, and a supplier has one active group. Deposits to and payments of a manual supplier are `SupplierTransfer` rows with receipts, and each Delivered records a drawdown, so the balance shown is the funding-ledger balance | **Important** |

## 6.25 Joki MLBB (per [ADR-126](./adr/ADR-126-joki-mlbb.md))

Rank boosting: the customer picks a current and target MLBB rank, pays, and hands over their login; one of the platform's penjoki plays the account to the target. Owned brands only, sold on the `/joki` page, never in a catalog or through a Reseller channel.

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **JOKI-1** | Joki is sold only where both the global Joki switch (`joki_settings.is_enabled`) and the brand's own `joki_enabled` are on, on an owned brand (`is_owned`; the admin forces it off otherwise). The joki game (`games.is_joki`) is in no catalog on any brand and in no Affiliate portal list; its packages are kept by joki, never by the Games & Packages screens or Bulk Markup | **Critical** |
| **JOKI-2** | The price is computed on the server from the panel's rank model and rates (whole RM): a star is paid at the rate of the tier it is won in, a division is worth its own stars, Mythic Grading is one flat price that guarantees Mythic 15★, Mythic and up is priced on the Mythic star count, Express uses the Express rates, and a climb of fewer than the minimum stars is refused unless it includes Grading. A route package sells its own climb at its own price (Reguler only); a quotation route is never sold. The client sends ranks and Express only | **Critical** |
| **JOKI-3** | A joki order is an ordinary order on the `Fixed` pricing basis: selling price = the joki price, cost = the penjoki's payout = price × the payout share in force at checkout (default 100%), no tier markup, no member price, no affiliate margin. It goes through the one storefront checkout (login, consent, blacklist, idempotency, voucher, payment), and its `joki_orders` row (ranks, Express, hero/role/play window, a snapshot of the quote, model, rates, share and terms) is written in the order's transaction | **Critical** |
| **JOKI-4** | No path changes a joki order's payout: resend keeps the cost and refuses another package, a retry after Failed returns the order to the pool at the same cost, Manual Delivered refuses another cost, Bulk Markup skips joki. There is no extra or partial pay: a failed or reassigned order pays the penjoki nothing (ADR-126 2026-10-24 addendum) | **Critical** |
| **JOKI-5** | A paid joki order waits on the assignment pool. An admin assigns it (Pending only, under the order and penjoki locks, to an active penjoki with a group), writing a `joki_assignments` row; the order and a fresh login link go to that penjoki's group. Reassigning kills the old link and the old penjoki's `.done`. A penjoki with orders in progress can't be switched off | **Critical** |
| **JOKI-6** | Progress: the penjoki sends `.progress PG-… Epic III 2` (Mythic and up: `Mythic 30`), or an admin updates it from Order Detail. Each update is checked against the rank model, kept in `joki_progress_updates`, sets the order's current rank and restarts its stale clock | **Important** |
| **JOKI-7** | The customer sees the climb and the current rank on Track Order (live) and in the WhatsApp status card. An opted-in customer gets a WhatsApp progress message: the first at once, then at most one per panel interval (default 2 h), always with the latest rank, never after the order finishes or the customer stops updates | **Important** |
| **JOKI-8** | Admin → Joki: the joki orders (waiting, in progress, stale, done, failed) with Assign and progress, each penjoki's open orders and amount owed with Record payment, and the settings (switch, rank model and icons, rates, Grading, minimum stars, route packages, share, roles, Express wording, terms, progress interval, banner). A Dashboard card counts waiting, in progress and stale joki orders; joki is left out of the Manual Queue and Need Action | **Important** |
| **JOKI-9** | The `/joki` page: rank icons with tier and star pickers, Reguler or Express, the route packages, a live price from the server, then the login form with consent, hero, role and play window, the terms, and payment. Reached from a "Joki Rank" menu item and a home banner | **Important** |
| **JOKI-10** | A penjoki is paid through the existing pay-after flow: `.done` records the drawdown (the amount owed), and the founder records each bank payment as a `SupplierTransfer` with a receipt. Revenue for a joki order paid in one month and delivered in the next follows the dated-facts rule of ADR-127 (§16 item 131, closed 2026-10-25) | **Critical** |


## 6.26 Marketing Campaigns — KOL promo codes (per [ADR-118](./adr/ADR-118-marketing-campaigns.md))

A KOL (influencer) is paid a monthly fee, a share of the sales their code brings, or both, to bring new customers to PekanGame with their own promo code. The platform answers one question per KOL and month: is this KOL worth paying again? v1 is the ADR's 2026-11-04 addendum (V1–V20): PekanGame only, new customers only.

| ID | Functional Requirement | Priority |
| --- | --- | --- |
| **CAMP-1** | A campaign is created with its first monthly fee row (RM0 allowed) on the primary brand. A renegotiation adds a row from its month; only a row's last month can change, and nothing in a closed accounting month can change. | Must |
| **CAMP-2** | A promo code is chosen by the admin: 3–20 letters and digits, stored uppercase, unique forever. Its percentage is fixed once redeemed; its budget, optional per-order maximum, window and on/off stay editable. No delete; pause it instead. Ending a campaign stops its codes. | Must |
| **CAMP-3** | At checkout the code takes a percentage off the Standard price (never Member, ResellerWallet, Joki or a membership purchase), shown to the customer as RM saved, never the percentage. It is refused when the order would keep less than the panel minimum margin (default 2%) or exceed the code's budget. | Must |
| **CAMP-4** | One KOL discount per customer per brand: refused when the email, phone or player account matches a delivered order on the brand, a live redemption, or a reseller's own email or phone. The customer sees one generic message. An identical customer's abandoned unpaid checkout is cancelled at its payment gateway and replaced. | Must |
| **CAMP-5** | The discount lowers `selling_price` and `platform_profit` before the order is written, is reserved with the voucher and quota, committed on delivery and restored on failure (a partial delivery restores its undelivered share). | Must |
| **CAMP-6** | `?promo=CODE` on any storefront page prefills the code for 7 days in the browser and logs one click per tab. It never attributes an order. | Should |
| **CAMP-7** | Every later order of a KOL customer is attributed to that KOL's code at creation and never rewritten. | Must |
| **CAMP-8** | Accounting: the discount is contra-revenue (gross − promo = net); the KOL fee is an advertising expense in its month of service (accrued from the schedule); each payment is an Advertising Envelope posting tagged with the campaign; the prepaid / owed balance is computed. Neither changes operating profit or the month-close allocation. | Must |
| **CAMP-9** | Admin → Customers → Campaigns (super admin): per campaign and range, clicks, new and qualified new customers, median first order, came back and 30-day repeat, sales and ledger profit (redeemed and attributed-only apart), discount given, accrued fees, CAC and net; all time beside it; per code the same basics. Panel settings: minimum margin, qualified first order (RM10), target CAC and trial months (no verdict until both are set). | Must |
| **CAMP-10** | A fee row can take a share of the month's recognised sales of the campaign's attributed orders (at most the panel minimum margin; never more than the campaign's profit that month; optional monthly cap), beside or instead of the fixed fee. Each month close freezes one statement per campaign (a reopen voids it); the campaign page gives its Sales Statement PDF (masked player IDs, sales only) ([ADR-118](./adr/ADR-118-marketing-campaigns.md) 2026-11-19 addendum). | Should |

---

# 7. Key User Flows

## 7.1 Top-Up Order (Happy Path — revised for supplier reality)

1. Customer visits storefront and selects a game.
2. Customer selects a package (price always resolved server-side from stored config — never from client input).
3. Customer enters Player ID (and Server ID if required).
4. **If** the game has a player-validator profile enabled (MID-8): system validates the player ID synchronously and blocks checkout on failure before payment is attempted.
   **Else:** system proceeds to payment, and validation happens implicitly when the order is submitted to the supplier (step 8) — this is a known, accepted limitation for suppliers without a validation endpoint, mitigated by the no-cash-refund/voucher policy (ADR-004/ADR-005).
5. System checks customer/player against the internal blacklist (FRAUD-2). Blocked entries are rejected before payment.
6. Customer completes payment through the payment gateway of the chosen method (CHIP, Curlec or HitPay). System generates a unique `reference_number` for the order **before** calling any supplier API (ORD-8).
7. System creates order: `payment_status = pending`, `delivery_status = not_started`.
8. The gateway's webhook (CHIP's `success_callback`, HitPay's `payment_request.completed`, Curlec's `payment.captured` / `order.paid`) confirms payment (verified per PAY-1) → `payment_status = paid`. **Only now** may delivery proceed (ORD-11) — `delivery_status` moves to `processing`.
9. System submits order to the appropriate supplier via the Adapter layer, using the same `reference_number` on any retry.
10. Supplier delivers credits and returns success response (normalized via Adapter) → `delivery_status = delivered`. A reconciliation job independently confirms this via the supplier's status-check endpoint if no callback is received within a threshold (ORD-10).
11. At step 8 the customer receives the **order payment receipt** by email, in the storefront's brand, whichever gateway took the payment (a voucher full cover too), while the Settings → Platform switch is on ([ADR-116](./adr/ADR-116-customer-order-notifications-over-whatsapp.md) 2026-12-06 addendum). A brand not on our sending domain (`pekangame.com`) gets no link in its receipt or any other brand email (2026-12-12 and 2026-12-13 addenda). At step 10 they receive a WhatsApp receipt (the order status card plus a review link), **if their phone number has opted in**. Opting in means messaging the customer-support number with any order number, from either WhatsApp button on the order page or typed by hand, and that message is answered with the order's status card. `STOP` opts out and `START` opts back in. See [ADR-116](./adr/ADR-116-customer-order-notifications-over-whatsapp.md) and its 2026-09-30 addendum.

## 7.2 Order Failure & Resolution (no cash refund, per ADR-004)

1. System attempts delivery via Supplier Middleware (only ever reachable when `payment_status = paid`, per ORD-11).
2. Supplier returns failure response (insufficient balance / invalid player / service down) — or player ID validation fails at order time for a supplier without pre-validation (7.1 fallback).
3. Before that, a confirmed "seller unavailable" refusal from Digiflazz (rc 53/55/58/62/66/68/71) is retried once on the cheapest qualifying sibling package, and an rc 58 with no sibling may be held until the supplier's cutoff ends ([ADR-147](./adr/ADR-147-supplier-cutoff-and-price-sync-revamp.md) decisions 9–14); only when neither applies does the system mark `delivery_status = failed`. `payment_status` remains `paid` (needs resolution) — the customer's money was genuinely received; only delivery didn't complete.
4. Admin sees it in the Orders Need Action KPI and pill.
5. Admin reviews order details: supplier response, player ID validity, balance status.
6. Admin resolves it by **(a) retry or resend delivery** (same or different supplier), or **(b) compensation**: a store-credit voucher, restoring the checkout voucher, or a refund to a reseller's own wallet. No refund to the original payment method exists, and none will be built (ADR-004 addendum, 2026-11-01). A rare exception, released 2026-11-12 via #791 (ADR-004 addendum, §16 item 179, closed): a super_admin pays a failed-order voucher's balance out by bank transfer, which closes the voucher; the published Refund Policy was changed to voucher-only on 2026-11-01 (§16 item 129, closed).
7. Customer notified of the outcome.

## 7.3 Supplier Price Sync

1. Admin or scheduler triggers Price Sync.
2. Supplier Middleware queries all supplier APIs (via Adapter layer) for latest product catalog and prices.
3. Middleware compares with local data: updates prices, creates new packages, deactivates removed ones (each with its reason code).
4. A package off for a supplier reason goes back on sale by itself at the first successful sync that sees its product active again, when that evidence is newer than the deactivation and the supplier's minimum wait (default 0) has passed ([ADR-147](./adr/ADR-147-supplier-cutoff-and-price-sync-revamp.md) decision 15).
5. System records sync details: games processed, packages created/updated/deactivated.
6. Admin → Price Sync → **Off at supplier** lists every package off for a supplier reason (reason, since when, the supplier's status and cutoff). Dismiss keeps one off for good; there is no Approve.
7. A package back on sale takes the updated price.

**Price swing ([ADR-138](./adr/ADR-138-package-sale-lifecycle.md)):** step 3's price update goes by direction. A rise applies at once. A drop of 30% or more is held: the package keeps selling at the old cost, and the highest price seen applies after 24 hours, or sooner if an admin Approves. A price back in range, or a product not seen active, closes the hold. More than 10 packages of one supplier swinging 30% or more in one run is treated as bad data: both directions are held, nothing applies by itself, and one email goes out. Each limit is set per supplier in `/middleware`.

**Addenda ([ADR-147](./adr/ADR-147-supplier-cutoff-and-price-sync-revamp.md), which supersedes [ADR-100](./adr/ADR-100-pending-reactivation-auto-approve.md); [ADR-094](./adr/ADR-094-combo-package.md); [ADR-046](./adr/ADR-046-supplier-management-screen.md)):** Stage 1 runs in one transaction per supplier, and a product missing from a successful price list is marked inactive. A status breaker holds a supplier-wide on/off flip (more than the supplier's share, default 10%) for one run. A dependent **combo** reactivates once all of its components are active again, by any path (step 4 or Supplier Management's bulk toggle, SUPP-1).

## 7.4 Withdrawal (ledger-based, per ADR-002)

1. An Affiliate accrues profit from delivered orders — each order's profit is written as a **credit entry** in the ledger, not added to a mutable balance field. (The platform's own `('platform', null)` account also accrues, but is no longer withdrawn from — ADR-083 2026-10-10 addendum, decision 17.)
2. On the 1st (cut-off 00:00 MYT) the platform's scheduled command opens a ticket for each Affiliate with at least RM10 after the tier-fee reserve, using the bank details saved in Profile (amount from SUM of ledger entries, not a cached balance; ADR-132).
3. Ticket created with status "Pending" — this itself does **not** yet write a ledger entry (a pending request is not a debit until approved).
4. Admin sees new pending withdrawal on Withdrawal Management page.
5. Admin reviews ledger history, confirms sufficiency.
6. Admin approves — **if amount is above the configured threshold, a second Super Admin approval is required (WTH-5, maker-checker)**.
7. On approval, a **debit entry** is written to the ledger atomically with the status change.
8. Admin processes bank transfer externally, then marks withdrawal as "Completed" with processing timestamp.
9. Affiliate notified of completed withdrawal.

## 7.5 Voucher Issuance (store-credit refund, per ADR-004)

Two distinct creation paths, confirmed with the founder 2026-07-24 — not one flow with two entry points, two genuinely different risk profiles:

**Path A — standalone, from the Vouchers page:**
1. Admin creates voucher: enters customer email, **sets the amount themselves**, records reason, optional expiry (a gift can expire; compensation never does). Amount at/above threshold can only be created by a Super Admin (VCH-6 — single-step role gate, not the same two-person maker-checker as WTH-5; see VCH-6's own row for why).
2. Voucher created with status "Active", system generates a unique code, `order_id` is null.

**Path B — from a failed order (§7.2's resolution options):**
1. Order fails and cannot be re-delivered (per 7.1/7.2), `delivery_status = failed`.
2. Admin triggers voucher issuance for that order — the amount is **never admin-entered**: it's server-computed as `final_amount − transaction_fee` (the same "never trust a client-submitted money value" principle as ORD-9, applied to refunds). No maker-checker threshold applies, since the amount is bounded by what the customer actually paid, not an open admin choice. One voucher per order — a second attempt is rejected.
3. Voucher created with status "Active", `order_id` set to the originating order, reason defaults to a delivery-failure note (admin can override).
4. **Restore-only, ADR-024's 2026-09-17 addendum:** if that computed amount is exactly `0` (a full-cover-by-voucher order, ADR-024 decision 5, that later fails delivery), no new Voucher is created — the button auto-labels "Restore Voucher" instead of "Issue Voucher," and only the order's own original voucher (the one it was paid with) gets its spent balance given back. Same one action either way, decided from the order's own state before the admin clicks anything.

**From here, both paths converge:**
4. Customer receives the voucher code on WhatsApp, at the order's phone number (Path B), or the phone the admin entered (Path A, optional). It is sent proactively, with no opt-in needed. It is never shown on the track-order page ([ADR-116](./adr/ADR-116-customer-order-notifications-over-whatsapp.md)). If the send fails or is skipped, the admin sees why on the order or voucher page and sends the code by hand.
5. Customer applies voucher on next purchase — remaining amount is decremented via an **atomic, row-locked** operation (VCH-5) so concurrent redemption attempts cannot double-spend the same voucher.
6. Voucher becomes "Exhausted" when remaining reaches zero, or "Expired" past expiry date.

## 7.6 Login Top-up Order (per [ADR-124](./adr/ADR-124-customer-account-credentials.md), [ADR-125](./adr/ADR-125-login-top-up-manual-supplier.md))

1. Customer selects a login game and a package. The storefront shows the game's login fields instead of Player ID, and a "Manual Processing" badge.
2. Customer enters the login, ticks the consent box and reviews. The review shows the masked identifier.
3. The server sets `player_id` from the identifier, checks the blacklist (FRAUD-2), and creates the order with its credentials in one transaction. Payment then follows §7.1 steps 6–8.
4. Once paid, fulfilment sets the order Pending on the manual supplier, and the bot posts it to the supplier's WhatsApp group with the one-time login link (MSUP-4).
5. The supplier opens the link, taps "Show login", tops up the account, then replies `.done PG-…` (or `.gagal PG-… <reason>`). An admin can confirm the same order from the Manual Queue instead.
6. **Delivered:** real cost defaults to the agreed cost, profit and the supplier drawdown are recorded, and the customer sees Delivered with the change-your-password line. The sweep wipes the login G hours later (LOGIN-6).
7. **Failed:** the order lands in Need Action (§7.2). Retry mints a new reference and posts again labelled RETRY, and the old link dies. If the login was wiped (past its ceiling, LOGIN-6), Retry is refused until a `super_admin` replaces it.
8. **No reply:** after the supplier's SLA, the bot posts one reminder to the group. The order stays Pending; nothing is auto-escalated.

---

# 8. Data Model (High-Level)

| Entity | Key Fields | Description |
| --- | --- | --- |
| **Game** | `id`, `name`, `slug`, `category`, `is_active`, `sort_order`, `image_url`, `banner_url`, `supplier_mappings` (JSON array of `{supplier_id, product_ref, supports_validation, supports_server_list}`), `validation_rules` (JSON; holds `credential_fields` for a login game, LOGIN-1), `member_pricing_enabled` (LOGIN-2), `credential_max_days` (nullable — a login game's own wipe ceiling, LOGIN-6), `is_joki` (JOKI-1), SEO fields | A game title available for top-up. `supports_validation` remains in the stored JSON shape (harmless, unread) but is dead — GAME-12 (which introduced it) is dropped, 2026-09-13; see §16. Real player-ID validation runs through `Game.player_validator_enabled`/`player_validator_profile_id` (`PlayerValidatorRegistry`, ADR-093) instead — an unrelated, separate mechanism. |
| **Package** | `id`, `game_id`, `name`, `cost_price` (API suppliers: from the supplier sync at the landed cost rate, [ADR-134](./adr/ADR-134-landed-cost-rate.md), never admin-editable; manual packages: agreed cost, admin-edited and audited, ADR-125), `markup_percent` (admin-set per package, decimal — added 2026-07-25), `standard_selling_price` (= `cost_price` × (1 + `markup_percent` / 100), rounded to the nearest sen — **stored**, recomputed only when `markup_percent` changes via `PackageMarkupService`, never recomputed live at order time; renamed from `reseller_cost_price` 2026-08-29, [ADR-027](./adr/ADR-027-vip-membership.md)), `is_active`, `supplier_id`, `supplier_package_ref`, `sort_order` | A specific top-up denomination within a game. `standard_selling_price` is the platform owner's own guest/standard price — it is **not** the customer-facing price for every buyer type; a real affiliate's own wholesale rate is a separate mechanism (`affiliate_membership_tiers`, see the Affiliate row below and [ADR-056](./adr/ADR-056-reseller-wholesale-pricing-subscription-tiers.md) — live, checkout wiring [ADR-060](./adr/ADR-060-multi-tenant-branded-storefront-custom-domain.md)). Today it happens to equal the customer-facing price (the primary brand runs at `markup_pct = 0`), but the schema/formula never assumes that. |
| **Supplier** | `id`, `name`, `slug`, `driver` (the adapter: an API driver, where `slug = driver`, or `manual`), `funding_mode` (`prepaid`/`pay_after`), `joki_role` (null, `pool` or `penjoki`, JOKI-5), `logo_url`, `is_active`, `api_config` (JSON — credentials, endpoints, or for a manual supplier `manual.reply_sla_minutes`; **encrypted at rest**), `balance`, `currency` | A game credit supplier integrated via Middleware, accessed only through its Adapter (6.21). A manual supplier (MSUP-1) is panel data, not code; capabilities (`scopeApiBacked`, `pollsStatus`, `displayBalance`) are asked of the row, never inferred from the slug. |
| **Affiliate** | `id`, `business_name`, `contact_name`, `email`, `phone`, `markup_pct`, `max_markup_pct`, `domains` (JSON array, nullable), `status`, `is_owned` (bool — our own brand, [ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md)), `is_primary` (nullable bool, DB-enforced-single — the console/job/non-`Host` fallback tenant, never deletable), `membership_enabled` (bool — per-brand consumer-Membership toggle, effective only when the global `PlatformSettings.membership_enabled` master is also on), `joki_enabled` (bool — per-brand Joki toggle, owned brands only, effective only with the global Joki switch, JOKI-1), `deleted_at` (soft-delete, ADR-058 58b), `notes` — **no `balance` column**; balance is derived from `LedgerEntry` — **renamed from `Reseller`/`resellers` 2026-09-04, [ADR-072](./adr/ADR-072-reseller-system-split.md) PR-A, zero behaviour change** (vacates the `Reseller` name for a future prepaid-wallet entity, ADR-073..075) | A branded storefront owner. **Every storefront is a row here** — ours and third-party alike, with no special code path ([ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md), superseding ADR-013's `business_name = 'Platform Owner'` magic string). `Affiliate::primary()` resolves the one `is_primary` row for any context with no `Host` to resolve a brand from. `markup_pct`/`max_markup_pct` = the affiliate's own margin on top of what they pay the platform (an `is_owned` brand defaults 0 — all margin books as `platform_profit`). **What an affiliate pays the platform** depends on which `affiliate_membership_tiers` row they're subscribed to (or `standard_selling_price` if none active) — [ADR-056](./adr/ADR-056-reseller-wholesale-pricing-subscription-tiers.md), live, checkout wiring ADR-060. |
| **Reseller** *([ADR-072/073](./adr/ADR-072-reseller-system-split.md))* | `id`, `business_name`, `contact_name`, `email`, `phone`, `reseller_tier_id` (nullable FK → `reseller_tiers`, restrict-on-delete, direct swap — no subscription state machine), `is_active` (bool, default true — account-level order-placement kill switch, doesn't freeze the balance), `notes`, `balance_cap_sen` (nullable, ADR-131: this reseller's Purchase Balance cap, null = the platform default `platform_settings.balance_cap_default_sen`), `deleted_at` (soft-delete; set only by the Close account action, ADR-131) — **no `balance` column**; wallet balance is derived from `LedgerEntry`, owner type `reseller_wallet` | The prepaid-wallet wholesale-buyer entity the Reseller API (ADR-074) and Reseller Bot (ADR-075) channels share — reclaims the `Reseller` name vacated by ADR-072's `Affiliate` rename. Structurally the opposite of `Affiliate`: only ever **spends** against a deposited balance, never earns. `reseller_tiers.markup_percent` (over `cost_price`, no monthly fee) prices every wallet order. Orders are placed through `ResellerOrderPlacementService` by the API (`reseller_api_keys`) and the Bot; portal login via polymorphic `affiliate_users`. |
| **LedgerEntry** | `id`, `owner_type` (platform/affiliate/reseller_wallet — `'affiliate'` since ADR-072 PR-A, was `'reseller'`), `owner_id`, `type` (platform and affiliate: order_profit/withdrawal/voucher_issued/membership_fee/affiliate_tier_fee, plus `adjustment`, designed but with no writer yet; reseller_wallet: the `WalletEntryType` enum, the one list), `amount` (signed sen: credit positive, debit negative), `reference_type`, `reference_id`, `created_at`, `created_by`, `reason` (required for `adjustment`) | **Immutable, append-only.** Sole source of truth for any balance. Never updated or deleted, only inserted (ADR-002). **Every delivered order writes exactly two `order_profit` credit entries** — one for `platform_profit` (owner_type=platform) and one for `affiliate_profit` (owner_type=affiliate, the order's `affiliate_id`) — kept as two rows even when both resolve to the same owner (an `is_owned` brand), so the ledger logic is identical for every affiliate. |
| **LedgerAccount** | `id`, `owner_type`, `owner_id` (unique together) | Pure lock/mutex anchor, **no balance column** — created upfront alongside the owner so `withdraw()` always has a row to `lockForUpdate()`, even for a brand-new owner with zero prior entries. See ADR-002 addendum. |
| **AdminUser** | `id`, `name`, `email`, `password`, `role` (super_admin/admin), `phone`, `is_active`, `mfa_secret`, `mfa_enabled` | System administrator account. |
| **Order** | `id`, `order_number` (customer-facing, e.g. `PG-` + 12 characters, platform-generated), `reference_number` (our idempotency key, generated before first supplier call — ORD-8, transformed per-supplier format by the Adapter per ADAPT-4), `customer_email`, `customer_name` (added 2026-07-25 for Xendit, ADR-001; kept), `customer_phone`, `player_id`, `server_id`, `game_id`, `package_id`, `supplier_id`, `affiliate_id` (**NOT NULL** since ADR-061 PR-B; FK `restrictOnDelete` — an order keeps its brand for the life of the record; the brand comes from ADR-060's `Host` resolution; renamed from `reseller_id` 2026-09-04, [ADR-072](./adr/ADR-072-reseller-system-split.md) PR-A), `cost_price` (snapshot from Package), `standard_selling_price` (snapshot from Package — renamed from `reseller_cost_price` 2026-08-29, [ADR-027](./adr/ADR-027-vip-membership.md)), `affiliate_markup_pct` (snapshot from Affiliate at order time — renamed from `reseller_markup_pct` 2026-09-04, ADR-072 PR-A), `selling_price` (= `standard_selling_price` + affiliate markup — customer-facing price), `voucher_discount` (nullable), `transaction_fee` (computed on `selling_price − voucher_discount`, per SET-11 rate for the chosen `payment_method`), `final_amount` (= `selling_price − voucher_discount + transaction_fee` — what the gateway charges), `real_cost_price_sen` (nullable, the supplier's real charge at delivery, ADR-111; a combo keeps it per leg), `platform_profit` (estimated at checkout per `pricing_basis`; on delivery recomputed as `selling_price − real cost − affiliate_profit`, ADR-111, combo ADR-107, partial ADR-094; read the cost behind it with `Order::effectiveCostPriceSen()`), `affiliate_profit` (= `selling_price − standard_selling_price` — renamed from `reseller_profit` 2026-09-04, ADR-072 PR-A) — all server-computed, ORD-9, `payment_status` (pending/paid/failed — reflects the payment gateway only), `paid_at` (nullable timestamp, set the instant `payment_status` becomes paid — added 2026-08-26, the sole source of truth for "when this order was actually paid," see `ReportService`/`DashboardService`), `delivery_status` (not_started/processing/delivered/failed/needs_review/pending/partially_delivered — reflects the Supplier API only; `needs_review` ADR-026, `pending` ADR-032, `partially_delivered` ADR-094 combo), `wallet_reseller_id` (nullable, ADR-073), `pricing_basis` (standard/member/affiliate/reseller-wallet/fixed — `fixed` is a joki order, JOKI-3), `manual_activity_at` (nullable — a manual order's stale clock, MSUP-6), `placed_via` (storefront/reseller_api/reseller_bot/sandbox, ADR-104 R16), `delivered_at` (nullable timestamp, set the instant `delivery_status` becomes delivered — added 2026-08-27, ADR-045, backfilled for pre-existing rows via `updated_at` as a best-available proxy), `payment_method`, `payment_ref`, `supplier_ref` (supplier's own order number, opaque string, format varies per supplier — only known after their response), `supplier_response` (JSON, PII-redacted), `timestamps` | A customer's top-up purchase transaction. Three distinct identifiers exist per order: `order_number` (ours, customer-facing), `reference_number` (ours, idempotency key sent to supplier), and `supplier_ref` (theirs, returned after success) — never conflate them. Cost/price fields are snapshotted at order time (not live-joined from Package/Affiliate) so historical orders stay accurate even if prices change later. **`payment_status` and `delivery_status` are two independent state machines — delivery may only move out of `not_started` when `payment_status == paid` (ORD-11); never conflate a single combined "status" field again.** |
| **Withdrawal** | `id`, `owner_type`, `owner_id`, `amount`, `bank_name`, `bank_account_no`, `bank_account_holder`, `status`, `admin_note`, `requested_by` (null on a ticket the platform opens), `payout_period` (`YYYY-MM`, unique per owner; null on manual-era rows, ADR-132), `approved_by` (must differ from `requested_by` above threshold — WTH-5), `processed_at` | Profit withdrawal ticket, settled against the ledger. |
| **Voucher** | `id`, `order_id` (nullable — set only when issued via Path B, §7.5), `code`, `customer_email`, `amount`, `remaining`, `status` (active/exhausted/expired/revoked/merged), `expires_at`, `reason`, `created_by`, `approved_by` (set only when created at/above the VCH-6 threshold — records which Super Admin's role satisfied the gate, not a second approver) | A store-credit refund issued to a customer — the only refund mechanism in the system (ADR-004). |
| **Review** | `id`, `order_id`, `customer_email`, `game_id`, `package_id`, `rating` (1-5), `comment`, `status`, `created_at` | Customer feedback on a completed order. |
| **BlacklistEntry** | `id`, `type` (player_id/email/phone), `value`, `reason`, `created_by`, `is_active`, timestamps | Internal fraud-prevention list, checked at checkout (FRAUD-1/2). Two tables, not one — corrects this row's original pre-build design (no `game_id`; a blacklist entry blocks everywhere, not per-game; `is_active` replaces hard-delete, see ADR-007's 2026-07-29 addendum for why). |
| **BlacklistHit** | `id`, `blacklist_entry_id`, `player_id`, `customer_email`, `customer_phone`, `ip`, timestamps | One row per blocked checkout attempt (FRAUD-3's audit trail) — not in the original §8 design, added during the 2026-07-29 build since a blocked attempt never creates an `Order` and so has no other record. |
| **BackupRun** | `id`, `source` (`database` / `openwa`), `status` (queued/running/success/failed), `triggered_by` (`system` or the admin's name), `disk`, `path`, `size_bytes`, `restore_test_passed`, `restore_test_details`, `error_message`, `started_at`, `finished_at`, timestamps | One backup attempt (`backup_runs`, ADR-039): the dump, where it landed, and its restore-test result. |
| **PlayerValidatorProfile** / **PlayerRegionMapping** | Profile: `key`, `name`, `public_name`, `public_slug`, `public_image_url`, `last_test_result`, `last_tested_at`. Mapping: `game_id`, `player_validator_profile_id`, `country_code` (ISO alpha-2, the only part read), `country_name` (label) | A validator profile checks a player ID through one provider; a game's region mappings route the reported country to that game's variant (ADR-005 2026-10-16 addenda). Results are cached in `PlayerValidation`. |
| **OrderCredential** | `order_id` (unique), `fields` (non-secret, plain), `secret_fields`, `secrets` (encrypted JSON), `secrets_set_at`, `secrets_expire_at` (the wipe ceiling, LOGIN-6), `closed_at`, `purged_at`, `consented_at`, `consent_text` | A login order's credentials (LOGIN-4). No relation from `Order`; excluded from the DB dump; secrets wiped by the sweep (LOGIN-6), consent kept. |
| **CredentialReveal** | `order_id`, `actor_type` (admin/supplier), `actor_id`, `action` (reveal/replace/identifier), `field_key`, `ip`, `created_at` | Audit of every look at or change to a login (LOGIN-5, MSUP-4). Pruned after one year. |
| **WhatsAppGroup** | `whatsapp_group_id` (unique), `owner_type` (reseller/supplier), `owner_id`, `is_active` | One registry of bot groups; replaced `reseller_whatsapp_groups`. Routes inbound commands to the reseller or supplier bot (MSUP-5, MSUP-7). |
| **SupplierLoginLink** | `token_hash` (SHA-256), `order_id`, `supplier_id`, `reference_number`, `joki_assignment_id` (nullable, JOKI-5), `expires_at` | The supplier's one-time login link (MSUP-4). Only the hash is stored, so a dump holds no working link; expired rows pruned daily. |
| **CustomerNotification** | `event`, `dedupe_key`, `order_id`, `voucher_id`, `session` (`customer_support`/`bot`), `phone` or `chat_id`, `message`, `status` (`queued`/`sent`/`failed`/`skipped`/`unknown`/`expired`/`superseded`), `due_at`, `attempts`, `error`, `sent_at` | The one persisted WhatsApp outbox: customer receipts on the customer-support session (ADR-116), supplier-group posts and reminders (MSUP-4, MSUP-6) and, since the ADR-116 2026-11-14 addendum, every reseller and supplier bot reply on the bot session. A joki progress message (JOKI-7) is queued with an earliest send time and worded when it is sent. |
| **OrderPaymentReceipt** | `order_id` (unique), `email`, `after_failure`, `status` (`queued`/`sent`/`failed`), `attempts`, `error`, `sent_at` | The order payment receipt email, one per order, written in the transaction that makes the order Paid and sent by `SendOrderPaymentReceiptJob` (ADR-116 2026-12-06 addendum and its second addendum). Kept apart from the WhatsApp outbox. |
| **JokiSetting** | one row: `is_enabled`, `payout_share_pct`, `min_stars`, `grading_price_rm`, `grading_express_price_rm`, `grading_lands_at_stars`, `max_mythic_stars`, `roles`, `express_description`, `terms_html`, `progress_message_interval_minutes` | Joki's panel settings (JOKI-1, 2, 3, 7). Whole RM |
| **JokiTier** | `name`, `sort_order`, `kind` (`divisional`/`mythic`), `divisions`, `stars_per_division`, `mythic_from_stars`, `rate_rm`, `express_rate_rm`, `icon_url` | The rank model, bottom first (JOKI-2) |
| **JokiRoute** | `package_id` (unique), from/to tier, division and stars, `price_rm` (nullable), `is_quotation` | A route package's climb and promo price, or a quotation (JOKI-2) |
| **JokiOrder** | `order_id` (unique), `from_rank`, `to_rank`, `current_rank`, `current_rank_at`, `is_express`, `hero_request`, `role`, `play_window`, `quote` (snapshot), `payout_share_pct`, `terms_snapshot` | What a joki order bought and its progress (JOKI-3, JOKI-6) |
| **JokiAssignment** | `order_id`, `from_supplier_id`, `to_supplier_id`, `assigned_by`, `created_at` | One row per Assign (JOKI-5). Never edited |
| **JokiProgressUpdate** | `order_id`, `rank`, `actor`, `channel` (`admin`/`supplier_bot`), `created_at` | One row per progress update (JOKI-6). Never edited |
| **Campaign** *([ADR-118](./adr/ADR-118-marketing-campaigns.md))* | `affiliate_id` (the primary brand in v1), `name`, `ended_at`, `created_by` | One KOL's push; parent of its codes and fee rows (CAMP-1). |
| **CampaignFee** | `campaign_id`, `monthly_fee_sen`, `revenue_share_bp`, `revenue_share_cap_sen` (nullable), `from_month`, `to_month` (nullable) | The KOL's agreed monthly terms: a fixed fee, a share of recognised sales, or both; append-only except `to_month` (CAMP-1, CAMP-8, ADR-118 V26). |
| **CampaignMonthStatement** | `campaign_id`, `accounting_period_close_id`, `period_month`, the terms, `sales_sen`, `profit_sen`, `share_sen`, `payable_sen`, `limited_by`, `lines`, `voided_at` | A campaign's fee for one closed month, frozen by the close and voided by a reopen (ADR-118 V30). |
| **PromoCode** | `campaign_id`, `code` (unique forever, uppercase), `discount_percent`, `max_discount_sen` (nullable), `budget_sen`, `is_active`, `starts_at`, `ends_at` | A KOL code (CAMP-2, CAMP-3). Budget used is computed from its redemptions, never a counter. |
| **PromoCodeRedemption** | `promo_code_id`, `order_id` (unique), `amount_sen`, `restored_sen`, `status` (reserved/committed/restored), `over_cap` | One code use on one order (CAMP-5). The order carries `promo_code_id`, `promo_discount_sen` and `attributed_promo_code_id` (CAMP-7). |
| **PromoCodeClick** | `promo_code_id`, `created_at` | One `?promo=` visit (CAMP-6). |

Not modelled here; each ADR holds its own schema: the reseller rebate tables ([ADR-139](./adr/ADR-139-reseller-milestone-rebate.md)), the CS assistant ([ADR-136](./adr/ADR-136-customer-support-assistant.md)), partner applications ([ADR-133](./adr/ADR-133-partner-onboarding.md)), and the supplier ledger with its landed cost pool ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md), [ADR-134](./adr/ADR-134-landed-cost-rate.md)).

---

# 9. Non-Functional Requirements

> **Security & financial-integrity rules are maintained as a standalone checklist in [`foundation-security.md`](./foundation-security.md) — read it before implementing anything that touches auth, money, pricing, supplier calls, or customer PII.** The bullets below are the remaining, non-security NFRs.

- **Responsiveness :** Admin Panel and Storefront must be responsive — mobile, tablet, desktop. Storefront is customer-facing, mobile-first.
- **Scalability :** Platform must support growth to 30+ affiliates (Phase 2) with thousands of daily orders without significant degradation. Database queries must be optimized (indexes, eager loading). Tenant-scoping is enforced at the ORM layer, not per-query by convention.
- **Performance :** Dashboard page load < 2s. End-to-end order processing < 5s (from payment to supplier delivery). Caching for game list, package prices.
- **Resilience :**
  - Supplier API failures must not block the system. Failed deliveries enter a retry queue.
  - A circuit breaker trips per-supplier after repeated failures, preventing cascading timeouts from a down supplier blocking the whole delivery queue.
  - Dashboard must remain accessible even when one supplier is down.
  - The system never relies solely on a supplier webhook/callback for final state — a scheduled reconciliation job independently confirms order and payment status (ORD-10, PAY-3).
- **Error Handling :** All supplier API errors must be logged with full request/response payload, credentials and excess PII redacted. Ops alerts (a failed backup, a long Horizon queue wait, a stale FX rate, a low supplier balance and the rest) are emailed to Settings → Platform "Alert emails", or to every active admin while it is empty (ADR-039 2026-12-20 addendum). Stuck orders, supplier balance and circuit-breaker state are also on the Dashboard (System Health). The low-supplier-balance email goes once per shortage, plus once more at the urgent level (ADR-115 2026-12-20 addendum). UptimeRobot polls `/api/health`, the OpenWA gateway's own health URL and `/api/health/whatsapp` (§16 item 11).
- **Data Privacy :** Player IDs and customer personal data (including validation-response data such as in-game nickname/country) must be handled securely, retained only as long as operationally needed, and never over-logged. No logging of raw credentials. Admin action audit trails, including impersonation.
- **Backup & Recovery :** Automatic daily backup, 7 daily / 4 weekly / 6 monthly retention (ADR-039, ADR-095); the OpenWA gateway's data daily, 14 days. Every archive is encrypted. Manual backup via admin panel. Backups must be downloadable.
- **Multi-language :** Not built: the storefront and admin are English only. More languages, together with more currencies, are a later expansion outside Malaysia (§16 item 117).
- **Financial Integrity :** Every entity representing money (order profit, withdrawal, voucher) is reconstructable from the `LedgerEntry` table alone. No balance is ever the sole record of truth (ADR-002).

---

# 10. Third-Party Integrations

| Service | Function | Notes |
| --- | --- | --- |
| **CHIP** | Payment gateway for FPX, FPX Business `fpx_b2b1` and DuitNow QR (which are switched on: §14). Also membership subscription + reseller wallet top-up checkout | 🟢 **Integrated with live keys since 2026-09-03** (RM1.00 flat FPX fee) — real money proven end-to-end (order `PG-PYAYMRYNUYV0`). Per-purchase `success_callback` (not a portal webhook), RSA signature verification with key-rotation re-fetch. Resolved per method via `PaymentGatewayFactory`. `app:chip-smoke-test`. ADR-022, ADR-068. |
| **HitPay** | Payment gateway for Touch 'n Go (`tng_a`) and GrabPay (`grab_a`, 2%, never paid), storefront and Membership, straight to the wallet with no gateway page | 🟢 **Proven with real money (Touch 'n Go from 2026-12-05); both rows off since 2026-12-11**, when the founder moved the wallets to Curlec for its lower fee. Kept as the fallback, one switch away. 1.90% fee, read from `all_inclusive_fee`. Webhook `POST /api/webhooks/hitpay`: HMAC of the body with the webhook endpoint's own salt, header `Hitpay-Signature`. Payouts from RM5; settlement per gateway (§16 item 212). ADR-022 (2026-12-04 and 2026-12-05 addenda). |
| **Fiuu** | Payment gateway for Touch 'n Go (`tng_f`, 1.5%) and GrabPay (`grab_f`, 1.4%) through Seamless, storefront and Membership, RM2,000 at most per order; Fiuu is SST-exempt | 🟡 **Live for Touch 'n Go (`tng_f` on, Curlec's `tng_b` off); GrabPay still on Curlec (`grab_f` off); settlement sync (PR B) not built** (§16 item 232). Checkout stores a `seamless` hand-off; our own hashed script on it posts the signed fields to Fiuu and follows the answer to the wallet: TNG's cashier on a computer, Fiuu's Touch 'n Go intermediate page on a phone (it opens the TNG app), Grab's login for GrabPay. `orderid` = `payment_ref` = our reference. Webhook `POST /api/webhooks/fiuu`, form-encoded: `skey` with the Secret Key; Fiuu posts `currency=RM`, read as MYR; the callback is answered `CBTOKEN:MPSTATOK`; always 2xx once signed. Status by `q_oid_batch` / `q_by_oid`; no Fiuu transaction yet is Pending, and the payable window ends it. Middleware: Test checks the keys; "Open payment page" opens a real RM1 hand-off. A second paid transaction for one record is alerted (Fiuu and Curlec carry a transaction id). ADR-022 (2026-12-19 Fiuu addendum). |
| **Curlec** | Payment gateway for Touch 'n Go (`tng_b`), GrabPay (`grab_b`) and Boost (`boost_b`) through S2S Redirect, storefront and Membership; 1.5% (Curlec charges no SST on its fees) | 🟢 **Live since 2026-12-11** (founder): `tng_b` and `grab_b` on, `boost_b` off; Touch 'n Go paid with real money, webhook received. One Curlec order per attempt (`receipt` = our reference), `payment_ref` = the Curlec order id. Its HTML is reduced to a wallet URL or a form that our own hand-off page posts. The customer returns through `POST /api/payments/return/{token}` to the order's status page. Webhook `POST /api/webhooks/curlec`: HMAC of the body with the webhook secret, header `X-Razorpay-Signature`; always 2xx once signed. An attempt ends at the payable window (Curlec reports no expiry). Settlements are synced like HitPay's: a `processed` settlement is a payout dated by its `created_at` in Malaysia, its rows from the recon report (PR B). ADR-022 (2026-12-11 Curlec addendum). |
| **~~Xendit~~** | ~~International payment processing~~ | **Removed entirely 2026-09-01** (ADR-022 addendum). Code archived to branch `archive/xendit-gateway` + tag `xendit-archive-2026-09-01`. International acceptance is gone, not dormant — its own grilled ADR if cross-border selling becomes real. xenPlatform was never adopted (ADR-059 decision 6 — the ledger splits partner money, not the gateway). |
| **Gamevion** | Supplier — game credit catalog, price feed, order creation/fulfillment | The backup supplier, MYR-billed, on `gamevion.cloud` since release #705 (ADR-137; the old `api.gamevion.com` contract of ADR-040 is retired). One `gvk_` Bearer key from the IP `159.223.39.16`; references `{game}:{sku}`; our reference is its `client_ref` (a repeat never charges twice); delivery by a signed `order.updated` webhook or a read-first status check. Only the games ticked in `/middleware` sync. Unfunded (no deposit recorded, balance RM 0) and none of its packages on yet. ADR-006/137. |
| **Digiflazz** | Second supplier — Indonesian H2H aggregator (game and data SKUs) | **The only live supplier.** Prod key wired 2026-09-02, **funded 2026-09-15**, delivering real orders. IDR→MYR at the landed cost rate, what the deposit actually cost (ADR-134, revising ADR-033). Inbound `POST /api/webhooks/digiflazz` (HMAC-SHA1 `X-Hub-Signature` + IP allowlist). Topup has no rate limit; the full price list is limited to 1 call per 5 min (`rc 83`), per Digiflazz CS on 2026-09-29. Same-`ref_id` re-submit replays the stored outcome, which ADR-102's 2026-09-29 addendum relies on. ADR-030/067/069. |
| **Supplier API(s) — general** | The Adapter contract all suppliers implement | Confirmed to vary significantly per supplier (auth, response envelopes, validation availability per-game, idempotency). All access goes through the Adapter layer (§6.21), resolved per-order by `supplier_id` (`SupplierAdapterFactory`, ADR-031). Onboarding a new supplier = a new adapter, enforced from MVP (ADR-006). |
| **OpenWA** | WhatsApp gateway, two sessions. `reseller-bot` runs the Reseller Bot channel (`.order` / `.baki` / `.listharga` / `.topupbaki`; `.batalbaki` from ADR-135) and, since ADR-125, supplier-group posts and commands (`.done` / `.gagal` / `.pending`). `customer-support` (+60 11-4301 3150) sends customer voucher codes and opted-in Delivered receipts, and receives opt-in/`STOP`; a sender shown only as a privacy id (`@lid`) is answered in its own chat (ADR-116, 2026-11-01 addendum); the CS assistant reads its inbound chats to draft answers (ADR-136) | Self-hosted on the prod box, v0.30.3 since 2026-11-20 (upgrade history: build-log; runs from `~/openwa-deploy/releases/<tag>` with `data/` and `.env` shared, `~/OpenWA` a symlink to the live release, upgraded with `scripts/openwa-upgrade.sh`, ADR-114 2026-11-02 addendum; daemon runs `node dist/main`, no rebuild on restart; `data/` + `.env` backed up nightly to R2, encrypted, ADR-039 2026-10-22 addendum; `MESSAGE_RETENTION_DAYS=90` since 2026-10-25), Baileys engine, `AUTO_START_SESSIONS=true` since 2026-10-14 (sessions come back by themselves after a restart), `BAILEYS_MARK_ONLINE_ON_CONNECT=false` since 2026-10-17 (the paired phones keep their notifications). `SEND_PACING` is on (warm-up and cold caps) and `SIMULATE_TYPING` is on. Inbound `OpenWaWebhookController` (HMAC `X-OpenWA-Signature`) routes by `sessionId`. The CS key also answers the phone → `@lid` lookup (`GET /contacts/{number}/lid`, v0.27.1+). ADR-075/076/114/116. |
| **Plunk**, **Resend** fallback | Transactional email — the order payment receipt (ADR-116 2026-12-06 addendum), membership OTP, receipts and renewal reminders, Night Market opening, partner-portal invites, domain-status mails, and ops alerts (backup failure, Horizon long-wait, stale FX rate, email fallback). Every other customer order message goes by WhatsApp (ADR-116). Customer emails go out in the storefront brand's name from `noreply@pekangame.com` (`MAIL_SENDER_EMAIL`, one sender for both) | API-based, both behind `TransactionalMailer` (ADR-027 2026-12-19 addendum). Plunk first (`PLUNK_API_KEY`, pay-as-you-go €0.001 an email, no daily cap); any Plunk failure sends through Resend (`RESEND_API_KEY`, Free plan: 3,000 a month, 100 a day, §16 item 223), and an account or connection failure skips Plunk for 10 minutes with one admin alert. Settings → Platform "Send email through Plunk first" off = Resend only. `pekangame.com` verified in both; Resend click and open tracking off. ADR-027/068. |
| **Laravel Reverb** | Realtime broadcasting — order-status push, replaces application-level polling on the customer buy-flow | Self-hosted WebSocket server + Echo client. ADR-047, ADR-071 PR4. |
| **Vercel** | Custom-domain provisioning for Affiliate whitelabel storefronts | `AffiliateDomainProvider` seam (Vercel / no-op). `affiliate_domains` table, self-serve onboarding, provider opacity in the portal; a domain may bring a `www` redirect twin (`redirects_to_domain_id`, ADR-060 second 2026-10-30 addendum). ADR-060 (reverses decision 3's Cloudflare-for-SaaS), ADR-078. |
| **Anthropic (Claude)** | CS assistant drafts on the CS WhatsApp number (Claude Haiku 5.5, chosen in run #3) | [ADR-136](./adr/ADR-136-customer-support-assistant.md); the answer and judge models are set in the panel; the API does not train on inputs. |
| **Google Gemini** | Admin Reports assistant over curated read-only SQL views; also selectable as a CS assistant model | [ADR-087](./adr/ADR-087-admin-reports-llm-assistant.md), ADR-136; paid tier, no training on inputs. |
| **Player validators (isan, UniPlay, RedxGame)** | Pre-payment player-ID check where a game has a validator profile (MID-8) | Supplier-independent ([ADR-005](./adr/ADR-005-player-id-pre-payment-validation-is-not.md) addenda); the public Game ID Checker uses the same chain ([ADR-123](./adr/ADR-123-public-game-id-checker.md)). |
| **Cloudflare** | Proxy in front of `api.`; Turnstile (Game ID Checker, the public reseller application); R2 storage (gallery, backups, accounting receipts, KYC documents) | [ADR-095](./adr/ADR-095-cloudflare-r2-storage-cutover.md) (R2), [ADR-123](./adr/ADR-123-public-game-id-checker.md) and [ADR-133](./adr/ADR-133-partner-onboarding.md) (Turnstile). |
| **Google Analytics (GA4) / Facebook Pixel / TikTok Pixel** | Website analytics + ad conversion tracking | IDs from Settings (per-brand for Affiliates). |

---

# 11. Proposed Features / Future Phases

The scheduled roadmap lives in §16 and build status in §15; neither is restated here.

Unscheduled ideas, not on the backlog:

- ~~**Automated Customer Support Chatbot.**~~ Now on the roadmap as the CS WhatsApp assistant ([ADR-136](./adr/ADR-136-customer-support-assistant.md), §16 item 158; Shadow since 2026-11-04). The WhatsApp status card (ADR-116) and the Reseller bot (ADR-075) cover order tracking.
- **Mobile Native Apps.** React Native or Flutter apps for the customer storefront experience.
- **Loyalty & Rewards Program.** Points system for customers based on order frequency/value.
- **Affiliate Marketing Module.** Third-party affiliate referral with commission tracking.
- **Cross-Affiliate Inventory Sharing.** Route orders to best-available supplier when one affiliate's preferred supplier is low on balance.
- **Automated Refund Decisions for retail orders.** Move from manual admin approval (MVP default, per Open Question resolution below) to rules-based automation once enough fraud/failure pattern data exists. (A failed wallet order is already refunded automatically, ADR-139; reactivation is automated, ADR-147.)

---

# 12. Open Questions / TBD

**Resolved during foundation audit (2026-07-23):** see [`adr.md`](./adr.md) for full rationale on payment gateway (ADR-001), refund policy (ADR-004), reseller tiering/scope (ADR-003), and frontend stack (ADR-009, superseding ADR-008).

**Resolved during Withdrawal/Voucher implementation (2026-07-24):** maker-checker thresholds — Withdrawal (WTH-5) is RM 2,000, `WITHDRAWAL_MAKER_CHECKER_THRESHOLD_SEN`; Voucher (VCH-6) is RM 500, `VOUCHER_MAKER_CHECKER_THRESHOLD_SEN`, and turned out to be a **different maker-checker mechanism**, not the same one at a different amount — see VCH-6's row in §6.11 and `foundation-security.md` §1 for why. ~~xenPlatform sub-account type is OWNED, not MANAGED~~ — moot: xenPlatform dropped entirely ([ADR-059](./adr/ADR-059-reseller-portal.md)).

**Resolved during the reseller batch grilling (2026-08-30, ADR-056..061):** wholesale pricing model (paid tiers, cost-anchored — ADR-056); tenant isolation mechanism (`BelongsToReseller` + global scope — ADR-057); partner auth (separate `affiliate` guard — ADR-058, guard renamed from `reseller` in ADR-072); partner domains use **custom domains only, no subdomains** (ADR-060 — TLS/provisioning is **Vercel-native custom domains**, not Cloudflare for SaaS; decision 3 was reversed 2026-09-06); money model — platform collects all retail centrally, ledger splits, no xenPlatform (ADR-059); the platform owner stops being a special case — every storefront is an `Affiliate` row (ADR-061, entity renamed from `Reseller` in ADR-072).

**Resolved during Database Backups build (2026-08-26):** backup storage target — `BACKUP_DISK`-configurable, defaults to local disk; the local-disk single-point-of-failure risk is explicitly tracked as a known gap, not an oversight (ADR-039). Closed since: prod runs `BACKUP_DISK=r2_backups` (ADR-095), and finance receipts moved to `r2_accounting` on 2026-10-08 (§16 item 56).

**Still open:**

- Blacklist data source: internal chargeback history only, or also manually curated from known fraud reports? Needs a policy for false-positive appeal.
- Multi-region payment routing (other countries → their own gateway). Malaysia now runs on gateways chosen per method (CHIP, Curlec, HitPay; ADR-022); regions: ADR-154, §16 item 117.

---

# 13. Glossary

- **Supplier Middleware :** System layer that handles API communication with game credit suppliers via the Adapter layer. Provides product matching, price sync, player validation (where available), and order delivery.
- **Adapter / Normalizer :** A per-supplier module implementing a common internal interface, translating that supplier's specific auth/response format into one canonical shape so business logic never depends on raw supplier response structure (6.21).
- **Ledger Entry :** An immutable, append-only record of a single credit or debit against the platform's, an affiliate's or a reseller wallet's balance. Balance is always a derived SUM, never a directly-mutated field (ADR-002).
- **Idempotency Key / Reference Number :** A unique identifier generated before the first attempt at a money-moving or order-creating API call, reused on every retry of that same logical operation so a retried request cannot create a duplicate effect.
- **Envelope / Envelope Ledger :** What company money is set aside for (Capital Rolling, Marketing Budget, …), never where it sits. Supplier top-ups, gateway payouts and moves between the company's own accounts never touch an envelope ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-10-10 addendum).
- **Posting :** One Envelope Ledger action: a header (type, date, receipt, director) over signed lines into or out of envelopes. Types: funding (loan or share capital), transfer, expense, director-paid expense, repayment, distribution, and profit allocation (month close only). Corrected only by a void (a reversal posting).
- **Director loan balance :** What the company owes one director: loans + director-paid expenses − repayments, computed from postings, never stored.
- **Operating profit :** The month's profit as `MonthlyAccountingSummaryService::operatingProfit()` defines it (ADR-083 2026-10-10 addendum, decision 11). Excludes compensation vouchers (a liability) and envelope expenses (already out of their envelopes).
- **Month close :** Once per ended KL month, in order from September 2026: allocates exactly the operating profit (plus any prior-month adjustment) to envelopes, snapshots the cash accounts, and checks the cash equation. Only the latest close can be reopened.
- **Product (Reports) :** What a customer bought, as the storefront shows it: the same game and denomination, else the same catalog code, else the package alone (`Package::productKey()`, ADR-034's dedup). A combo and a native package of the same amount are one product. Each order keeps a snapshot (`orders.product_key`, `product_name`) taken when it is created, so a resend swap never moves it ([ADR-104](./adr/ADR-104-admin-panel-visual-redesign.md) 2026-11-03 addendum).
- **Prior-month adjustment :** How much earlier closed months' live operating profit has moved since they were closed; carried into the next close so a closed month is never rewritten.
- **Cash equation / gap :** At a close, what the company holds (cash accounts, supplier prepaid, gateway payments not yet settled, per gateway) minus what it owes or has set aside (envelopes, wallets, affiliate earnings and unpaid withdrawals, vouchers outstanding, undelivered orders, reseller rebates earned and not claimed). A gap above RM1 needs a written note.
- **Rebate milestone :** One step of a reseller's monthly rebate ladder for one month: reach the step's recognised sales, get its fixed RM reward, capped at a share of our actual profit on that reseller's orders. A step is earned when reached and claimed in the portal into Purchase Balance. An unclaimed step lapses at 00:00 KL on the 1st of the month after next ([ADR-139](./adr/ADR-139-reseller-milestone-rebate.md)).
- **Unspent rebate :** The part of a reseller's Purchase Balance that came from rebate claims and is not spent yet. It is derived by replaying the wallet ledger (a purchase spends rebate first), never stored, and forfeited when the account closes (`UnspentRebate`, ADR-139 decision 14).
- **Rebate breakage :** Unspent rebate forfeited at account closure, booked as income. A lapsed unclaimed reward is not breakage: it reverses the rebate line in the month it lapses (ADR-139 accountant addendum).
- **Maker-Checker :** A dual-control pattern where the person who initiates a sensitive action (large withdrawal, WTH-5; a large voucher is a role gate only, VCH-6) cannot also be the sole approver of that same action.
- **Cost Price :** What a package costs us from its supplier, in sen. For an API supplier billed in a foreign currency it is converted at the landed cost rate (below). Base for all markup calculations.
- **Landed cost rate :** What one unit of a supplier's currency actually cost us: a moving average over our deposits, prepaid transfer fees included. Used at both FX seams, Price Sync and delivery; the market mid-rate is display-only ([ADR-134](./adr/ADR-134-landed-cost-rate.md), revising ADR-033).
- **System Markup :** Profit percentage added on top of cost price (system's margin).
- **Affiliate Markup :** Profit percentage an affiliate adds on top of their wholesale base (`affiliates.markup_pct`, capped by `max_markup_pct`). Real since [ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md); an `is_owned` brand has none (forced 0 and ignored at pricing, ADR-061 2026-10-30 addendum: all margin books as `platform_profit`). Applied at checkout — ADR-060. Renamed from "Reseller Markup" 2026-09-04, [ADR-072](./adr/ADR-072-reseller-system-split.md) PR-A.
- **Off at supplier :** A package switched off for a supplier reason (`supplier_sync`, `supplier_issue`, `unfunded`). It goes back on sale by itself at the first sync that sees it active again; an admin can only Dismiss it to keep it off (ADR-147, replacing ADR-100's Pending Reactivation queue). See §7.3.
- **Player ID :** Unique identifier for a player within a game (username, user ID, or character ID).
- **Server ID :** Server identifier within a game (for games with multiple servers).
- **Region Validator :** Mapping of country codes to game variants (e.g. MY → Malaysia variant, ID → Indonesia variant).
- **Game ID Checker :** The public storefront page (`/check-id`, [ADR-123](./adr/ADR-123-public-game-id-checker.md)) where anyone checks a player ID and is told the nickname and **our store** for that account. Separate from checkout's validation: its own endpoint, limits and table (`public_player_checks`), and it never approves a checkout.
- **Content locale :** The language a game's page content is written in: `ms` for Malaysia, `en` for Singapore and the Philippines, which share one English set. Each locale is published on its own; a region shows only its locale's content (`Region::locale()`, [ADR-140](./adr/ADR-140-seo-meta-strategy-and-game-content.md) 2026-12-17 addendum).
- **Game family (checker) :** One validator profile shown on the Game ID Checker (Mobile Legends, Free Fire, …), with its own public name, URL slug and image. A family spans the region stores that profile maps to (e.g. Mobile Legends → Mobile Legends Malaysia / Indonesia / …).
- **Dry Run :** Testing mode for API calls without creating real orders or deducting balance.
- **Stuck Order :** Order that is "paid" but not yet "delivered" beyond a threshold (e.g. 5 minutes).
- **Multi-Tenant :** Architecture where a single system instance serves multiple affiliates (tenants) with data isolation. Schema-ready from MVP (ADR-003); used by Affiliate storefronts (ADR-060/061).
- **xenPlatform :** Xendit's sub-account payment-splitting product. Never adopted ([ADR-059](./adr/ADR-059-reseller-portal.md) decision 6): the platform collects all money in its own gateway accounts and the ledger does the split. Founder, 2026-10-12: its fee is too high and no other platform that splits payments was found, so it is not planned.
- **Blacklist :** Internal, platform-owned list of player IDs/contacts blocked from ordering due to prior fraud/chargeback history, independent of any supplier-side blacklist (ADR-007).
- **Method Key :** A stable identifier for a real-world payment method (e.g. `tng`, `fpx_maybank2u`, `grabpay`) independent of which `PaymentGateway` processes it — distinct from `channel_code` (gateway-specific, unique per `payment_methods` row) and `category` (coarser grouping like `fpx`/`ewallet` that legitimately holds several different active methods at once). Exists so at most one gateway's row for the same customer-facing method can be active at a time (ADR-022's newest addendum).
- **Voucher Merge :** An admin-triggered, opt-in action that consolidates two or more of one customer's active vouchers into a single new code, sized to the sources' combined `remaining` (not their original `amount`). The sources are voided (`status = 'merged'`, `remaining = 0`) — never deleted — and no `ledger_entries` row is written, since a merge creates no new cost: an admin-issued source's cost was booked at its own issuance, and a compensation source is customer cash that never debits the ledger (ADR-024 2026-10-12 addendum). An expired source cannot be merged (ADR-036 2026-10-12 addendum), nor can a voucher an order is still using, and if any source has no expiry the merged voucher can't have one (ADR-036 2026-11-07 addendum). Distinct from *redemption* (spending a voucher at checkout) and from Path B's *restore* (giving a reserved amount back to `remaining`) — a merge never happens automatically and is never part of the checkout flow itself (ADR-036).
- **Voucher Expiry :** A voucher is expired when `expires_at` is set and past (`Voucher::isExpired()`). Nothing sets `status` to `expired`; the stored status stays `active`. Checkout and merge refuse it, and admin screens show it as expired through `display_status` (§16 item 84). The Monthly Summary's breakage reads `expires_at` too. Only gift credit (Path A) can expire: a compensation voucher never does (ADR-036 2026-11-07 addendum).
- **Membership Renewal Reminder :** An email to a member 3 days before (`before`) and 1 day after (`after`) their paid-through date, counted in Malaysia days, one of each per paid-through period (`membership_reminders`). Not marketing; no unsubscribe. A WhatsApp reminder the day before the end goes to a member who opted in by message (`MEMBER REMIND ON <host> <code>`), behind a Settings switch (ADR-068 2026-11-29 addendum, §16 item 85).
- **Customer (Customer Analytics) :** Not a stored entity — a derived grouping of `Order` rows by `customer_email`, computed at query time. This does not reopen ADR-011 (guest checkout, no `Customer` model/login); it's the same field Reports already surfaces as `latest_order.customer_email`, now used as a grouping key (ADR-049).
- **Standard Selling Price :** The platform owner's own guest/non-member retail price — `cost_price × (1 + package.markup_percent)`. Renamed from `reseller_cost_price` 2026-08-29 once its usage was recognized as never affiliate-specific — see Affiliate Wholesale Tier below and [ADR-027](./adr/ADR-027-vip-membership.md).
- **Affiliate Wholesale Tier :** A paid, admin-CRUD-managed row in `affiliate_membership_tiers` that an affiliate subscribes to monthly to unlock a lower `cost_price`-based wholesale rate for their own purchases from the platform. Fully independent of consumer VIP Membership (ADR-027) — no membership feature exists on any *third-party* affiliate storefront, and an affiliate's tier is never derived from anything their own downstream customers do. An unpaid or lapsed affiliate (past a ~3-day grace period) falls back to Standard Selling Price, the same price a guest pays — not a shutdown, just the walk-in rate, self-correcting on payment. Code: `affiliate_membership_tiers` + `affiliate_subscriptions`, `PricingService::calculateForAffiliate()`, `AffiliateTierFeeService` + grace/lapse state machine, `ChargeAffiliateTierFeesCommand` ([ADR-056](./adr/ADR-056-reseller-wholesale-pricing-subscription-tiers.md); admin CRUD ADR-058 58b; checkout ADR-060). Renamed from "Reseller Wholesale Tier" (and `calculateForReseller()`) 2026-09-04, [ADR-072](./adr/ADR-072-reseller-system-split.md) PR-A.
- **`is_owned` affiliate :** A storefront the founder owns (our brand), flagged `affiliates.is_owned` ([ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md); entity renamed from `Reseller`/`resellers` 2026-09-04, [ADR-072](./adr/ADR-072-reseller-system-split.md) PR-A). Its contribution is internal money, not a payable; it has no markup and no wholesale tier (ADR-061 2026-10-30 addendum): it prices on the standard chain and every margin books as `platform_profit`; it may run consumer Membership. Contrast a third-party affiliate (`is_owned = false`) — feature-limited, **no consumer Membership** (the founder's chosen differentiator). Replaces the `business_name = 'Platform Owner'` magic string.
- **`is_primary` affiliate :** The single `is_owned` row (`affiliates.is_primary`, DB-enforced as exactly one via a nullable-unique index) that every non-`Host` code path resolves to — console commands, queue jobs, migrations, not-yet-brand-aware admin screens — via `Affiliate::primary()`. Never deletable. [ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md). Since ADR-060, storefront requests resolve their brand by `Host`; `is_primary` stays only the fallback.
- **`Reseller` (wallet) :** Distinct from `Affiliate` (whitelabel storefront partner, above) — a `Reseller` spends from a prepaid deposit balance and never withdraws it; the only money it receives is a refund or a claimed rebate, both credited to that balance ([ADR-139](./adr/ADR-139-reseller-milestone-rebate.md)); buffers the platform's own working capital against Digiflazz/Gamevion running dry. Split out of the original single `Reseller` table and renamed from it 2026-09-04 ([ADR-072](./adr/ADR-072-reseller-system-split.md)/[ADR-073](./adr/ADR-073-reseller-wallet.md)). Assigned a `reseller_tiers` markup tier (admin-managed, zero self-serve pricing); orders it places carry `orders.wallet_reseller_id` and `pricing_basis = 'reseller-wallet'`, with `affiliate_profit` always `0` by construction (`PricingService::calculateForAffiliate(affiliateMarkupPct: 0.0)`, [ADR-073](./adr/ADR-073-reseller-wallet.md) decision 1) — the markup is realized as ordinary `platform_profit` instead. Two ordering interfaces share one order-placement contract (`ResellerOrderPlacementService::placeOrder()`, [ADR-073](./adr/ADR-073-reseller-wallet.md) decision 4): the **Reseller API** (per-tenant `reseller_api_keys`, [ADR-074](./adr/ADR-074-reseller-api-channel.md)) and the **Reseller Bot** (WhatsApp via OpenWA, group-identity mapping, [ADR-075](./adr/ADR-075-reseller-bot-channel.md)).
- **Purchase Balance :** The name a Reseller sees for the wallet below (portal, Reseller API text, bot, receipts), and "Add Balance" for a top-up, per CHIP's activation condition (ADR-131 decision 1): "wallet" and "e-wallet" suggest a regulated e-money product. Display name only: the code, the admin panel, the ledger types and the API field names keep "wallet".
- **Wallet ledger types :** The `ledger_entries.type` values a `Reseller` (wallet) account's own ledger carries (owner type `reseller_wallet`). The one list is the `WalletEntryType` enum; every writer takes its type from there. **Wallet Top-up** — a credit, written by either of two equal-standing paths: an admin's manual credit (`ResellerWalletService::manualCredit()`, PR-C, with an optional receipt/proof file) or the reseller's own self-serve CHIP checkout (`ResellerWalletService::completeTopup()`, PR-G, ADR-073 decision 3(a) — a `wallet_topup_attempts` row, `pending → paid/failed/expired`, capped at one `pending` attempt at a time). **Wallet Debit** — the synchronous spend at order-placement time (`ResellerOrderPlacementService::placeOrder()`, PR-D), the tier-priced cost of one order, debited from the same `LedgerService::debit()` primitive every other debit in this codebase uses. **Wallet Refund** — a credit reversing a specific debit, written only by `OrderSettlementService::settle()`: automatically within a minute for a Failed order (ADR-139 decisions 26–29), by an admin for a partial delivery or a Failed order held for a late supplier success. An internal-credit reversal, not a reopening of [ADR-004](./adr/ADR-004-no-cash-refunds-ever.md)'s "no cash refund" policy: the money stays in Purchase Balance. **Wallet Rebate** — a credit when the reseller claims a rebate milestone (`RebateClaimService`, ADR-139). **Wallet Rebate Forfeit** and **Wallet Closure Refund** — the two debits at account closure (`ResellerClosureService`, ADR-131 decisions 12–16): unspent rebate is forfeited, then the remaining balance is refunded by bank transfer.
- **`reseller_code` / `catalog_code` :** The stable, human-readable product-code scheme both Reseller channels order against, since a raw `Package.id` is unstable across a supplier swap (ADR-031/SYNC-5/6). `games.reseller_code` (`[A-Z]{2,10}`, globally unique) identifies the game; a package resolves via `{reseller_code}-{denomination}` for a numeric-value package (e.g. `MLMY-14`) or `{reseller_code}-{catalog_code}` for a bundle/pass with no inherent numeric value (e.g. `MLMY-P1`, `packages.catalog_code` — must contain a letter, mutually exclusive with `denomination`). Two independent equivalence-key spaces by construction, so a bundle can never falsely dedup against an unrelated real-value package. Resolved by the shared `Package::cheapestActiveFor()` / `ResellerCatalogService::resolveByCode()` seam ([ADR-074](./adr/ADR-074-reseller-api-channel.md)/[ADR-075](./adr/ADR-075-reseller-bot-channel.md) catalog-code addendum, built PR-E0).
- **Campaign :** A KOL/influencer marketing push — the grouping parent for one-or-more `PromoCode`s, with its own monthly fee schedule, and the unit `ReportService::campaignBreakdown()` rolls a KOL's attributed sales and ledger profit up against (Customer Analytics has no campaign filter in v1). Distinct from `Affiliate` (a branded storefront the KOL would have to actively run) — a `Campaign` lets the platform pay a KOL without them operating any storefront at all ([ADR-118](./adr/ADR-118-marketing-campaigns.md)).
- **PromoCode :** A multi-use discount code under one `Campaign`, redeemable by many different customers (contrast `Voucher`, below, which is locked to one named customer). A percentage off the Standard price only (never Member pricing, ResellerWallet or Joki), shown to the customer as RM saved, one per customer per brand, for new customers only, with its own budget cap — never shares a budget with a sibling `PromoCode` under the same `Campaign`, so multiple codes (e.g. one per KOL or platform) can be compared fairly ([ADR-118](./adr/ADR-118-marketing-campaigns.md)).
- **Attributed order :** An order stamped once, at creation, with the KOL code that brought its customer (`orders.attributed_promo_code_id`): the code redeemed on it, or for a later order the code that customer redeemed before on that brand. Never rewritten; the scorecard shows redeemed and attributed-only orders apart ([ADR-118](./adr/ADR-118-marketing-campaigns.md) V6).
- **Qualified new customer :** A customer a KOL code brought in whose first order is at least the panel minimum (RM10) or who bought again. The scorecard's CAC divides by this count, so tiny one-off orders can't pad it ([ADR-118](./adr/ADR-118-marketing-campaigns.md) V14).
- **CAC (campaign) :** A campaign's accrued KOL fees for the period ÷ its qualified new customers. Fees by month of service, never payment date. With a panel target and trial length set, the campaign page gives a verdict after the trial ([ADR-118](./adr/ADR-118-marketing-campaigns.md) V14, PR 4 notes).
- **Order Credential :** A customer's game-account login held for one order in its own encrypted table (`order_credentials`), never on `orders`; revealed only to a super_admin with MFA step-up and an audit row, wiped once the order closes ([ADR-124](./adr/ADR-124-customer-account-credentials.md)). Written at checkout for a login game ([ADR-125](./adr/ADR-125-login-top-up-manual-supplier.md) PR 1b). Build status: §15.
- **Login Top-up :** A top-up the supplier performs by logging in to the customer's account (Roblox, eFootball), not by player ID; packages are entered by hand at an agreed cost ([ADR-125](./adr/ADR-125-login-top-up-manual-supplier.md)). Build status: §15.
- **Manual Supplier :** A supplier with no API (`suppliers.driver = manual`), behind the same `SupplierAdapter` seam; it confirms or fails each order from its WhatsApp group (`.done` / `.gagal`) or the admin Manual Queue fallback ([ADR-125](./adr/ADR-125-login-top-up-manual-supplier.md)). Build status: §15.
- **Manual Queue :** The admin list of paid orders waiting on a manual supplier (the fallback to the supplier's WhatsApp group, [ADR-125](./adr/ADR-125-login-top-up-manual-supplier.md) PR 2b); Delivered defaults to the agreed `cost_price` (a different real cost needs a reason, decision 36) and goes through `finalizePendingDelivery()`, like every other confirmation. Build status: §15.
- **Funding Mode :** `suppliers.funding_mode`, `prepaid` (we hold a balance with them; every API supplier) or `pay_after` (we owe them after delivery, a payable). A manual supplier picks one in the panel; every penjoki is `pay_after` (ADR-126 decision 8).
- **Joki / Penjoki :** Joki is a rank-boosting service (MLBB first, owned brands only): the customer picks a current and target rank and hands over their login. A penjoki is the player who does it, modelled as a `pay_after` manual supplier (`suppliers.joki_role = penjoki`) with their own WhatsApp group ([ADR-126](./adr/ADR-126-joki-mlbb.md)). Build status: §15.
- **Assignment pool :** The one supplier (`suppliers.joki_role = pool`) a paid joki order waits on until an admin assigns a penjoki. It posts to no group, mints no login link, gets no reminder, is never Delivered (Failed is allowed) and is switched only by the Joki switch (ADR-126 decision 15).
- **Mythic Grading :** The 10 placement matches an MLBB account plays when it first reaches Mythic. Joki sells it at one flat price that guarantees Mythic 15★ (`grading_lands_at_stars`); only stars past that are charged per star (ADR-126 2026-10-23 PR 2b addendum).
- **Pricing basis :** `orders.pricing_basis`, which price chain an order was priced on: Standard (guest), Member, Affiliate (a third-party brand's markup), ResellerWallet (tier markup) or Fixed. The one list is the `PricingBasis` enum.
- **Order payment receipt :** The email a storefront buyer gets when their order becomes Paid, in the brand's name, on any gateway or a voucher full cover (ADR-116 2026-12-06 addendum). Not the WhatsApp **Delivered receipt** (status card after delivery, opt-in only), the **membership receipt** (a Membership payment) or the **Purchase Balance Payment Receipt** (a reseller's Add Balance, in the portal's Billing tab).
- **Fixed pricing basis :** `PricingBasis::Fixed`, a joki order's price from the server's rate table, with cost = price × the penjoki's payout share and no affiliate markup (ADR-126 decision 2).

---

# 14. Build Status

**Where things stand.** Checked read-only on prod 2026-12-06 unless a line gives
its own date. This section holds the current state only; rewrite a line when it
changes, and put the history in `build-log.md`.

The platform is live in production: storefront (plus every Affiliate whitelabel
brand), admin panel, Affiliate/Reseller portal and the developer-docs site.
Payments run on **CHIP** (FPX, DuitNow QR) and **Curlec** (Touch 'n Go and
GrabPay since 2026-12-11; Boost off), both proven with real money. **HitPay**
(proven on Touch 'n Go from 2026-12-05) has its wallet rows off since the switch
to Curlec and stays as the fallback. **Digiflazz is the only live
supplier** (funded 2026-09-15). **Gamevion** (MYR-billed, the backup supplier)
is on its new API at `gamevion.cloud` (ADR-137) but switched off since
2026-11-16 (sync timeouts, §16 item 177), unfunded, not used by founder decision
(§16 item 162), and its API key was refused on 2026-11-24, so it needs a new key
first. No customer order has ever been routed to it. Two manual (`pay_after`)
suppliers are on: **Gamevion Manual** (Login Top-ups for Roblox, from its
WhatsApp group, ADR-125) and the joki assignment pool (ADR-126). **Email** goes
through **Plunk** (pay-as-you-go), with **Resend** (Free plan, 100 a day, §16 item 223) as the
fallback since 2026-12-19 (ADR-027 2026-12-19 addendum).

**Customers.**
- **Storefront brands:** PekanGame (the primary brand); **OhahaStore** (`ohahastore.com`, owned, payments approved 2026-10-30); **PajoStore** (`pajostore.com`, a third-party affiliate, payments approved 2026-11-09; the founder confirmed with CHIP that it may collect payments, 2026-11-11); **SabiqMarket** (`sabiqmarket.com`, owned, created and payments approved 2026-12-01).
- **Reseller wallet:** active: AyrisShop (orders the most), JA Gaming and FixFast (test). Deactivated as dormant (ADR-142): Naeem Industries (2026-11-24) and KZMartMY (2026-11-28).
- **Test accounts:** **FixFast** (a reseller; its login was given to CHIP for its review) and **FixFast Demo** (an affiliate on `fixfastapp.com`, payments not approved). All-time counts include the founder's early tests.
- **Snapshot (prod, 2026-12-12):** 1,766 paid retail orders from 869 customer emails (PajoStore 887, PekanGame 460, OhahaStore 271, SabiqMarket 144, FixFast Demo 4); 134 paid wallet orders; 24 active members; paid retail orders by gateway: CHIP 1,627, HitPay 130, Curlec 8 (one more is covered in full by a voucher). These numbers live only here; refresh the line rather than restating them elsewhere.

**Switched on by the founder.**
- **Membership** is on (PekanGame and OhahaStore, checked 2026-11-22; an affiliate never has it). Its WhatsApp reminder is on (`membership_whatsapp_reminders_enabled`, checked 2026-12-18; §16 item 85).
- **Customer WhatsApp notifications** (ADR-116) are on.
- **Night Market** (ADR-141) is on, globally and for PekanGame and OhahaStore (since 2026-11-28).
- **Public reseller applications** (ADR-133) are open.
- **The CS assistant** (ADR-136) runs in **Shadow** since 2026-11-04: it drafts and never sends, until a category meets the Live gate (§16 item 158).
- **Joki MLBB** (ADR-126): PekanGame's own switch is on but the global switch is off, so no brand sells joki (checked 2026-11-22).
- **PekanClip** (ADR-148): sign-ups closed (`clipper_signups_open` off); launch checklist §16 item 203.
- **Digiflazz seller optimizer** (ADR-146): 37 games on Auto (prod, 2026-12-09). Mode Live since 2026-12-13 (first Live run through Chrome: #79). Cloudflare blocks the server from the buyer panel, so every panel call goes through the Chrome relay on the founder's Mac, which must be awake with Chrome open at the run times (§16 item 219).
- **Multi-region** (ADR-154): PekanGame sells in Singapore and the Philippines since 2026-12-17 (`affiliates.regions` = SG, PH; no other brand). Both quotes come from the daily HitPay probe (buffer 0.5%). Singapore pays with PayNow and has no Membership until §16 item 228; the Philippines pays with QR Ph or GCash and sells Membership through GCash. The first SGD payment (PayNow, 2026-12-17) was paid, confirmed by webhook and delivered; the Philippines has no payment yet, and the region counts as open only after both (§16 item 117).
- **Reseller dormancy** (ADR-142) is on since 2026-11-17: a reseller with no transaction is warned on day 4 and deactivated on day 7.
- **The reseller rebate** (ADR-139): the first ladder is in effect since 2026-12-01.
- **Storefront tracking** (ADR-151): PekanGame has GA4, Meta, TikTok and Clarity; no other brand has IDs (§16 item 209).
- **Storefront facts** (ADR-140, Settings → Customers & orders): delivery "Average delivery: 1–10 minutes" (since 2026-12-17), WhatsApp support "11 am - 2 am daily".

**KOL campaigns** (ADR-118): 11 running (checked 2026-12-12): 2ez4Jepv, Mik4ca, KLuq, KuruKuru, Achai, AIM, iNaoki, Smooth, CACEIS, Syuki and CIWING, beside the not-ended "PekanGame (Demo)". Codes, fees and statements: Admin → Customers → Campaigns. Scorecard settings: target CAC RM15, 2-month trial.

**Accounting:** September, October and November 2026 are closed (November on 2026-12-04: operating profit RM4,205.27 allocated; the −RM10.94 gap is carried from September's cutover, no new gap).

**Payment methods (checked read-only on prod 2026-12-11 22:30 MYT):** `fpx` and
`dnqr` (DuitNow QR) on (CHIP); `tng_b` (Touch 'n Go) and `grab_b` (GrabPay) on
(Curlec, 1.5%, switched on 18:28 MYT after a passing Middleware Test); `boost_b`
off; `tng_a` and `grab_a` off (HitPay, the fallback); `paylater_grab_a` off
(HitPay, held until the dispute recording, §16 items 221 and 222); `fpx_b2b1`
off. Still the same on 2026-12-18. Since 2026-12-11, Curlec has 100 paid Touch 'n
Go orders and 1 paid GrabPay order (2026-12-17; checked 2026-12-18). Grab's own
page for a Curlec GrabPay payment also offers Grab's "Pay in instalments" (our
PayLater row stays off); the founder asked Curlec its fee, default and dispute
terms and whether it can be switched off (2026-12-18, §16 item 220). On 2026-11-05 CHIP's compliance team declined further methods
and said reseller or affiliate payment collection is not supported under our
account; PekanGame's own sales stay supported, and the founder confirmed with
CHIP that PajoStore may collect payments (2026-11-11). CHIP's 2026-12-21 reply on the methods asks for every brand on its merchant portal and a refund to the original payment method in the Refund Policy (§16 item 235). Since 2026-12-17 `paynow_a` (SGD), `qrph_a` and `gcash_a` (PHP) are on (HitPay), sold only in their region. A reseller only buys
stock through a Purchase Balance top-up. Switch history: build-log.

**Latest release 2026-12-19 (`staging`→`main`, PR #1147, founder asked).** Merge `02d0e759`; no migration. It shipped:
- #1146: Fiuu's notification currency `RM` is read as MYR (the first real payments were paid by the status poll but each notification was refused as an amount mismatch, with an alert); the Fiuu status answer no longer supplies a paid time. The seller optimizer retries a passing panel 5xx on a read (5, 15, 45 s) before it stops ([ADR-146](./adr/ADR-146-digiflazz-seller-optimizer.md) 2026-12-19 addendum; run #109).
- Docs: #1145 (release record of #1144).

**Release before it, 2026-12-19 (PR #1144).** Merge `378cb477`; one migration (`payment_handoffs.expires_at`, `payment_transaction_id` on orders and membership attempts, Fiuu's `tng_f` and `grab_f` rows, off; checked on prod). It shipped:
- #1143: Fiuu Seamless PR A for Touch 'n Go and GrabPay, built and off ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-19 addendum, item 232): our own hand-off script, form-encoded webhook with callback acknowledgement, the second-Paid alert, Middleware "Open payment page". Curlec still takes both wallets.
- Docs: #1142 (the Fiuu addendum), #1141 (release record of #1140).

**Release before it, 2026-12-19 (PR #1140).** Merge `cefa462f`; two migrations: #1139 Plunk primary with Resend as the fallback (item 231), #1138 the dependency audit, #1137 MCP `query-reports` fix; docs #1136.

Earlier: #1135 (2026-12-18, the admin MCP server, ADR-155, item 230), #1132 (2026-12-18, the seller optimizer reads a SKU whose seller is gone, "Off at supplier" split), #1129 (2026-12-18, item 229, multi-region outside checkout), #1124 (2026-12-18, the home `<h1>` visually hidden, PayNow, QR Ph and GCash marks), #1119 (2026-12-17, a membership plan sold only where a method can pay it), #1116 (2026-12-17, SEO/GEO for the primary brand, `games.content_*` dropped), #1112 (2026-12-17, game content per locale, multi-region hardening), #1105 (2026-12-17, Reverb CSP, the last `*_sen` keys, Curlec settlement sync), #1100 (2026-12-17, ADR-154 PR 5 to 7b-3, shipped off), #1087 (2026-12-15, Curlec checkout URL as `text`), #1085 (2026-12-14, decision 15 and item 226 step 1), #1081 (2026-12-14, the multi-region money core, shipped off). Details and prod checks: `build-log.md`.

**On `staging`, not released:** nothing.

**Not yet seen on prod:**
- the first rebate month and claim (ADR-139, from 2026-12-01);
- a step-up save by an MFA admin (ADR-131);
- Google crawling the new game pages (ADR-140; checks on 25 Nov, 9 Dec and 6 Jan 2027, §16 item 178);
- a KOL link in a real TikTok or Instagram browser (auto-apply, the saved note, the bank logos), and the membership page on a real phone;
- Approve all's cache forget on Redis (ADR-138): a held row was approved one at a time on 2026-11-07, not yet through Approve all;
- the first rc 58 hold (ADR-147); a held order's "Held until" status on the storefront has only been seen in tests (automatic failover has run 8 times, checked 2026-12-06);
- the Price Sync card showing "running" during a sync, and the Horizon long-wait email no longer arriving (#774).

**Earlier releases** are recorded release by release in `docs/build-log.md`
(2026-11-20 onward) and `docs/build-log-archive.md` (before that, including
PRD §14's own per-release paragraphs from #514 to #687, moved 2026-11-04).
This section keeps only the current state.

**Storefront domain:** `pekangame.com` (`pekangame.space` and both `www.`
hosts 308-redirect to it since 2026-10-08). `api.`, `admin.`, `reseller.`,
`onboarding.`, `docs.` and `cdn.` stay on `pekangame.space`.

**Infrastructure:**
- Backend runs on the `pekangame-prod-lwf` DigitalOcean droplet, with the
  managed MySQL cluster `topup-prod-mysql` (2 GiB since 2026-12-06, ADR-144) in the same DO team (ADR-114).
- The box waits for a reboot (checked 2026-12-12): unattended upgrades on 2026-12-09 installed a new kernel, and it still runs 6.8.0-151. The founder does it in a patch window (ADR-145 runbook).
- The 4 frontends are on Vercel in `sin1`.
- Cloudflare sits in front of `api.`.

- **Per-feature-area status:** §15 below.
- **Full chronological build record** (every session, what shipped, the gotchas): `docs/build-log.md` (entries before 2026-11-20 in `docs/build-log-archive.md`).
- **Decision rationale** (Context → Decision → Rationale → Consequence): `docs/adr.md`.

---

# 15. MVP Scope Tracker

What is built and in use, one row per feature area. **Each row is the current
state only**, written as true today; it is rewritten, not appended to.
- Which switches are on, which brands, suppliers and campaigns are live, and
  the latest release: §14.
- What is open: §16.
- Why it is built that way: the ADRs in the last column.
- What shipped when (PR numbers, dates, build notes): `docs/build-log.md`.

Status: 🟢 built and in use · 🟡 built, not fully in use (the row says what is missing) · 🚧 being built.

| Area | Status | Key ADRs |
| --- | --- | --- |
| Auth & Admin Users (AUTH-1..7) | 🟢 Admin signs in with a cookie session (2 days idle, 7 days at most) and optional TOTP MFA with step-up on dangerous actions. Logins are rate-limited per IP and locked per account after 10 failures. Partner portal and impersonation use Sanctum tokens (12 h). | ADR-019, ADR-121 |
| Admin Dashboard (DASH-1..6) | 🟢 Daily briefing (period filter, status strip, trend, channels, top games, busy hours, highlights). System Health shows the per-task scheduler heartbeat and the PHP code cache, both of which feed `/api/health`. | ADR-045, ADR-104, ADR-122 |
| Money core (Pricing, Ledger, Voucher, Order status, idempotency) | 🟢 Full service layer, concurrency-proven. Balances come from `SUM(LedgerEntry)`, never a balance column. | ADR-002 |
| Affiliates / whitelabel (RES-1..6) | 🟢 Each affiliate gets a branded storefront, resolved by `Host`, with Vercel custom domains (plus a `www` redirect twin). Wholesale tiers and subscription state; per-brand pricing, ledger split, Membership and vouchers. Owned brands (`is_owned`) price as the platform. A custom domain takes no payment until an admin approves it (ADR-131). A deactivated affiliate is read-only; bank-detail changes are audited and emailed. The portal has a Reports page (ADR-149). Brands on prod: §14. | ADR-056–061, ADR-078, ADR-112, ADR-131, ADR-149 |
| Reseller (wallet) — portal, API and bot channels | 🟢 The prepaid **Purchase Balance** is funded by an admin manual credit or a self-serve gateway top-up (portal and `.topupbaki`): RM10,000 per top-up, RM100,000 default cap. One order contract (`ResellerOrderPlacementService`) serves the portal, the REST API `/v1` (keys, IP allowlist, delivery webhook, rate limits; docs on the docs-site) and the WhatsApp bot. The balance page has Overview, Billing and Activity tabs, with a receipt PDF per top-up. A Failed wallet order is refunded automatically within a minute. A monthly rebate ladder runs (ADR-139). Tier changes take effect on the next 1st. Dormancy (ADR-142) and one Close account action. | ADR-072–076, ADR-084, ADR-091, ADR-097, ADR-131, ADR-135, ADR-139, ADR-142 |
| Supplier Adapter (ADAPT-1..4) | 🟢 Digiflazz is the only live, funded supplier. Gamevion is on its v2 API but switched off and unfunded (§14; §16 items 162, 177). Manual pay-after suppliers deliver Login Top-up and joki through a WhatsApp group (ADR-125). Per-supplier circuit breaker; `SupplierAdapterFactory` by `driver`; async delivery by webhook and poll; an ambiguous outcome goes to Pending (replay-safe supplier) or NeedsReview; a per-game player-input contract. | ADR-006, ADR-030–032, ADR-067, ADR-069, ADR-097, ADR-098, ADR-102, ADR-125, ADR-137 |
| Payment Gateway (PAY-1..4) | 🟢 Gateways chosen per payment method. **CHIP** takes `fpx` (with the bank-direct grid) and `duitnow_qr` (code `dnqr`); `fpx_b2b1` is built but off. **Curlec** takes `tng` and `grabpay` (S2S Redirect, 1.5%; `boost` built, off), and **HitPay** has the same two wallets, off, as the fallback. One webhook route, `POST /api/webhooks/{gateway}`. A failed attempt is final. Each method has its own **payment window** (`payable_minutes`, 30 by default; set in `/middleware/payment-methods`), sent to the gateway as its expiry and kept on the order and membership attempt (`payment_expires_at`); the sweep asks the gateway once it has passed, and a gateway that never reports expiry (Curlec) is ended by that window. A method shown as our own QR (`qr_lifetime_seconds`) is offered on the storefront only; the customer gets `check-payment` and "Try Again". Credentials are in the encrypted `payment_gateways` row (`/middleware/payment-gateways`). **Grab PayLater** (`paylater_grab_a`, HitPay, 6.5% paid by the customer, storefront only) is built and off (§16 item 221). Each method has a **minimum order** set in `/middleware/payment-methods` (`min_order_minor`, on the price after every discount and before the fee; a full voucher cover always passes): checkout refuses below it, and the storefront shows the method greyed with its minimum. Payment categories (names and checkout order) come from one backend enum, `PaymentCategory`; every surface reads its label from the API. A method row has one currency (MYR on every row in use), an optional minimum fee, ceiling and fee bands; every amount check compares the currency as well as the amount. Which methods are on: §14. | ADR-022, ADR-110, ADR-130, ADR-154 |
| Games & Packages (GAME-1..11) | 🟢 GAME-1..11 (GAME-12 dropped). A game or package with order history can't be deleted (ADR-119). Login games have manual packages at an agreed cost (ADR-125). | ADR-029, ADR-119, ADR-125 |
| Combo Package | 🟢 Several packages sold as one SKU (up to 5 legs). The price is the sum of the legs or an override, never below cost. Each leg has its own references and attempts. A partial delivery is settled by voucher or wallet refund, with a real-cost residual. Combos follow their components on and off, and a component's markup reprices them. Editing a combo's legs is parked (§16). | ADR-028, ADR-046, ADR-094, ADR-106, ADR-107 |
| Price Sync (SYNC-1..6) | 🟢 Raw sync, then promote to catalog. Price propagation and a sanity guard: floor, held drops, mass-change and status breakers. FX at the landed cost rate (ADR-134). A package goes on only through `PackageActivation`. Partial runs and a stale-supplier email; Product Manager relinks. Under ADR-147, one `PackageAvailability` seam ranks packages on every channel with the supplier cutoff as a preference, and a package resells at the first sync that sees it active. "Off at supplier" lists a product we switched off in our own Digiflazz panel apart, folded, and the stat card counts only the supplier's (`off_in_panel`); it resells the same way once switched on there. A confirmed seller-unavailable failure fails over once to a sibling; rc 58 holds an order up to 120 min. Failover has run on prod (8 times by 2026-12-06); a hold has not yet happened (§14). | ADR-015/016, ADR-025, ADR-033, ADR-034, ADR-067, ADR-134, ADR-138, ADR-147 |
| Digiflazz Seller Optimizer | 🟡 Picks each SKU's cheapest available seller in the Digiflazz buyer panel at 06:00, 19:00 and 23:00 MYT and saves it for games set to Auto or Trusted list; Manual games are reported only. Settings: `/middleware/seller-optimizer`. Which games are Auto: §14. The panel sits behind a Cloudflare challenge the server can't pass, so every panel call goes through the PekanGame Seller Relay Chrome extension (`seller-relay-extension/`) in the founder's own Chrome: the schedule and Run now queue a run, which starts once a registered Chrome is ready and waits up to 3 hours for one. No panel cookie is stored on the server. A relayed call is kept until Chrome answers it, so a call lost mid-way is sent again. A run stops when the Mac running that Chrome sleeps; the next run starts again from the first SKU (§16 item 219). A SKU whose seller withdrew it (seller `-`, no price) gets a new seller, the rise cap measured from its last synced price, or is skipped when it has none. | ADR-146 |
| Supplier Management (SUPP-1..5) | 🟢 CRUD, encrypted credentials, balance refresh. One low-balance rule, `SupplierBufferService` (ADR-115), drives the chip, the Dashboard, `/admin/balance` and the email: the busiest 24 hours of the last 60 days, one email per shortage plus one urgent email. Switching an API supplier off takes its packages and combos off sale. A manual supplier can be on only with an active WhatsApp group (`/admin/suppliers`). | ADR-046, ADR-069, ADR-115, ADR-125, ADR-138 |
| Orders Management (ORD-1..11) | 🟢 Checkout and fulfilment, Resend (one seam), ORD-10 reconciliation, manual Check from Supplier/Gateway, one compensation guard. KPI cards, toolbar and Excel export; Processing = processing + pending, with a Payment filter. A manual queue handles manual-supplier orders. A late supplier result is kept, emailed and shown, and every reference sent is registered. A super admin can reopen a delivered order or combo leg that the supplier failed late. A daily email lists deliveries at a loss. | ADR-017, ADR-024, ADR-026, ADR-092, ADR-096, ADR-102, ADR-103, ADR-105, ADR-106, ADR-108, ADR-111, ADR-125 |
| Reports (RPT-1..4) | 🟢 7 tabs: paid sales with a Bridge to Accounting; ledger profit filed by recognition; Compare on every tab; channels, including API vs Bot; failed and compensated; the rebate line; best sellers by product snapshot. An affiliate's figures are its storefront orders only. LLM assistant at `/admin/reports/assistant` (super_admin); its views carry customer contact masked, never raw. | ADR-086, ADR-087, ADR-088, ADR-104, ADR-127, ADR-155 |
| Admin MCP server (AI agents) | 🟢 Released and switched on (2026-12-18); the founder's Claude app is connected (item 230). Read-only MCP server at `api.…/mcp` for the founder's AI agents (the Claude app's custom connector). Sign-in is OAuth through the admin panel's own login: only an active super_admin with MFA, a fresh authenticator code on every Allow, Claude's callbacks only. Tools: sales sections from `ReportService`, an order by number, orders needing attention, operations (health, suppliers, price sync, seller optimizer), the accounting month, health, and one guarded SELECT over the report views (ten, widened from three). Contact is masked and secrets, voucher codes and customer-written text never leave (`McpRedactor`). Admin → Settings → AI agents has the switch (off by default, step-up), the connected agents and Revoke; every call is logged 90 days. | ADR-155 |
| Withdrawals (WTH-1..6) | 🟢 The platform opens one payout ticket per affiliate each Malaysia month (ADR-132). Maker-checker at RM 2,000. A payout is recorded with bank proof, transfer day and reference behind step-up, through one writer. A monthly Commission Statement (PDF and CSV) per affiliate (ADR-152). PekanClip payouts share the payout seam. | ADR-059, ADR-083, ADR-132, ADR-152 |
| Vouchers (VCH-1..6) | 🟢 Store credit, used at checkout (partial or full cover). Typed expiry, a double-submit key, merge. Super Admin only at RM 500 and above (VCH-6). An admin-issued (marketing) voucher is for an owned brand only, needs an expiry (default from a panel setting) and may name a KOL campaign; it is charged to the marketing voucher envelope when issued, and its unspent part returns to that envelope and the platform ledger on revoke or expiry (daily task, and before every month close). Compensation vouchers touch neither. `vouchers.source` splits customer cash from gift credit: customer cash can be paid out by bank transfer (super_admin, step-up) and never revoked; gift credit can be revoked, with a reason. | ADR-004, ADR-024, ADR-035, ADR-036, ADR-153 |
| Marketing Campaigns — KOL promo codes | 🟢 Percentage-off promo codes per campaign: one discount per customer per brand, a margin floor, and `?promo=` links. Monthly fees, fixed and/or a share of sales, with a frozen statement each month. What a marketing voucher paid is not the KOL's sales, and a voucher given for a campaign counts in its CAC. The campaign scorecard is in Admin → Customers → Campaigns, its table split Active / Ended (active first). Running campaigns: §14. | ADR-118, ADR-153 |
| Customer Analytics (ANL-1..5) | 🟢 `/admin/customer-analytics`: customers grouped by email, with segments, a server-paged list and a detail page with order history and profit. Filters by date, Affiliate, Reseller and region; a foreign order shows its charge beside the RM. | ADR-049, ADR-050, ADR-102 |
| Membership (VIP, per-brand) | 🟢 Per-brand VIP with 2 fixed tiers: email-OTP identity, member pricing and quota (an order above the remaining quota gets the discount on the quota's share only; the catalog shows that same price), self-serve subscribe through the payment gateway, renewal reminder emails. Every customer email (OTP, receipt, reminder, Night Market) goes out in the brand's name; a queued one is retried, then alerted on Email. The WhatsApp reminder is built and switched on (§16 item 85). A Standard-price buyer on an owned brand sees what the top tier would have paid for that order (or the typical saving below a panel threshold) on the order status page once delivered, and in one line of the payment receipt email and WhatsApp receipt, each with a switch. Switch state: §14. | ADR-027, ADR-055, ADR-068, ADR-080 |
| Night Market | 🟢 Weekly cards dealt from a customer's purchase history cut part of the markup (never below cost + 1.5%): one card per player account per package per week. The `/night-market` page, the Friday banner and opt-in messages; admin price labels and loss reporting. On for PekanGame and OhahaStore (§14). The order status page and receipts point Standard-price buyers to it. Six-week review: §16 item 187. | ADR-141, ADR-055 |
| Customer notifications (WhatsApp) | 🟢 Sent from the OpenWA `customer-support` session: voucher codes, Delivered receipts to opted-in numbers, status cards and not-found replies, STOP/START. `@lid` chats are tied to their checkout phone. One outbox with idempotency, a reply lane, retries, health checks and alerts (Middleware → WhatsApp). One order message goes by email instead: the order payment receipt at Paid, in the brand's name, on every gateway and a voucher full cover, with its status on the admin order page; released and switched on (Settings → Platform). A brand whose storefront is not on our sending domain (`pekangame.com`) gets no link in any brand email (receipt, membership, Night Market), only plain text; PekanGame keeps its links (ADR-116 2026-12-12 and 2026-12-13). All email goes through Plunk, with Resend as the fallback (ADR-027 2026-12-19). Every phone field (checkout, admin voucher, PekanClip) has a country selector; a number is read once in its country (libphonenumber) and stored as `customer_phone_msisdn` beside the raw value, which every send and comparison reads (ADR-116 2026-12-13 second addendum). | ADR-075, ADR-116 |
| Customer-support assistant (CS WhatsApp) | 🟡 Shadow only: it drafts and never sends. Chats are kept masked in `cs_messages`; there is a knowledge book with nightly suggestions (`/admin/cs-knowledge`). `CsAnswerer` (Claude Haiku 5.5) drafts, and the drafts are graded nightly. Live (PR 4) is not built; it waits for a category to meet the Live gate (§16 item 158). | ADR-136 |
| Reviews (REV-1..5) | 🟢 Guest review after Delivered, admin moderation, shown on the homepage marquee and each game page (brand-scoped). | ADR-053, ADR-082 |
| Server patching | 🟢 The daily `server-patch-check` emails when PHP is behind its branch's latest release or the box waits for a reboot. PHP comes from packages.sury.org. | ADR-114, ADR-145 |
| Backups (BAK-1..5) | 🟢 Nightly encrypted DB dump to private R2 (`pekangame-backups`): fail-closed, with a structure-only companion for the excluded tables. OpenWA data is backed up nightly. A nightly restore test runs; `app:restore-backup` restores into an empty database only. | ADR-039, ADR-095, ADR-117, ADR-144 |
| Image Gallery (IMG-1..2) | 🟢 On R2 (`cdn.pekangame.space`): upload with WebP conversion, search, copy URL, and delete with a usage warning. The in-form picker is `ImageUrlInput`. | ADR-095 |
| SEO (SEO-1..7) | 🟢 Per-brand settings, meta templates, redirects, crawler rules, JSON-LD, robots/sitemap/`llms.txt`, per-brand canonical and OG image. A per-page meta registry and per-game content (ADR-140), kept per content locale: Malay for Malaysia, English for Singapore and the Philippines, each edited and published on its own tab in Admin → SEO → Games; abroad a blank or draft English set shows no About or FAQ, never the Malay. `BrandCapabilities` keeps other brands from naming PekanGame. For the primary brand (ADR-140 2026-12-17 addendum (2)): `proxy.ts` answers a real 404 for a game, Game ID Checker family or feature page the brand does not serve in the region (from `storefront-status`); `llms.txt` has a section per region and the company facts; the Organization node names the company; the sitemap carries hreflang; every game page ends with links to its other server regions and more games; IndexNow pings on content publish, a game's switch or slug, and a region opening (when `INDEXNOW_KEY` is set). Tracking (ADR-151): one module, a server-side purchase event for owned brands, and Clarity; which vendor IDs are set: §16 item 209. Google crawl of the game pages: §16 item 178. | ADR-029, ADR-042, ADR-120, ADR-140, ADR-151 |
| Settings (SET-1..11) | 🟢 `/admin/settings`, four tabs by who a setting affects (`?tab=` opens one): **Store** (branding, logo and favicon, footer, legal pages including Refund Policy, the company details on receipts), **Customers & orders** (storefront facts, maintenance mode, receipt email, customer WhatsApp, login wipe policy), **Resellers** (Purchase Balance limits, inactivity), **Pricing** (bulk markup, Night Market). One support WhatsApp number per brand, also the one a deactivated reseller is told to message. Payment methods (SET-7/11) are in the Payment Methods tool. SET-9 dropped. | ADR-028, ADR-089, ADR-131 |
| Developer Tools (DEV-1..2) | 🟢 `/middleware/developer-tools`: all 5 adapter methods, typed-DTO editor, dry run by default. | ADR-054 |
| Blacklist / Fraud (FRAUD-1..4) | 🟢 `BlacklistService` and `CheckoutVelocityGuard` in checkout; `/admin/blacklist`. | ADR-007 |
| Middleware Panel (MID-1..13, MUI-1..11) | 🟢 Product Manager, price sync and FX, request logs, credentials, test orders, Developer Tools, manual suppliers, seller optimizer, tracking, payment gateways, WhatsApp outbox. Player validation: the MLBB chain is isan → UniPlay → Synostore. The check is off for Free Fire, Genshin, HSR and ZZZ because RedxGame refuses our server (§16 item 186). MUI-4 dropped. | ADR-005, ADR-051, ADR-052 |
| Storefront (checkout flow) | 🟢 Catalog, checkout, player validation, track order. Complete per-brand themes with CI contrast checks (ADR-150). Per-game How to Buy and a delivery badge; ID fields follow the game's contract; a login form for login games. Step 2 can be browsed before the ID is checked. Redis read cache behind a stale-while-revalidate proxy. Support links open the CS number with a brand prefill. A mobile bottom bar with a centre Menu; a recent-purchases ticker (a switch); the promo field; payment copy that names no gateway. | ADR-062–065, ADR-071, ADR-077–079, ADR-089, ADR-097, ADR-109, ADR-116, ADR-118, ADR-125, ADR-150 |
| Multi-region storefront (SG, PH) | 🟡 Open on PekanGame in Singapore and the Philippines since 2026-12-17; the first SGD payment is verified, the first PHP payment and the first HitPay payout check are open (§16 item 117). Phone fields carry a country and the storefront formats money in one place (§16 item 117). Middleware → Regions holds each foreign region's quote source (off, HitPay's own rate by a daily probe, or open.er-api) and buffer. One task publishes the daily SGD/PHP selling quote, probing HitPay at 06:05 and once more at 14:00, valid for HitPay's day and two runs past it so the morning handover has no gap, with an open.er-api cross-check; switching a region's source off closes it at once; SG and PH use the HitPay probe. Prices convert from MYR in one place (`Presentment`). Checkout can price, charge and book a foreign order through one seam (`RegionPrice`): the order keeps the customer's SGD or PHP amounts beside its MYR book, taken at the quote's rate with the selling price as the remainder; each storefront request carries a region beside its brand (no header is Malaysia), checkout, the catalog and membership price in it, and a closed region shows no prices and refuses checkout; the order status, checkout, its preview and the voucher preview carry every amount only as a money object in its currency, and the storefront shows it as written; the catalog, hero slides and membership API carry money objects only too (no `*_sen` key). Payment amounts are compared with their currency everywhere; HitPay can charge PayNow and QR Ph (SGD, PHP; the order status page shows our own QR with its countdown, Save QR and an expired state, never HitPay's page) and GCash (PHP), all on since 2026-12-17; a membership plan is sold only where a method offered on Membership can pay it, so Singapore (QR only) has no Membership until item 228. A foreign order can be paid with a voucher in its own currency, booked at the MYR the voucher carries; a failed foreign order is compensated by a voucher in its charge currency, never cash, and a payout short of its charges is alerted. Night Market is Malaysia-only. A membership has a region and holds its quota in that region's currency: a plan can carry a fee and quota per currency, the member price applies only on an order in the membership's region, a foreign subscription keeps its SGD or PHP charge beside its MYR book, and a fee paid for a membership active in another region applies nothing and waits for review (the founder sets a plan's SGD/PHP price in Admin → Membership, warned when it buys more quota than Malaysia's plan, and has set all four; the membership API and storefront carry every amount as a money object; the catalog and checkout read a member's quota through one rule). A settled foreign charge keeps what the payer paid beside the MYR the gateway paid; one check compares charges in their own currency; the conversion is its own Foreign exchange line in the books, and a conversion beyond the quote's buffer is alerted. Reports, Orders and the orders export take a region filter, with figures in RM; the bridges show only unfiltered, and a FX card beside profit shows the books' Foreign exchange line for the region. A foreign order's detail and export row show its charge, what the gateway paid and the FX difference, and the Report Assistant sees the same. Customer Analytics, the vouchers page and the partner portal show a foreign order's or voucher's own currency beside its RM book, and a foreign voucher has no cash-refund button. Every message link to a regional page (membership, a voucher's store) keeps the region. An owned brand is switched on per region in Admin → Affiliates; a region the brand does not sell in is refused, and Joki, login top-up, Night Market and the reseller price list are Malaysia's at every gate. The storefront serves `/sg` and `/ph` once a brand sells there: the proxy checks the brand's regions before render, every read and link keeps the region, and canonical, `hreflang` and the sitemap are per region (PekanGame sells in SG and PH). Each method shows its own mark (PayNow, QR Ph, GCash since 2026-12-18). Abroad, every amount on screen, in tracking and in JSON-LD is in the region's currency; the payment picker follows the server's per-method fit; a member's quota applies only in its own region; the savings badge and the membership calculator use MYR amounts converted by the backend; the phone field defaults to the region's country; and a strip suggests the visitor's own store from their IP country, never redirecting. Each region has its own SEO text in Admin → SEO → Regions, for every brand that sells there; a blank field shows the storefront's English default, never Malaysia's Malay text. A game's About, FAQ and summary abroad are its English set (SEO row), and nothing when that is blank or a draft. | ADR-154 |
| Reseller Price List (`/price-list`) | 🟢 Browse by game, then region, with search and an "Apply to become a reseller" button. Grouping comes from `games.family` / `games.region_label`. | ADR-091 |
| Game ID Checker | 🟢 `/check-id` with Turnstile, per-IP limits and a provider budget, sharing the MLBB chain with checkout. Only Mobile Legends is listed while the other families' check is off (§16 item 186). A new affiliate domain must be added to the Turnstile widget by hand (closed item 108: not built, by the founder's decision). | ADR-123 |
| PekanClip, campaign clippers | 🟡 Built and released, not launched. Includes: clipper accounts and the `clippers.` site (ms/id/en); campaign clip terms; submission and review; view tracking and credits; payouts through the shared payout seam; TikTok Login Kit (Sandbox only) and Google sign-in; the `/pekanclip` admin panel. The site is public at `clippers.pekangame.com` with sign-ups closed (`clipper_signups_open` off), no clippers, and TikTok Sandbox credentials only (set 2026-12-07). A clipper stays signed in for 30 days, across tabs. Public pages carry their language in the URL (`/`, `/id`, `/en`) and are indexed only from the launch (the first opening of sign-ups). YouTube is not built. Launch checklist and the security review's open fixes: §16 item 203. | ADR-148 |
| Customer Login (Login Top-up) | 🟢 The customer's game login is kept in encrypted `order_credentials`, left out of DB dumps, and wiped by a 15-minute sweep within per-game ceilings. A super_admin reveals or replaces it behind step-up, with an audit row. The identifier is masked everywhere. The supplier gets a short link `/s/<token>`. | ADR-124, ADR-125, ADR-126 |
| Joki MLBB | 🟡 Built, not on sale: the global switch is off (§14). Rank boosting from Epic up through the one checkout, an assignment pool of penjoki, progress updates, Admin → Joki, the `/joki` calculator. | ADR-126 |
| Partner portal UI | 🟢 On the ADR-104 tokens and the admin's generated `components/ui` kit. Grouped nav shell, dashboards, orders, Purchase Balance, earnings, withdrawal, settings, forgot password. | ADR-104, ADR-112, ADR-128, ADR-131 |
| Partner onboarding | 🟢 Public application on `onboarding.` (`/apply`, `/onboard/[token]`) with Turnstile and private KYC documents. Admin → Partners → Applications. Approval provisions the account through `ResellerProvisioningService`; a readiness checklist shows in the portal. Applications open: §14. | ADR-133 |
| Internal Accounting (supplier ledger, settlements, month close) | 🟢 An Accounting Overview is the landing page: one month's revenue and operating profit (compared only between closed months), a six-month trend from closed months, a Needs attention list, where the money is as of the latest close, and the envelopes. The Monthly Summary draws its lines in the backend's four sections (profit and loss, money moved, spent from envelopes, balances), with a flat Bukku view, and the month close as numbered steps. Every Accounting page is on the ADR-104 tokens and the kit, and the admin's colour-class test keeps the old classes out of its folders. Supplier transfers and an append-only foreign-currency supplier ledger (moving-average cost), with supplier balance readings beside the ledger. Envelope Ledger postings; Transaction Register. The Monthly Summary has a month close: proof gate, frozen position, a frozen summary journal for the accountant (refused when it does not reconcile to the cash equation; its account codes, names and the first financial year end are set on the Chart of accounts tab; the pack carries the journal, trial balance, profit and loss, balance sheet, cash flow statement and bank reconciliation drawn from it), a month-end pack for the accountant, and a closed-month watch. The cash equation shows unsettled payments per gateway; KOL fees and PekanClip lines are included. Payment Settlements is one core with a tab per gateway, a count of settlements by status and an All / With a difference filter: CHIP by upload; HitPay and Curlec by a daily payout sync (and Sync now) booked on the bank statement's date: each tab lists the payouts, and one in the month-end window is recorded when the founder confirms its bank date. A settlement that does not reconcile is accepted with a note (a Super Admin can undo it) before its month closes; the close lists the payouts it waits for. Closed months: §14. | ADR-083, ADR-110, ADR-118, ADR-127, ADR-134, ADR-135, ADR-152 |
| Balance / Wallet Visibility | 🟢 `/admin/balance`: supplier balances (a manual supplier shows its funding-ledger balance) and every reseller's Purchase Balance, with the ADR-115 buffer rule. | ADR-046, ADR-073, ADR-115 |
| Action feedback (toasts) | 🟢 One PrimeReact toaster with a `notify` facade, generated into the portal. A money-action failure is sticky; field validation stays inline. | ADR-129 |
| Admin list loading | 🟢 Every admin list loads through `useListQuery`, with skeleton rows (`admin/src/lib/table-loading.test.ts`). | ADR-038, ADR-104 |

**UI kit:** every admin and portal screen uses the PrimeReact `components/ui`
kit (ADR-038, complete 2026-08-29; `RichTextEditor` is the one hand-rolled
primitive). Every admin screen is on the ADR-104 tokens; `admin/src/lib/color-tokens.test.ts`
keeps TailAdmin palette shades, `dark:` colour overrides and `bg-white` out of
the whole admin (ADR-104 2026-12-08 addendum).

---

# 16. Open Items & Backlog

**Last full re-check: 2026-12-12, in the docs audit after #1060.** The
dated history of earlier re-checks is in `build-log-archive.md` ("PRD §16 text
moved 2026-11-11") and in each `build-log.md` docs-audit entry. This list
holds only **open** items. "Next up" is the one place they are sorted, one
short entry each; "Details" holds the full text once, by number. Everything
closed is one line under "Recently closed", pointing to where the full story
lives (`docs/build-log.md` / `docs/adr.md`); items closed more than 30 days
ago move verbatim to `build-log-archive.md` at the next docs audit. Item
numbers are kept stable so older build-log and memory references still
resolve. This list drifts easily: re-verify an "open" line against real code
or production before building on it.

## Next up

**Founder's rule (2026-10-08): clear the backlog below before any new
feature.** Every open item, sorted by what it needs to finish. Re-verify
before building.

**A. Buildable now: code, no new design**
- **220** Curlec for Touch 'n Go, GrabPay and Boost ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-11 Curlec addenda). Released in #1052; the founder set it up and switched Touch 'n Go and GrabPay on 2026-12-11 (HitPay's rows off). Touch 'n Go is paid end to end (4 orders, webhook received, fee read back). The first GrabPay payment was paid on 2026-12-17. Open: Boost on (its mark is #1054, released). The fee rounding gap (Curlec rounds its fee up, our surcharge rounded to the nearest sen) is fixed by #1056 (released #1063) (build-log 2026-12-11 and 2026-12-12). PR B: `CurlecPayoutSource`, built after the first two settlements (2026-12-15 and 16) matched our orders to the sen and reached Maybank the same day; released in #1105. The founder's first Sync now (2026-12-17) recorded the three settlements so far, all matched; a false "bank returned it" line for Curlec's `processed` status is fixed by #1107 (released). Curlec's own customer receipt cannot be switched off (Curlec FAQ, build-log 2026-12-18). Open: Grab's page offers "Pay in instalments" on a Curlec GrabPay payment, which ADR-022 assumed only HitPay's PayLater row could take; the founder asked Curlec (2026-12-18) the fee, who bears default, how disputes are deducted, whether the webhook tells it apart and whether it can be switched off. An ADR-022 addendum follows the answer.
- **232** Fiuu takes Touch 'n Go and GrabPay through Seamless ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-19 addendum, grilled and stress-tested; founder, to start Fiuu's 6-month clock for Indonesia and the Philippines). Our own script on the existing hand-off page, Curlec's rows kept as the fallback. PR A released in #1144 (adapter, `seamless` hand-off, form-body webhook and callback acknowledgement, the second-Paid alert, rows, Middleware). PR B: `FiuuPayoutSource` before the December close. Go-live does not wait for Fiuu's Website approval (founder, 2026-12-19: Fiuu already accepts the Pending domain); it waits on the release and one real Touch 'n Go order, made on an iPhone: on a phone Fiuu sends Touch 'n Go through its own intermediate page, which opens TNG in a new tab that Safari may block.

**B. Needs a short grill / ADR addendum first**
- **225** CHIP's DuitNow QR without CHIP's page (founder, 2026-12-14; [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-14 addendum, decision 5): today `dnqr` sends the customer to CHIP's hosted page. First check whether CHIP's API returns the QR itself (as HitPay's `generate_qr` does); if it does, show it on the same QR page as PayNow and QR Ph; if not, record why it stays.

**C. Founder actions (no code)**
- **203** PekanClip launch ([ADR-148](./adr/ADR-148-campaign-clippers.md)): all eight build PRs are released and the site is public with sign-ups closed; launch waits on TikTok App Review, a YouTube build and its audit, Search Console, and the accountant's answers (security review and SEO/GEO released in #993). Details below.
- **117** Multi-region storefront ([ADR-154](./adr/ADR-154-multi-region-storefront.md)): open on PekanGame in SG and PH since 2026-12-17; the first SGD payment is verified. Left: a trusted payer's first PHP payment (QR Ph or GCash), then the first HitPay payout's check (each charge's `home_currency_amount` and the FX line, about −1% of the booked MYR). Phase 2 (USD by card) waits on Curlec's answers and item 214. Details below.
- **85** Membership WhatsApp reminder: released, switch on; `night_market_alerts` dropped (released 2026-12-10). Open: the first real member's opt-in and reminder, checked in the database. Details below.
- **158** Grade the CS assistant's drafts; PR 4 (Live) is built once a category meets the Live gate ([ADR-136](./adr/ADR-136-customer-support-assistant.md)). Details below.
- **235** CHIP's 2026-12-21 reply on the extra payment methods ([ADR-004](./adr/ADR-004-no-cash-refunds-ever.md) 2026-12-21 addendum). Done 2026-12-21: the Refund Policy offers a refund to the original payment method as the customer's choice (one template, every brand), Terms and About Us aligned; OhahaStore, SabiqMarket and PajoStore added as brands on CHIP's portal (Pending Approval), PekanGame's brand now links `/refund-policy`. Open: the founder answers CHIP, then CHIP's brand approvals and its decision on the methods.
- **11** Sentry (error tracking) is still not set up. Details below.
- **230** Admin MCP server ([ADR-155](./adr/ADR-155-admin-mcp-server.md)): released and switched on 2026-12-18 (Passport keys set, the new report views granted; no Cloudflare rule was needed, Claude reaches `/mcp` and `/oauth` as is). Open: record the Cloudflare finding as an ADR-155 addendum. Details below.

**D. Waiting on a trigger: don't build early**
- **206** e-Invoicing: exempt below RM3M a year (accountant, 2026-12-09); revisit as annual turnover nears RM3M or when a reseller asks for an invoice. Details below.
- **223** Resend stays on the Free plan (founder, 2026-12-12; [ADR-027](./adr/ADR-027-vip-membership.md) 2026-12-12 second addendum): 3,000 a month and 100 a day. Since the 2026-12-19 addendum Resend is only the fallback behind Plunk, so the cap matters only during a Plunk outage. Trigger: a Plunk outage that crosses a busy day (about 60 emails a day, peaks over 100), or a 429 from Resend in the log → Pro ($20 a month, no daily cap). Also open: Plunk's answer on which email it flagged.
- **231** 2026-12-19: Plunk primary again, Resend as the fallback ([ADR-027](./adr/ADR-027-vip-membership.md) 2026-12-19 addendum, grilled with the founder): any Plunk failure falls back at once, an account or connection failure skips Plunk for 10 minutes with one admin alert, a Settings → Platform switch, one sender for both. Released in #1140; open: the founder confirms `pekangame.com` is verified in Plunk and sets a monthly spend cap there. Details: build-log 2026-12-19.
- **222** Record a PayLater dispute ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-12 dispute addendum; grilled Q1–Q14 and stress-tested, not built). Record dispute by hand; a Payer-refunded order counts as compensated; an open dispute holds the order's store credit; refunded closes only that order's share; its own ledger reason; account 4040; the deduction offsets the HitPay payout; PayLater storefront-only in code. Trigger: early January 2027, after the December close.
- **233** ShopeePay on Fiuu (ADR-022 2026-12-19 addendum, decision 1): Fiuu's Seamless shows its own QR page for ShopeePay, on an iPhone too (`app_url: null`), so it stays out. Trigger: Fiuu enables app-to-app (Jump App) for our account (asked 2026-12-19) and a phone opens the ShopeePay app straight from our hand-off; then a short ADR-022 addendum adds the row and its mark.
- **221** HitPay wallets beyond Touch 'n Go (founder, 2026-12-11). HitPay's GrabPay row is off since the wallets moved to Curlec; its first-payment checks wait until it is used. **Grab PayLater is built, off** (ADR-022 2026-12-11 PayLater and 2026-12-12 addenda; §15 Payment Gateway). HitPay answered in writing on 2026-12-12: no default risk for us; disputes are deducted from our HitPay balance; game credits are Grab's call (we go ahead and switch off if Grab objects through HitPay); PajoStore may take it. Fee 6.5% flat, no SST; no maximum order. PayLater is held through the December close: item 222 (dispute recording, designed 2026-12-12) in early January, then the brands' refund-policy pages and Grab's display terms, one real payment, and a 4-week pilot on PekanGame only before the affiliates (ADR-022 2026-12-12 dispute addendum). ShopeePay stays QR only for Malaysia (no app-to-app; on HitPay's product list, no date) (build-log 2026-12-11 and 2026-12-12).
- **202** Supplier cutoff and Price Sync revamp ([ADR-147](./adr/ADR-147-supplier-cutoff-and-price-sync-revamp.md)): the flap-churn review ran 2026-12-06 (no change needed); open only for the first real rc 58 hold. Details below.
- **178** SEO Search Console: the last check is 2027-01-06 (the +4-week check ran 2026-12-09) ([ADR-140](./adr/ADR-140-seo-meta-strategy-and-game-content.md)). Details below.
- **187** Night Market's six-week success check (ADR-141 decision 29), due about 2027-01-09. Details below.
- **209** Tracking pixels for OhahaStore and SabiqMarket, only when they run their own ads ([ADR-151](./adr/ADR-151-storefront-tracking-redesign.md)). Details below.
- **186** Player-ID check for Free Fire, Genshin, HSR and ZZZ stays off until RedxGame or another official checker gives access. Details below.
- **162** Gamevion v2 API, when the founder decides to use Gamevion ([ADR-137](./adr/ADR-137-gamevion-v2-api.md)); needs a new API key and item 177 first. Details below.
- **177** Gamevion's price sync no longer fits its 300 s job; fix before Gamevion is switched back on. Details below.
- **169** Send `max_price` to suppliers for reseller-wallet orders only ([ADR-137](./adr/ADR-137-gamevion-v2-api.md) 2026-11-07 and 2026-11-15 addenda): losses over RM20 in a Malaysia month or over RM5 on one order; the daily loss email says when.
- **219** Seller optimizer through the founder's Chrome ([ADR-146](./adr/ADR-146-digiflazz-seller-optimizer.md) 2026-12-10 and 2026-12-11 addenda): installed on the founder's Mac, extension 1.0.1; Live since 2026-12-13 (run #79 complete). Runs #103–#105 stopped on a SKU whose seller was gone; fixed by the ADR-146 2026-12-18 addendum, released in #1132. Closes after a week of complete Live runs from that release; the Mac must be awake at run times. Details below.
- **160** An admin editor for an affiliate's default OG image (ADR-060 2026-11-03 addendum), when an affiliate asks.
- **139** FPX bank-down status on the bank grid (ADR-130 decision 9), only if real payments show customers failing at a down bank; advisory and fail-open.
- **4** Bot-host resize, when capacity calls for it.
- **59** OpenWA engine switch, with item 4.
- **111** Turnstile on the admin and portal logins (ADR-019 2026-10-17 addendum), at the first "Account locked" alert that isn't the founder.
- **192** Reactivating an affiliate gives the primary flag to its first domain to go active ([ADR-058](./adr/ADR-058-reseller-authentication-admin-reseller.md) 2026-11-16 addendum), when an affiliate with several custom domains is reactivated.
- **171** Campaign promos beyond new PekanGame customers (needs an [ADR-118](./adr/ADR-118-marketing-campaigns.md) addendum; money-critical), when the founder wants one.

**E. New features: after the backlog** (each needs its own ADR + grill; the founder decides when)
- **218** The accountant's books in the month-end pack ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-09 addendum, designed and stress-tested): one frozen summary journal per close, with the profit and loss, balance sheet, cash flow and bank reconciliation drawn from it, a README, and a chart-of-accounts tab. The share-capital fix, the RM10.94 transfer and item 212 are done; open: the company secretary's and the Digiflazz-deposit questions. Details below.
- **184** Send every Delivered receipt without opt-in (founder, 2026-11-14). Reopens ADR-116 decision 5 and its cold-reachout rationale; needs an addendum with opt-in and volume data first. The narrower 2026-11-26 ask (opt in the checkout number on an order-number message) is built: ADR-116 second 2026-11-26 addendum, PR #875. Details below.
- **214** Domestic cards through a gateway's hosted or embedded card form (Curlec Checkout or HitPay drop-in; no PCI DSS), founder, 2026-12-04 ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) second 2026-12-04 addendum, decision 4). Its own grill: third-party script and CSP (ADR-101), fee per gateway (Curlec 2.4%, HitPay 1.2% + RM1), chargebacks, card fraud. Curlec's cards were switched off when S2S was enabled (2026-12-11, the founder chose S2S for FPX and wallets), so HitPay's drop-in is the remaining route.
- **216** Hashed email and phone in the server purchase events to Meta and TikTok (founder, 2026-12-05). Meta's Event Match Quality for Purchase is 4.4/10 and TikTok flags "no email or phone" on its Purchase event (EMQ 38), because ADR-151 sends neither and parks Meta Advanced Matching. Revising that needs an [ADR-151](./adr/ADR-151-storefront-tracking-redesign.md) addendum and grill, the Privacy Policy naming the hashed contact sent to each vendor, and possibly the lawyer. Trigger: the founder starts paid ads on Meta or TikTok (TikTok reports a 13% lower CPA on average with both).
- **213** Let a customer cancel a pending payment or change method on the order status page (founder, 2026-12-04, [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-04 addendum decision 29). Money-critical for CHIP too: held promos and vouchers (ADR-118), one `payment_ref` per order, a cancel racing a payment, and HitPay's wallet link outliving the request. Its own grill.
- **104** Reseller wallet top-up KPIs (how often, how much). Its trigger (item 28) has fallen.
- **151** A partner sandbox (test-type reseller API key), its own money-critical ADR. Its trigger (item 146) has fallen.
- **152** Refresh the admin sandbox (`/middleware/sandbox`) for wallet and combo orders; do it with item 151, which shares `FakeSupplierAdapter`.
- **228** Pay a Pass with a QR (PayNow, QR Ph) on the Membership page (founder, 2026-12-17; [ADR-154](./adr/ADR-154-multi-region-storefront.md) 2026-12-17 sold-in addendum). Needs an [ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) addendum relaxing decision 9 and a grill (money path): `PaymentQr` and its image endpoint serve an order only; a membership attempt needs its own QR state, a waiting page reusing `PaymentQrCard`, and a first real PayNow payment. Until then Singapore sells no Pass.
- **234** Self-serve reseller sign-up: add money and choose a tier, then straight into the portal (founder, 2026-12-21; modelled on a competitor's flow walked through 2026-12-21). Reworks [ADR-133](./adr/ADR-133-partner-onboarding.md)'s manual screening; touches the wallet top-up seam, so it needs an ADR-133 addendum, a grill and a code trace. After item 232. Details below.
- **194** Leader and agents on a Telegram bot ([ADR-143](./adr/ADR-143-leader-agent-telegram-bot.md), Proposed, founder, 2026-11-18): a reseller becomes a leader with their own agents (agent balances, leader markup, top-ups paid to the leader). Gated on the founder confirming demand with resellers. Details below.

## Details

117. **Multi-region storefront (founder, 2026-10-17; reopened 2026-12-08).**
     Design: [ADR-154](./adr/ADR-154-multi-region-storefront.md), grilled in
     seven rounds and stress-tested by four code-trace forks (build-log
     2026-12-08). Open before or at the build:
     - [x] item 212's grill decided `settlement_currency` / `settlement_amount_minor` and the FX line are built with this item, where the first foreign charge exists (ADR-022 2026-12-10 addendum, decision 9); item 212 adds only a MYR `currency` column
     - [ ] Curlec's answers for phase 2. Answered 2026-12-08: international cards 3.3% + SST, **MYR only** (no USD/SGD/PHP charging; the card bank does FX), PayPal at card pricing with separate enablement. So Curlec cannot charge a USD region. Still pending from Curlec: international-card requirements, 3D Secure, chargeback liability (build-log 2026-12-10)
     - [x] decision 24 (phone read once with its country) built first, with a country selector on every phone field (ADR-154 2026-12-13 addendum)
     - [x] decision 25, storefront part: one `formatMoney()` (`storefront/src/lib/money.ts`) and a lint against "RM" literals; the API's `{minor, currency, display}` and the backend `Money::format` come with the money core
     - [x] PHP and SGD membership prices decided (ADR-154 2026-12-17 pre-launch addendum): Singapore 1:1 (Pass Santai S$6.90 / S$335, Pass Sultan S$19.90 / S$605); the Philippines Pass Santai ₱119 / ₱5,500, Pass Sultan ₱349 / ₱10,000
     - [x] region clauses for Terms, Privacy and Refund Policy drafted and approved by the founder in place of a lawyer, benchmarked against SEAGM and Joytify (ADR-154 2026-12-17 pre-launch addendum)
     - [x] HitPay: our account creates requests in SGD (PayNow) and PHP (QR Ph, GCash); GCash has a direct link, PayNow and QR Ph have none (probe, build-log 2026-12-13; shown as our own QR, the line below)
     - [x] the daily quote's source: HitPay's own rate by a daily probe, priced × 1.01, valid for HitPay's day (ADR-154 2026-12-13 quote addendum)
     - [x] PayNow and QR Ph as our own QR, never HitPay's page; an expired QR starts a new order (ADR-022 2026-12-14 addendum)
     - [x] HitPay confirmed the QR lifetimes (2026-12-14): PayNow about 500 s, QR Ph 5 minutes, fixed; no new QR for the same request (ADR-022 2026-12-14 addendum)
     - [x] HitPay answered (2026-12-14): on an SGD or PHP charge, `fixed_fee`, `discount_fee` and `net_amount` are MYR, the currency of `home_currency_amount`, on the charge and in a payout's charge list (build-log 2026-12-14)
     - [x] HitPay answered (2026-12-17): the daily create-and-delete probe is fine and once a day is enough (rate fixed at 06:00 SGT); the probe now runs at 06:05 and a 14:00 check. QR Ph refunds closed: no refund goes through HitPay (ADR-154 2026-12-17 pre-launch addendum)
     - [x] decision 15 (settlement fields, FX line) released before the first real SG or PH order (ADR-154 2026-12-14 settlement addendum): a foreign charge is recorded at the MYR HitPay paid, with its charge; one FX line; the drift alert
     - [x] refunds abroad designed: a voucher in the charge currency, never cash; no HitPay dashboard refund, alerted (ADR-154 2026-12-15 PR 5 addendum, points 1–6; item 227)
     - [x] PR 5 designed, code-traced and stress-tested (ADR-154 2026-12-15 PR 5 addendum): 5a vouchers and compensation, 5b membership backend, 5c membership API and storefront as money objects; Night Market Malaysia-only
     - [x] PR 5a, vouchers, compensation and item 227 (build-log 2026-12-15)
     - [x] PR 5b, membership backend (plan price per currency, region, quota, attempt charge set; build-log 2026-12-15)
     - [x] PR 5c, membership API and storefront as money objects (expand), the admin screen for a plan's SGD/PHP price, and the membership messages in the membership's currency (build-log 2026-12-15)
     - [x] the founder entered the four plan prices abroad in Admin → Membership → Prices abroad (checked on prod 2026-12-17)
     - [x] a plan shows only where a method can pay it (ADR-154 2026-12-17 sold-in addendum): Singapore opens without Membership until item 228; the Philippines sells it through GCash once GCash is ticked for Membership
     - [x] PR 5c step 2, once 5c is on `main`: the membership API drops its `*_sen` money keys (as item 226 step 2); with the line below in one PR (build-log 2026-12-17)
     - [x] PR 6, Reports, Orders, the export, the order detail and the Report Assistant by region (ADR-154 2026-12-15 PR 6 addendum; build-log 2026-12-15)
     - [x] PR 7a: the membership API and checkout take the storefront's region; BuyerPromo's membership card on a foreign order, in its currency; a Night Market card refused abroad where it is offered (ADR-154 2026-12-16 PR 7 addendum, points 7–9; build-log 2026-12-16)
     - [x] PR 7b-2: the /membership landing's copy and spend calculator abroad: the MYR spend picks converted and rounded by the backend (PR 7b addendum, point 16)
     - [x] PR 7-prep: a four-fork audit of PRs #1068–#1094, every finding fixed (ADR-154 2026-12-15 PR 7-prep addendum; build-log 2026-12-15)
     - [x] PR 7a: `affiliates.regions` for owned brands (Admin → Affiliates), `StorefrontRegion` from `X-Storefront-Region` (a region the brand does not sell in is a coded 404), every Malaysian default on those paths required instead, the payment-method list's currency from the region, the catalog and hero priced in the region with a closed state, a closed region's checkout a coded 503, Joki, login top-up, Night Market and the price list Malaysia's at every gate, the membership return to its region's page (ADR-154 2026-12-16 PR 7 addendum, points 1–10; build-log 2026-12-16)
     - [x] PR 7b-1: `/sg` and `/ph` in `proxy.ts` (the region header, the brand's regions checked before render, SEO redirects without the prefix, `/my` to the root, root-only files 404 under a prefix), `apiFetch` sends the region, `RegionLink` / `useRegionRouter()` / `useRegionPathname()` with lint, the order carries its region for the status page's links (ADR-154 2026-12-16 PR 7b addendum, points 1–8; build-log 2026-12-16)
     - [x] PR 7b-2: the method picker by decisions 18–19 from the total preview's per-method fit and fee (the storefront computes no fee; PR 7b addendum, point 14), the phone default, the region popup from `x-vercel-ip-country` (points 16–17 of the PR 7 addendum)
     - [x] PR 7b-2: every ringgit shim goes: the catalog and hero `*_sen` keys out of the wire schemas, `moneyOr()`, `priceRm` / `memberPriceRm`, `formatMoney()`'s MYR default, `add_to_cart`'s value, the JSON-LD's MYR, pixel tracking's fixed MYR, BuyerPromo's `_sen`, Malaysia-only copy abroad; the savings badge's RM100 converted from MYR; the member-quota line through `applicableQuota()` (PR 7b addendum, points 11–13, 15, 17)
     - [x] once 7b-2 is on `main`: the backend's catalog and hero drop their `*_sen` keys (as item 226 step 2), and the order status page's membership card drops its own
     - [x] PR 7b-3: per-region SEO text in Admin → SEO (title, description, templates per region; English defaults with `{country}` for SG and PH; the per-game override stays Malaysia's), grilled and stress-tested first (founder chose option B, 2026-12-16)
     - [x] pre-launch hardening: a three-fork audit of `staging`, every finding fixed or kept with its reason; off closes a region at once, the probe twice a day, one "covered by voucher" rule (ADR-154 2026-12-17 pre-launch addendum; build-log 2026-12-17)
     - [x] PR A: game content per locale (ADR-140 2026-12-17 addendum, ADR-154 PR A addendum): `game_contents` with Malaysia's Malay copied as `ms`, `Region::locale()`, an English tab in Admin → SEO → Games, the storefront section's language and headings from the payload; abroad a blank or draft English set shows nothing
     - [x] the English summary, About and FAQ for the 18 games with published Malay content: drafted by Claude from the Malay, approved by the founder, published on prod 2026-12-17
     - [x] the contract step: `games.content_*` dropped (ADR-140 2026-12-17 addendum, decision 1)
     - [x] PR B, SEO/GEO for the primary brand in every region (ADR-140 2026-12-17 addendum (2)): a real 404 from the proxy, `llms.txt` per region with the company facts, Organization `legalName` and contact, the home `<h1>` (visually hidden since 2026-12-18) and blurb from the admin's region text, `/membership` and hreflang in the sitemap, related links on every game page, IndexNow, the GA4 `region` parameter. Malaysia stays `lang="en"` / `en-MY` (founder, 2026-12-17)
     - [x] after PR B's release: `INDEXNOW_KEY`, the GA4 `region` dimension, Bing Webmaster Tools and the SG/PH home SEO text (also the home `<h1>` and blurb), all done 2026-12-17
     - [x] founder, in the admin (2026-12-17): the home title no longer repeats the brand; the meta description template no longer names FPX or a delivery time; delivery is 1–10 minutes everywhere (fact line and shared FAQ changed to match the game FAQs; build-log 2026-12-17)
     - [x] PR 7b-1: canonical, `hreflang` and the sitemap per region and brand through `canonicalMetadata()`; the game payload names its regions (PR 7b addendum, point 9)
     - [x] the approved region clauses are in the admin's legal pages (Terms, Refund Policy, Privacy Policy; 2026-12-17, build-log) (decision 29 as revised 2026-12-17)
     - [x] the accountant confirmed a foreign voucher as non-monetary, its use at its carrying MYR (IFRIC 22) (2026-12-17)
     - [x] PR 4 scoped and code-traced: 4a charge on the wire, 4b checkout and booking, 4c display; decision 13's identity corrected; no member price or voucher abroad until PR 5 (ADR-154 2026-12-14 addendum)
     - [x] PR 4a, the charge on the wire and payment methods per currency (build-log 2026-12-14)
     - [x] PR 4b, checkout and booking: `RegionPrice`, the order's charge set, selling as the remainder, one pricing path for preview, checkout and the voucher Apply (build-log 2026-12-14)
     - [x] PR 4c designed, grilled and stress-tested (ADR-022 2026-12-14 second addendum: payment window per method, expiry for a gateway that never reports one, our QR on the order status page; ADR-154 2026-12-14 4c addendum)
     - [x] PR 4c-1a, the payment window for every gateway (`payable_minutes` and `qr_lifetime_seconds` per method, `payableUntil`, `payment_expires_at` with a backfill, `reportsExpiry()`, a QR method storefront-only)
     - [x] PR 4c-1b, the backend display (QR builder and `qr.svg`, money objects beside the `*_sen` keys, `Money::format`, purchase currency, one price mapper, catalog purge, `package_id`)
     - [x] PR 4c-2, the storefront (QR card, `useOrderWatch`, Try Again with the package, help copy, `toMinor()` gone from the order and checkout amounts; ADR-154 2026-12-15 build notes 6–9); then item 226
     - [x] opened on PekanGame (2026-12-17, build-log): SG and PH on the HitPay probe; PayNow, QR Ph and GCash on, GCash on Membership; SG and PH ticked in Admin → Affiliates
     - [x] first real SGD payment (PG-1YEJHHVPARIU, PayNow, 2026-12-17): Paid by webhook, delivered in 24 s, S$1.22 booked RM3.91 at the quote; HitPay's charge shows `exchange_rate` 3.172131, RM3.87 converted, fee RM0.64, net RM3.23 (FX −RM0.04, the expected −1%)
     - [ ] the first HitPay payout with that charge: the settlement records `settlement_amount_minor` 387 and the FX line −4 sen, with no drift alert
     - [ ] first real PHP payment (QR Ph or GCash) by a trusted payer in the Philippines, checked the same way
     - [ ] then the region counts as open; close this item


206. **Invoices and e-Invoices for resellers and affiliates (founder,
    2026-11-26; answered 2026-12-09).** A reseller may ask for an invoice
    for their own books. ADR-131 decision 8 issues a Payment Receipt for a
    top-up, not an invoice (the balance is a liability; revenue is
    recognised at the order, ADR-127), and e-Invoicing stays in the
    accounting software, not our code (ADR-083 decision 6).
    **The accountant's answer (via the founder, 2026-12-09):**
    - **LWF is exempt from e-Invoicing for now.** LHDN raised the exemption
      threshold from RM1M to RM3M annual turnover (e-Invoice General
      Guideline v4.8, from about 1 September 2026; the exact date differs
      between sources). It does not apply if a non-individual shareholder,
      holding, related company or joint venture turns over RM3M or more;
      LWF's three shareholders are individuals. The company secretary or
      tax agent confirms. ADR-083's context line "Phase 4 … effective
      1 Jan 2026" (2026-09) predates this.
    - **When e-Invoicing applies:** a refundable Purchase Balance deposit
      needs no e-Invoice; invoice the orders (per order, or one monthly
      e-Invoice per reseller). A consolidated e-Invoice is only for buyers
      who don't ask; a buyer who asks gets their own, and any single sale
      over RM10,000 needs its own. The software (SQL Account, Xero, Bukku)
      issues it; it needs each reseller's company name, TIN, SSM number,
      address, email and phone, and each order's date, description,
      quantity and amount.
    - **Until then:** a reseller who asks gets a normal invoice or monthly
      statement of their orders. The Payment Receipt stays as it is. The
      accountant's suggested extra line ("An invoice is issued when orders
      are placed") is not added: the system issues no per-order invoice
      (ADR-131's 2026-11-26 correction).
    - **Open:** whether SST applies to game credits (tax agent).
    - **Affiliate commission (question 4, ADR-152 decision 11):** not
      answered separately; under the exemption no self-billed e-Invoice is
      due. Re-ask with the trigger below.
    **Trigger to revisit:** annual turnover approaching RM3M (December 2026
    is running at about RM170k a month, about RM2M a year), or the first
    reseller asking for an invoice (then decide: the founder issues it from
    the accounting software, or a monthly order statement like the
    affiliate Commission Statement, its own small design). Collecting
    resellers' TIN and SSM number at onboarding waits for the same trigger.

202. **Supplier cutoff and Price Sync revamp (ADR-147, Accepted, 2026-11-22).**
    Build order (ADR-147 decision 23), each its own PR into `staging`:
    1. Cutoff data and the seam: WIB minutes-of-day parser in the Digiflazz
       adapter (`supplier_products.cutoff_start_min/end_min`, null = no
       cutoff), one WIB helper, `PackageAvailability`, cutoff-ranked
       cheapest-picks (two cost picks merged, the storefront's kept, an
       invariant test), the bot's `maxPriceSen`; remove the buggy
       `cutoff_window` trigger. Tests use prod's unpadded values (`0:15`,
       `23:0`, `5:0`).
    2. Pipeline: `status_since` replaces the streak, resell at once (minimum
       wait setting, default 0), atomic bulk Stage 1 that marks a missing
       promoted product inactive, the status breaker, the finder always
       scoped, deactivation reasons, the 180-day prune of the two log tables,
       validated numeric settings in `SupplierConfigSchema` and one
       `SupplierSyncPolicy`; env keys removed.
    3. Failover and hold: one "on confirmed failure" method in
       `OrderFulfillmentService` (both `fulfill()` and
       `finalizePendingDelivery()`), before Failed is written; the resend
       money core shared; gate cost max(catalog, live); floors storefront
       0 sen, reseller 0.5%; `attempt_type = failover`; `fulfil_not_before`
       honoured by reconcile; four subprocess concurrency proofs (ADR-147
       money code trace).
    4. Display: storefront held-order status and 60 s package cache, reseller
       API status and error fields plus `scramble:export`, bot texts, the
       "Off at supplier" screen and cutoff in Product Manager.
    Progress: all four built 2026-11-22 and released together via #832
    (2026-11-22, merge `55dd9cbf`). Off at supplier and the Product Manager
    cutoff line were seen on prod the same day. No failover or hold has run
    on prod yet (rc 58 has never occurred; rc 66 hit 8 orders before).
    **Flap-churn review, 2026-12-06** (read-only on prod, 14 days after
    release): 3,313 switch-offs (2,497 `supplier_sync`, 676 combo cascades);
    101 packages went off 10 or more times, mostly MLBB Malaysia (30), PUBG
    Mobile Global (31), MLBB Philippines (19) and Where Winds Meet (9). They
    are not quick flaps: no package came back on for under 15 minutes
    before going off again (109 of 1,222 on-spans under an hour; median on
    8 h, median off 2.5 h). Only 1 of the 438 paid orders on those packages
    failed. Daily `supplier_sync` switch-offs fell from about 200 to under
    75 from 2026-12-03. **Decision: keep `resale_min_wait_minutes` at its
    default 0**; a wait would delay real availability without removing
    flaps. **Failover:** 8 automatic failovers so far (2026-11-25 to 12-03,
    all storefront orders, PG1 → PG2): 6 delivered at once; 1 delivered
    after an admin resend; 1 (PG-FXCBXLJY95IB, RM358.28) failed and was
    compensated with a customer-cash voucher. Profit stayed above the floor
    on every one. Open: the first real rc 58 hold (none yet).

187. **Night Market + storefront engagement (ADR-141 2026-11-27 addendum,
    Accepted; ADR-123 2026-11-27 addendum).** Grilled with the founder
    (Q1–Q32), stress-tested in three code passes and simulated through
    `OrderPricingResolver` on 302 prod orders (302 matched). Settled: every
    owned brand (`is_owned`, current and future); email-OTP identity via a neutral verified-email seam; four
    stored cards a week, one free reroll; a new `PricingBasis::NightMarket`;
    cut 60–90% of markup (combo 80%) with a 1.5%-of-cost floor and an RM0.50
    minimum saving; the card is a fourth checkout instrument (reserve,
    release, commit at the existing seams); no weekly budget, a kill switch
    and a weekly alert; separate WhatsApp marketing consent; an admin price
    breakdown and tag. Storefront, buildable before Night Market itself: a
    labelled centre Menu and a grid drawer with Track Order in it, a Membership
    tab that stands out, Quick Top-Up removed on mobile, a real-data
    recent-purchases ticker. Suggested PR order: (1) storefront nav, drawer,
    Membership tab, Quick Top-Up; (2) the ticker; (3) Night Market backend
    (basis, formula, cards, instrument, gate, settings, admin view); (4) the
    Night Market page, notifications and centre button. Success check six
    weeks after launch (ADR-141 decision 29).
    All PRs released via #891 (2026-11-28) and switched on for PekanGame
    and OhahaStore the same day; follow-up fixes via #893. Build history:
    build-log 2026-11-27 and 2026-11-28. Open: the six-week
    success check (decision 29), due about 2027-01-09.

184. **Delivered receipts without opt-in (founder, 2026-11-14).** Today a
    receipt goes only to a customer who wrote to the CS number first
    (ADR-116 decision 5): every receipt to a stranger is a cold reachout,
    OpenWA's pacing allows 5→100 a day by session age, and a ban on the CS
    number also takes down human support. Before any build: the share of
    customers who opt in today, storefront orders per day, and a safe cold
    rate, then an ADR-116 addendum and a grill.
    **Narrower ask (founder, 2026-11-26):** on any order-number message, opt
    in the order's checkout number too, until it sends STOP, on every brand.
    Today the sender is opted in, and a hidden-number (`@lid`) chat is tied to
    the checkout number only when OpenWA confirms it is that number. On prod,
    91 of 107 order-number chats already reach the checkout number (87 tied
    `@lid` chats, 4 visible); 16 came from another number (14 `@lid` not
    tied, 2 visible), and those 16 are what the ask changes. Grilled and
    built the same day (ADR-116 second 2026-11-26 addendum, PR #875); track
    the `asked_order` STOP rate after a month. The broad version above stays
    open.

186. **RedxGame-only player checks are down (found 2026-11-13).** From the
    production box, RedxGame's checker page loads (200) but its
    `POST /tools/check` answers a Cloudflare 403; the same request from a
    home connection answers 200. MLBB was carried by UniPlay until it went
    down too (503, 2026-11-15/16). MLBB no longer uses RedxGame: its chain
    is isan → UniPlay → Synostore (ADR-005 2026-11-16 and 2026-12-01
    addenda). Free Fire never had a valid check (every attempt
    `region_unknown`), and isan's Free Fire and Genshin/HSR/ZZZ lookups don't
    give what checkout needs (2026-11-16). Getting past the block (browser
    headers, proxies) is not an option. **Founder's decision (2026-11-17):**
    the check is off for every Free Fire game, Genshin, HSR and ZZZ, and
    stays off. Trigger: official access from RedxGame or another official
    checker.

4. **Bot-host capacity (+$20/mo resize)** — resize only when capacity actually
   calls for it. It is also the moment to revisit the OpenWA engine (item 59:
   Baileys stays until then). OpenWA now shares `pekangame-prod-lwf` with the API
   (ADR-114).

11. **Error tracking (Sentry) is not set up** (ADR-019's accepted deferral).
    What does run: UptimeRobot polls `https://api.pekangame.space/api/health`
    (DB, Redis, Horizon and the scheduler; 503 when one is down) and the
    WhatsApp health endpoint (item 95); DigitalOcean alerts on the droplet's
    memory and disk (>80% for 5 min) and on the managed MySQL's memory (95%
    for 5 min, item 195). Next step: the founder decides whether Sentry is
    wanted now; the monitoring history is in the build-log archive.

59. **`ENGINE_TYPE=baileys` runs both OpenWA sessions — decided 2026-10-10: Baileys
    stays until the droplet is upgraded** ([ADR-075](./adr/ADR-075-reseller-bot-channel.md)'s
    2026-10-10 addendum). Waiting on a trigger: the host resize (item 4), a WhatsApp
    warning or ban, or `reseller-bot` volume that makes a ban cost more than the
    resize. Before any switch, check whether OpenWA can set the engine per session
    (`ENGINE_TYPE` is global, so a switch would also move `customer-support`), and
    plan the QR re-pairing of both numbers.

85. **Membership renewal reminder on WhatsApp** ([ADR-068](./adr/ADR-068-self-serve-membership-subscription-payment.md)
    2026-11-29 addendum, which replaces decisions 15–19 of its 2026-10-13
    addendum). Trigger fired 2026-11-29: 12 active members, all paid, nobody
    renewed yet; first expiry 2026-11-30, ten more on 10–28 December. Grilled
    with the founder (Q1–Q19) and stress-tested by three forks the same day.
    The member taps "Remind me on WhatsApp" (receipt email, `/membership`,
    H-3 email) and sends `MEMBER REMIND ON <host> <code>` to the CS number;
    one WhatsApp reminder from the day before expiry; one STOP ends every
    purpose. PR 1: `message_subscriptions` replaces `night_market_alerts`
    (expand–contract, before the first Night Market email on 2026-12-04),
    STOP through `whatsapp_contacts`, one host→brand resolver, one opt-in
    link helper, the invalid-opt-in reply, the shared STOP footer, the
    send-time re-check in `prepare()`. PR 2: the opt-in code, the reminder,
    the Settings switch (off), the admin view. One release; then a later
    release drops `night_market_alerts`. Built 2026-11-29: PR 1 = #909, PR 2 =
    #910 (build-log 2026-11-29); released 2026-11-29 via #911 (switch off).
    The switch is on (checked 2026-12-09). The contract step was released
    2026-12-10 (#1039): `night_market_alerts` is dropped; its 5 rows were
    already in `message_subscriptions` with the same ids, unchanged since the
    copy, so nothing was re-copied. Open: the first real opt-in (none of 24
    active members by 2026-12-10; the founder has no active membership to test
    with) and its reminder, checked in the database; then the item closes.

104. **Reseller wallet top-up KPIs (founder, 2026-10-15) — design not started.**
    Nothing shows how often or how much Resellers top up their wallets. Today
    there are only current balances (`/admin/balance`), the total owed
    (Dashboard), one reseller's ledger (wallet modal) and single top-up rows
    (Accounting → Transactions); Reports' reseller section counts order spend,
    not top-ups. Not part of item 28: ADR-115 forecasts supplier drain from
    orders, blended over channels (its decision 3), while top-ups are money
    coming in. Closest related: ADR-083 decision 8 (wallet liability vs
    supplier balance, raw numbers until real reseller volume). Idea, to grill:
    per reseller and period, top-up count, total, average, last top-up and
    average days between, on `/admin/balance` or Reports; source is
    `ledger_entries` type `wallet_topup` (CHIP and manual admin credit both
    write it; `reference_type` tells them apart). Prod 2026-10-15: 2 resellers, 3 paid top-ups (RM464.01), 2
    expired, 2 failed, too little data to read a pattern from. Trigger: with
    item 28 (two weeks after launch). That trigger fell when item 28 shipped
    (2026-11-05, #699), so the item waits on the founder and its own grill.

111. **Turnstile on the login forms — parked 2026-10-17 (founder), waiting
    on a trigger.** Why it waits (ADR-019 2026-10-17 addendum): 1 admin with
    MFA, 3 invite-only portal accounts, no attack in the logs, and per-IP +
    per-account limits already in place. A password lockout now emails the
    admins, which is the signal. Turnstile Free's limits (20 widgets, 10
    hostnames each, unlimited challenges) don't block it: `admin.` and
    `reseller.` are covered by the existing widget's `pekangame.space`.
    - **Trigger:** the first "Account locked" alert that isn't the founder.
      (Public portal signup was the second trigger; the founder ruled it out on
      2026-11-01: the ADR-133 application, with its own Turnstile, is the only
      way in.)
    - **For the grill then:** fail-open vs fail-closed when Cloudflare is
      down (fail-closed can lock the founder out of admin), E2E test keys,
      and whether checkout needs it too.



151. **A partner sandbox** (a test-type reseller API key: orders flagged `is_test`, no Purchase Balance debit, `FakeSupplierAdapter` outcomes, webhook still sent), its own money-critical ADR (grill + code trace: wallet, ledger, reports, receipts, rate limits, bot) after item 146's PR 1 ships (it did: item 146 closed 2026-11-01, so the item now waits on the founder). The checklist's first-order step changes to "test in the sandbox, then order" when it exists ([ADR-133](./adr/ADR-133-partner-onboarding.md) "Not decided here"; the admin-only sandbox is [ADR-018](./adr/ADR-018-sandbox-test-orders.md)).

158. **Customer-support assistant on the CS number** ([ADR-136](./adr/ADR-136-customer-support-assistant.md),
     Accepted 2026-11-03 after the grill and a stress test). PR 1 (#672), PR 2
     and PR 3a (#677, fixes #680), the run #3 candidates (#684) and PR 3b Shadow
     (#687) are released; run #3 chose Claude Haiku 5.5. The founder switched
     the mode to Shadow on 2026-11-04 (03:53 UTC). **Founder, 2026-11-10: stay
     in Shadow and keep growing the knowledge book; the Live gate (20 graded
     drafts and 90% per category, `live_min_drafts` unchanged) is not lowered**
     (ADR-136 2026-11-10 addendum). **2026-11-23 addendum:** a "should have handed over" blocks a category only for 7 days (`live_handover_window_days`, a panel setting); count and accuracy stay all-time; the rule lives in `CsLiveGate`. `order_failed` read ready with it; whether it still meets the gate after a week of drafts from the #836 fix (due 2026-11-30) is not yet recorded. Next: the founder grades drafts, then
     **PR 4 (Live)** once a category meets the gate: the CS Staff group, safety
     limits and local OCR (decision 32; §15 row). **2026-11-30 addendum (released via #923, 2026-12-01):** one text check for replies and knowledge, knowledge only (no FAQ), the brand when unknown, takeover in Shadow, knowledge gaps apart from wrong answers, one conversation split; the founder edits E19 (RM10 minimum deposit, no "markup") in the panel. Decision 31 is met (lawyer's
     OK, Privacy Policy line live on every brand). OpenWA's first 90-day message
     prune is around 2026-12-24; PR 1 already keeps the chats.
     **Before Live (item 229, 2026-12-18):** a chat's region. The lookup
     (`CsGameInfo`) and the knowledge book answer for Malaysia only (game
     pages, FPX and TNG). An order number gives its region; without one, a
     +65 or +63 phone does not (the MLBB account's region is not where the
     buyer lives). Needs an ADR-136 addendum before PR 4.

162. **Gamevion v2 API** ([ADR-137](./adr/ADR-137-gamevion-v2-api.md), money-critical). All code is live: #701–#704 released via #705, and the sync scope fix (#706) via #707. **Trigger: the founder decides to use Gamevion.** Decided 2026-11-07: not yet, so the repoint stops at 6 of 71 packages, and all 71 stay off.

     **Proven without money, 2026-11-07:** one order sent through the real adapter at RM0 balance answered 402 `insufficient_balance` ("RM 0.00 < RM 0.71"), mapped to a confirmed failure, so the key, the IP allowlist, the order endpoint and our error mapping all work. The player ID was made up, so the balance check appears to come before the player check. **Not proven:** a delivery, its webhook, drawdown and real cost.

     **When the trigger comes, in order:**
     −1. get a new API key: the current one was refused (`unauthorized`, connection test 2026-11-24);
     0. the Gamevion supplier is switched off since 2026-11-16 because its sync times out: fix item 177 first, then switch it on (switching on restores no package);
     1. in Product Manager, link the new groups that have no old items, such as `Mobile Legends (Malaysia)` (item 172 linked the items in old groups, so Valorant, Free Fire and Honor of Kings are ready);
     2. repoint the other 65 packages with "Link to existing" (Claude's match list, 2026-11-05: all 71 have a match; First Topup 50+50 and 250+250 only to a smaller-bonus item, so check them on Gamevion or delete them);
     3. a small deposit, recorded in `/admin/accounting`, then one funded storefront test order on one cheap package (HOK 16 Tokens) before any other package is switched on.

     **Don't press Reactivate on the Gamevion supplier before that test order.** It switches on every repointed package at once (6 on 2026-11-07; the other 65 are blocked `supplier_sync`), and at RM0 balance a customer could pay for an order that can only fail.

     **Gamevion's catalog comes and goes.** Its `/api/games` list fell from 1,313 to 320 entries at 03:00 UTC on 2026-11-07 and was back at 1,315 by 05:30, with no error from them; our new-API rows went from 1,541 to 800 and back to 1,164, PUBG included. The founder may want to ask Gamevion why before depositing. A repointed package is safe: its item is kept, it goes off, and returns on the next good sync, or after 6 syncs if Gamevion marks it inactive ([ADR-137](./adr/ADR-137-gamevion-v2-api.md) 2026-11-07 addendum). Check HOK 16 Tokens still exists before the test order.

     The item closes after the funded test order is checked in the database.

177. **Price-sync ceiling for Gamevion** (founder, 2026-11-10; [ADR-137](./adr/ADR-137-gamevion-v2-api.md)
     2026-11-10 addendum). Gamevion allows 40 pricelist calls a minute, so each
     chosen game costs about 2 s (the forced 1.6 s pause plus the call): 74 games
     took ~152 s on 2026-11-10, and the 300 s job fits about 140. No bulk upsert: it would save seconds.
     **2026-11-16: the ceiling is already crossed at 74 games.** Since 2026-11-12
     about 19 of Gamevion's pricelists answer in 4–10 s instead of ~0.3 s (all 200),
     so one sync needs ~310 s plus our 10 s timeout's retries; Gamevion synced in 0
     of 49 runs on 2026-11-15 (build-log, 2026-11-16). The founder switched the
     Gamevion supplier off the same day. **Trigger: before Gamevion is switched back
     on (item 162).** Then decide (ADR-137 addendum): a longer pricelist timeout
     without retries on timeout, a longer job limit kept in step with Horizon's
     `timeout` and the queue's `retry_after`, and Digiflazz syncing before Gamevion.

178. **SEO meta strategy and per-game "About this game" content** (founder,
     2026-11-11; [ADR-140](./adr/ADR-140-seo-meta-strategy-and-game-content.md)).
     Why: Search Console showed 0 of 37 game pages ever crawled and 0 external
     links, and the pages differed only by name. PR 1 (meta strategy, #781) and
     PR 2 (per-game content and the admin editor, #782) were released in #783 on
     2026-11-11; the content was entered and published per game in the admin the
     same day (what, when and the before/after: build-log 2026-11-11). Open:
     (1) **founder:** backlinks from the brand's social profiles to game pages;
     the home default title prints the brand twice (`… | {store_name}`); the
     game Meta Template's "harga diskaun ahli" also shows on brands without
     Membership (FixFast, PajoStore); the Aniimo pack "Lumin Cystals" typo;
     Zenless Zone Zero's content once it has packages.
     (2) **Dead columns: done.** Migration `2026_11_16_100000` dropped
     `seo_title_local`, `seo_description_local` and `seo_keywords` from `games`;
     released in #791 (build-log 2026-11-12), and on 2026-11-14 production had
     the migration and none of the three columns (read-only check).
     (3) **Checks** against the 2026-11-11 baseline (10 indexed, 41 Discovered, no
     game page crawled, Discovery 2%, 0 external links) on 25 Nov, 9 Dec and
     6 Jan 2027: a game's "Last crawled" no longer N/A, Discovered falling,
     Discovery % rising, external links above 0. Closes after the +8-week check
     is in `docs/build-log.md`. The +2-week check ran 2026-11-26 (build-log):
     one game page indexed (MLBB Malaysia), Discovered 41→39, Discovery 7%,
     5 external links but none to a game page. The +4-week check ran
     2026-12-09 (build-log): 15 indexed, Discovered 35, three game pages
     indexed (MLBB Malaysia, MLBB Indonesia, PUBG Mobile Global), Discovery
     10%, the same 5 external links, none to a game page; clicks are almost
     all brand queries.

194. **Leader and agents on a Telegram bot** ([ADR-143](./adr/ADR-143-leader-agent-telegram-bot.md), Proposed,
     founder, 2026-11-18). A reseller with the Leader feature recruits agents
     who top up by paying the leader directly (the leader approves in the bot),
     order through a leader-branded Telegram bot at the leader's markup, and
     are debited from their own balance while the leader's Purchase Balance
     pays us at the leader's price. Our books record only the sale to the
     leader. A throwaway prototype (outside the repo, fake money) was tested
     by the founder on 2026-11-18; its findings are in the ADR. **Gate:** the
     founder confirms with resellers that they want it and that agents will
     use Telegram. Then: grill decisions 10–18 and the open questions, run the
     money code trace, mark Accepted.

209. **Storefront tracking redesign** ([ADR-151](./adr/ADR-151-storefront-tracking-redesign.md), Accepted,
     founder, 2026-11-29). Built in three PRs and released together via #918
     (2026-11-29): PR 1 the storefront module (one `track()`, adapters, CSP
     from the same registry, page views on route change, the browser funnel
     and the checkout-browser purchase), the shared pixel-ID rule and the
     `seo_scripts` drop; PR 2 server purchase for owned brands on
     `OrderStatusUpdated` and membership, secrets under `/middleware`,
     attribution context with a 30-day prune, idempotent deliveries and the
     daily alert; PR 3 Clarity (owned brands, Balanced masking).
     **Set up for PekanGame on 2026-11-29**: privacy text sections 3 and 8
     first, then GA4 (`G-90CM7L6VQB`), Meta Pixel and its CAPI token, TikTok
     Pixel and its Events token, Clarity, and the GA4 Measurement Protocol
     secret. **Checked on prod 2026-12-05:** `tracking_deliveries` holds 119
     `sent` rows each for `ga4`, `meta` and `tiktok`, none failed. No other
     brand has an ID. **Checked in the vendors' dashboards 2026-12-05:** Meta
     deduplicates browser and server purchases (best practice); TikTok
     receives them as `Purchase` (accepted). Low match quality is item 216.
     Open (trigger): OhahaStore and SabiqMarket get their own pixels only
     when they run their own ads.

203. **PekanClip, campaign clippers** ([ADR-148](./adr/ADR-148-campaign-clippers.md), Accepted for the
     core 2026-12-01; proposed 2026-11-24). A clip budget for the whole campaign (default RM200) and rate
     (default RM2 per 1,000 verified views) on each KOL campaign; clippers
     connect TikTok (Login Kit) or YouTube, submit public clips; the system
     checks each one and an admin reviews only new clippers' first clips, big
     earners, flags and a sample (disclosure toggle required); views are
     tracked every 12 hours for 30 days and credited to a `clipper` ledger
     balance, paid monthly (TT in RM for foreign clippers). Grilled and
     code-traced 2026-11-24; TikTok's 2026-11-26 answer (commercial use needs
     its express written consent) and YouTube's policies (read 2026-12-01: an
     API Compliance Audit is the route) gate the platform integrations, not
     the core. Re-traced and stress-tested 2026-12-01 (22 fixes, S1–S22).
     **Founder (2026-12-01): build the core now**, official APIs only.
     **TikTok granted written consent 2026-12-02** (consent addendum C1–C11):
     `user.info.basic` + `video.list` only, read `view_count` and the caption
     only, sign-up limited to Malaysia and Indonesia, paid clips keep their
     counted views; the spike rule is now a RM20-per-snapshot hold with an
     admin like-rate check, calibrated on @pekangame's own Studio data.
     **State (2026-12-06):** all eight build PRs are released (last via
     #955), inert on prod: sign-ups closed, no production TikTok
     credentials. Build history: build-log 2026-12-01 to 2026-12-06.
     **Launch checklist** (ADR-148 hardening and 2026-12-06 addenda):
     - [x] TikTok's answer to C6: granted 2026-12-06, as review signals (built in PR A)
     - [x] DNS and a Vercel domain for `clippers.pekangame.com`; `CLIPPERS_URL` on the backend `.env` (Turnstile already covers `pekangame.com` subdomains)
     - [x] the payout envelope: Marketing Budget
     - [x] security review against `foundation-security.md` §5a: done 2026-12-06, every finding fixed in #990 and #991, released in #993
     - [x] SEO/GEO (ADR-148 SEO/GEO addendum): released in #993
     - [ ] Search Console for `pekangame.com` (which Google account owns it, or a Domain property via a Cloudflare TXT record)
     - [ ] TikTok App Review: submitted 2026-12-08 (Production draft: Login Kit, `user.info.basic` + `video.list`, prod redirect URI, Sandbox demo video), in review. Demo data stays until TikTok answers: clipper 1, its connected TikTok account, demo campaign #13 (open) and clip #1. After the answer: reject the clip, end campaign 13, close clipper 1
     - [ ] YouTube: the provider and channel connect are not built; build them, then the YouTube API Compliance Audit
     - [ ] the accountant's answers (decision 15, S21), before the first payout
     - [ ] then the founder opens sign-ups (PekanClip → Settings): this is the launch, from which the public pages are indexed and pekangame.com's footer links to PekanClip
     - [ ] optional: the founder buys `pekanclip.com`; a Cloudflare 301 to `clippers.pekangame.com`

218. **The accountant's books in the month-end pack** ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md)
     2026-12-09 addendum, decisions 1–35; grilled Q1–Q50 with the founder,
     dry-run on production for September to November, stress-tested by
     three forks). Before the build, by the founder:
     - [x] Share capital (done 2026-12-09, build-log): reopen November and October, void envelope posting
       #35, record three share-capital fundings dated 19 Oct 2026 (Lokman
       RM400, Wheng RM400, Farres RM200), close both months again with the
       same figures (decision 31). Before the December close.
     - [x] Transfer RM10.94 to Maybank LWF with no envelope posting
       (decision 32). Done by the founder on 2026-12-05.
     - [x] Item 212 (HitPay payouts) before the December close (decision 33): released #1039, payouts 1–3 recorded by the sync (2026-12-10).
     - [ ] Ask the company secretary: the financial year end (an
       18-month first period is allowed), a board resolution adopting the
       pre-incorporation transactions, and the share issue date
       (decisions 25, 26, 31).
     - [ ] Can the Digiflazz deposit be withdrawn as cash? (decision 15)
     Build, one PR each into `staging` (decision 2): (1) the README;
     (2) the cash flow statement and the bank reconciliation; (3) the
     frozen journal, trial balance, profit and loss and balance sheet, the
     chart-of-accounts tab, the close guard and the unmapped-key test. The
     journal seam may land with PR 2, which reads it.
     **State (2026-12-09):** all three PRs built and released in #1031
     (#1026–#1030; the README's text approved by the founder, decision
     35). Open: the founder's questions above (build-log
     2026-12-09).


219. **Seller optimizer through the founder's Chrome (found 2026-12-09, designed and built 2026-12-10).**
     Since run 61 (2026-12-09 11:00 UTC), `member.digiflazz.com` answers
     403 with `cf-mitigated: challenge` to the box. On 2026-12-10 Digiflazz
     said it has no seller-selection API and cannot whitelist our IP for the
     panel, and suggested Chrome; `chrome-headless-shell` on the box met a
     Turnstile. The founder set the mode to `off` the same day. The
     [ADR-146](./adr/ADR-146-digiflazz-seller-optimizer.md) 2026-12-10
     addendum sends every panel call through a Chrome extension in the
     founder's own browser (`seller-relay-extension/`); it never solves a
     Cloudflare check. **Released 2026-12-10 (#1039).** Installed
     2026-12-11 on the founder's MacBook (device 1). Dry runs 65–67 each
     stopped after 15–150 SKUs with "Chrome stopped answering": a call the
     extension lost mid-way was never sent again. Fixed by the ADR-146
     2026-12-11 addendum (extension 1.0.1), released 2026-12-11 (#1052).
     Runs 70–73 on 1.0.1 still stopped after 0–216 SKUs: the run's wait
     loop (`Cache::pull`) deleted an answer stored between its read and its
     delete. Fixed by the ADR-146 2026-12-12 addendum (released #1063; the
     extension is unchanged).
     Runs 76–77 after #1063 stopped because the Mac slept mid-run (idle
     sleep on battery, `sleep` 1 minute), not a code fault. Dry run #78
     completed (1,260 SKUs, against run #60's 1,261) and Live run #79
     completed on 2026-12-13 (454 switches, all accepted). The founder
     keeps the Mac awake at the run times. Close when Live runs complete
     through Chrome for a week (to 2026-12-20). Possible hardening, not
     built: the extension holds `chrome.power.requestKeepAwake` while it
     serves a run. Evidence: build-log 2026-12-09 to 2026-12-13.
     Runs #103–#105 (2026-12-18) stopped at the product list: four Free
     Fire Indonesia codes had lost their seller (seller `-`, price null).
     Fixed by the ADR-146 2026-12-18 addendum (released in #1132);
     Mac sleep also stopped the 06:00 runs on 16 and 17 Dec. The week of
     complete Live runs restarts from that release.

230. **Admin MCP server** ([ADR-155](./adr/ADR-155-admin-mcp-server.md), founder,
     2026-12-18; grilled Q1–Q21, stress-tested S1–S14). Released in
     #1135 (build-log 2026-12-18). Before switching it on:
     - [x] the release, with its migrations (Passport tables, the switch, the call log, the masked and widened report views)
     - [ ] the founder generates Passport keys on the box and puts them in the prod `.env` (`PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY`)
     - [ ] the founder grants `report_assistant` SELECT on the seven new views
     - [ ] a Cloudflare WAF skip rule for `/mcp`, `/oauth/*` and `/.well-known/oauth-*` on `api.` (set from the founder's Chrome, rule shown first)
     - [ ] switch on in Admin → Settings → AI agents, connect the Claude app, ask it a question, and check `mcp_calls`

234. **Self-serve reseller sign-up** (founder, 2026-12-21). Not designed;
     findings and open questions only, for the grill.
     - **Today ([ADR-133](./adr/ADR-133-partner-onboarding.md)):** stage 1
       form, the founder screens it, a stage-2 link for documents (the
       CHIP list, [ADR-131](./adr/ADR-131-chip-activation-conditions.md)
       condition 4), then approval with a tier. Dormancy
       ([ADR-142](./adr/ADR-142-reseller-dormancy-auto-deactivation.md))
       already deactivates a reseller with no transaction for 7 days from
       approval. Scale on 2026-12-20: six reseller accounts ever; two never
       ordered (one deactivated for dormancy, one new).
     - **The founder's ask:** sign up, documents, then **add money and
       choose a tier** (each tier its own minimum first top-up; the chosen
       tier holds for the first month; a few sample prices per tier shown
       on the step), then straight into the portal or API. The minimum top-up
       stops sign-ups that never order. A sign-up that does not pay within
       3 days is switched off and has to ask to be switched back on.
     - **The competitor's flow (walked through 2026-12-21 on a real sign-up,
       stopped before payment).** Four steps: (1) business name, name,
       email, WhatsApp, password (10+ characters), terms, Turnstile; an
       email link valid 24 hours opens a page with a confirm button (the
       GET alone creates nothing), then the applicant is signed in;
       (2) one document: the SSM e-Info profile showing the owner (not the
       certificate), or with no SSM an IC or passport plus a selfie holding
       it; FPX top-ups must come from the applicant's own account, other
       names are refunded; (3) add money: RM100 to RM5,000, all of it
       spendable credit, no joining or monthly fee ("nothing is taken on the
       1st"; they had a monthly fee before), the method charge shown and
       paid by the partner (FPX RM1, FPX B2B RM2.50, DuitNow QR 0.9%,
       USDT 0.5–0.8%, or a manual transfer over WhatsApp); can sign out
       and pay later, no deadline shown; (4) after the payment clears they
       **still approve by hand**, usually the same day, then an
       authenticator app is required at every sign-in. Partner prices are
       visible only after approval; a failed order is refunded to credit.
     - **Open for the grill:** (a) approve automatically or by hand after
       payment, and who checks the documents; (b) cutting the documents to
       one needs CHIP's written agreement (condition 4), and a payer-name
       match needs the gateway to return the payer's name; (c) a decline
       after payment: refund through Close account (ADR-131) or a new path;
       (d) the tier from month 2: kept until the admin changes it, or by
       monthly sales from the 1st ([ADR-073](./adr/ADR-073-reseller-wallet.md)
       tier changes wait for the 1st; [ADR-139](./adr/ADR-139-reseller-milestone-rebate.md)
       already rewards volume); a tier bought once by one large deposit
       would otherwise keep its price however little is ordered; (e) the
       3-day rule: an unpaid application expires (sign up again) or a
       created account is deactivated (ADR-142's seam with a first-top-up
       period); (f) sample prices come from the public price list
       ([ADR-091](./adr/ADR-091-public-reseller-price-list-page.md)), never a
       `markup_percent`; (g) the portal has no MFA (descoped with
       ADR-059); whether this item adds it.

## Recently closed (full detail in `docs/build-log.md` or, before 2026-11-20, `docs/build-log-archive.md`; why in `docs/adr.md`)

- **229** 2026-12-18: every feature outside checkout checked against multi-region ([ADR-154](./adr/ADR-154-multi-region-storefront.md)). No wrong money; regional links, the vouchers page, Customer Analytics, the partner portal and the Report Assistant fixed at shared seams, with the missing tests (KOL code on a SGD order). The founder kept admin-created vouchers MYR only, and no game hidden per region: a brand's own hidden list applies in every region, and only joki and login top-up stay Malaysian (ADR-154). The CS assistant's region is a condition before item 158's Live. Details: build-log 2026-12-18.
- **227** 2026-12-17: refunds of a foreign charge ([ADR-154](./adr/ADR-154-multi-region-storefront.md) PR 5 addendum, points 1–6). A refund is a voucher in the charge currency for what was paid less the fee, never cash. A HitPay dashboard refund raises the settlement alert. Released in #1100 (PR 5a, #1091).
- **226** 2026-12-17: the customer API's old `*_sen` money keys dropped for order, checkout and voucher preview ([ADR-154](./adr/ADR-154-multi-region-storefront.md) 4c addendum, decision 2). Step 1 was released in #1085 and step 2 (#1089) in #1100. The catalog, hero and membership `*_sen` keys go in their own step (item 117).
- **224** 2026-12-13: brand emails link only on our sending domain ([ADR-116](./adr/ADR-116-customer-order-notifications-over-whatsapp.md) 2026-12-13 addendum, founder's option (a)): the rule follows the domain, not `is_owned`, in one place for every brand email; OhahaStore and SabiqMarket lose their links too. On staging. Details: build-log 2026-12-13.
- **212** 2026-12-11: Touch 'n Go through HitPay and the gateway-neutral payment and settlement seams ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-12-04, 2026-12-05 and 2026-12-10 addenda): live since 2026-12-05; the payout sync released #1039, its KPI fix #1044. Payouts 1–3 recorded on their bank dates, payout 1's +RM0.85 fee waiver accepted with a note. Details: build-log 2026-12-04 to 2026-12-10.
- **217** 2026-12-08: order payment receipt by email ([ADR-116](./adr/ADR-116-customer-order-notifications-over-whatsapp.md)): released #985 and #988, switched on 2026-12-06; the founder turned CHIP's "Notify customers about successful payments" off on 2026-12-08. Details: build-log 2026-12-06 and 2026-12-08.
- **200** 2026-12-08: seller optimizer rollout ([ADR-146](./adr/ADR-146-digiflazz-seller-optimizer.md)): the founder retired the PC script and relies on the optimizer; 12 games on Auto, and the founder is switching on the 25 Digiflazz games without a policy. Rapid Reloads (@csrapidreloads) holds no SKU since 2026-12-01; PUBG in December 339 delivered, 1 failed. Details: build-log 2026-12-08.
- **108** 2026-12-08: Turnstile hostnames for affiliate domains ([ADR-123](./adr/ADR-123-public-game-id-checker.md)): not built, by the founder's decision; a new affiliate custom domain is still added to the widget ("PekanGame Game ID Checker", 5 of 10 hostnames) by hand in Cloudflare, or the ID checker on that domain fails closed (checkout unaffected). Details: build-log 2026-12-08.
- **150** 2026-12-08: Membership and Night Market shown to Standard-price buyers ([ADR-055](./adr/ADR-055-membership-upsell-promo-card.md) 2026-12-08 addendum, grilled and stress-tested). A card on the order status page once delivered, and one line in the payment receipt email and the WhatsApp delivered receipt (lawyer confirmed, no separate opt-in), all from `BuyerPromo`. Released in #1031 (2026-12-09); review the join and opt-in rate four weeks after, about 2027-01-06. Details: build-log 2026-12-08.
- **195** 2026-12-06: managed MySQL resized from 1 GiB to 2 GiB by the founder (ADR-144 2026-12-06 addendum): trigger (c) fired at the check; buffer pool 32 MB → 256 MB; about 8 s of refused connections during the switch, no order or job affected. Details: build-log 2026-12-06.
- **189** 2026-12-06: second payment gateway prerequisites, closed in the docs audit. HitPay was chosen and is live for Touch 'n Go (item 212); `method_key` is the real method (#947); Curlec is approved but not built (ADR-022 2026-12-03 and second 2026-12-04 addenda); cards are item 214; multi-region stays parked item 117.
- **215** 2026-12-05: the supplier's balance read at one instant, beside our ledger ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-12-04 addendum, grilled Q1–Q16 with a stress test). Stored readings (hourly, after a transfer change, at month end), the webhook stops writing the balance, drift only at a reading, Accounting → Suppliers Readings page. Built #954, released #955; first prod reading compared at 0 difference (build-log 2026-12-05).
- **211** 2026-12-01: reopen a delivered order, or one combo leg, after a late supplier failure ([ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md) 2026-12-01 addenda, [ADR-127](./adr/ADR-127-financial-truth-dated-facts.md) 2026-12-01 addendum; grilled Q1–Q16 and C1–C6, three-fork stress test). A super admin's Reopen undoes the delivery's money in one transaction (profit reversed, instruments held again, supplier `REFUND`, drawdowns keyed per reference); Resend, Retry or settlement then books it once. A month close waits for unresolved reopens. Single orders released via #932; the first case PG-SO3JQ5UW9W9V was reopened and resent on prod. Combo legs and the month-close guard: #933, released via #937 (2026-12-02); the first combo case PG-NZI0D6W6ILQE was reopened and retried on prod. Details: build-log 2026-12-01 and 2026-12-02.
- **210** 2026-12-01: affiliate Commission Statement ([ADR-152](./adr/ADR-152-affiliate-commission-statement.md), grilled Q1–Q15 and stress-tested by three reviewers). Monthly PDF statement of account and order CSV per non-owned affiliate, from the ledger on demand; portal Withdrawal page, admin payout tickets and the month-end pack (with a closing-balance check). Folded in: one timestamp for an order's recognition and its profit rows, a CSV formula-injection guard at `Csv` (three exports moved onto it), one PDF letterhead and seller block (the KOL statement gains the address), `ContactMask::accountNo()`, the Safari download fix, the receipt route throttled. Released via #923 (2026-12-01). `docs/build-log.md` 2026-12-01.
- **208** 2026-11-28: storefront theme token system ([ADR-150](./adr/ADR-150-storefront-theme-token-system.md)). Complete themes on the Material 3 roles, one flat light/dark list, stroke and shadow as roles, contrast and colour-class tests in CI; dark themes Black Gold, Midnight Cobalt, Crimson Night (PajoStore on Black Gold). PR 1 + PR 2 released via #897, release B (one `theme` column, old pair dropped) via #903 (2026-11-28).
- **207** 2026-11-26: affiliate portal Reports ([ADR-149](./adr/ADR-149-affiliate-portal-reports.md)). `GET /api/affiliate/reports` behind one whitelisting seam (`AffiliateReportService`), customer segments scoped to the brand, the dashboard's sales from the same `ReportService::summary()`, a shared Last month preset and bar list; portal `/reports`. Released via #879 (2026-11-26).
- **205** 2026-11-26: admin lists load through one hook ([ADR-104](./adr/ADR-104-admin-panel-visual-redesign.md) 2026-11-26 addendum). `useListQuery` behind all 29 admin `DataTable` lists plus Gallery; a refetch dims the rows under the kit's spinner; a slower older response can no longer replace a newer one (seven filtered lists had no guard, reproduced on Request Logs); `useLatestRequest` removed; `table-loading.test.ts` guards it.
- **204** 2026-11-26: admin Orders filters ([ADR-092](./adr/ADR-092-admin-orders-kpi-cards.md) 2026-11-26 addendum, code-traced and stress-tested with the founder). `DeliveryStatus::inProgress()` (Processing + Pending) behind the admin Processing pill and card and both partner portals' Processing tab; Pending (Supplier) and Awaiting Payment pills replaced by a Payment filter (Paid default); cards count paid orders through the pill's own filter code (card = list, tested); Dashboard Pending payments links to Waiting; Membership's `?search=` link works.
- **128** 2026-11-26: shared admin loading skeleton. `<DataTable loading>` in the admin kit renders five skeleton rows, one bar per header column; 31 list tables use it instead of a "Loading…" line, and `table-loading.test.ts` keeps it that way. The founder signed off on the look (light and dark). Page-level loading (early returns, Suspense fallbacks, modals) is unchanged.
- **105** 2026-11-25: compensation reads batched and the Monthly Summary in one request ([ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md) and [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-11-25 addenda). Customer Detail and `forPeriod()` run a fixed number of queries; proof files found once are remembered (Close and the pack always ask R2); a nightly check stores each closed month's live figure and emails if one moves. PR #865, released via #870; the Monthly Summary filter restyle follows as its own PR. `docs/build-log.md` 2026-11-25.
- **81** 2026-11-25: month-end pack for the outside accountant ([ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-11-25 addendum; grill Q1–Q19, three-fork stress test, code trace). Released in four steps: #856 (withdrawal payout proof, CHIP upload refused in a closed month), #860 (proof gate and evidence store, frozen balance listings, month-end supplier balance snapshot, the pack), #863 (summary order). Every close now builds one ZIP (summary PDF, Register, ledgers, balance listings, CHIP, supplier balances, director accounts, KOL statements, every proof, outside-documents checklist). September and October packs built on prod (v2 current): 0 proofs missing, Digiflazz against our ledger 0 difference in both months.
- **193** 2026-11-25: reseller dormancy (ADR-142) seen working on prod. The first deactivation ran 2026-11-24 10:00 MYT (Naeem Industries) and its group WhatsApp was sent; FixFast ordered after its 2026-11-21 warning, so its clock restarted (deactivation 2026-11-28 unless it transacts).
- **190** 2026-11-24: supplier reference registry ([ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md) 2026-11-24 addendum). Every reference sent is kept in `supplier_references`, written where `fulfill()` and `claimLeg()` set it. A webhook for a superseded reference finds its order: a late Success is kept as a late result (alert worded by the current status, refunds held), and an automatic failover or hold follow-up is then closed Failed instead of sent. The current references are backfilled by the migration (939 on prod). Released via #853 (2026-11-24).
- **122** 2026-11-24: closed with no code. Every combo leg delivered since 2026-10-31 stores its real cost (`order_delivery_legs.real_cost_price_sen`, 224 of 229 on prod), and the Monthly Summary fallback reads it before the catalog cost. The 5 without one are September legs, from before real cost existed, in a closed month; they stay as history.
- **185** 2026-11-24: closed with no code (founder). The bot's typing pause was already shortened and is acceptable, so no upstream OpenWA issue is opened.

- **199** 2026-11-23: the box's PHP source moved from Ondrej's PPA mirror (`ppa.setup-php.com`) to `packages.sury.org/php` ([ADR-145](./adr/ADR-145-server-patching-policy-and-alert.md) 2026-11-21 addendum). The founder ran the swap; `apt-cache policy php8.4-fpm` shows sury.org as the only origin (candidate 8.4.28-3, installed 8.4.28-2, upgraded in the next patch window). Detail in `build-log.md`.
- **201** 2026-11-22: `cs:reclassify-outgoing` ran on prod after release #832 (ADR-136 2026-11-21 addendum): the dry run and the real run each found 129 of our own sends kept as staff and 188 Shadow drafts to grade again; a second run found 0. Item 158's Live gate can now be read.
- **198** 2026-11-21: first server patch window ([ADR-145](./adr/ADR-145-server-patching-policy-and-alert.md) 2026-11-21 addendum): PHP 8.4.27 → 8.4.28, kernel 6.8.0-124 → 151 after the reboot, nginx 1.31.9, Redis 8.10.3 bound to localhost, Memcached and six unused PHP extensions purged; health, Horizon, scheduler and both OpenWA sessions checked after. `docs/build-log.md` 2026-11-21.
- **183** 2026-11-20: OpenWA upgraded v0.29.1 → v0.30.3 through `scripts/openwa-upgrade.sh` (no OpenWA DB migration; backup tarball kept, v0.29.1 release kept for rollback), `TRUSTED_PROXIES=127.0.0.1,::1` set in its `.env` (nginx already resolves the Cloudflare client IP), and the retired `SendResellerBotReplyJob` deleted.
- **165** 2026-11-20: a KOL fee can be a share of the recognised sales of the campaign's attributed orders (with or without a fixed fee, optional monthly cap), never more than the campaign earned and at most the promo margin floor; frozen per campaign in a statement at the month close (voided with it on a reopen), with a Sales Statement PDF for the KOL. ADR-118 2026-11-19 addendum (V26–V34); `docs/build-log.md` 2026-11-20.
- **197** 2026-11-19: the Monthly Summary's payment processing line counted the CHIP fee of a boundary day twice when consecutive settlement files overlap (November showed −RM14.81 for a real −RM0.03); it now reads the reconciled transactions ([ADR-110](./adr/ADR-110-chip-integration-hardening.md) 2026-11-19 addendum). September and October unchanged. `docs/build-log.md` 2026-11-19.
- **196** 2026-11-19: a Digiflazz Gagal callback now stores its failure as `error_code`/`error_message` (the raw payload kept beside them), like every other supplier-result producer. Found in the 2026-11-19 read-only prod audit: 20/20 failed combo legs had no `failure_reason` and 21 failed plain orders showed no code or message under Latest supplier result. Old rows left as history. `docs/build-log.md` 2026-11-19.
- **191** 2026-11-17: Digiflazz's Drift Threshold set to 1,000 IDR by the founder (checked on prod: `api_config.drift_threshold` = 1000), so the daily drift email sees an unrecorded charge on any order.
- **188** 2026-11-15: a late supplier result is kept for combo legs too, in the append-only `late_supplier_results` table (a resend no longer erases it), alerted by email both ways, and only a late Success blocks compensation; Order Detail banner and settle/resend warnings; the drift check emails and waits for in-flight orders ([ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md), [ADR-083](./adr/ADR-083-internal-accounting-financial-reconciliation.md) 2026-11-15 addenda). Released via #811 (2026-11-18). Details: build-log 2026-11-15.
- **182** 2026-11-14: OpenWA settings after the WhatsApp hardening (release #797): `SIMULATE_TYPING_MAX_MS=1500` and `WEBHOOK_FAILURE_PAYLOAD_RETENTION_HOURS=72` loaded, Supervisor `stopwaitsecs` 75, `message.failed` on the customer-support webhook, `allowedIps` 127.0.0.1 on both operator keys, and `bot.pekangame.space` behind Cloudflare Access (founder's email only). The UptimeRobot monitor on `bot.pekangame.space/api/health` is paused; `/api/health/whatsapp` covers OpenWA down. Checked read-only, build-log 2026-11-14.
- **180** 2026-11-14: one payment-method lookup by channel code, and a started payment keeps its gateway ([ADR-022](./adr/ADR-022-multi-gateway-payment-strategy.md) 2026-11-14 addendum). Wallet top-up and membership attempts stamp `gateway` like orders do, so the five gateway lookups are gone; `PaymentMethod::chargeableForChannel()` / `forChannel()` and the `ChargeablePaymentChannel` rule are the only lookups left, and a guard test keeps it so. No behaviour change today. Released 2026-11-14 via #797; production checked: all 27 attempts `chip`.

- **179** 2026-11-12: cash refund of a failed-order voucher by bank transfer, and revoke limited to gift credit ([ADR-004](./adr/ADR-004-no-cash-refunds-ever.md) 2026-11-12 addendum), released via #791. On production all 18 vouchers are `customer_cash`, the 5 active ones can't be revoked, and no cash refund has been recorded yet.
- **181** 2026-11-12: portal password reset for Reseller and Affiliate users ([ADR-058](./adr/ADR-058-reseller-authentication-admin-reseller.md) 2026-11-12 addendum) and the bot's top-up method chosen in the admin ([ADR-076](./adr/ADR-076-reseller-bot-v2.md) 2026-11-12 addendum), released via #791. On production the bot method is FPX, and `/forgot-password` is live.

- **161** 2026-11-11: reseller milestone rebate plus automatic refund ([ADR-139](./adr/ADR-139-reseller-milestone-rebate.md)), released via #769. The founder saved the first ladder on 2026-11-10 MYT (effective 2026-12-01), and its save sent the "JADUAL REBATE BARU" notice to every active, eligible reseller's group (`RebateNotifier::ladderSaved()`; checked read-only: FixFast, Naeem Industries and AyrisShop, one group each, all `sent` at 18:55–18:56 UTC). That is the announcement (founder, 2026-11-11). The first rebate month is a §14 "Not yet seen" line. The item's last Next-up text is in `build-log-archive.md`, "PRD §16 text moved 2026-11-11".
- **164** 2026-11-08: `/middleware` on the ADR-104 tokens, a pure reskin in one PR per page (#740 to #750): Suppliers, Price Sync, Dashboard, Payment Gateways, Validators, Payment Methods, Developer / API Tester, Backups, Request Logs, Sandbox, Product Manager, with their modals. No `gray-*` / `brand-*` / `white/[…]` class is left under `app/middleware`, `components/middleware` or `components/price-sync`; the admin Orders components the Sandbox reuses are not part of it. Benchmarked by screenshot against admin `/orders`, light and dark. Released via #755.
- **176** 2026-11-08: the OPcache fix on the box ([ADR-066](./adr/ADR-066-production-deploy-via-laravel-forge.md) 2026-11-08 addendum). Release #737 ran the new reload and the cache restarted with it, hit rate 99.18%.
- **159** 2026-11-07: OpenWA upgraded v0.27.1 to v0.29.1, so one-to-one chats stay in the dashboard list after a restart ([ADR-075](./adr/ADR-075-reseller-bot-channel.md) 2026-11-08 addendum). About 1m40s offline; both sessions back and the status webhook received. A message in and three out were then seen on the new version.
- **175** 2026-11-07: KOL attribution gaps ([ADR-118](./adr/ADR-118-marketing-campaigns.md) 2026-11-07 addendum, V21 to V25), released via #728. No code has been redeemed yet, so the first real redemption still needs checking in the database.
- **170** 2026-11-07: item 163's small findings, released via #728: a sandbox order is never compensated ([ADR-094](./adr/ADR-094-combo-package.md) addendum), membership checked as owned-brand-only on read and a brand's tier read only through `storefrontPriceTerms()` ([ADR-061](./adr/ADR-061-every-storefront-is-a-reseller.md) addendum), one wallet-refund SQL, one profit formula. The same-reference window stays ([ADR-102](./adr/ADR-102-order-delivery-failure-guard-unification.md) addendum).
- **163** 2026-11-07: seam audit finished, released via #728. Seams A, E, F and G were item 166, C item 167, D item 168, the small findings items 170 and 175, and B was downgraded to watch only. Its last two inputs: a package staying on its game is a deliberate rule (1 of 1,477 differs, package 516, by decision), and the Link dialog no longer changes an existing game's checkout ([ADR-067](./adr/ADR-067-digiflazz-adapter-completion.md) 2026-11-07 addendum).
- **173** 2026-11-07: no grace period for Gamevion ([ADR-137](./adr/ADR-137-gamevion-v2-api.md) 2026-11-07 addendum). A package skipped on a 503 is back on the next good sync, about 30 minutes later, proved by test through the real job.
- **174** 2026-11-07: closed with no code. The three packages (Free Fire Thailand 1052 Diamond, Blood Strike 200 and 600 Gold) are `inactive` at DigiFlazz, streak 0, so off is right. After sync 3375 no package was off with a streak of 6 or more, and Twilight Pass came back by itself at its sixth sync. The streak keeps no history, so the earlier reading can't be rechecked.
- **172** 2026-11-07: a game link belongs to the group ([ADR-067](./adr/ADR-067-digiflazz-adapter-completion.md) 2026-11-07 addendum), released via #723.
- **168** 2026-11-07: a voucher in use can't be closed ([ADR-036](./adr/ADR-036-voucher-merge.md) 2026-11-07 addendum), released via #723; no reservation sat on a merged or revoked voucher.
- **167** 2026-11-07: combo leg safety ([ADR-103](./adr/ADR-103-combo-order-per-leg-independence.md) 2026-11-07 addendum), released via #723; no leg at `Processing` at release.
- **166** 2026-11-06: ADR-138, package sale lifecycle, built in four PRs (#711–#714) and released via #715. `closeRow()`'s old-rule branch removed afterwards. Seams A, E, F and G closed.
- **Older closed items** (closed before 2026-11-06): moved verbatim to `docs/build-log-archive.md`, in the sections "PRD narrative moved 2026-10-12", "PRD §16 closed items moved 2026-10-16", "PRD §16 closed items moved 2026-11-26" and "PRD §16 closed items moved 2026-12-06". Item numbers stay stable; search the archive by number.

## Parked by founder decision — not scheduled

- **66 Combo edit-composition.** A combo is never edited: to change one,
  create a new combo and deactivate the old one (the founder's workflow
  since the 2026-10-13 MLBB Malaysia rebuild, two combos per denomination).
  This keeps every combo a fixed SKU, so the paid-but-unfulfilled edit
  window never exists. Reopen only as a "Duplicate combo" button (no money
  path) if rebuilding combos by hand becomes a chore (ADR-094 2026-10-14
  addendum).

- **CHIP `.env` fallback vars stay on Forge.** `CHIP_SECRET_KEY`/`CHIP_BRAND_ID`
  are deliberately kept as a belt-and-braces fallback to the DB-first
  credentials (ADR-110 PR-C). This is not an owed cleanup; don't re-flag it.

---
