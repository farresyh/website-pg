# ADR-148: Campaign clippers — clippers clip a KOL campaign's content and are paid per 1,000 verified views, from a clip budget on the campaign

> **Standing (2026-12-01):** In force (Status: Accepted for the core, 2026-12-01 addendum) — PekanClip at `clippers.pekangame.com`; the core is built now; TikTok stays in Sandbox until its written consent and YouTube waits for an API Compliance Audit answer. Extends [ADR-118](./ADR-118-marketing-campaigns.md) (a clip budget as the campaign's third component), [ADR-002](./ADR-002-ledger-based-balance-not-a-mutable-column.md) (a `clipper` ledger owner), [ADR-132](./ADR-132-affiliate-monthly-auto-payout.md) (the monthly payout ticket), [ADR-072](./ADR-072-reseller-system-split.md) and [ADR-133](./ADR-133-partner-onboarding.md) (a third account type and a third host of the partner portal), and [ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) (its own expense lines). The 2026-12-01 addendum's fixes (S1–S22) override decisions 17–44 and T1–T19 where they conflict.

**Status:** Accepted for the core, 2026-12-01 (see that addendum); Proposed 2026-11-24. PRD §16 item 203 (group E). Researched with the founder in Malay on 2026-11-24 (R1–R6, below). Decisions 1–16 are the founder's, from the research. Decisions 17–44 were Claude's draft, grilled with the founder in five rounds the same day and settled. The money code-trace pass ran the same day (T1–T19 below). Still open before Accepted: TikTok's express written consent (2026-11-26 addendum).

## Context

**The idea (founder, 2026-11-24).** Clippers Farm-style "clip for views" for our own KOL campaigns. Clippers cut short edits of a KOL's content, post them on their own TikTok or YouTube Shorts, and are paid per 1,000 verified views. The KOL gets reach beyond their own followers (it keeps smaller KOLs happy to work with us), and PekanGame gets cheap reach: at RM2 per 1,000 views we pay 3–8× less than TikTok Ads' Malaysian CPM (about RM5–15, plus 8% digital service tax). We are the only brand: no brand self-serve, no brand fee, no brand funding.

**Why now, and Indonesia.** The Malaysian clipper scene is small; Indonesia's is much bigger. The founder wants foreign clippers, Indonesian ones especially, as a stepping stone to PekanGame's planned Indonesia region (pekangame.com with Malaysia and Indonesia regions, like Codashop's `/ms-my` and `/id-id`; not designed yet). Earnings stay in RM.

**Research done before this ADR (2026-11-24).** The working notes are kept outside this public repo. What they established:
- **R1, Clippers Farm** (a test clipper account, logged in): lifecycle submitted → human QA → approved and tracking (views fetched about every 6 h, views before approval count) → earnings locked when the campaign finalises → 7-day dispute window → paid to an RM wallet. The verified count never goes down (the highest is kept; a drop is flagged). Clips older than 14 days leave auto refresh. One URL ever, by anyone. The author must stay the verified handle and the required hashtag must stay in the caption on every check, else the clip is rejected and its earnings reversed. Payout on request, minimum RM50, manual transfer within about 7 business days, a bank-details snapshot per payout; a clip reversed after payout becomes a negative adjustment against future earnings. Its "no scraper" claim is false: its privacy policy lists Apify for view counts and account checks. Its terms and privacy are marked placeholder. Its admin told a clipper not to add "#ad" while its form asks for an ad disclosure.
- **R2, official APIs only** (founder: no scraper, it costs extra).
  - **TikTok** Login Kit + Display API v2: `view_count` only for the **logged-in user's own** public videos (`/v2/video/list/`, `/v2/video/query/` up to 20 IDs, which also verifies ownership). So every clipper connects with "Login with TikTok", and ownership is proven by the OAuth itself. Access token 2 h, refresh token 180 days and **rotated on every refresh**; 600 requests/min per endpoint. App review needs a fully developed public website with Terms and Privacy visible without a menu, and a demo video recorded in Sandbox (up to 10 test users we own); several days to 2 weeks. Terms III.3(c) forbids commercial use without TikTok's written consent; III.3(h) forbids building databases on individuals. A developer app (Draft) exists under our company; the founder asked TikTok support in writing on 2026-11-24 about commercial consent, Malaysia eligibility, `view_count` freshness and storing view history.
  - **YouTube** Data API v3: `videos.list?part=statistics,snippet` with an API key returns `viewCount` and `channelId` for any public video, 1 quota unit, 10,000 units a day, no review. Ownership without OAuth: a code in the channel description, read with the API key, then every submitted video's `channelId` must match. YouTube policy (from a summary, to be read verbatim): statistics from non-authorised data are refreshed or deleted after 30 days.
  - **Instagram** needs a professional account and Business Verification: later or never.
- **R3, law and platform rules.** Malaysia's Content Code 2022 cl. 6.3 requires paid third-party marketing to be clearly disclosed with the content; CMCF's influencer guidelines are in draft, and the industry asks that a platform's built-in "paid partnership" label count. TikTok's and YouTube's originality rules give no reach (TikTok: not on the For You feed) to re-uploads without "anything new", so clips need real edits. Clippers reuse a KOL's content, so the KOL must agree in writing. PDPA 2024 amendment: a DPO is required above 20,000 data subjects, 10,000 with sensitive data (financial data counts), or for "regular and systematic monitoring"; breach notification since 2025-06-01. e-Invoice: reportedly exempt below RM3m turnover including self-billed, unless a related company is at or above it; s.107D and CP58 unverified.
- **R4, our code** (read-only, prod via SELECT): 8 campaigns, 7 running, RM1,700 a month in fixed KOL fees, no revenue share in use, 0 campaign-tagged Envelope payments (the founder pays KOLs on the 1st–7th of the next month), 0 withdrawals ever. See "What exists" below.
- **R5, the founder's business answers** (decisions 4–9).
- **R6, Indonesia (desk research 2026-11-24, minimum-compliance level).** No general Indonesian rule on influencer ad labels was found; the 2026 rule (OJK POJK 6/2026) covers financial products only, not game top-ups. So the TikTok disclosure toggle (decision 10) is the one rule for every clipper. Indonesia's personal data law (UU 27/2022) applies to a foreign company when the processing has a legal effect in Indonesia; its implementing regulation (PP 33/2026) takes effect on 2027-01-16; transfer abroad without adequacy or safeguards rests on the data subject's consent. So an Indonesian clipper consents at sign-up to their data being processed outside Indonesia. Both from secondary sources; Indonesian counsel only if the clipper side grows.

**What exists and how it maps (traced 2026-11-24).**
- `Campaign` + `CampaignFee` rows (`CampaignFeeSchedule`): a KOL fee is an Advertising expense in its month of service (the accountant's rule, ADR-118 V12); cash is a **campaign-tagged** Envelope posting (`budget_envelope_postings.campaign_id`); the balance is prepaid or accrued; the month close freezes `CampaignMonthStatement`. Closed months cannot move (`AccountingPeriod::assertOpen`).
- **Three readers treat every campaign-tagged Envelope expense as KOL fee cash:** `CampaignFeeSchedule::paidThroughSen()` (the KOL's prepaid/accrued balance), `MonthlyAccountingSummaryService::kolFeeLines()` (`kol_fees_paid_sen`) and `envelopeExpensesByCategory()` (which leaves them out of the category lines). A clipper payout tagged with the campaign would show as a KOL fee paid. See decision 41.
- `LedgerService` (ADR-002): append-only `ledger_entries`; `LedgerOwnerType` is platform | affiliate | reseller_wallet (36 files use it); `credit()` takes an `idempotency_key`, `dedupe_key` is the DB backstop; `withdraw()` debits under a `ledger_accounts` row lock.
- `withdrawals`: polymorphic `owner_type`/`owner_id`, `payout_period` unique per owner (ADR-132), Malaysian bank snapshot (`bank_name`, `bank_account_no`, `bank_account_holder`), Pending → Approved (debit) → Completed / Rejected, maker-checker. `AffiliateBankDetailsService` + `affiliate_bank_changes` audit bank changes.
- Partner portal (`reseller/`): `affiliate_users` with polymorphic owner (`AccountOwnerType`: affiliate | reseller, 14 files), Sanctum bearer, no MFA (descoped for the portal, `reseller/src/app/login/page.tsx`), `EnsureAccountType` on every endpoint; `proxy.ts` splits hosts (portal vs `onboarding.`, ADR-133).

## Decision

### Founder decisions (2026-11-24)

1. **A clip budget is part of a Campaign** (ADR-118), next to its KOL fee and promo codes. Not a separate platform.
2. **No promo code per clipper.** A clipper only clips and earns per verified view. Sales attribution stays per KOL code (a clip may show the KOL's own code).
3. **Official APIs only, no scraper.** TikTok through Login Kit + Display API; YouTube through the Data API.
4. **Budget per campaign, set in the panel**; default RM200 (first stated as "a month"; the grill made it one budget for the whole campaign, decision 24). RM0 means the campaign takes no clips.
5. **Rate per campaign, set in the panel**; default RM2 per 1,000 verified views, allowed RM1–RM5. No platform fee: the clipper gets the whole rate.
6. **Platforms at launch: TikTok and YouTube Shorts.** Instagram later.
7. **Open sign-up, 18 and over.**
8. **Clippers from outside Malaysia are welcome**, Indonesians especially. Earnings are in RM.
9. **Foreign payouts by Telegraphic Transfer (TT) from our Malaysian bank.** No third-party payout service. A foreign clipper's profile holds bank name, SWIFT/BIC, account number, holder name and bank country (address if the bank asks).
10. **Disclosure: TikTok's "Disclose commercial content" toggle is required** ("Let others know this post promotes a brand or business"). No in-video "Ad" text and no "#iklan" are required. YouTube Shorts: its "paid promotion" checkbox, the same rule.
11. **The API cannot see the toggle**, so it is enforced by: a required self-declaration at submit; the admin checking the public "Promotional content" / "Paid partnership" label at QA and rejecting until it is on; the Terms (turning it off later can reverse earnings) and spot checks after approval.
12. **QA evidence per approved clip:** the reviewing admin, the time, a "disclosure label seen" flag, an optional screenshot, and the clipper's timestamped self-declaration.
13. **The KOL's written OK** (WhatsApp or email, kept) before a campaign opens for clips.
14. **Minimum compliance, simple procedures** as long as nothing crucial is breached: clipper Terms and Privacy pages; bank details admin-only with one writer and an audit (the affiliate pattern), and encrypted on the clipper (beyond the affiliate pattern: decision T10); no DPO now.
15. **Before the first clipper payout, not before the build:** the founder asks the accountant (question list drafted when the build starts) about the e-Invoice exemption and related companies, s.107D, s.109B on payments to non-residents, and the DPO.
16. **Languages: Malay, Indonesian and English**, for the clipper site and its Terms. The clipper's profile has a country, and the payout details follow the country.

### Grilled decisions (Claude's draft, settled with the founder in five rounds, 2026-11-24)

**Accounts and site**

17. **A clipper is a third account type** on the partner portal: `AccountOwnerType::Clipper`, a `clippers` table (display name, country, language, phone, date of birth, status), a login row in `affiliate_users`, the same guard and `EnsureAccountType`. **Sign in with Google or email + password** (email verified), both landing on the same clipper by the verified email; Google sign-in uses only the basic scopes (`openid`, `email`, `profile`), which need brand verification, not a sensitive-scope review (founder: it raises trust). MFA optional.
18. **`clippers.pekangame.com`**, a third host of the `reseller/` app (the ADR-133 pattern in `proxy.ts`): a public campaign list, Terms and Privacy visible without a menu (TikTok's review rule), the clipper dashboard.
19. **Sign-up = a short profile, a self-declared 18+ with date of birth (no document upload), then a recorded acceptance** of the clip rules (one row with the version and time, like `reseller_rebate_terms_acceptances`), with consent to processing outside the clipper's country (R6). The payout bank holder name is checked against the profile at the first payout.
20. **One clipper account per person**, checked by email, phone and the connected platform account (a TikTok `open_id` or a YouTube channel belongs to one clipper, ever). **Up to 3 connected accounts per platform** per clipper.
21. **Terms and Privacy:** Claude drafts them in Malay, Indonesian and English from our storefront's legal pages and Clippers Farm's structure (content licence, required disclosure, fraud, reversal, payouts, PDPA and processing outside Indonesia); the founder reviews; a lawyer only if the founder wants one.

**Connected accounts**

22. **TikTok: connected through Login Kit** (`user.info.basic`, `user.info.profile`, `video.list`). Tokens stored encrypted. Every refresh stores the new refresh token in the same transaction as its use (it rotates). A failed refresh asks the clipper to reconnect; their clips pause tracking until then, and nothing earned is lost.
23. **YouTube: a code in the channel description**, read once with our API key, proves the channel; every submitted video's `snippet.channelId` must then equal it. No YouTube OAuth scope. (To confirm at build: `channels.list` returns `snippet.description` with an API key.)

**Campaign clip terms**

24. **Clip terms on the campaign**, edited on its admin page: **one budget for the whole campaign** (sen; default RM200; founder: when it is spent, it is spent), rate (sen per 1,000 views, RM1–RM5 enforced server-side), platforms, brief, source footage links, one required hashtag (set per campaign, default `#PekanGame`), open/closed.
25. **The budget can be raised at any time, never below what has been credited.** When it is spent the campaign takes no new clips and further views earn nothing; the page shows "Budget penuh". The last credit is paid up to what is left (RM1.20 left on a RM3 credit pays RM1.20). Unused budget is not money and needs no entry.
26. **No per-clip cap.** Clippers Farm retired per-clip caps and minimum-view thresholds for new campaigns (its guide, updated 2026-09-19). A view costs the same whichever clip earns it; the spike hold (decision 33) and review (decision 30) handle fraud.
27. **The KOL's written OK is a file on the campaign** (screenshot of the WhatsApp or email, plus its date), stored on the private `r2_accounting` disk and opened by admins through a temporary link. The clip terms cannot be opened without it.
28. **The rate is frozen on the clip when it enters tracking.** A later rate change applies only to clips that enter after it.
29. **A campaign that ends** (ADR-118's end rules) takes no new clips; clips already tracking keep earning until their own 30 days end, while budget is left.

**Submission and review**

30. **The system reviews first; an admin reviews only the risky clips** (founder, 2026-11-24).
    - **Automatic checks at submit**, each a hard rejection: the video belongs to one of the clipper's connected accounts (TikTok `video/query` with the clipper's token; YouTube `channelId`); the video ID was never submitted by anyone (unique on platform + video ID, rejected clips included); the hashtag is in the caption; the campaign is open with budget left; the video was posted after the campaign opened; the clipper ticked the disclosure self-declaration. YouTube only: `paidProductPlacementDetails.hasPaidProductPlacement` is true, if the API returns it for another channel's video with an API key (to confirm at build; otherwise YouTube is reviewed like TikTok). A clip that passes enters **tracking** at once and earns.
    - **Review queue** (an admin approves or rejects with a reason and decision 12's evidence), for a clip that is: (a) one of a clipper's first 3 clips; (b) past RM10 in earnings; (c) flagged (decision 33: spike, drop over 10%, hashtag gone, author gone); (d) in a random 10% sample of the rest. The three numbers are panel settings. The TikTok disclosure label can only be checked by a person, so this queue is where it is checked; small, unsampled clips go unchecked by design, their reach (and legal exposure) being small.
    - **Money waits for review.** A clip in the queue keeps earning credits, but its credits stay out of the payout ticket until approved (decision 38). Rejected: its credits are reversed (decision 37). A rejected video can never be resubmitted.
31. **Views before entering tracking count**: a clip earns from zero views.

**Tracking**

32. **A snapshot job every 12 hours** (TikTok's guidance), on a background lane, `CRITICAL` in `TaskSchedule`: TikTok via each clipper's token, 20 video IDs per call; YouTube via the API key, 50 IDs per call. Each snapshot keeps the time, view/like/comment/share counts and the caption check. **Tracking lasts 30 days from entering tracking**; after that the clip's count is final.
33. **Counted views = the highest verified count so far**; a lower count never takes money back. Flags that send a clip to review: a drop of more than 10%; the hashtag or the author gone; a **spike**, which also holds the clip (no new credit until cleared): views up more than 20× in 12 hours with a like-to-view ratio below 1% (both panel settings, to tune after a month of real data).
34. **Deleted, private, or the hashtag removed on two snapshots in a row, inside the 30 days:** the clip stops ("unavailable") and everything it earned is reversed; an admin can restore it. After the 30 days its money stays.

**Money**

35. **Earned money is a ledger balance**: a new `LedgerOwnerType::Clipper` (`('clipper', clippers.id)`), a liability we owe. Each snapshot that raises counted views credits `floor(new views × rate ÷ 1000)` in sen, the remainder carried on the clip so rounding never loses or invents a sen, idempotent on `(clip, snapshot)`. The credit is written under a lock on the campaign's clip budget row and never exceeds the budget left.
36. **The expense is the credits, in the month they are written** (accrual, as a KOL fee in its month of service): an Advertising expense of the campaign. The Monthly Accounting Summary gets clip lines like `kolFeeLines()`: accrued (credits net of reversals in the month), paid (payouts in the month), payable (the clipper ledger balance at month end). Never in `operatingProfit()` or the allocation. The accountant confirms this, with its MPERS basis, before the first payout (decision 15).
37. **A reversal is a negative ledger entry dated now**, never an edit of an earlier month; a closed month is never touched. A reversal after payout can make the balance negative; future credits offset it (Clippers Farm's clawback). The founder accepts the risk of a clipper who leaves owing; a holdback is added only if it happens.
38. **Payout: the ADR-132 monthly ticket.** A daily command opens one ticket per clipper for the Malaysia month from the 1st, `withdrawals.owner_type = clipper`, `payout_period` unique; the founder transfers 1st–7th with the KOL fees. Amount = `min(balance at cut-off, current balance) − credits of clips still awaiting review` (the same kind of computed reserve as ADR-132's tier fee). Minimum: **RM50 to a Malaysian bank, RM100 abroad**; below it the balance waits for next month.
39. **Malaysian payouts by DuitNow, free.** **Foreign payouts by TT in RM**; the clipper bears the fees. Our sending fee is a panel setting ("Caj TT luar negara", default **RM14.68**, the founder's bank today), copied onto the ticket when it opens and editable on a Pending ticket with an audit (who, when, old → new); the ticket shows gross, TT fee and amount sent. Intermediary and receiving fees fall on the clipper (SHA). The ledger debit is the gross; the Envelope records the amount sent plus the bank charge, so our cost nets to zero.
40. **Foreign payee fields** (SWIFT/BIC, bank country, address if asked) on the clipper, encrypted, admin-only, changes audited like `affiliate_bank_changes`; snapshotted on the withdrawal as nullable columns.
41. **Payout cash is an Envelope Advertising expense linked to the withdrawal, never tagged with the campaign** (`budget_envelope_postings.withdrawal_id`, new). The three readers of `campaign_id` keep it as KOL cash only, and `envelopeExpensesByCategory()` leaves the withdrawal-linked postings out too (they are clip lines). One payout covers clips from several campaigns, which is why the link is the withdrawal.

**Notifications, data, admin**

42. **Email only, through Plunk**: clip rejected (with the reason), held, approved after review, payout ticket opened, payout completed. No WhatsApp: a clipper is not a customer (ADR-116 does not apply) and the bot number takes no ban risk.
43. **What we keep:** raw platform statistics (snapshots) are deleted after 30 days; the counted figure on each clip, its credits and the review evidence stay as payout records. On account closure, platform tokens and raw data go at once; payout and fraud records stay (YouTube's 30-day rule, TikTok III.3(h)).
44. **Admin surfaces** in the PrimeReact kit on the `/orders` pattern: a clip terms card (with the KOL OK file) on the campaign page; the review queue; clips per campaign with views, credits, flags; a clipper list with status; the payout worklist reusing ADR-132's page.

**Build order (founder, 2026-11-24).** The core first (accounts, campaign clip terms, review, ledger, payout) with YouTube, and TikTok in Sandbox so its demo can be recorded for app review. If TikTok's review is slow, launch YouTube Shorts first.

### Code-trace pass (2026-11-24): three read-only forks, findings verified

One fork per layer (ledger and payout; accounting readers; auth, portal and admin), each reading real code. Claude re-checked the key findings in code. **These override decisions 17–44 where they conflict.**

**Ledger and budget**

- **T1. A reversal is its own `LedgerService` method** that takes the clipper's `ledger_accounts` lock like `debit()` but has no "insufficient" check, so it can go negative (decision 37). Plain `credit()` takes no lock (`LedgerService.php:68`) and allows a negative amount (`VoucherService.php:94` does it on purpose); an unlocked reversal landing between the opener's plan and its insert would leave a ticket bigger than the balance and a 422 at approve.
- **T2. One lock order everywhere: the campaign's clip budget row, then the clipper's `ledger_accounts` row**, in credit, reversal and restore. Inside the transaction the budget row's `lockForUpdate` comes before any plain SELECT of budget used (the REPEATABLE READ snapshot gotcha of 2026-11-16), or two snapshot jobs overspend.
- **T3. Budget used is computed**: the sum of the campaign's clip credits net of reversals, never a counter (the `PromoCode` rule). Each credit carries `reference_type = 'clip_snapshot'` and its snapshot ID. So a reversal gives its budget back. "Never below what has been credited" (decision 25) means never below that net sum.
- **T4. Ledger types:** `clip_credit` (idempotency key `clip:{clip}:snap:{snapshot}`, well under `varchar(64)`, and added to the `dedupe_key` type list like `wallet_rebate`) and `clip_reversal` (kept out of that list: a clip restored and reversed again needs a second row).

**Payout**

- **T5. A separate `ClipperPayoutService`** with `AffiliateWithdrawalService`'s shape (`min(cut-off, current) − reserve`, skip reasons, the period unique index), not a generalised affiliate service: the affiliate one takes an `Affiliate`, its subscription and RM10. The review reserve fills the fee-reserve slot and counts held-clip credits created **before the cut-off**. `no_bank` includes SWIFT and country for a foreign clipper.
- **T6. `withdrawals` gets `transfer_fee_sen`** (copied at open, editable while Pending with an audit) **and `transfer_reference`**; SWIFT and bank country as nullable columns (the three bank fields are NOT NULL; `requested_by` is already nullable since 2026-09-02). `amount` stays the gross, which is what `approve()` debits.
- **T7. `complete()` of a clipper ticket writes its Envelope posting itself**, through `BudgetEnvelopeService::post()` with a new `withdrawalId` argument: one Advertising expense of the **gross** (amount sent + TT fee, the fee named in the description), from an envelope set in the panel. The ledger debit, the clip "paid" line and the Envelope always agree, and the posting can't be forgotten. A completion dated in a closed month fails at `AccountingPeriod::assertOpen` (loud, correct).

**Accounting readers**

- **T8. `envelopeExpensesByCategory()` also filters `whereNull('withdrawal_id')`** (today it filters only `campaign_id`, `MonthlyAccountingSummaryService.php:178`), or clip payouts count twice: in the Advertising category line and in the clip paid line. `paidThroughSen()` and `kolFeeLines()` already ignore an untagged posting. `CashPositionService::envelopes()` counts it, correctly: the cash left the envelope.
- **T9. The clipper balance is not a cash-position claim**, like an accrued KOL fee: the envelope holds the cash until it is paid, so adding it to `CashPositionService::asOf()` claims would open a gap on every credit. The clip lines in the Monthly Accounting Summary are info lines: accrued = credits net of reversals by `created_at` inside `monthBounds()` (the KL month in UTC, never a UTC day: the snapshot job runs near 00:00 MYT); paid = the T7 postings; **payable = clipper ledger balance + approved-not-completed clipper tickets** (a ticket approved on the 30th and paid on the 2nd is still owed at month end); a negative total shows as "receivable from clippers". They freeze with the close automatically (`MonthCloseService` stores `forPeriod()` in `profit_lines`).
- **T10. Encryption:** the affiliate bank fields are not encrypted (no cast, `Affiliate.php`); the affiliate pattern is "not fillable, one writer, audited". Clipper bank and SWIFT fields get an `encrypted` cast on the clipper (the `Supplier`/`ResellerWebhook` pattern) and stay in `$hidden`; the withdrawal snapshot stays as for affiliates.
- **T11. Scenario builder:** a clipper flow in `MoneyFlows` (credit → reversal → ticket → approve → complete with its posting) proves the cash gap stays 0 and T8's filter. Transaction register: clipper withdrawals get a name (today "Withdrawal payout — clipper" with none).

**Auth, portal, admin**

- **T12. `AffiliateUser::ownerBusinessName()` is a two-arm `match`**: a clipper throws `UnhandledMatchError` in invite and password reset, and `forgotPassword` runs inside `defer()`, so the reset email silently never arrives. Add a Clipper arm and a test. The reset link picks its base URL by owner type (today always the portal's).
- **T13. Routes:** a `/clipper` prefix with `account.type:clipper`, a clipper status denial in `EnsureAccountType` (its status check is reseller-only), the login response gets a `clipper` key, and the ADR-072 route-table test (`RouteAccessTest`) covers the third type. `affiliate_users.email` is unique across types, so one email cannot be both a partner and a clipper (fine with decision 20).
- **T14. The portal frontend is typed for two owner types** (`lib/auth.ts`, `portal-nav.ts` and two-way ternaries in several pages): a clipper would silently get the Affiliate views. The clipper host serves its own route group and `proxy.ts` keeps clippers out of portal routes and partners out of clipper routes. `CLIPPERS_URL` in CORS and services config; no Sanctum stateful entry (bearer).
- **T15. No MFA** for clippers, as the portal (decision 17's "MFA optional" was based on a wrong reading).
- **T16. Google and TikTok sign-in are new code** (no Socialite or OAuth login today; Socialite would be a new dependency: decide at build, a thin HTTP client is enough for two providers). Tokens use the `encrypted` cast and `$hidden`.
- **T17. The KOL OK file uses `AccountingFileStore`** on the accounting disk (`r2_accounting` on prod) and is downloaded through a streamed admin endpoint, like Envelope receipts (decision 27's "temporary link" corrected).
- **T18. Admin withdrawals payload gets a generic `owner{type,id,name}`**, clipper bank-change detection (today `null` for non-affiliates, so the warning would silently vanish), and SWIFT and TT-fee columns. Clip screens get their own controller, service and page components: `CampaignController` (343 lines) and the campaign page (395) would pass ~500.
- **T19. The clipper campaign view shows only the rate, budget left and the brief**, never the KOL fee, sales, profit or anything from `CampaignMonthStatement`.

**Concurrency proofs to build** (`tests/Concurrency`, real subprocesses): credit vs credit on one budget (overspend); reversal vs the monthly opener; reversal vs approve; restore vs reversal of one clip.

### Gates before Accepted and before build

- **TikTok support's written answer** on III.3(c) commercial consent and on Malaysian and Indonesian users. A "no" stops the TikTok half; YouTube alone may not be worth it.
- Before the first payout (not the build): decision 15's accountant answers.

## Rationale

- **A campaign component, not a platform:** we are the only brand, the KOL relationship and its accounting home already exist, and the clip cost is an advertising cost of the same campaign.
- **OAuth as ownership:** TikTok can only show views to the video's owner, so the connection that gives us the count also proves the clip is theirs; no bio-code step, no scraper.
- **Ledger, not a table of earnings:** ADR-002 makes every balance ledger-only; the payout, the clawback and the cut-off already work for affiliates on the same seams.
- **Accrual from credits:** the credit is the moment we owe the money, so it is the expense; payouts are only cash, like a KOL fee paid in the next month.
- **System review first:** the view count is already verified by the platform's API; only content (the disclosure label, the brief) needs a person, and that risk grows with reach, so review is targeted at new clippers, big earners, flags and a sample.
- **Monthly payout:** one cycle with the KOL fees, fewer transfers, and TT fees that make small foreign payouts uneconomic anyway.

## Consequence to track

- A new `LedgerOwnerType` and `AccountOwnerType` case: T3, T9, T12–T14 and T18 list every reader that needs it.
- TikTok's app review is on the critical path: build the connect and submit flow in Sandbox first, record the demo, then submit (days to 2 weeks, not guaranteed).
- `view_count` freshness is undocumented; a 12-hour job may lag. Tracking cost: about 2 TikTok calls per clipper per run.
- The budget lock serialises credits per campaign; fine at today's scale (one row per campaign; revisit if a campaign ever has thousands of active clips).
- Unreviewed small clips can carry a missing TikTok disclosure label; accepted by the founder as a reach-weighted risk (decision 30). Review the sample rate after the first month.
- PDPA's "systematic monitoring" DPO trigger and Indonesia's PP 33/2026 (2027-01-16): revisit if the clipper base grows past a few hundred.

### 2026-11-26 addendum — TikTok's written answer: commercial use needs express written consent; nothing is built until it is granted

**Context.** TikTok for Developers Support answered the 2026-11-24 request (founder, pasted 2026-11-26):
1. **Commercial use.** The clip-rewards program is commercial use. Developer Terms III.3(c) require TikTok's express written consent; **App Review is not that consent**. A request may be sent with the purpose, the specific use cases, basic app information and anything else that helps.
2. **Malaysia** is not listed as unsupported for developers or users; production use still depends on App Review, with no guarantee. Indonesia was not answered separately.
3. **`view_count`** (`/v2/video/query/`, `video.list` scope, owner-checked) has no documented refresh interval, delay or freshness SLA; TikTok does not document it as real-time, final or guaranteed for payment settlement and "cannot treat it as a sole authoritative basis for performance payments".
4. **Metric history.** The Developer Terms restrict building databases or records about individuals or content; user consent or an accounting need alone does not permit an indefinite timestamped history of TikTok metrics. Retention must stay within the approved use, be disclosed in the Privacy Policy, comply with law, be limited to what TikTok authorises, and TikTok information is deleted on termination.
5. **App Review materials:** a fully developed, public product and website with visible Terms and Privacy; a Sandbox demo; an end-to-end demo of Login Kit, `user.info.basic` and `video.list`; the clipper submitting a video from the same authorised account; the exact metrics read and how they are used; the rewards calculation, polling frequency, capped campaign budget, disconnect and deletion; every selected product and scope demonstrated, unused ones removed.

Grilled with the founder the same day (Q1–Q5).

**Decision.**
1. **The build waits for TikTok's written consent** (founder; replaces the 2026-11-24 build order "core + YouTube first, TikTok in Sandbox", and "launch YouTube Shorts first if TikTok is slow"). App Review cannot come first: it needs the built product and a Sandbox demo. So the order is: (a) send the written-consent request now; (b) only after a written yes, build (TikTok in Sandbox, YouTube alongside); (c) App Review with the demo; (d) launch once both TikTok gates pass. A refusal reopens whether YouTube Shorts alone is worth building.
2. **The consent request goes out now**, drafted by Claude from this ADR, reviewed and sent by the founder. It asks explicitly for (i) using `view_count` read through `/v2/video/query/` to calculate capped per-view rewards, and (ii) keeping each clip's counted view figure as part of its payout record.
3. **Payment basis stays per 1,000 views** (decision 5). The clipper Terms say views are counted as PekanGame reads them from the platform at each check, PekanGame's count is final, and a difference from what the app shows is no claim. Review, the budget cap, spike holds and clawback (decisions 25, 30, 33, 37) carry the risk TikTok does not.
4. **Payout records** (revises decision 43 for TikTok): if TikTok's written consent covers it, each clip's counted views stay with its payout record; if not, the record keeps only the RM credited, the rate and the clip reference, and the TikTok view figure is deleted after payment and the 30-day dispute window. Never kept on an accounting need alone.
5. **Disconnect or account closure:** TikTok tokens, snapshots and view figures are deleted at once; only decision 4's payout record stays. An unpaid clip is paid on its last locked count; one with no locked count is not paid. The Terms and Privacy Policy say so.

**Consequences to settle at build (not re-grilled):** read only the fields the reward uses (`view_count`, plus the caption for the hashtag check), not like/comment/share (decision 32); drop `user.info.profile` (decision 22) unless a screen needs it, per "remove any scope that is not used"; YouTube API Services' own storage rule to be re-read before the build (decision 43 assumed 30 days).

**Gates.** Replaces "Gates before Accepted and before build": **TikTok's express written consent for commercial use** gates Accepted and the build; TikTok App Review gates the launch; decision 15's accountant answers gate the first payout.

### 2026-12-01 addendum — PekanClip: the core is built now, both platform integrations wait for permission; pre-build re-trace and stress test

**Context.**
- TikTok had not answered the 2026-11-26 consent request (a reply in the closed support thread). The founder submitted a new support request on 2026-12-01 (Content Display → Display API, App ID 7711415671317415957; reference 7414270a3a187a18, answer promised in 1–3 days). Its text tells TikTok that, until written consent, the integration is built and tested only in Sandbox (test accounts, no real creators), with no App Review, no real TikTok user connected and no reward paid on TikTok data.
- The founder asked whether App Review alone could stand in for consent. It cannot: TikTok said App Review "does not by itself constitute separate written consent".
- **YouTube was read from the primary sources** (API Services Terms, Developer Policies, Developer Policies Guide, `channels.list`, `videos`; checked by hand 2026-12-01). Decision 3's "YouTube by API key, no review" does not hold:
  - Developer Policies §III.F.3: API clients "must not offer or provide incentives, rewards, or other compensation to users for engaging with YouTube Applications … by performing actions like viewing content", and "must not offer features or services that trade video views for a fee". Paying a creator per view of their own video is not named, but sits close.
  - The Guide forbids "Gamify channel performance by ranking or tracking views between different channels", and says to apply for an **API Compliance Audit** when unsure.
  - §III.E.4: statistics read as Non-Authorized Data (an API key) "must not [be stored] for more than 30 days"; with the owner's authorisation (OAuth) they may be kept longer, re-verified every 30 days. §III.L (from 2026-06-01): derived metrics and stored statistics only for audited developers.
  - Not answered by the docs: whether `channels.list` with an API key returns `snippet.description` (decision 23), and whether `paidProductPlacementDetails` is returned to a non-owner (decision 30).
  - Also required: a link to YouTube's Terms, Terms that bind users to them, and a Privacy Policy that names YouTube API Services and links the Google Privacy Policy (§III.A.1–2).
- **Clippers Farm** (the reference) uses neither official API nor manual checks: its Privacy Policy names Apify, a scraping service, for view counts and account checks (R1). It avoids the API terms by scraping, which the platforms' own terms forbid.
- **A pre-build re-trace** ran against current code (245 commits after the 2026-11-24 trace): three read-only forks (ledger and payout; accounting and reporting readers; auth, portal, admin and campaign), each stress-testing scenarios with real numbers through the real code paths. Claude re-checked the key findings in code (`ownerBusinessName()`, `recordPayout()`, `MonthCloseService::preview()`'s `net_sen`, `AccountingEvidenceService`, `BudgetEnvelopeService::void()`, `approve()`'s `InsufficientBalanceException` path, the `dedupe_key` list, the `ledger_entries` index). These override decisions 17–44 and T1–T19 where they conflict.

**Decisions (founder, 2026-12-01).**
- **B1. Name: PekanClip**, at `clippers.pekangame.com` (decision 18's host kept). The TikTok app "PekanGame Clippers" is renamed before App Review.
- **B2. Build the core now**, before either platform answers: clipper accounts, campaign clip terms, submission and review, tracking framework, ledger, payout and accounting. **Both platform integrations wait for their permission** (replaces the 2026-11-26 addendum's decision 1, and the 2026-11-24 build order's "launch YouTube Shorts first if TikTok is slow"):
  - TikTok: built and tested **in Sandbox only** until written consent; App Review only after it.
  - YouTube: an **API Compliance Audit** request is sent, describing PekanClip honestly; no real channel is tracked until YouTube answers. Whether ownership moves from the description code (decision 23) to YouTube OAuth (Authorized Data, decision 43's storage) is decided with that answer.
- **B3. Official APIs only.** No scraper and no manual view entry. If TikTok or YouTube refuses, the founder decides then (a manual-verification mode was raised and set aside for now).
- **B4. Sandbox testing** uses dedicated TikTok test accounts we own as target users (up to 10), not the PekanGame brand account or the founder's own; the brand account may be added as a second target user to see real figures. No reward is ever paid in Sandbox.
- **B5. Campaigns:** any owned brand's campaign can open for clips (the brief names the brand); the founder may open one campaign per KOL (for example clips of that KOL's livestream). Clip terms read `Campaign::hasEnded()` live, never a copied flag: an admin can un-end a campaign.

**Fixes from the re-trace (each replaces the decision named).**

*Accounts and access*
- **S1. Google sign-in looks up `affiliate_users` only where `owner_type = clipper`** (decision 17). A Google email that matches an affiliate or reseller login is refused with a generic message; matching by email alone would log a clipper into a partner account.
- **S2. Email is verified before a password account can sign in.** Signing in with Google to an unverified clipper row clears its password and marks the email verified (blocks pre-account takeover). Needs `email_verified_at` for clipper logins (partners are invite-only and have none).
- **S3. Separate endpoints:** `/api/clipper/{register,login,forgot-password,set-password,me,logout}` accept only clippers; the affiliate login refuses a clipper; clipper routes live in `routes/clipper.php` (`routes/api.php` is already 1,385 lines) under `account.type:clipper`. `proxy.ts` serves only the clipper route group on `clippers.` and 404s it on the portal host. `AffiliateUser::ownerBusinessName()` gets a Clipper arm, and the reset/invite link picks the clippers host by owner type (T12, still true). No admin impersonation of clippers.
- **S4. Sign-up never says "email taken"**: it answers generically, like `forgotPassword`, so it is not a partner-email lookup.
- **S5. Suspending a clipper deletes their tokens** (the `ResellerAccountStatus` pattern), `EnsureAccountType` denies a suspended clipper, and login refuses one.
- **S6. Open sign-up gets Turnstile, a per-IP throttle and an "open sign-ups" switch** (the partner-application pattern). Phone uniqueness (decision 20) compares through `App\Support\PhoneNumber`.
- **S7. "One platform account, one clipper, ever"** (decision 20) keeps only an HMAC of the TikTok `open_id` or YouTube channel ID (keyed by an app secret), so TikTok data can still be deleted at disconnect (2026-11-26 decision 5). A unique index on `(platform, account_hmac)` is the race guard; a duplicate-key error is a 409. The same applies to decision 30's "a video ID is never submitted twice" (unique on an HMAC of platform + video ID). Disclosed in the Privacy Policy.
- **S8. Languages: typed dictionaries** (`ms`, `id`, `en`) in the clipper route group, the locale from the profile (a cookie before sign-in). No i18n library exists in any app and none is added. Plunk emails and the Terms use the same three languages.

*Ledger and budget*
- **S9. A credit is a target, not an increment** (replaces decision 35's carried remainder): `credit = min(floor(counted_views × rate ÷ 1000) − net_credited(clip), budget_left)`, only for a clip in `tracking`. Exact by construction (no remainder column); a restore or a budget raise catches up on the next snapshot.
- **S10. Credits lock only the campaign's clip-terms row**, not the clipper's ledger account (credits only add; the payout plan's `min()` makes them harmless). Reversal and restore take clip-terms row → clipper ledger account (T2's order). A budget edit takes the clip-terms lock and compares with the computed used amount.
- **S11. Ledger reference = the clip**: credits and reversals carry `reference_type = 'clip'`, `reference_id` = the clip (the snapshot only in the idempotency key `clip:{clip}:snap:{snapshot}`), replacing T3's `clip_snapshot`. Index `ledger_entries (owner_type, reference_type, reference_id)` so "used" is not a scan of every clipper row. `clip_credit` dedupes on `idempotency_key` alone (T4's `dedupe_key` list change is dropped: it would rebuild a virtual column for nothing); the snapshot job treats a duplicate key as already credited.
- **S12. Restore refuses when the budget left is short** ("raise the budget by RM x first"); there is no admin overspend path.

*Payout*
- **S13. Review reserve formula** (replaces decision 38 and T5): `amount = min(B_cutoff − R_cutoff, B_now − R_now)`, where R is the credits of clips awaiting review (created before the cut-off for R_cutoff, all of them for R_now). T5's `min(B_cutoff, B_now) − R_cutoff` overpays when an approved clip is reversed after the cut-off (worked: RM25 paid where RM20 was owed).
- **S14. Approve re-plans a clipper ticket.** A reversal after the ticket opened made `approve()` fail with an insufficient balance (422) and leave the period blocked. Approve, after locking withdrawal → ledger account, recomputes the available amount and shrinks the ticket (audited old → new), or rejects it with the reason when it falls below the minimum. Shrinking from inside the reversal is not used (gap-lock deadlock against the opener).
- **S15. One owner-neutral completion seam.** Since 2026-11-28, `AffiliateWithdrawalService::recordPayout()` is the one writer of a completed payout (proof, `transferred_on` in the open month, `bank_reference`). It moves to an owner-neutral `WithdrawalPayoutService`; for a clipper ticket it also writes the Envelope posting (`post(..., withdrawalId:)`) in the same transaction, dated `transferred_on`. Lock order: withdrawal → envelopes. T6's `transfer_reference` is dropped (use `bank_reference`); `transfer_fee_sen`, SWIFT and bank country are still added. Approve moves to the same service.
- **S16. The actual TT fee is recorded at completion** (audited old → new; decision 39 allowed edits only while Pending). Amount sent = gross − actual fee; the posting = gross; so bank out always equals the gross and the cash gap stays 0 (a RM16.00 charge on a RM14.68 ticket would otherwise leave −RM1.32). The foreign minimum (RM100) applies to the gross; the panel refuses a TT fee setting at or above it.

*Accounting*
- **S17. Net includes clips:** `MonthCloseService::preview()`'s `net_sen` subtracts `clip_fees_accrued_sen` like the KOL accrual; the three clip keys go into `MonthEndPackLabels::PROFIT`, the admin summary, its TypeScript type and the month-close panel (T8's filter without this would overstate net).
- **S18. One proof per payout:** `AccountingEvidenceService` skips Envelope postings that carry a `withdrawal_id` (the proof is on the withdrawal); the posting's `reference_no` is `withdrawal:{id}`. Otherwise every clipper payout blocks the month close with a second proof gap.
- **S19. `BudgetEnvelopeService::void()` refuses a posting that carries a `withdrawal_id`** ("belongs to payout #N"), like a profit allocation; a voided payout posting would leave a Completed ticket with no cash record.
- **S20. Payable as of a month end** mirrors `withdrawalsApprovedNotPaid()` (ledger debit before the month end, `processed_at` null or on/after it), filtered to clippers, never today's status. **A roll-forward check fails month-end pack version 1** like the commission-statement check: `payable_end = payable_start + clip_accrued − clip_paid`.
- **S21. Accountant questions added to decision 15:** whether the TT fee the clipper bears is part of the advertising expense (gross) or a bank charge; whether a negative clipper balance after a clawback is shown as a receivable (MPERS s.11) or impaired at once.

*Admin and files*
- **S22. Clip screens get their own controller, service, routes and page components**; the admin withdrawals payload gets a generic `owner{type,id,name}` built by a presenter (T18), not more branches in `Admin\WithdrawalController`. The KOL OK file is enforced in the clip-terms service (opening is refused without it), and replacing it keeps the old one.

**Status.** Accepted for the core (B2), 2026-12-01: the gates of the 2026-11-26 addendum now gate the integrations, not the build. TikTok production use and App Review wait for TikTok's written consent; tracking real YouTube channels waits for YouTube's audit answer; decision 15's accountant answers (with S21) gate the first payout.

**Build plan (each its own PR into `staging`; founder, 2026-12-01).** 1. Clipper accounts (S2–S6, `LedgerOwnerType::Clipper`, terms acceptance; Google sign-in S1 comes with PR 7, S7 with PR 3, S8 with PR 2). 2. A minimal public PekanClip site on the `reseller/` app's third host with the Terms and Privacy Policy (MY/ID/EN, with the YouTube and TikTok clauses), brought forward because YouTube's API Compliance Audit form requires a public access URL and Privacy Policy URL, a Google Cloud project number, and architecture and user-flow diagrams. 3. Campaign clip terms in the admin (budget, rate, hashtag, brief, KOL OK file). 4. Submission and review queue with the platform behind one seam and a fake provider. 5. Tracking job, credits, reversals, budget lock and the concurrency proofs. 6. Payout and accounting (S13–S21). 7. TikTok Login Kit in Sandbox; Google sign-in. 8. The rest of the clipper site. The YouTube audit is filed after PR 2 (the founder creates the Google Cloud project; the founder submits the form); YouTube's provider is built once the audit answers.

**Consequence to track.**
- Two outside answers now gate the launch, TikTok's consent and YouTube's audit; either may refuse, and the core then has no platform. That risk is accepted to have the core ready.
- If YouTube's answer requires OAuth, decision 23 and its sign-up step change (Google's OAuth verification for a YouTube scope; to check then).
