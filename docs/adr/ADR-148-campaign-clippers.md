# ADR-148: Campaign clippers — clippers clip a KOL campaign's content and are paid per 1,000 verified views, from a clip budget on the campaign

> **Standing (2026-12-31):** In force (Status: Accepted for the core, 2026-12-01 addendum) — PekanClip at `clippers.pekangame.com`. The 2026-12-24 payout-terms addendum adds a minimum and a cap per clip and new default figures (revises decisions 4, 5, 26, 31 and 38). The 2026-12-23 addendum connects YouTube through Google OAuth, launches on TikTok first, and puts every platform behind one connect seam with a daily access check. TikTok's written consent was granted 2026-12-02 (that addendum narrows scopes, fields and countries, and recalibrates the spike rule); like and comment counts granted 2026-12-06 as review signals (that addendum and the next record the §5a security review); TikTok's App Review passed 2026-12-22; YouTube waits for its build, Google's OAuth verification and YouTube's API Compliance Audit. Extends [ADR-118](./ADR-118-marketing-campaigns.md) (a clip budget as the campaign's third component), [ADR-002](./ADR-002-ledger-based-balance-not-a-mutable-column.md) (a `clipper` ledger owner), [ADR-132](./ADR-132-affiliate-monthly-auto-payout.md) (the monthly payout ticket), [ADR-072](./ADR-072-reseller-system-split.md) and [ADR-133](./ADR-133-partner-onboarding.md) (a third account type and a third host of the partner portal), and [ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) (its own expense lines). The 2026-12-01 addendum's fixes (S1–S22) override decisions 17–44 and T1–T19 where they conflict; the 2026-12-24 addendum follows FigCraft v2.1 for the public bar and the language control; the 2026-12-02 addendum (F1–F11) settles the clipper site's design (storefront brand, an exception to ADR-038; no Join; money stages computed from the ledger). The 2026-12-31 addendum (E1–E6) settles what search engines get: a closed campaign, an API with no answer, the brand's identity and the links.

**Status:** Accepted for the core, 2026-12-01 (see that addendum); Proposed 2026-11-24. PRD §16 item 203 (group E). Researched with the founder in Malay on 2026-11-24 (R1–R6, below). Decisions 1–16 are the founder's, from the research. Decisions 17–44 were Claude's draft, grilled with the founder in five rounds the same day and settled. The money code-trace pass ran the same day (T1–T19 below). TikTok's express written consent (2026-11-26 addendum) was granted 2026-12-02.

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
4. **Budget per campaign, set in the panel**; default RM200 (first stated as "a month"; the grill made it one budget for the whole campaign, decision 24). RM0 means the campaign takes no clips. *(Default budget and rate revised: M5, 2026-12-24.)*
5. **Rate per campaign, set in the panel**; default RM2 per 1,000 verified views, allowed RM1–RM5. No platform fee: the clipper gets the whole rate. *(Default budget and rate revised: M5, 2026-12-24.)*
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
26. *(Revised by the 2026-12-24 payout-terms addendum, M1–M2.)* **No per-clip cap.** Clippers Farm retired per-clip caps and minimum-view thresholds for new campaigns (its guide, updated 2026-09-19). A view costs the same whichever clip earns it; the spike hold (decision 33) and review (decision 30) handle fraud.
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
38. **Payout: the ADR-132 monthly ticket.** A daily command opens one ticket per clipper for the Malaysia month from the 1st, `withdrawals.owner_type = clipper`, `payout_period` unique; the founder transfers 1st–7th with the KOL fees. Amount = `min(balance at cut-off, current balance) − credits of clips still awaiting review` (the same kind of computed reserve as ADR-132's tier fee). Minimum: **RM50 to a Malaysian bank, RM100 abroad**; below it the balance waits for next month. *(Malaysian minimum revised to RM20: M6, 2026-12-24.)*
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

### 2026-12-02 addendum — PekanClip frontend: the founder's v1 design checked against this ADR and the code

**Context.** The founder designed the clipper site in FigCraft (PekanClip v1: landing, overview, campaigns, campaign details, submit, my clips, earnings and payouts, connected accounts, profile; desktop and mobile), on PekanGame's storefront brand, with Clippers Farm and the PR 2 site as references. The handoff lives outside the repo. Claude checked it against decisions 1–44, S1–S22 and the code. Findings:
- The design's money ladder (Estimated → Pending → Approved → Available → Paid) assumes every clip is reviewed and that unreviewed money is not payable. Neither holds: a clip that passes the automatic checks earns at once (decision 30), and its credits are in the payout unless the clip awaits review (S13). Credits of a clip still inside its 30 days are paid and clawed back if it is later reversed (decisions 34, 37).
- The design adds a **Join campaign** step (as Clippers Farm does). This ADR has no membership: a clipper submits to any open campaign, and the disclosure self-declaration on every submission (decision 11) is the stronger acceptance record.
- **Payout details:** since the ADR-058 2026-11-16 addendum, an affiliate edits their own bank details in the portal through `AffiliateBankDetailsService` (one writer, `affiliate_bank_changes`, an email to the affiliate, an alert to admins, the ticket flag `bank_details_changed_since_last_approval`). Decisions 14 and 40's "admin-only" means only admins see the full details; the clipper writes them.
- **Campaign data:** `campaigns` has `name` and `ended_at` only: no planned end date, start date or game. The design's "Ends 31 Dec", "Upcoming", "Ending soon" and game filter have no data behind them.
- **Colours:** the design's tokens equal the storefront `default` theme (ADR-150) and add "proposed" success and danger colours. The storefront theme already has `success`, `danger`, `danger-container`, `warning`, `warning-text`. The portal's own tokens already use `ink`, `surface`, `border` and `cyan-*`, so the storefront names cannot sit beside them unprefixed. `scripts/sync-shared-files.mjs` already copies `storefront/src/lib/theme-presets.ts` into the portal, drift-guarded by CI.
- **Money stages, worked through S13 and S14:** balance 100, credits awaiting review 20 → ready 80; the ticket opens for 80 (Pending, not yet debited) → ready 0; a counting clip worth 30 is reversed → balance 70, ready −30; approve shrinks the ticket to 50 (S14) → ready 0; approve debits 50 → balance 20, ready 0, in payout 50. The stages below hold at every step.

**Decisions (founder, 2026-12-02; Claude's proposals settled in Malay).**
- **F1. Clipper pages use the storefront brand, not PrimeReact.** *(One exception, the date picker: H1, 2026-12-24.)* This is an exception to ADR-038 for the pages under `reseller/src/app/clip` only; the admin's clip screens stay PrimeReact (decision 44). A small kit in `reseller/src/components/clip` (button, badge, card, input, budget bar, clip row) uses native elements: `<select>`, a checkbox switch, `<details>` for the FAQ, a plain `<table>`. The PR 1–2 clip pages move off `components/ui` onto it.
  - **Colours:** `sync-shared-files.mjs` also writes `reseller/src/app/clip-theme.generated.css`: the storefront `default` theme's roles as `--color-pc-<role>` (the prefix avoids the portal's names). The portal's colour-token test reads it, and CI's drift job guards it. PekanClip follows the PekanGame theme when that theme changes.
  - **No new colours.** Status badges use the theme's `success`, `danger`, `danger-container`, `warning` and `warning-text`.
  - **Fonts:** Space Grotesk, Inter and JetBrains Mono are copied from the storefront by the same script.
  - **Light theme only.**
- **F2. No Join.** The submit form sits inline on the campaign page (no modal or bottom sheet).
  - "Clippers" on a campaign = the distinct clippers with at least one clip that entered tracking.
  - "Your campaigns" = the campaigns the clipper has clips in.
  - The new-clipper checklist has two steps: connect an account, then submit a first clip.
- **F3. Money stages** (replace the design's ladder). Each is computed from the ledger, withdrawals and clip review state; none is stored.
  - **In review:** net credits of the clipper's clips awaiting review (R_now in S13).
  - **Ready for payout:** ledger balance − In review − the amount of the clipper's Pending (not yet debited) ticket. It can be negative after a reversal; it is then shown as owed and taken from future earnings.
  - **In payout:** Pending tickets plus Approved tickets not yet completed.
  - **Paid:** completed tickets.
  - **Counting is a clip status, not a money stage.** Ready shows "of which RM x from clips still counting", with the note that a clip deleted or made private inside its 30 days has its earnings taken back.
  - **"Earned this month"** = the clipper's credits net of reversals in the Malaysia month (decision 36's accrual, per clipper). It replaces "Estimated this month".
- **F4. Clip statuses:** Counting (day N of 30), In review, Held (spike, decision 33), Final (30 days done), Unavailable (reversed, restorable; decision 34), Rejected (with its reason).
  - A submission that fails an automatic check never becomes a clip; it is an error on the form.
  - The success state says "Counting" or "In review". A clipper's first three clips always show "In review".
  - The view count can be absent on an old paid TikTok clip (2026-11-26 decision 4); the page shows "—".
- **F5. Submit form:**
  - A required disclosure self-declaration, worded per platform (TikTok's "Disclose commercial content"; YouTube's "paid promotion"; decision 10).
  - The campaign hashtag, shown as required with a copy button.
  - One error message for each automatic check in decision 30.
- **F6. Payout details: the clipper writes them**, through a writer that mirrors `AffiliateBankDetailsService` (an audit row, an email to the clipper, an alert to admins, the ticket flag). There is no hold after a change; an admin sees the flag before approving, as for affiliates.
  - **Malaysia:** bank name, account number and holder, paid by DuitNow transfer. No DuitNow-proxy field.
  - **Abroad:** adds SWIFT/BIC, bank country, and an address if the bank asks.
  - All fields are encrypted (decision 40, T10). The clipper sees them masked.
  - A foreign ticket shows gross, TT fee and amount sent (decision 39).
- **F7. Campaign status: Open, Almost full (80% of the clip budget used) and Budget full.** Closed and ended campaigns leave the marketplace but stay on the clipper's own clips.
  - There is no end date, Upcoming or Ending soon.
  - The marketplace is one grid, open campaigns first and then most budget left. Search, game filter, sort and tabs wait until there are more than about a dozen open campaigns.
  - Card and page fields come from the clip terms (PR 3): clipper-facing title, the KOL's display name, cover image, brief, must-include, source links, hashtag and platforms.
- **F8. Rules come from one place.** Rate range, tracking days, minimum payouts, payout window and TT fee are one `rules` object on `GET /api/clipper/status`, rendered by the landing page, sidebar, campaign page and earnings page. They are never typed into a page.
- **F9. Dropped from v1.**
  - The notifications bell and panel.
  - Email preference toggles: every email is transactional (decision 42).
  - Clipper-ID and payout-reference formats: the database ids are used.
  - "Log out of all devices".
  - Self-service account deletion: closure is by email to support. TikTok data is deleted by disconnecting, which is self-service.
  - The mobile "+" button: the bottom nav has four tabs.
  - Sample RM figures in the landing hero: the calculator, marked "Example only", is the example.
  - A CMS for the FAQ: the text lives in the S8 dictionaries.
  - **Leaderboard** stays in the menu greyed under "Coming later", not clickable.
- **F10. Language switch: BM / ID / EN** (S8), not EN/BM.
  - Profile holds name, phone, country, language and date of birth (read-only).
  - There is no email change in v1. Sign-in is password or Google, not an email code.
- **F11. Connected accounts:**
  - TikTok is connected through Login Kit (Sandbox until consent).
  - YouTube is connected by the channel-description code (decision 23) until the audit answer (B2).
  - "What we can see" lists exactly decision 22's scopes.
  - Disconnecting warns that TikTok data is deleted at once and that an unpaid clip with no locked count is not paid (2026-11-26 decision 5).

**Consequence to track.**
- Clipper pages diverge from the portal kit on purpose. A screen that needs a component the clip kit lacks gets a native element first. A PrimeReact import under `app/clip` or `components/clip` is a review flag.
- F3's Ready can show a negative figure; its wording is checked with real data after the first reversal.
- F7's "about a dozen" trigger for search and filters is checked when campaigns are opened, not built ahead.

### 2026-12-02 addendum — TikTok's written consent granted; what it narrows, and a spike rule calibrated on real data

**Context.**
- **TikTok granted written consent** under Developer Terms III.3(c) on 2026-12-02 (support ticket 7414270a3a187a18; founder pasted the email; full text kept outside the repo with the research notes). It covers PekanGame Clippers (App ID 7711415671317415957, LWF Group Sdn. Bhd.) on `clippers.pekangame.com`, for exactly the use our request described:
  - clippers aged 18+ **in Malaysia and Indonesia**, each clip with "Disclose commercial content" on (self-declared, checked by staff);
  - Login Kit with **`user.info.basic` and `video.list` only**;
  - ownership checked through `/v2/video/query/` with the clipper's own token, other accounts' clips rejected;
  - accepted clips queried every 12 hours **for 30 days from submission**, 20 videos per call, **reading only `view_count` and the caption** (for the hashtag);
  - reward on the highest `view_count` read so far, at a fixed rate per 1,000 views (default RM2, up to RM5) within the campaign budget (default RM200), paid monthly by bank transfer, spikes held for review, the Terms saying our count is final and not real-time;
  - each **paid** clip's final counted view figure kept in its payment record (with amount, rate and clip reference); raw results deleted after 30 days; tokens and all TikTok data deleted at once on disconnect or closure, except that record; nothing sold, shared or published.
  - Also: no downloading, caching, re-hosting or editing TikTok videos; no removing attribution or TikTok branding; no implying TikTok's endorsement. TikTok may revoke it at any time, and any breach revokes it.
- **The narrow field list was ours.** Our request (2026-12-01) asked to read only `view_count` and the caption, so like, comment and share counts are outside the consent although `video.list` returns them.
- **Spike data (2026-12-02).** Claude pulled 53 of @pekangame's own videos from TikTok Studio in the founder's browser (hourly views for the first 48 hours, daily for the first 7 days; files in the research folder, outside the repo). On the 33 videos with 3,000+ views, read as our 12-hour snapshots would see them:
  - Organic growth between two 12-hour checks reached **50×** (1,753 → 87,895, our best video), then 7.5×, 4.8× and 4.4×; the rest 1.1–2.7×. Decision 33's "20× in 12 hours" would hold our best organic video.
  - The **like rate stayed 3.1–10.4%**, and the most viral videos had the highest (about 10%). Bought or bot views typically come with very few likes. So views alone cannot tell organic from bought; likes can.
  - The founder rejected "a brand account is not like a clipper's": PekanGame's account also started from zero, as clippers do.
- **Rate range.** The founder asked whether RM2 is a minimum: it is the default; the panel takes RM1–RM5 (`UpdateClipTermsRequest`), inside the consent's "default RM2, up to RM5".

**Decision (founder, 2026-12-02).**
- **C1. The TikTok gate moves from consent to App Review** (revises B2's TikTok bullet). Real TikTok creators are connected and rewarded only after App Review passes; until then TikTok stays in Sandbox (B4). Everything below is in scope of the consent and is built as written.
- **C2. Scopes: `user.info.basic` and `video.list` only** (revises decision 22; settles the 2026-11-26 note). `user.info.profile` is dropped, so there is no `@username`: connected accounts show TikTok's `display_name` and avatar, the avatar loaded from TikTok's URL and never stored as a file (revises F11's account rows).
- **C3. Fields read: `view_count` and the caption, nothing else** (revises decision 32's like/comment/share counts). The caption is read to check the hashtag and not stored; a snapshot keeps the time, the view count and the hashtag result. No TikTok cover image or thumbnail is read or shown: My clips uses the campaign art or a platform mark (revises the v2 design's `thumbUrl`).
- **C4. Tracking lasts 30 days from submission** (decision 32's "from entering tracking" restated in the consent's words; the same instant, since a clip enters tracking at submit, decision 30).
- **C5. Spike rule, views only, until likes are allowed** (replaces decision 33's spike test; its other flags stay): a snapshot whose new credit for one clip exceeds **RM20** (panel setting) holds the clip for review instead of crediting it. At RM2 per 1,000 that is 10,000 views in 12 hours: 5 of our 33 videos crossed it between two later checks, 9 counting the first 12 hours after posting (a clip submitted the moment it is posted). The ratio test is dropped. The admin's review checklist: open the clip, compare likes and comments to views on its public page, and look for a "Promoted" or "Sponsored" label. Thresholds are tuned after the first month of real clips.
- **C6. Like and comment counts requested for fraud checks only.** The founder sent TikTok a request on 2026-12-02 (same ticket) to also read `like_count` and `comment_count` on the same calls, used only to flag or hold a clip, never to compute a reward, stored with the snapshot and deleted with it after 30 days, never in the payment record, deleted at disconnect, visible only to review staff, disclosed in the Privacy Policy. **If granted:** a spike (C5) with a like rate under 1.5% is held; one at 3% or more is credited without a hold (both panel settings); in between goes to review as C5. **If refused:** C5 stands.
- **C7. The paid clip's counted views stay in its payout record** (settles the 2026-11-26 addendum's decision 4 on its first branch). A clip disconnected before it is paid loses its view figure at disconnect; its RM credits stay in the ledger, so its payout record has amount, rate and clip reference only (the design's "—"). A clip paid before disconnect shows its counted views.
- **C8. Sign-up is limited to Malaysia and Indonesia** (founder chose this over "other countries for YouTube only"; revises decisions 8 and 42's "foreign clippers" to Indonesian ones). The country is required and must be MY or ID, for every platform. Foreign payouts (decision 39, S16) therefore mean Indonesian banks.
- **C9. Paid promotion of a clip is banned in the Terms**, explicitly: no TikTok Promote, ads or other paid boosting (§4 already bans bought views). Views from paid promotion are real but bought, so a clip that used it is rejected and reversed.
- **C10. TikTok's content rules on the site:** campaign source videos are the KOL's own files under the KOL OK (decision 13), never downloaded from TikTok; clips are linked to, never embedded from a stored copy; no "official TikTok partner" or "approved by TikTok" wording; the Connect button follows TikTok's brand guidelines.
- **C11. The S7 HMACs stay after disconnect.** They are one-way codes of the TikTok `open_id` and video IDs, kept to enforce "one account, one clipper, ever" and "a video is submitted once", and already named in the Privacy Policy. Read as a fraud record, not TikTok data; revisited if TikTok objects.

**What changes in the code and the design.**
- Terms and Privacy (`reseller/src/lib/clip/legal.ts`, ms/id/en, a new Terms version): Terms §6 "30 days from submission"; §4 adds C9; Privacy §2 drops "caption" from what is kept; Privacy §4 adds the counted view figure to the payout record (C7), and C6's like and comment counts only if TikTok grants them. Done in the next code PR, before App Review.
- Sign-up (`ClipperRegisterRequest`): country `in:MY,ID` (C8), in the same PR.
- The clipper pages (PR 8), built from FigCraft v2 as the reference (founder: the FigCraft file is a sketch and brand guide, not updated for these): account rows show the display name (C2); no TikTok thumbnails (C3); a paid TikTok clip shows its counted views (C7); "What we can see" reads "your display name and profile picture; the view count and caption of the clips you submit" (C2, C3); the country field offers Malaysia and Indonesia only (C8).

**Rationale.** The consent is the permission; reading or keeping anything outside it would revoke it, so the build follows its words, not what the API happens to return. Our own data showed a views-only spike rule either holds every viral clip or misses bought views, so the honest interim rule is a money threshold plus a human look at the public page, while we ask for the one signal that separates them. Limiting countries to the two the consent names avoids a TikTok-only exception in sign-up.

**Consequence to track.**
- TikTok's answer to C6. Until then every clip that earns more than RM20 in 12 hours waits for an admin.
- App Review is the last TikTok gate; its demo must show only C2's scopes and C3's fields.
- Any later change to what we read, keep or show on TikTok data goes back to TikTok before it is built.

### 2026-12-02 addendum — PR 4 build decisions: clip submission and the review queue

**Context.** PR 4 builds decision 30's submission checks and review queue, with the platform behind one seam and a fake provider (founder go-ahead 2026-12-02: clipper pages wait for PR 8; the review numbers are panel settings). Building it settled points the ADR left open.

**Decision.**
- **P1. Lifecycle and review are two axes.** `clips.status` is the lifecycle (tracking, final, unavailable, rejected); review is `clips.open_review_id`, pointing at the one open row in `clip_reviews` (append-only, one row per pass through the queue, with decision 12's evidence). A clip keeps counting while it awaits review (decision 30), and S13's reserve reads an indexed column. The clipper's status (F4) is derived by `ClipView`: rejected, then unavailable, then in review, then final, then counting.
- **P2. "Posted after the campaign opened" uses `campaign_clip_terms.opened_at`**, set by `ClipTermsService` on the first opening and kept through a close and reopen.
- **P3. A TikTok video's posting time comes from its ID** (the top 32 bits are the Unix time; checked against three @pekangame videos to the minute), so the check reads no field beyond the consent's `view_count` and caption (C3). YouTube's provider will use `publishedAt`.
- **P4. TikTok share links** (`vm.`/`vt.tiktok.com`, `tiktok.com/t/…`) are resolved by following TikTok's own redirect and reading only its `Location` header; no page content and no Developer Services call.
- **P5. The hashtag is matched as a whole tag in any case**: `#PekanGame` matches `#pekangame!`, not `#PekanGameFans` or `abc#PekanGame`.
- **P6. The S7 HMAC is keyed from `APP_KEY`.** Rotating `APP_KEY` must rehash `account_hmac` and `video_hmac` from the old key (noted in `ClipFingerprint`).
- **P7. One provider per platform from `config/clip.php`** (`CLIP_TIKTOK_DRIVER`, `CLIP_YOUTUBE_DRIVER`); empty means "not open yet" (`platform_unavailable`); `fake` serves tests and local development (`php artisan clip:fake-video`) and is refused in production. The seam is one method, `findVideo(account, videoId)`, read with the account's own access, so another account's video is null, not an error.
- **P8. Refusal codes** (F5, one message each): `not_declared`, `not_a_link`, `campaign_closed`, `platform_not_allowed`, `already_submitted`, `no_connected_account`, `platform_unavailable`, `platform_unreachable`, `not_your_video`, `video_private`, `posted_before_open`, `hashtag_missing`; and for connecting, `account_taken` and `account_limit`. The PekanClip site maps each to its ms/id/en copy (PR 8).
- **P9. Review:** first N clips per clipper, then a random sample (`Lottery`), both panel settings on the Campaigns page (defaults 3 and 10%). Approve needs "disclosure label seen" (decision 11); reject needs a reason, ends the clip and the video can never return. Any admin may review (ops work, like the Manual Queue); the settings stay super admin. The clipper is emailed after commit, in their language, best-effort (decision 42).
- **P10. Lock order on submit: terms row, then clipper row.** Credits (PR 5) take terms row, then ledger account, so no cycle. The platform is asked before the transaction; the write re-checks the campaign under the lock, and the unique `video_hmac` catches a race on the same video.

**Consequence to track.**
- PR 5 adds the reversal of a rejected clip's credits inside `ClipReviewService::decide()`, and the past-RM10 and C5 spike reasons to `ClipReviewReason`.
- PR 7 adds the TikTok tokens to `clipper_platform_accounts` and, at disconnect, nulls `external_id`, `display_name`, `avatar_url` and the clips' `video_id`/`video_url` (keeping a paid clip's link for its payout record, C7).

### 2026-12-02 addendum — PR 5 build decisions: tracking, credits, reversals and the budget lock

**Context.** PR 5 builds decisions 32–37, S9–S12 and consent addendum C3–C5. The founder approved the plan on 2026-12-02, including the RM20 spike hold and the RM10 review, both panel settings, and an immediate credit on restore. A code trace before building found that every existing `ledger_entries` reader filters by `owner_type` or `type`, so clipper rows reach no report until PR 6 adds the clip lines.

**Decision.**
- **K1. One money writer, `ClipCreditService`.**
  - It writes credits, reversals and catch-ups (restore, cleared hold).
  - A credit is S9's target: `floor(counted_views × rate ÷ 1000) − net credited`, capped by the budget left.
  - Rows carry `reference_type = 'clip'` (S11): `clip_credit` with the idempotency key `clip:{id}:snap:{snapshot}`, `:restore:{unavailable time}` or `:release:{review}`, and `clip_reversal`.
  - `ClipTermsService::usedSen()` is the computed net of those rows.
- **K2. One lock order on every path: terms row, clip, clipper's ledger account (T2).** The clip's campaign is read *before* the transaction. A plain read ahead of the locks fixes the REPEATABLE READ snapshot, and the "budget used" and "net credited" sums then miss a credit committed while waiting. This is the 2026-11-16 gotcha. `ClipCreditConcurrencyTest` found it here: 1,600 sen credited on a 1,000 budget, and a reject leaving 1,400 sen unreversed. It passes after the fix.
- **K3. `LedgerService::clawback()` (T1).** It takes the account lock like `debit()` but has no insufficient check, so a reversal after a payout leaves a negative balance (decision 37). The clipper's ledger account opens at sign-up, as a reseller's does.
- **K4. The check.**
  - `clip:track` runs hourly and checks each tracking clip once its last check is 12 hours old (15 minutes' slack), grouped by connected account.
  - A clip is never checked after day 30; the run marks it Final (C4).
  - An unreachable platform skips the account and changes nothing.
  - Snapshots keep the time, the views and whether the hashtag was there; `clip:prune-snapshots` deletes them after 30 days (decision 43).
- **K5. Flags.** One clip has one open review, and new reasons join it:
  - a drop over 10% → `drop`;
  - gone, private or without the hashtag once → `missing`, and twice in a row → Unavailable with everything reversed;
  - past the earnings setting → `earnings`, once per clip;
  - one check owing more than the spike setting → `spike`. This holds the clip: views keep counting, nothing is credited.
- **K6. Review money.** Approve clears a hold and credits what the clip earned meanwhile, up to the budget left; this also covers a clip whose 30 days ended while it was held. Reject reverses everything the clip earned.
- **K7. Restore** is super admin, on the campaign's new clips card. It credits again at once and is refused with "raise the budget by RM x" when the budget left is short (S12).
- **K8. Spot check (decision 11).** "Send to review" on the clips card puts any counting or final clip in the queue with the reason `spot_check`, so an admin can reject a clip found later, for example one with bought views.

**Consequence to track.**
- PR 6 adds the clip lines to the Monthly Accounting Summary and month close (S17–S20) and the payout reserve (S13). PR 6 must ship before PR 7 connects a real platform. PR 5 itself is inert on production: the platform drivers are empty there, so no credit can be written. It may be released before PR 6 (corrected in the hardening addendum below).

### 2026-12-02 addendum — PekanClip hardening after a review of PR 1–5

**Context.** Before PR 6, the founder asked for a careful review of everything built for PekanClip: what runs locally, what production would do, and whether any of it was patched together. Claude re-read the code and checked production read-only. Findings:
- **One money bug in PR 5.** The spike hold compared what a clip was *owed* with the threshold. A clip capped by a full budget keeps an owed amount that grows with no spike, so it was held as a "spike" (rate RM2, budget RM10: 15,000 → 16,000 views added RM2, but RM22 owed passed the RM20 hold).
- The last check could fall up to 12 hours before day 30 ends, so views from the final hours were lost.
- A suspended clipper's clips kept being checked and credited.
- The review queue did not show the clip's state, so an unavailable clip could be approved by someone expecting that to restore it.
- A regular admin could clear a hold, which credits money.
- The clips card reused a component named for the rebate screens.
- **Not online:**
  - `clippers.pekangame.com` has no DNS record, so the PR 2 site is not reachable;
  - production has no `CLIPPERS_URL`, so a set-password email would link to `clippers.localhost`;
  - sign-ups are closed and have no admin switch.
  - PR 5 is inert on production (empty platform drivers), which corrects the PR 5 addendum's "release together with PR 6".

**Decision.**
- **H1. A spike is this check's growth.** The rule is `floor(new counted × rate ÷ 1000) − floor(previous counted × rate ÷ 1000) >` the hold setting. It replaces C5's reading of "what one check would credit", which counted an owed backlog.
- **H2. One last check in the final hour** of a clip's 30 days. It runs when the clip's last check is more than two hours before the end, so views up to day 30 count.
- **H3. A suspended clipper's clips pause.** They are not checked and earn nothing new, and they resume if the clipper is reactivated (S5).
- **H4. The review queue shows the clip's state.** It shows Held, Unavailable ("approving does not restore it") or Rejected, and the views counted.
- **H5. Only a super admin may approve a held clip** (founder, 2026-12-02), because clearing a hold credits money. It is enforced in `ClipReviewService`; the Approve button is hidden for other admins.
- **H6.** The table component is renamed `CardTable` (`components/tables`).

**Consequence to track.** A launch checklist is in PRD §16 item 203.

### 2026-12-03 addendum — PR 6 pre-build trace: payout, accounting, and a PekanClip panel of its own

**Context.**
- Before building PR 6 (payout and accounting, S13–S21), the founder asked for a code-trace and stress test against the current code (PR 4, PR 5 and the hardening had landed since S13–S21 were written).
- Three read-only forks traced one layer each (payout; accounting readers; admin and downstream), with worked numbers. Claude re-checked the key findings in code.
- Production scale (read-only, 2026-12-03): one withdrawal ever (an affiliate, period 2026-12, Completed); 0 clippers, 0 clip terms, 0 clipper ledger rows. The envelopes include "Marketing Budget" (id 2).

**What held.**
- S13's reserve is right in six worked cases: approval or reversal after the cut-off, a review opened after it on earlier credits, a clawback to a negative balance, and held, rejected or unavailable clips.
- There is no lock cycle. Opener, clawback, approve and month close all end at `ledger_accounts`; completion is withdrawal → envelopes. `post()`'s nested `storeThen(null)` and transaction become a savepoint inside the completion transaction.
- S20's roll-forward holds exactly over three months, including a shrink at approve, a TT fee and a clawback to negative.
- T9 holds: neither the clipper balance nor an approved-unpaid clipper ticket is a cash-position claim.

**Decision.**
- **W1. R is "awaiting review now".** It is the net clip ledger rows of this clipper's clips with `open_review_id` set, as the plan runs; R_cutoff also filters `created_at < cutoff`. Rebuilding "open at the cut-off" from `clip_reviews` is not used: it would hold back money already approved. `amount = max(0, min(B_cutoff − R_cutoff, B_now − R_now))`.
- **W2. Minimum and TT fee follow the bank's country, not the clipper's.** The destination sets the cost.
  - A Malaysian bank: RM50 minimum, no fee, no SWIFT.
  - Any other bank: RM100 minimum on the gross (S16), SWIFT required, and the TT fee copied from the setting at open.
- **W3. Clipper bank details are built in PR 6** (the fields did not exist).
  - Columns on `clippers`: `legal_name`, `bank_name`, `bank_account_no`, `bank_account_holder`, `bank_country`, `swift_bic`. They use the `encrypted` cast, sit in `$hidden`, and are not fillable (T10).
  - One writer, `ClipperBankDetailsService`, on the `AffiliateBankDetailsService` pattern, audited in `clipper_bank_changes`. A clipper endpoint `PUT /api/clipper/bank` and a read `GET /api/clipper/payouts` serve PR 8's pages.
  - The withdrawal snapshots `swift_bic` and `bank_country` (nullable) and `transfer_fee_sen` (default 0).
- **W4. Legal name (founder, 2026-12-03; replaces decision 19's "checked against the profile").** The clipper gives their full name as on their IC or KTP with the bank details. The ticket shows a "name mismatch" flag when the normalised holder name (upper case, punctuation dropped, spaces collapsed) differs. It never blocks a payout: banks shorten long names.
- **W5. A suspended clipper gets no ticket (founder, 2026-12-03).** The plan skips with `suspended`, and the worklist shows it with the balance. The money waits for an admin decision.
- **W6. The payout envelope is a panel setting (founder, 2026-12-03).** `platform_settings.clip_payout_envelope_id` is edited with the other PekanClip settings. Completing a clipper ticket is refused with a clear message while it is unset or the envelope is archived (`post()` already refuses an archived envelope). Also on `platform_settings`: `clip_payout_min_my_sen` (5000), `clip_payout_min_foreign_sen` (10000) and `clip_tt_fee_sen` (1468). An `after()` check against the stored values keeps the TT fee below the foreign minimum (a `lt:` rule misses a patch that sends one field).
- **W7. S14 in detail.** Approve of a clipper ticket locks the withdrawal, then the ledger account, *before* computing. It re-plans at the ticket's own `payout_period` cut-off.
  - If the amount shrinks, the ticket shrinks, audited in a new `withdrawal_changes` table (field, old, new, admin, reason). The same table records a Pending TT fee edit and S16's actual fee.
  - If the amount falls below the minimum, the ticket is **committed** as Rejected with the reason, not thrown: a throw would roll back the reject.
  - The affiliate path does not re-plan: its balance falls only through the tier fee, which is already reserved.
- **W8. S15's seam takes the admin.** `WithdrawalPayoutService::{approve, reject, recordPayout}` replace the controller's approve/reject and `AffiliateWithdrawalService::recordPayout()`. `recordPayout` takes the `AdminUser`, because `post()` requires one. Both `Testing/WithdrawalTest*` commands call the seam.
- **W9. Accounting readers that were not in S17–S20:**
  - `MonthClosePanel` adds its own expense total. `preview()` now returns one total of expenses after profit (envelope, KOL accrued, clip accrued), and the panel shows it, so it cannot drift from `net_sen`.
  - `CashPositionService::withdrawalsApprovedNotPaid()` and `ledgerLines()` take a `LedgerOwnerType`, so S20's payable reuses them rather than copying them. `ledgerLines()` names a clipper by `display_name`.
  - The evidence label "Affiliate payout" becomes "Payout" with the owner's name. Completed clipper withdrawals are already in the evidence check.
  - The Transaction Register names the clipper (T11).
  - `budget_envelope_postings.withdrawal_id` is unique: one posting per payout.
- **W10. A PekanClip panel (founder, 2026-12-03; revises decision 44 and S22's placement).**
  - `/pekanclip` is a panel of its own in the admin app, on the Middleware Panel pattern (`PanelShell` and its own sidebar). Its menus: Review (moved from `/admin/clips`), Clips (all campaigns), Clippers (status, country, balance, bank set, Suspend and Reactivate), Payouts (clipper tickets, the monthly worklist, Record payout with the TT fee) and Settings (review settings, payout settings, the sign-ups switch).
  - The PekanGame admin keeps only the campaign page's "Clip terms" card, with a link into the panel: the clip budget is a component of the KOL campaign (ADR-118). `/admin/withdrawals` shows affiliate tickets only.
  - **Access:** any admin may enter. Review, Clips and Payouts follow today's rules: any admin reviews (P9); approving a payout under the RM2,000 maker-checker threshold is open to any admin. Clippers' Suspend and Reactivate, Settings, approving a held clip (H5) and restore (K7) are super admin. Laravel enforces every rule; the panel only hides.
- **W11. What is and is not separate.**
  - The screens are separate (W10).
  - The ledger is one engine with the clipper as its own owner (`owner_type = clipper`, its own entry types), as affiliates and resellers already are; no PekanGame report reads those rows.
  - Money leaving the bank goes through the one withdrawal seam, whoever is paid.
  - The books are one set: PekanClip is a marketing programme of LWF Group Sdn Bhd, so its cost is the company's Advertising expense. It shows as its own PekanClip section in the Monthly Accounting Summary (accrued, paid, payable), outside operating profit and the allocation (decision 36). Separate books only if PekanClip ever becomes its own company.
- **W12. Other build details.**
  - `clipper:open-payouts` runs daily, CRITICAL, in `TaskSchedule`, like the affiliate opener.
  - Ticket-opened and payout-completed emails go through a best-effort job after commit, in the clipper's language (decision 42), for clippers only.
  - The worklist shows each clipper's "held for review" amount. Many below-minimum clippers show as one count and total.

**Consequence to track.**
- Review volume decides how much is paid. Every clip past RM10 and every clipper's first three clips wait for an admin, so a queue not cleared before the 1st holds that money for a month.
- A credit, or a review opened by a check, can commit just after an opener's or approve's snapshot (credits take no ledger lock, S10). The ticket may then pay a clip flagged a moment later; a later reject becomes decision 37's accepted clawback.

### 2026-12-03 addendum — PR 7 build decisions: TikTok Login Kit (Sandbox) and Google sign-in

**Context.**
- PR 7 connects the first real platform (TikTok, Sandbox only, C1) and adds Google sign-in (decision 17, S1–S2). Before building, the founder asked for a stress test and code trace against the code from PR 1–6.
- TikTok's docs, read 2026-12-03: an access token lives 2 hours and a refresh token 180 days. A refresh "will return a different `refresh_token`", and a replaced one makes later refreshes fail until the user authorises again. Users may grant only some of the requested scopes. `video.list` reads the user's public videos only. The token, refresh and revoke pages could not be read (HTTP 403), so their request and error shapes are confirmed in Sandbox.
- Setup done with the founder on 2026-12-03:
  - TikTok: a Sandbox "PekanClip Sandbox" on the PekanGame Clippers app, with Login Kit (Web), `user.info.basic` and `video.list` only (C2).
  - Google: a Cloud project "PekanGame Clippers" (`pekangame-clippers`), owned by the founder's Gmail. PekanGame has no Google Workspace, and none is needed. Its consent screen is "PekanClip", External, in Testing mode, with a Web client. The same project serves YouTube's audit (B2).
- The trace found two silent-wrong-money paths in how PR 4–5 meet a real provider (M1, M2 below).

**Decision.**
- **M1. Disconnect ends the account's clips.** PR 4 nulls `video_id` at disconnect. A clip still `tracking` whose account is reconnected would then read as missing twice, become Unavailable and have everything reversed. So at disconnect every `tracking` clip of that account becomes Final, paid on what it has already earned (2026-11-26 decision 5).
- **M2. A token or scope failure is never "video missing".** A provider returns `readVideos()` results only from a successful response. A 401 (`access_token_invalid` after one refresh attempt, `scope_not_authorized`) or any non-`ok` error throws, so the check skips the account and changes nothing. Returning an empty list would reverse every clip of the account.
- **M3. Refresh is serialised per account.** Concurrent refreshes would spend a rotated token and disconnect the clipper for no reason.
  - A refresh runs under a per-account cache lock (Redis on production). After the lock it re-reads the row, because another worker may have refreshed already.
  - The returned pair is saved at once. No database row lock is held across the HTTP call.
  - A refused refresh (invalid grant) sets `reauth_required_at`: the account's clips pause, as for a suspended clipper (H3), and a submission on it is refused with `reconnect_required`. Reconnecting the same account stores new tokens and clears the flag.
- **M4. Both scopes or nothing.** A TikTok connection whose granted scope lacks `user.info.basic` or `video.list` is refused with `scope_missing`, and nothing is stored.
- **M5. OAuth state is bound to the browser.** This blocks login CSRF: a victim signed into an attacker's PekanClip account who then enters their own bank details.
  - The page creates a random nonce in `sessionStorage` and sends it with the start request.
  - The `state` is random, single use and expires after 10 minutes. It is kept in the cache with the nonce's hash, the PKCE verifier, the purpose and, for TikTok, the clipper.
  - The callback never puts a bearer token in a URL. It redirects with a one-time code (60 seconds), which the page exchanges with the same nonce, through a route handler that also sets the presence cookie (the `clip-login` pattern).
- **M6. Google sign-in** (decision 17, S1, S2) uses the authorisation-code flow with PKCE and scopes `openid email profile`.
  - The identity is the `email` of an ID token with `email_verified` true. The token is received directly from Google's token endpoint over TLS (OIDC Core 3.1.3.7), so no signature check is needed.
  - The email is matched only to a login where `owner_type = clipper` (S1). A partner's email gets the same generic refusal as an unknown error.
  - A suspended clipper is refused.
  - A clipper whose email is not yet verified becomes verified, and signs in. Under PR 1 its password is still null, so S2's "clears its password" has nothing to clear.
  - Google's `sub` is not stored (decision 17: the email is the link).
- **M7. Google sign-up for a new email (founder, 2026-12-03, option a).**
  - The callback issues a sign-up ticket (10 minutes, single use, bound to the nonce) that carries the verified email to the sign-up form. The clipper fills the same profile (country MY or ID, phone, date of birth, Terms and cross-border consent, Turnstile) behind the same sign-ups switch.
  - The account is verified at once and signed in, with no set-password mail.
  - A password can be added later through "forgot password".
- **M8. Disconnect deletes the TikTok data** (2026-11-26 decision 5, C7, PR 4 addendum).
  - Our access is revoked at TikTok (best-effort).
  - Tokens, `external_id`, `display_name` and `avatar_url` are nulled, and the snapshots of its clips are deleted.
  - Every clip loses `video_id`. Only a paid clip keeps `video_url` and `counted_views`; on the others they are nulled.
  - The S7 HMACs stay (C11).
- **M9. "Paid clip" (founder, 2026-12-03).** A clip with a `clip_credit` row created before the cut-off of one of its clipper's Completed withdrawals. It matches S13: credits before a paid cut-off are what that payout covered.
- **M10. Configuration and environments.**
  - `TIKTOK_CLIENT_KEY`, `TIKTOK_CLIENT_SECRET`, `TIKTOK_REDIRECT_URI`, `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` and `GOOGLE_REDIRECT_URI` are set in `.env`.
  - Local testing uses `https://backend.test/…/tiktok/callback` (Herd, TLS) and `http://localhost:8000/…/google/callback`, because Google refuses a `.test` host.
  - Production keeps `CLIP_TIKTOK_DRIVER` empty until App Review passes (C1). The Sandbox only admits its own target users, and none is a production clipper.
  - Google stays in Testing mode until launch. Brand verification needs `pekangame.com` verified in Search Console.
- **M11. Avatar URLs** come from TikTok's CDN and may expire. They are refreshed at each reconnect, and the page falls back to the name's initial.
- A private TikTok video is not returned by `video.list`, so at submit it is refused as `not_your_video` rather than `video_private`, and in tracking it counts as missing (decision 34), unchanged.

**Consequence to track.**
- The token, refresh and revoke request shapes are confirmed in Sandbox before App Review; the provider's tests pin what we send.
- Production: the callback URIs on the production API host are registered when App Review starts (launch checklist, item 203).

### 2026-12-03 addendum — PR 8 build decisions: the clipper site from FigCraft v2

**Context.**
- PR 8 builds the rest of the clipper site from the founder's FigCraft v2 handoff, which already applies F1–F11. The handoff lives outside the repo. The screens are Landing, Overview, Campaigns, Campaign details with the inline submit form, My clips, Earnings & payouts, Connected accounts and Profile, each on desktop and mobile.
- The v2 tokens equal the storefront `default` theme role for role, so F1's generated `--color-pc-*` file is the colour source.
- The handoff's nine open questions are answered from this ADR, except where the founder decided below (2026-12-03).

**Decision.**
- **G1. A clipper campaign API.**
  - It serves only T19's fields: title, KOL name, cover, brief, must-include, source links, hashtags, platforms, rate, total budget, budget left, used percent and status.
  - The status is computed from `acceptingClips()` and `usedSen()`:
    - Open;
    - Almost full, at 80% or more used (F7);
    - Budget full, when nothing is left.
  - A closed or ended campaign is left out of the list, but stays reachable through the clipper's own clips.
  - The order is open first, then most budget left.
  - A public variant for the landing page returns at most 4 campaigns, Open or Almost full only.
- **G2. Overview.** One endpoint computes everything from the ledger, withdrawals and review state; nothing is stored.
  - **F3's stages:**
    - In review = R_now;
    - Ready = balance − R_now − the Pending ticket;
    - of which still counting = the net credits of this clipper's clips still counting and not awaiting review;
    - In payout = Pending + Approved-not-completed;
    - Paid = Completed.
  - **Earned this month:** credits net of reversals in the Malaysia month.
  - **Views:** the counted views of clips submitted in the last 30 days (founder, 2026-12-03).
  - **Also:** the clips count, the next payout (window, the minimum by the bank's country (W2), the masked method, and the TT fee as an estimate from the setting (S16 records the actual)), the latest 3 clips and "Your campaigns" (F2).
- **G3. F8's `rules` object** on `GET /api/clipper/status`: rate range, tracking days, payout window, both minimums, TT fee, "no platform fee" and the support email (`business@pekangame.com`, founder, 2026-12-03; `CLIPPERS_SUPPORT_EMAIL`). No page types these.
- **G4. Profile edits** go through one writer in `ClipperAccountService`.
  - The clipper may change display name, phone, country (MY or ID, C8) and language.
  - The phone stays unique through `PhoneNumber` (S6).
  - Email and date of birth are read-only (F10).
  - The sign-in method shown is derived: "Google" when the login has no password.
- **G5. Several required hashtags (founder, 2026-12-03; revises decision 24's "one required hashtag").**
  - `campaign_clip_terms.hashtags` is a JSON list of 1 to 3 tags. It replaces `hashtag`, and existing rows migrate.
  - Every tag must be in the caption, at submit and at each check, each matched as a whole tag (P5). A missing one is decision 34's "hashtag removed".
  - It is still a hashtag check on the caption, inside C3's "caption, for the hashtag". The App Review notes name it.
- **G6. My clips as designed.**
  - Server-side filters: status tab, platform, a campaign search, and sort (newest, most views, most earned).
  - Each tab shows its count.
  - Held counts under In review.
- **G7. The Unavailable reason** reads "gone, private or hashtag removed on day N", from `unavailable_at`. A Rejected reason is the admin's text (P9).
- **G8. Routes.**
  - `/home` becomes `/dashboard` (PR 8 to-do, founder 2026-12-02); the old path redirects.
  - Sign-in returns to `?next=` only when it is a signed-in clipper path, never another host (no open redirect).
- **G9. YouTube** shows "opens once YouTube approves our access" until the audit answers (B2). The design's verify flow is not built yet.
- **G10.** The clipper kit follows the design system's shape rules: 2px ink borders, hard offset shadows, radius 6 and 8, and one filled violet button per viewport. Status badges use the theme's own colours (F1).

**Consequence to track.**
- The App Review submission describes the hashtag check as "every required campaign hashtag", per G5.

### 2026-12-04 addendum — PekanClip visual refine after a design review

**Context.** The founder found the clipper site too plain and its colours competing ("AI slop"). An outside design review (ChatGPT, pasted by the founder) named the causes: the same strong ink border and hard shadow on every component, violet, cyan, magenta and yellow all competing, oversized mascot and colour blocks, every section repeating title plus white cards, and a lone campaign card in a grid looking empty.

**Decision (founder, 2026-12-04).**
- **The palette stays the PekanGame theme (F1 unchanged).** The refine changes hierarchy, not colours. A PekanClip-only palette was offered and set aside until this has been seen.
- **G10 revised.** Hard shadows go only on the main CTA and on the card a section is about (`raised`). Ordinary cards take a light border, and lists use dividers. Fewer uppercase labels: buttons and links use sentence case.
- **The rate badge is ink with white text.** It replaces magenta, which the v2 design system reserved for it. Magenta backgrounds on the rules strip and the calculator result were also tried, and the founder set them aside ("pelik"); both stay ink.
- **The landing.**
  - "Get paid" is in violet, and the lead is shorter.
  - The hero is one dominant clip preview, a clearly labelled placeholder until creator art is cleared with the KOL (decision 13), with a smaller mascot.
  - While sign-ups are closed, "See open campaigns" is the main action and a small chip says sign-ups open soon.
  - One open campaign shows as a wide featured layout; several show in a grid; none shows as a compact empty state.
  - How it works is one connected sequence.
  - Why PekanClip folds in beside the calculator and drops the point the rules strip already makes.
  - The FAQ and the closing CTA are denser.
- **Overview.** "Ready for payout" is the one featured metric (violet), and the others are quieter.

**Consequence to track.** Creator thumbnails need assets the KOL has cleared; until then the hero and campaign art stay labelled placeholders.

### 2026-12-06 addendum — TikTok grants like and comment counts (C6); the security review against `foundation-security.md` §5a, part 1

**Context.**
- **TikTok granted C6 on 2026-12-06** (same ticket; founder pasted the email; full text kept outside the repo with the research notes). Under the existing `video.list` scope we may read `like_count` and `comment_count` through `/v2/video/query/`, on these conditions: each clipper's own token and own videos; in the same calls as `view_count`, at most 20 IDs per request; **no more often than once every 12 hours**, for up to 30 days from submission; used only as risk signals to trigger staff review or hold rewards during that review; rewards from `view_count` only; seen by authorised review staff only, never shown, published, sold or disclosed; kept no more than 30 days and deleted at disconnect and at account closure; the Privacy Policy updated before collection starts (fields, purpose, frequency, retention, review, deletion); a service provider that processes them disclosed. A low like or comment rate may only send a clip to a person, never be the sole reason to deny a reward permanently.
- **Security review (2026-12-06):** three read-only forks, one per layer (auth/OAuth, money, platform data and consent), findings verified by Claude against the code. The money layer is sound (no double credit, no credit past the budget, no money value from a request). The findings below are fixed in two PRs; this addendum records PR A, the consent and data part.

**Decision (founder, 2026-12-06).**
- **D1. One like-rate line, not two** (revises C6's "under 1.5% held, 3% or more credited, between to review": both lower bands held, so only the 3% line decided anything). A spike (C5) whose like rate at that check reaches `clip_spike_like_pass_bp` (panel setting, default 300 = 3.00%) is credited without a hold; below it, or with no like count (YouTube, or TikTok not returning one), it is held for review as C5. The rate never rejects or reverses anything.
- **D2. The snapshot keeps `likes` and `comments`** beside `views`, pruned with it. The review queue shows the last check's counts and like rate to admins (review staff); no clipper endpoint returns them (asserted in a test).
- **D3. TikTok is queried at most once every 12 hours** (security finding: three paths broke it). The submit's ownership query is the clip's first check (`last_checked_at` = submit time; the migration backfills clips never checked); the 15-minute slack and the extra final-hour check are dropped. Cost: views after a clip's last check before day 30 do not count, and an hourly scheduler makes the cadence 12–13 hours.
- **D4. The snapshot pruner runs hourly**, so nothing outlives 30 days (daily let a row live 31).
- **D5. Closing a clipper account** (Terms §9, Privacy §4, the grant; there was no path): an admin acts on the clipper's emailed request (founder chose the admin button over self-service). `ClipperAccountService::close()` marks the clipper `closed` and ends its sessions, then runs `ClipperPlatformAccountService::disconnect()` for every account, so deletion has one path. Re-running it finishes a half-done close. A closed account is never reactivated or suspended; unlike suspension it is still paid its balance (`ClipperPayoutService::plan()` withholds only `suspended`).
- **D6. Review screenshots go with the clip's platform data** at disconnect (files deleted after commit; the review row, decision and "label seen" stay), and the Privacy Policy names them.
- **D7. A token refresh never outlives a disconnect.** `TikTokTokenStore` stores a refreshed pair under the account's row lock, the lock `disconnect()` now also takes; if the account was disconnected meanwhile, the new token is revoked, not stored.
- **D8. Privacy Policy (ms/id/en, "Last updated 2026-12-06")** discloses the like and comment counts with every condition above, the per-video one-way code (C11), review screenshots, and that hosting stores the counts on our behalf. The accounts page's "What we can see" names them. No clipper exists on production, so no notice is owed.

**Still open (PR B and after).**
- PR B (next addendum): the clipper login and Google sign-in reach Laravel from Vercel's server, so every clipper shares one IP's rate limit (portal login too) and Turnstile and the terms-acceptance IP record Vercel's; the TikTok connect binds its state to a clipper but not the browser that finishes it (connect CSRF); unverified pending sign-ups hold an email or phone forever; a TT fee is not re-checked when approval shrinks a ticket.
- YouTube is not built (no provider; the Privacy §3 and the landing describe it). The API Compliance Audit needs it first.

**Consequence to track.** The like-rate line is tuned after a month of real clips, like C5's RM20. Any further field or use of TikTok data goes back to TikTok first.

### 2026-12-06 addendum — security review §5a, part 2 (PR B): real client IPs, the TikTok connect CSRF, stale sign-ups, the TT fee

**Context.** The four findings the previous addendum left for PR B. Each is fixed at the point every caller goes through, not at the one line the review named.

**Decision (founder approved the approach in chat, 2026-12-06).**
- **E1. The browser signs in against Laravel directly** (clipper password and Google sign-in; the partner portal's login too). Before, Next.js route handlers on Vercel called Laravel, which saw Vercel's IP: every clipper shared one login rate limit (5 a minute), Google sign-ups one register limit (about 10 an hour), and Turnstile's `remoteip` and `clipper_terms_acceptances.ip` recorded Vercel. This is the admin panel's pattern since ADR-121: the Next routes (`/api/clip-login`, the portal's `/api/login`) only set the presence-only cookie and are not a security boundary; `/api/clip-google` is deleted. No header from Vercel is trusted: Laravel still trusts only Cloudflare's ranges. Production CORS preflights for the three endpoints answered 204 with the right origin (2026-12-06).
- **E2. The TikTok connect is tied to the tab that started it,** like Google sign-in (M5). The start carries a tab nonce (only its hash is stored, with the clipper); the callback exchanges nothing and hands the page a one-time connect code (60 s); `POST /accounts/tiktok/finish` needs that code, the same nonce and the same clipper's bearer token, and only then exchanges TikTok's code. A connect link sent to someone else lands in their browser and connects nothing (test: Budi's link, Aina's tab).
- **E3. A sign-up nobody verifies within the link's 24 hours is discarded** (`clipper:discard-unverified`, hourly, ROUTINE; `ClipperAccountService::discardPending()`), freeing the email and phone; it never touches a clipper with ledger entries. **Revises S2:** a Google sign-in for a pending email discards the pending profile instead of verifying it, and the mailbox owner signs up with their own answers; a profile typed by someone who never proved the mailbox is never inherited.
- **E4. A clipper ticket's TT fee is checked against the payout in one place** (`WithdrawalPayoutService::assertFeeBelowPayout`), at every fee edit and when approval shrinks the ticket. A fee that no longer fits refuses the approval (the admin corrects the fee) instead of recording "negative sent".

**Not changed.** Bank-detail changes keep no step-up (as affiliates; mitigated by the email, the admin alert and the audit row). Maker-checker on platform-opened tickets stays one super admin with step-up, as for affiliates. A ticket of a clipper suspended after it opened is still rejected by hand.

### 2026-12-06 addendum — PekanClip SEO/GEO: the domain, language URLs, indexing from launch, server-rendered numbers

**Context.** The site went public at `clippers.pekangame.com` (DNS 2026-12-06) with every page `noindex`. A read-only check found: no SEO/GEO decision for PekanClip in any ADR (ADR-120/140 cover the storefront); one URL serving three languages by cookie, so search engines see only Malay and Indonesians (the main clipper market) never find the Indonesian page; `<html lang="en">` over Malay content; the landing's numbers filled by JavaScript, so crawlers, AI engines and link previews read `{min}–{max}`; no Open Graph; no `robots.txt`, sitemap or `llms.txt` (404); no link from pekangame.com. The founder asked whether a separate `pekanclip.com` would be better. Grilled in three rounds with the founder, then stress-tested against the code and the live hosts.

**Decision (founder, 2026-12-06).**
- **G1. The domain stays `clippers.pekangame.com`.** TikTok's written consent (2026-12-02, 2026-12-06) names it, as do Login Kit, Google OAuth and the CORS list; moving means asking TikTok again. A subdomain keeps the PekanGame brand and trust and separates the audience (clippers, not top-up buyers). `pekangame.com/clip` would put two apps behind one host (the storefront is per-brand, ADR-060) and break the consent's wording. `pekanclip.com` starts with no authority and only pays off if PekanClip served other brands, which decision 1 rules out. The founder buys `pekanclip.com` and it 301s to the subdomain, for the brand only (not a launch item).
- **G2. Language in the URL for the public pages:** `/`, `/terms`, `/privacy` in Malay; `/id/…` and `/en/…`; `hreflang` `ms`, `id`, `en`, `x-default` → `/`. Language only, no country (`ms-my`): every clipper is paid in RM under the same rules; a country part waits for a real difference (the storefront's multi-region plan is where `ms-my`/`id-id` belong). A public page's URL sets the language and writes the `pekanclip_lang` cookie, so a visitor from `/id` signs up and lands in Indonesian; signed-in and form pages keep the cookie. No redirect by browser language. `<html lang>` is the page's language.
- **G3. Indexing follows the launch, not the sign-up switch.** `platform_settings.clipper_launched_at` is set the first time sign-ups open and never cleared; closing sign-ups later (a full budget, a review backlog) keeps the site indexed and the landing says sign-ups are paused. Stress test: tied to the switch, every temporary close would drop the site from Google for weeks.
- **G4. Indexed after launch: the landing, Terms and Privacy in three languages (9 URLs).** Sign-up, sign-in, signed-in pages and campaign pages stay `noindex` always (campaigns open and close too fast to index).
- **G5. The landing's numbers are rendered on the server** from `/api/clipper/status` (the panel settings, G3 of the 2026-12-03 addendum), fetched with a 5-minute cache. Stress test: `/status` is limited per IP and the Vercel server is one IP (the PR B finding), so an uncached server fetch would 429; a stale copy is served while revalidating.
- **G6. Share image (Open Graph) drawn by the server from one template** in the PekanClip design (logo, mascot, Space Grotesk/Inter), per language, with the rate range from the panel. `next/og` reads neither woff2 nor webp, so static TTF instances of the two fonts and a PNG of the mascot sit in `reseller/src/lib/clip/og/` (made once with fontTools from the synced woff2; the mascot from the brand kit).
- **G7. `robots.txt`, `sitemap.xml`, `llms.txt` and structured data,** all from the same dictionaries and settings. `robots.txt` is host-aware (one app serves the portal, onboarding and clippers) and **never blocks crawling** (revised at build from the grill's "the portal always `Disallow: /`"): a blocked page cannot show its `noindex`, so `noindex` (meta and header) is what keeps the portal, onboarding and every non-public PekanClip page out of search; the portal's `/robots.txt` used to 307 to `/login`. Only the clippers host, after launch, names its sitemap, which lists the 9 URLs with alternates; `llms.txt` describes PekanClip after launch. The landing carries `Organization` and `FAQPage` JSON-LD whose answers are the visible FAQ text; Google shows FAQ results only for government and health sites since 2023, so this is for AI engines, not a rich result.
- **G8. A footer link on pekangame.com, the primary brand only, after launch,** through `BrandCapabilities` (ADR-140), a `pekanclip` flag; affiliate brands never show it (ADR-140: another brand never names the primary).
- **G9. Search Console** for the subdomain: a Domain property on `pekangame.com` covers it. The Google account in the founder's Chrome has no Search Console property (checked 2026-12-06), so which account owns pekangame.com's, or adding a Domain property (a TXT record in Cloudflare), is a launch-checklist item. No tracking pixel on the clipper site (the Privacy Policy names none; TikTok's consent is strict on data).

**Built (same day).** `platform_settings.clipper_launched_at`, set in `PlatformSettings::booted()` the first time `clipper_signups_open` is true; `/api/clipper/status` returns `launched`; `BrandCapabilities` `pekanclip`; the storefront footer link. In `reseller/`: `lib/clip/locale-path.ts` (the public pages, their URLs, the host check; `proxy.ts` sets `x-pekanclip-locale` and, on a language URL, the cookie; `serverLocale()` and the root layout's `<html lang>` read it), `lib/clip/server-status.ts` (5-minute cache), `lib/clip/seo.ts`, `lib/clip/rules.ts` and `lib/clip/money.ts` (one builder and formatter for every surface), `app/robots.ts`, `app/sitemap.ts`, `app/llms.txt/route.ts`, `app/api/clip-og/route.tsx`. The landing and the sign-up page say "sign-ups are paused" after the launch. An interim "PC" favicon (founder, 2026-12-06: no official logo yet, files go in the repo when it exists, no upload system until one is needed) on the clippers host only: the portal's favicon moved from the `app/favicon.ico` file convention, which every page of the app inherits, to `public/` and the root layout's `icons`, which the PekanClip layout replaces.

**Consequence to track.** TikTok App Review forms use the `/en/terms` and `/en/privacy` URLs. `llms.txt` and the landing describe YouTube Shorts, which is not built yet; the YouTube build lands before the launch. Content pages for search ("how to become a clipper") are not built; the URL scheme leaves room. A country part in the URL is added only when pay or rules differ by country.

### 2026-12-07 addendum — the official logo kit; the share card follows its design (revises G6)

**Context.** The founder delivered the PekanClip logo kit v1.0 (mark "F3 Clapperboard PC": violet clapper board, "PC" with cyan counter and play, striped arm; ink `#19192F`, paper `#F7F4EC`, violet `#6B38D4`, cyan `#57DFFE`). Its README is written for a plain static site: files at the site root and a `<head>` snippet. Here one Next.js app serves three hosts, and the root `/favicon.ico` is the partner portal's.

**Decision.**
- The kit's web files live under `reseller/public/images/clip/` and the PekanClip layout declares them (`icons`, `manifest`), so only the clippers host gets them; the snippet is not pasted. The interim "PC" icons are removed. The `.ico` is rebuilt to hold 16, 32 and 48 px (the kit's held 16 and 32).
- The header logo (`ClipLogo`) is the kit's `pekanclip-horizontal.svg`, never redrawn in CSS; 48 px tall, 44 px when compact (the kit's 140 px minimum width).
- **G6 revised:** the share card is drawn in the layout of the kit's `og/pekanclip-og-default` (logo, kicker, headline with the accent word in violet, one line, domain pill), per language, since the kit's PNG is Malay only. It states no rate, so it cannot go stale; the rate range stays in `llms.txt` and on the pages. The mascot card (placeholder art) and the per-campaign template are not used until there is creator art and a campaign page to share.

**Rationale.** One drawing serves three languages; files in the repo, no upload system (the 2026-12-06 decision).

**Consequence to track.** The card says "TikTok or Shorts": YouTube must ship before the launch, or the line changes. The kit's TikTok avatar and 1024 px app icon are used outside the repo (TikTok App Review, TikTok profile); the 120 px icon is for Google's OAuth consent screen.

### 2026-12-07 addendum — a clipper stays signed in for 30 days, across tabs

**Context.** Preparing the TikTok App Review demo, the founder signed in, closed the tab, opened a new one and was signed out. The clipper token lived in `sessionStorage` like the partner portal's (ADR-009), which the browser clears when the tab closes, while the presence cookie stayed: the new tab looked signed in to `proxy.ts`, then the shell found no token and sent the clipper to sign in. On a phone, TikTok's consent can also return in another tab. Clippers move no money themselves (payouts are platform-opened tickets, a bank change alerts the admin), so the portal's per-tab rule costs them more than it protects.

**Decision (founder, 2026-12-07: 30 days).**
- **H1. The clipper token lives in `localStorage`** (`lib/clip/session.ts`): every tab of the clippers host shares it and it survives a restart. A sign-out in one tab reaches the others by the `storage` event. The partner portal keeps `sessionStorage` (ADR-009). The Google and TikTok nonces stay per tab (M5, E2).
- **H2. A clipper token carries its own expiry, 30 days** (`ClipperAuthController::SESSION_DAYS`), and the presence cookie lasts as long (`CLIP_SESSION_DAYS`). Signing out deletes the token at once; suspension and closure delete every token as before.
- **H3. Token lifetime is one rule in one place.** Sanctum's blanket `expiration` is off (`null`); the token callback in `AppServiceProvider` judges a token with its own `expires_at` by that (Sanctum already checks it), and every other token by `sanctum.default_token_minutes` (12 hours, the old value). Partner tokens therefore keep their 12 hours; an impersonation token keeps its hour; admins still never authenticate by token (ADR-121).

**Consequence to track.** A clipper who signs in on someone else's device stays signed in there for up to 30 days unless they sign out. Any new kind of token without its own expiry gets the 12-hour default.

### 2026-12-23 addendum — YouTube through Google OAuth; launch on TikTok first; one connect seam for every platform

**Context.** TikTok's App Review passed (Live 2026-12-22) and the Production credentials are on the prod `.env`; Google sign-in is published (In production, basic scopes). YouTube is not built. B2 left two things to settle at build: how a channel is proven (decision 23's description code or YouTube OAuth) and what we may store. Facts checked 2026-12-23:
- With an API key, `channels.list` returns a channel's `snippet.description`, and `videos.list` returns `statistics` (`viewCount`, `likeCount`), `snippet.publishedAt`, `contentDetails.duration` and `paidProductPlacementDetails.hasPaidProductPlacement` for other people's public videos (22 of 200 sponsor-search results were `true`).
- `youtube.readonly` is a **sensitive** scope (Cloud Console: "This is a sensitive scope, which will require verification before it can be used"), not restricted: verification asks for a demo video of the OAuth flow and a scope justification, and no paid security assessment.
- Developer Policies §III.E.4: statistics such as view counts read as Authorized Data may be stored beyond 30 days if the client checks "every 30 days that it is still authorized by the user"; other Authorized Data is deleted or refreshed after 30 calendar days. §III.D.2.3: after a revocation the token is revoked and Authorized Data deleted "within 7 calendar days".
- Since 2025-03-31 a Short's `viewCount` counts every play and replay "with no minimum watch time" (Data API revision history); YouTube's own creator pay uses "engaged views", which the API does not return.
- Paid-promotion disclosure: neither YouTube's nor TikTok's official pages say it lowers reach; both say undisclosed branded content may be removed or restricted (YouTube may also label it itself).

A code trace against the build (2026-12-23) found the seam fits (`ClipPlatform::findVideo/readVideos`, `ClipCreditService::applyCheck`, the spike rule and the review queue are platform-free) and four places that would be copied rather than extended:
- **T1.** `ClipperPlatformAccountService::disconnect()` revokes only when `platform === 'tiktok'`.
- **T2.** `TikTokTokenStore` holds logic every OAuth platform needs (per-account refresh lock, re-read after the lock, store under the row lock, revoke a token refreshed during a disconnect, reauth flag); only the refresh and revoke calls are TikTok's. Google neither rotates refresh tokens nor gives them an expiry.
- **T3.** The connect flow is TikTok by name: routes `accounts/tiktok/connect|finish` and `oauth/tiktok/callback`, three controller methods, two FormRequests, three `ClipperOAuthService` methods.
- **T4.** A revocation made on the platform reaches us only when a refresh fails, and then the account is only flagged (`reauth_required_at`); its data stays. An account with no tracking clip is never touched, so a revocation there is never seen. This misses YouTube's 7-day rule and §III.E.4's 30-day check, and leaves TikTok data behind the same way.

**Decision (founder, 2026-12-23; grilled Q1–Q16).**
- **Y1. Launch on TikTok first; YouTube Shorts shows "coming soon"** on the landing, the share card and `llms.txt` until its two reviews pass. Replaces "YouTube before the launch" (the 2026-12-06 SEO/GEO and 2026-12-07 logo addenda's consequences).
- **Y2. A YouTube channel is connected through Google OAuth with `youtube.readonly`**, the same flow as TikTok (replaces decision 23's description code). One authorization connects the one channel the user picks; another channel is another connect, up to three (decision 20). A channel belongs to one clipper, ever (S7's HMAC of the channel ID).
- **Y3. The 12-hour check reads with the clipper's own token** (decision 32, as TikTok), so what we keep is Authorized Data.
- **Y4. One check of access for every platform, daily.** A successful call with an account's token is a check. A daily job refreshes the token of each connected account not checked in the last 24 hours (no API quota). A refusal that means the access is gone (OAuth `invalid_grant`, TikTok's equivalent) disconnects the account through `disconnect()`, the one deletion path (tokens, name, picture, snapshots and video IDs go at once; payout records stay, C7, M9; its tracking clips become Final, M1). A transient error changes nothing. Covers §III.E.4's 30-day check and §III.D.2.3's 7 days. A later reconnect returns the channel to the same clipper (the HMAC stays).
- **Y5. A Short is a public video of at most 3 minutes** (`contentDetails.duration`), checked at submit, a hard refusal. `PlatformVideo` gains a duration; null (TikTok) skips the check.
- **Y6. The hashtag may be in the title or the description**: the provider passes both as the caption; `ClipHashtag` is unchanged.
- **Y7. Disclosure stays required (decision 10) and is a review flag, not a refusal.** A video whose `hasPaidProductPlacement` is false is sent to the review queue once (a new `ClipReviewReason::Disclosure`, at submit or at the first check that reads it false; `ClipReviewQueue::everOpened`, as Earnings). TikTok, which returns no such field, keeps the self-declaration and review.
- **Y8. The spike rule is unchanged** (D1's one like-rate line, `clip_spike_like_pass_bp`): YouTube does return `likeCount`, so D1's "no like count (YouTube)" no longer holds. A hidden like count reads as null and the spike is held.
- **Y9. One rate per campaign for both platforms**, though a Short's views are plays and replays. Recalibrate from real Shorts data; a per-platform rate in the clip terms only if the data asks for it.
- **Y10. YouTube opens to clippers by a panel switch** (`/pekanclip` → Settings, default off), on top of `CLIP_YOUTUBE_DRIVER`. While off, only a clipper an admin marks as a test account (`clippers.is_test`) may connect and submit. Connect, submit and the Accounts page ask one place whether a platform is open to a clipper. Test clippers are left out of clipper reports.
- **Y11. One connect seam for every platform** (fixes T1–T3): a small `ClipPlatformOAuth` per platform (authorize URL, exchange a code for the account and its tokens, refresh, revoke). One `PlatformTokenStore` replaces `TikTokTokenStore`; `disconnect()` revokes through the seam; routes become `accounts/{platform}/connect|finish` and `oauth/{platform}/callback` (TikTok's registered redirect URL is unchanged). `PlatformTokens::refreshExpiresAt` becomes nullable, and a refresh that returns no new refresh token keeps the old one. Reading videos stays on `ClipPlatform`.
- **Y12. The audit demo uses PekanGame's own channel** (@pekangame) on a test clipper on production, closed after the demo, as the TikTok demo was.
- **Y13. Both reviews go together after the build**, with one demo video (YouTube connect with the full consent screen, a submission, a check): Google's OAuth verification for `youtube.readonly` with brand verification (logo v2.1 uploaded then), and YouTube's API Compliance Audit. The scope is added to the consent screen only then, and Google sign-in is tested right after.
- **Y14. Privacy Policy and the Accounts page** name Google OAuth and link `myaccount.google.com/permissions` for revoking (§III.A).

**Build order.** 1. The connect seam (Y11), TikTok unchanged and its tests green. 2. The daily access check (Y4). 3. The YouTube provider and connect, the panel switch and `is_test` (Y2, Y3, Y10). 4. The submit checks and the Disclosure flag (Y5–Y7). 5. Copy: Privacy, Accounts, "coming soon" (Y1, Y14). Then the demo and both reviews.

**Rationale.** OAuth makes YouTube the same flow as TikTok and its statistics Authorized Data. Building YouTube on today's TikTok-named code would copy three pieces; one seam keeps a third platform (Instagram, decision 6) to one implementation. The daily check closes a deletion gap TikTok already has.

**Consequence to track.** Two outside reviews gate YouTube, and either may refuse; §III.F.3 (no rewards for views) is the open risk the audit answers. Shorts views run higher than TikTok's for the same reach, so watch cost per campaign by platform. Google's 100-user cap for an unverified app is never reached while the switch keeps YouTube to test clippers.

### 2026-12-23 addendum — decision 15's answers (accounting, tax, DPO), answered by the founder

**Context.** Decision 15 (with S21) gated the first clipper payout on answers about the accounting treatment, the e-Invoice exemption, s.107D, s.109B and the DPO. The founder answered on 2026-12-23 from their own reading; these are the founder's answers, not a written opinion from the accountant. Each condition an answer rests on was checked against the Terms (`reseller/src/lib/clip/legal.ts`) and the code the same day.

**Decision (founder, 2026-12-23).**
- **A1. Accrual is right (decision 36, MPERS).** The Advertising expense is the credits in the month the views are verified, with a payable for what is unpaid; a balance below the payout minimum is still a liability. Views after the last 12-hour check of a month are not accrued: at most 12 hours of views, not material. The Envelope expense is written only when the payout ticket is Completed (decision 41, S15); no manual posting.
- **A2. A foreign payout is booked gross** (answers S21's first question): Advertising RM100, no bank charge; the payable of RM100 is settled by RM85.32 to the clipper and the RM14.68 TT fee the clipper bears. Rests on the Terms saying so: Terms §8 does ("the transfer fee and any intermediary or receiving bank fees are deducted from your payout"). Matches decisions 39 and S16.
- **A3. A negative clipper balance is a receivable, not impaired at once** (answers S21's second question), with the Advertising expense credited back. Rests on a right to recover: Terms §7 gives it ("a reversal after a payout is taken from your future earnings"). Never offset against another clipper's payable: `CloseJournal` already splits each clipper into `pekanclip_receivable` or `pekanclip_fees_payable`. **Impairment is tested at each reporting date and booked when the clipper is banned or inactive.** Not built: a closed clipper's negative balance stays a receivable today.
- **A4. No withholding tax on an Indonesian clipper working from Indonesia.** s.109B: services performed wholly outside Malaysia are exempt (P.U.(A) 323/2017). s.109 (royalty): low risk, the Terms give LWF no licence or copyright in a clip (checked: there is no such clause). s.109F: not for recurring activity (Public Ruling 1/2010). The Malaysia–Indonesia treaty (Articles 7 and 14) adds cover. **Reassess** if a clipper works while in Malaysia, if the Terms come to give LWF a right to reuse clips (royalty, treaty rate 10%), or for a one-off payment outside the clip programme.
- **A5. s.107D and CP58 apply to agents, dealers and distributors**; a clip editor paid per view probably is not one (an interpretation). s.107D (2%) applies only above RM100,000 paid to one individual in the previous year, so not in the first year. CP58: for incentives over RM5,000 a year to one person, by 31 March of the next year; issue it when in doubt. Needs a yearly paid total per clipper, not built.
- **A6. e-Invoice exempt below RM3 million turnover**, self-billed e-Invoices included (LHDN guideline v4.8). A company that starts in 2026 is exempt if its first year's turnover is expected below RM3 million; reaching it starts e-Invoice on 1 January of the second year after. The exemption is lost through a non-individual shareholder, holding, related company or joint venture at or above RM3 million: LWF's shareholders are three individuals (Lokman, Wheng, Farres). Watch the turnover.
- **A7. A DPO is required above 20,000 data subjects, or 10,000 with sensitive data (financial data included), or for regular and systematic monitoring.** The count against those thresholds is not taken yet.

**Consequence to track.** The first payout gate (decision 15) is cleared by the founder. Open, none of them a launch gate: impairment of a banned or inactive clipper's negative balance (A3); a yearly paid total per clipper for CP58 before 31 March 2027 (A5); the DPO count (A7); the e-Invoice turnover watch (A6). The tax answers (A4–A6) are the founder's reading; an accountant's confirmation is still worth having before payouts grow.

### 2026-12-24 addendum — the public bar and the language control follow FigCraft v2.1

**Context.** The eight FigCraft v2.1 screens were compared with the code at 1440 and 390 px. They match except for the landing's bar, the language control and the navigation glyphs. The floating pill also broke Malay labels over two lines once the page scrolled.

**Decision (founder, 2026-12-24).**
- **V1. The public header is FigCraft's flat full-width bar**, the section tabs on one ink line. Replaces the floating pill (founder, 2026-12-04), its shrink on scroll included.
- **V2. The language control is a dropdown** (BM / ID / EN closed, full names open) on the public pages and the signed-in shell. Replaces F10's three-button switch; what a choice does is unchanged (SEO/GEO addendum G2).
- **V3. The navigation glyphs stay PrimeIcons** (2026-12-23), not the handoff's drawings.
- **V4. "Your campaigns" on Overview says "View campaign"** and opens the campaign page, as FigCraft; it was "Submit clip", to the form.
- **V5. Nothing a clipper uses names Shorts while only TikTok is open** (Y1): the link field, the disclosure tick, the first step and the link error name TikTok, and My clips has no platform filter (revises G6's filters until YouTube opens; the API keeps it). A campaign that lists YouTube still shows both in the submit form.

**Consequence to track.** The YouTube build (Y10, Y14) brings back My clips' platform filter and the "TikTok or YouTube" wording of the first step and the link error.

### 2026-12-24 addendum — payout terms: a minimum and a cap per clip, RM1 by default, RM20 to a Malaysian bank

**Context.** The founder compared our rule (every view paid from the first, limited only by the campaign budget) with Motion Klip (a minimum per video or accumulated) and with Rinee's campaign (Rp3,000, about RM0.68, per 1,000 views; 10,000 views minimum; Rp500,000 maximum per clip). At the old defaults (RM2, RM200) one clip with 100,000 views took a whole budget. Decision 26 refused caps because a view costs the same whichever clip earns it; that misses that the views past a cap cost nothing. Campaign budgets will now be about RM1,000 to RM2,000.

Tested on 53 of @pekangame's own TikTok videos (1.09 million views) at RM1: no limits RM1,091; the RM100 cap alone RM963; cap and 5,000 minimum RM940, with 23 videos paid nothing. So the cap does the saving and the minimum mainly filters weak clips.

**Decision (founder, 2026-12-24).**
- **M1. A campaign has a minimum number of views per clip** (`min_views`). Below it a clip earns nothing; once its counted views reach it, it is paid from the first view (revises decisions 26 and 31).
- **M2. A campaign has a maximum one clip can earn** (`max_per_clip_sen`; revises decision 26). There is no cap per clipper: at these budgets a clipper would need ten clips of 100,000 views to use one up. For both, 0 means no limit. The panel refuses a cap below what the minimum views are worth.
- **M3. One function prices a clip,** `ClipCreditService::worthSen()`: credits, restore, a cleared hold and the spike test all use it. The spike test compares the clip's worth before and after the check, so reaching a high minimum counts in full (a clip could otherwise pass a 50,000 minimum unseen) and views past the cap do not hold a clip.
- **M4. Both limits are frozen on the clip at submit,** with the rate (decision 28). Clips from before this addendum have none.
- **M5. A new campaign's form starts from** RM1 per 1,000 views, 5,000 views, RM100 per clip and a RM1,000 budget (revises decisions 4 and 5; the RM1–RM5 range stays). The landing's calculator and examples use the same values, from `/status`.
- **M6. The Malaysian payout minimum is RM20** (was RM50; revises decision 38), because RM50 now takes 50,000 views and DuitNow is free. Abroad stays RM100, against the RM14.68 TT fee.
- **M7. A clip says why it shows RM0.00 or stopped:** "3,200 / 5,000 views to be paid", "RM100.00 cap reached".
- **M8. The budget stays first come, first served** (decision 25), in the order views are counted. Views below the minimum reserve nothing, so a clip that reaches it after the budget is used earns nothing. The campaign page, the FAQ and the Terms say so.
- **M9. Terms version 3** points to the limits shown on the campaign and the payout minimum shown on the Earnings page, and types no figure, so a panel change never makes the Terms wrong.
- **M10. TikTok:** the founder has already told TikTok about the rate range; nothing more is sent.

**Accounting (stress test).**
- A clip below its minimum is not a liability. IFRS for SMEs 21.4(a) and 21.6, on which MPERS is based, need an obligation at the reporting date the entity has no realistic alternative to settling; until the minimum is reached the clipper can claim nothing. The credit, and so the Advertising expense, is dated the check that reaches it. The rebate ladder does the same (`RebateLiability`: "reached").
- Views from one month paid in the next because of this are bounded by the minimum's worth per clip, RM5 at the defaults: not material, as A1.
- Every reader takes clipper money from the ledger rows (Monthly Summary, `CloseJournal`, Cash Position, Transaction Register, payout plan), and none recomputes it from views, so none changes. The roll-forward `payable_end = payable_start + accrued − paid` is unaffected.

**Consequence to track.**
- The hold (RM20) and the earnings review (RM10) are in ringgit, so at RM1 they are reached at 20,000 and 10,000 views, twice as many as before. Both are panel settings.
- A clipper's first three clips still go to review even when they never reach the minimum: more review work for clips that pay nothing. Kept, because staff check the disclosure label there.
- Terms §10 promises that a new version is accepted before continuing; there is no such step for an existing clipper. None is active today. Build it before the Terms change again with clippers on board.

### 2026-12-24 addendum — the site: a PrimeReact date picker, and a launch video in the hero

**Decision (founder, 2026-12-24).**
- **H1. The birth date uses PrimeReact's `DatePicker`,** styled in the clipper kit (`DobPicker.tsx`), instead of the browser's date popup, which looked dated and differs per device. The one exception to F1's rule against PrimeReact components on this site: a calendar with keyboard, language and age limits is not worth writing by hand.
- **H2. The landing's hero shows a landscape launch video made by PekanGame** (revises the 2026-12-04 refine's placeholder "until creator art is cleared"). The frame becomes 16:9 when the video arrives. It never shows a clipper's TikTok video: the consent (2026-12-02 addendum) forbids downloading or re-hosting them. A KOL appears only with their OK.

**Consequence to track.** The video as delivered (2026-12-24, English, 37 s) does show figures: RM1 per 1,000 views on its campaign cards, and "min 5,000 views, max RM100 per clip, terms vary by campaign" at the end. Changing those defaults in the panel (M5), or opening YouTube, means a new video. It plays only when asked, because it has music and weighs 3 MB.

### 2026-12-24 addendum — YouTube build step 3: what Google's API changes in the seam

**Context.** Step 3 of the 2026-12-23 YouTube addendum (Y2, Y3, Y10). Google's OAuth and YouTube Data API pages, read 2026-12-24, differ from TikTok's in four ways that the seam did not cover:
- Google's revoke ends every grant of that Google login to our project, not one token. Revoking one channel would end the clipper's other channels on the same login, and the next access check (Y4) would then make their clips Final.
- An access token lasts an hour, so at a disconnect the stored one has usually expired. The refresh token can be revoked too.
- With the owner's token the owner's private videos may be read, and any channel's public video is returned: "returned" proves neither ownership nor that the video is public.
- A 403 can be our own quota or project set-up, not the clipper's access.

**Decision.**
- **Y15. One revoker** (`PlatformGrantRevoker`) is the only caller of `ClipPlatformOAuth::revoke()`. Where a revoke ends every grant (YouTube), the token is dropped but not revoked while the clipper has another channel connected, or when the channel belongs to another clipper. The last channel is revoked, with its refresh token.
- **Y16. The provider checks the channel and `privacyStatus` itself.** A video made private or unlisted counts as not returned (S12's two missed checks).
- **Y17. Only a 401 or `insufficientPermissions` asks for a reconnect.** Quota, rate and set-up errors skip the check and change nothing (M2). `invalid_grant` with a subtype (a Workspace session policy) is not a revocation (Y4).
- **Y18. `ClipPlatformRegistry::isOpen()` is Y10's one place:** connect, submit, the Accounts page and a new campaign's default platforms ask it. A tracking clip does not: it is checked to its end after the switch goes off.
- **Y19. YouTube uses the Google client of the sign-in**, with its own redirect URI, so both reviews cover one project.
- **Y20. A test clipper's money stays in the books.** Y10 leaves test clippers out of clipper reports; no such report exists yet, so the panel only shows a "Test" tag. The ledger, payouts and accounting never filter on it.

**Consequence to track.** To confirm with the live demo, since Google's pages do not say: that a login with several channels gives a token for the one picked. The switch must stay off until step 4 (the 3-minute limit and the Disclosure flag) is released.

### 2026-12-24 addendum — YouTube build step 4: what Y5 and Y7 left open

**Decision.**
- **Y21. A video with no length is refused like one over 3 minutes** (`video_too_long`). YouTube gives a live or upcoming stream `P0D`; accepted, it could grow to hours after the submit. The length is read at submit only: YouTube does not let a published video be replaced by a longer one.
- **Y22. Only a clear "off" raises the Disclosure flag.** A missing `hasPaidProductPlacement` is not a "no". The flag joins the first-clips or sample review when there is one, and once asked, in an open or a decided review, it is not asked again.

**Consequence to track.** The flag holds the clip's money out of a payout while the review is open, as every open review does; it does not stop views from being credited. The switch stays off until both of Google's reviews pass (Y10, Y13).

### 2026-12-24 addendum — YouTube build step 5: what a clipper is told about disclosure

**Context.** The founder worries that clippers believe the disclosure setting lowers their views and will not clip, and asked whether their tick alone frees us from it. It does not: TikTok's consent (2026-12-02) covers clips with the setting on, "self-declared, checked by staff", and any breach revokes it; YouTube Help holds brands and creators responsible, and its API tells us when the box is off. TikTok's support page, read in a browser 2026-12-24, says the setting does not affect a post's distribution in feeds, that an undisclosed post may be restricted or removed, and that it can be turned on after posting. YouTube Help says the box can be ticked after upload and that undisclosed content may be removed; it says nothing on reach.

**Decision (founder, 2026-12-24).**
- **Y23. Disclosure stays required and checked** (decisions 10, 11, Y7); what changes is how it is explained. The submit form gives each platform's own reason beside the tick, with a link to its page. Only TikTok's gets the "does not change distribution" line; we claim nothing about YouTube's reach.
- **Y24. A clipper is told why a clip is in review only when they may know:** the box is off (they can fix it) or it is one of their first clips (a published rule). Any other reason reads as a plain "In review", so nobody learns to stay under a fraud check. The box wins when both apply.
- **Y25. My clips shows its platform filter once a clipper has clips on both platforms** (V5), whatever the YouTube switch says. The first step says "Connect your account".
- **Y26. A missing label is asked for before a clip is rejected** (revises decision 11's "rejecting until it is on"; a rejection is final, decision 30). "Ask to fix label" on the review queue emails the clipper, in their language, how to turn it on, once per review (`clip_reviews.label_asked_at`), and My clips shows the same. The review stays open: nothing is decided and no money moves. It works for both platforms; TikTok's API does not show the setting, so there a person looks again.

**Consequence to track.** After the launch, count how many clippers stop at the submit form before changing the rule again. Reviewers must ask before they reject for a missing label (Y26); nothing enforces it.

### 2026-12-24 addendum — Public campaign pages

**Context.** Signed out, a visitor saw at most four campaigns, on the landing, and "View brief" sent them to sign-in: nobody could read a brief before signing up, and a shared campaign link was a login page. Decision 18 already asked for "a public campaign list". The founder pointed to clippersfarm.com, whose list and briefs are public and ask for an account only to join.

**Decision (founder, 2026-12-24).**
- **P1. One address for everyone.** `/campaigns` and `/campaigns/<id>` stay the only URLs: `proxy.ts` shows a signed-in clipper the panel's page and anyone else the public one (files under `/clip/browse`). A separate `/browse-campaign` would give each campaign two links. The public forms carry a language like the other public pages (`/id/campaigns/16`); a signed-in clipper who opens one lands on the plain URL.
- **P2. The public page shows the brief, the terms and the budget,** with a calculator on the campaign's own terms, then sign up or sign in (which returns to the campaign). The list holds every campaign the marketplace holds, Budget full included. T19 still bounds the fields. A closed or ended campaign answers 404 with a link to the open ones. The pages are indexed and in the sitemap, and share the campaign's cover. This adds to PR 8's G1: the landing keeps its own four.
- **P3. The source links open after sign-in.** The public API sends only how many there are, never the URLs. The brief and "Must include" are public text, and the panel says so beside the fields.
- **P4. Ended campaigns are not shown as results yet.** The only one is the demo; revisit when a real campaign has ended.

**Consequence to track.** The data is cached for a minute on the site's server, so a closed campaign can show for up to about a minute longer; a submit is still refused at once. A link typed into the brief is public, whatever P3 says.

### 2026-12-30 addendum — the site says who is paid, and the video leads the hero

**Context.** Google refused `youtube.readonly` on 2026-12-28 under Developer Policies III.F.3 (no compensation to users for viewing, liking or sharing). Its answer to the founder's explanation asks for a new submission and settles nothing. The landing said "Get paid for your views" and nowhere said that viewers are not paid.

**Decision.**
- **W1. The headline sells the work:** "Get paid for your edits" (ms "suntingan", id "hasil edit"). The rate per 1,000 verified views stays on every page that shows it: how the fee is worked out is not hidden.
- **W2. Viewers are never paid, said in words:** a FAQ answer (so the landing's `FAQPage` data too) and section 3 of the Privacy Policy. The Privacy Policy has its own date; the Terms do not change, so `ClipperTerms::VERSION` stays.
- **W3. The launch video is the hero's main attraction** (founder; revises H2 and the 2026-12-04 refine's mascot): no mascot beside it, the wide column on a desktop, between the headline and the text on a phone.

**Consequence to track.** A clipper's fee still follows the view count, and Google may refuse that itself. The fallback is a fixed fee per approved Short on YouTube only; it needs its own decision. The site must be released before the project is submitted again.

### 2026-12-31 addendum — What a search engine gets is always true (revises G3, G4; corrects P2's consequence)

**Context.** The founder asked for every root cause behind PekanClip's search and AI visibility, not a patch. Read from the code and the live pages the same day:
- Campaign 13, closed 2026-12-24, still answered 200 with "Dibuka" and `index, follow` a week later, while the API answered 404. Next's Data Cache stores only a 200, so the 404 never replaced the page cached while the campaign was open. P2's consequence said "about a minute".
- An API with no answer looked like a decision. With nothing cached, every public page became `noindex, nofollow`, the sitemap was empty, `llms.txt` was a 404, and a campaign page was a 200 with an error text. Not seen on production; reproduced against a stub.
- No page linked to `/id` or `/en`: the language menu was buttons, drawn only when open. The landing's first HTML linked to no campaign, nor to `/campaigns`: the browser fetched them. Search engines follow `<a href>` only. `/id` is the one sitemap address Google had not indexed; that this is why is likely, not proven.
- Google showed "pekangame.com" as the site's name. Its guide: without `WebSite` data on a subdomain's home page, the parent domain's name may be used. The landing had none, and its Organization changed address with the language.
- Terms and Privacy carried the landing's description, and no visible text said what PekanClip is.

**Decision.**
- **E1. A public campaign read is kept for the clock minute it was made in.** The minute is part of the request's address, so a closed campaign is a 404, and out of the sitemap, within a minute, whoever visited before. No rule names a campaign.
- **E2. "No such campaign" and "no answer" are different answers.** The first is a 404; the second is a 500 on the campaign pages and the sitemap, and a 503 on `llms.txt`. Google keeps an indexed page through a temporary 5xx. The landing, Terms and Privacy need no campaign and stay up.
- **E3. `noindex` needs a stated reason:** the API saying PekanClip has not launched. The launch is never undone (G3), so silence means indexable.
- **E4. One source for who PekanClip is** (`lib/clip/brand.ts`), read by the metadata, the structured data and `llms.txt`. The landing carries one graph: Organization and WebSite with the same `@id` and address in every language, the other name "Pekan Clip" (what people type, as "Pekan Game" is on the storefront), the logo, and PekanGame's own node as the parent. The FAQ opens with "What is PekanClip?", visible, in the structured data and in `llms.txt`.
- **E5. Every indexed page can be reached by links.** On a public page the language menu is links, present in the HTML while closed; the landing's open campaigns are rendered on the server; the footer links to `/campaigns`. Terms and Privacy have their own descriptions; their text does not change.
- **E6. pekangame.com says what PekanClip is, once, in its own words** (extends G8): a short section on the Malaysian home page, before the FAQ, and a line in its `llms.txt`, on the primary brand after the launch. The footer link stays. Not in the header or on `/about-us`, and not on the Singapore or Philippine pages: clippers live in Malaysia or Indonesia. It states no rate. Its box is the brand colour (`primary`, white text on pekangame.com) with a white button and a clapperboard icon on the accent block, not the white of the cards around it (founder, 2026-12-31).
- **G4 stands corrected:** an open campaign's pages are indexed (P2 already said so).

**Rejected.** A `noindex` for campaign 13: one page's symptom. A purge call from Laravel, as the storefront has (ADR-077): a new secret and job for a page that may be a minute old. `unstable_cache`: Next's guide points away from it. A 200 with an empty campaign from the API: cacheable, but the first visitor after a quiet spell, often a crawler, would still get the old page. "Pekan Clippers" as another name: we never use it. `sameAs`: PekanClip has no profile of its own. `JobPosting` for campaigns: not a job vacancy. Taking `/id` and `/en` off a campaign whose brief is Malay: Google's guide allows `hreflang` when only the frame is translated.

**Checked, no change needed.** Canonicals, `hreflang`, `robots.txt`, the share images, `<html lang>`, redirects. The storefront caches the same way, but an admin save purges its cache at once and its proxy answers 404 from its own list of served pages.

**Consequence to track.** During an API outage the campaign pages show an error rather than an old copy. Google learns the name and the new links only as it crawls again; "pekanclip" being corrected to "pekan clip" also needs people to search for and mention the name. `reseller/tests/clip-public-pages.mjs` holds E1, E2, E3 and E5 in CI on the real build.
