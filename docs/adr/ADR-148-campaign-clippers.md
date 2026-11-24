# ADR-148: Campaign clippers — clippers clip a KOL campaign's content and are paid per 1,000 verified views, from a clip budget on the campaign

> **Standing (2026-11-24):** In force as a proposal only (Status: Proposed); nothing here is decided for build. Would extend [ADR-118](./ADR-118-marketing-campaigns.md) (a clip budget as the campaign's third component), [ADR-002](./ADR-002-ledger-based-balance-not-a-mutable-column.md) (a `clipper` ledger owner), [ADR-132](./ADR-132-affiliate-monthly-auto-payout.md) (the monthly payout ticket), [ADR-072](./ADR-072-reseller-system-split.md) and [ADR-133](./ADR-133-partner-onboarding.md) (a third account type and a third host of the partner portal), and [ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) (its own expense lines). Needs the grill, a money code-trace pass and three outside answers (below) before Accepted.

**Status:** Proposed, 2026-11-24. PRD §16 item 203 (group E). Researched with the founder in Malay on 2026-11-24 (R1–R6, below). Decisions 1–16 are the founder's. Decisions 17–40 are Claude's draft and are open for the grill.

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
- **Three readers treat every campaign-tagged Envelope expense as KOL fee cash:** `CampaignFeeSchedule::paidThroughSen()` (the KOL's prepaid/accrued balance), `MonthlyAccountingSummaryService::kolFeeLines()` (`kol_fees_paid_sen`) and `envelopeExpensesByCategory()` (which leaves them out of the category lines). A clipper payout tagged with the campaign would show as a KOL fee paid. See decision 33.
- `LedgerService` (ADR-002): append-only `ledger_entries`; `LedgerOwnerType` is platform | affiliate | reseller_wallet (36 files use it); `credit()` takes an `idempotency_key`, `dedupe_key` is the DB backstop; `withdraw()` debits under a `ledger_accounts` row lock.
- `withdrawals`: polymorphic `owner_type`/`owner_id`, `payout_period` unique per owner (ADR-132), Malaysian bank snapshot (`bank_name`, `bank_account_no`, `bank_account_holder`), Pending → Approved (debit) → Completed / Rejected, maker-checker. `AffiliateBankDetailsService` + `affiliate_bank_changes` audit bank changes.
- Partner portal (`reseller/`): `affiliate_users` with polymorphic owner (`AccountOwnerType`: affiliate | reseller, 14 files), Sanctum bearer, MFA (ADR-131), `EnsureAccountType` on every endpoint; `proxy.ts` splits hosts (portal vs `onboarding.`, ADR-133).

## Decision

### Founder decisions (2026-11-24)

1. **A clip budget is part of a Campaign** (ADR-118), next to its KOL fee and promo codes. Not a separate platform.
2. **No promo code per clipper.** A clipper only clips and earns per verified view. Sales attribution stays per KOL code (a clip may show the KOL's own code).
3. **Official APIs only, no scraper.** TikTok through Login Kit + Display API; YouTube through the Data API.
4. **Budget per campaign, set in the panel**; default RM200 a month. RM0 means the campaign takes no clips.
5. **Rate per campaign, set in the panel**; default RM2 per 1,000 verified views, allowed RM1–RM5. No platform fee: the clipper gets the whole rate.
6. **Platforms at launch: TikTok and YouTube Shorts.** Instagram later.
7. **Open sign-up, 18 and over.**
8. **Clippers from outside Malaysia are welcome**, Indonesians especially. Earnings are in RM.
9. **Foreign payouts by Telegraphic Transfer (TT) from our Malaysian bank.** No third-party payout service. A foreign clipper's profile holds bank name, SWIFT/BIC, account number, holder name and bank country (address if the bank asks).
10. **Disclosure: TikTok's "Disclose commercial content" toggle is required** ("Let others know this post promotes a brand or business"). No in-video "Ad" text and no "#iklan" are required. YouTube Shorts: its "paid promotion" checkbox, the same rule.
11. **The API cannot see the toggle**, so it is enforced by: a required self-declaration at submit; the admin checking the public "Promotional content" / "Paid partnership" label at QA and rejecting until it is on; the Terms (turning it off later can reverse earnings) and spot checks after approval.
12. **QA evidence per approved clip:** the reviewing admin, the time, a "disclosure label seen" flag, an optional screenshot, and the clipper's timestamped self-declaration.
13. **The KOL's written OK** (WhatsApp or email, kept) before a campaign opens for clips.
14. **Minimum compliance, simple procedures** as long as nothing crucial is breached: clipper Terms and Privacy pages; bank details encrypted and admin-only (the affiliate pattern); no DPO now.
15. **Before the first clipper payout, not before the build:** the founder asks the accountant (question list drafted when the build starts) about the e-Invoice exemption and related companies, s.107D, s.109B on payments to non-residents, and the DPO.
16. **Languages: Malay, Indonesian and English**, for the clipper site and its Terms. The clipper's profile has a country, and the payout details follow the country.

### Draft decisions (Claude, open for the grill)

**Accounts and site**

17. **A clipper is a third account type** on the partner portal: `AccountOwnerType::Clipper`, a `clippers` table (display name, country, language, phone, date of birth for the 18+ check, status), a login row in `affiliate_users`, the same guard and `EnsureAccountType`. Email + password with email verification; MFA optional. Google sign-in is left out of v1 (one more OAuth app for a login that a connected TikTok account already gives us).
18. **A third host, `clippers.pekangame.com`**, served by the `reseller/` app (the ADR-133 pattern in `proxy.ts`). It carries a public campaign list, Terms and Privacy visible without a menu (TikTok's review rule), and the clipper dashboard. `.com` because it is the brand domain the multi-region plan grows on (open: the founder's call).
19. **Sign-up is a short profile, then a recorded acceptance** of the clip rules (one row with the version and time, like `reseller_rebate_terms_acceptances`), with consent to processing outside the clipper's country (R6).
20. **One clipper account per person**, checked by email, phone and the connected platform account (a TikTok `open_id` or a YouTube channel can belong to only one clipper, ever). Several platform accounts per clipper are allowed (open: how many).

**Connected accounts**

21. **TikTok: connected through Login Kit** with scopes `user.info.basic`, `user.info.profile` and `video.list`. Tokens are stored encrypted. Every refresh stores the new refresh token in the same transaction as the use (it rotates; losing it forces a reconnect). A clipper whose refresh fails is asked to reconnect; their clips stop tracking until they do, and nothing earned is lost.
22. **YouTube: a code in the channel description**, read with our API key, proves the channel once; then every submitted video's `snippet.channelId` must equal it. No Google OAuth in v1. (To confirm at build: `channels.list` returns `snippet.description` with an API key.)

**Campaign clip terms**

23. **Clip terms on the campaign**, edited on its admin page: monthly budget (sen), rate (sen per 1,000 views, RM1–RM5 enforced server-side), platforms, brief (rich text), source footage links, one required hashtag, open/closed. A clip is accepted only while the campaign is running (ADR-118's end rules) and its terms are open.
24. **The rate is frozen on the clip at approval.** A later rate change applies to clips approved after it, never to clips already earning.
25. **Budget is per Malaysia calendar month**, like the KOL fee. Views gained in a month are paid from that month's budget; unused budget does not roll over. (Open: per month or per campaign total.)

**Submission and QA**

26. **Submit = a public post URL**, resolved to the platform's video ID. Rejected at once: a video not owned by one of the clipper's connected accounts (TikTok `video/query` with the clipper's token; YouTube `channelId`), a video ID already submitted by anyone (unique on platform + video ID, rejected clips included), a missing required hashtag, a closed campaign, the disclosure self-declaration not ticked.
27. **QA by an admin** against the brief: approve (with decision 12's evidence) or reject with a reason. A rejected video can never be resubmitted; the clipper posts a new edit.
28. **Views before approval count** (Clippers Farm's rule): a clip earns from zero views, so views gained while it waited for QA are paid, within the budget. (Open: earn from zero, or from the count at approval.)

**Tracking**

29. **A snapshot job every 12 hours** (TikTok's own guidance), on a background lane, `CRITICAL` in `TaskSchedule`: TikTok via each clipper's token, 20 video IDs per call; YouTube via the API key, 50 IDs per call. Each snapshot row keeps the time, view count, like/comment/share counts and the caption check.
30. **Counted views = the highest verified count so far.** A lower count never takes money back; a drop of more than 10% is flagged for the admin.
31. **Tracking window: 30 days from approval** (open: Clippers Farm uses 14 days from posting). After it, the clip's count is final.
32. **Re-checked on every snapshot:** the video is still on a connected account (author), still public, and still carries the hashtag. A failure on two snapshots in a row stops the clip (status "unavailable") and reverses what it earned in the open month (decision 36); the admin can restore it. A spike (views up more than a set multiple in 12 hours with a like-to-view ratio below a set floor; both panel settings) holds the clip: no new credit until an admin clears it.

**Money**

33. **Earned money is a ledger balance:** a new `LedgerOwnerType::Clipper` (`('clipper', clippers.id)`), a liability we owe. Each snapshot that raises counted views credits `floor(new views × rate ÷ 1000)` in sen, with the remainder carried on the clip (so rounding never loses or invents a sen), idempotent on `(clip, snapshot)`. The credit is written under a lock on the campaign's month budget row and never exceeds the budget left; once the budget is spent, further views earn nothing that month and the clip shows "budget full".
34. **The expense is the credits, in the month they are written** (accrual, like a KOL fee in its month of service): Advertising expense of the campaign. The Monthly Accounting Summary gets clip lines like `kolFeeLines()`: accrued (credits net of reversals in the month), paid (payouts in the month), payable (the clipper ledger balance at month end). Like KOL fees, never in `operatingProfit()` or the allocation.
35. **Payout cash is an Envelope Advertising expense linked to the withdrawal, never tagged with the campaign** (`budget_envelope_postings.withdrawal_id`, new). The three readers above keep reading `campaign_id` as KOL cash only, and `envelopeExpensesByCategory()` leaves out the withdrawal-linked postings too (they are clip lines, not category lines). One payout to one clipper covers clips of several campaigns, which is why the link is the withdrawal and not the campaign.
36. **Reversal is a negative ledger entry dated now**, never an edit of an earlier month. A reversal after the money was paid makes the clipper's balance negative; future credits offset it (Clippers Farm's clawback). A closed month is never touched; the reversal lands in the open month.
37. **Payout: the ADR-132 monthly ticket**, opened on the 1st by the same kind of daily command, `withdrawals.owner_type = clipper`, `payout_period` unique, amount = `min(balance at cut-off, current balance)`, transferred 1st–7th with the KOL fees. Minimum RM50 for a Malaysian bank, RM200 for a foreign TT (open: real TT fees for the founder's bank); below it the balance waits.
38. **Foreign payee fields** on the clipper (encrypted, admin-only, changes audited like `affiliate_bank_changes`) and snapshotted on the withdrawal: SWIFT/BIC and bank country added as nullable columns. TT fees are ours (the clipper gets the full amount: open) and are recorded as a separate Envelope bank-charge expense, not netted from the payout.

**Data**

39. **What we keep:** snapshots as payout evidence, with the clipper's consent, for as long as tax records need them; raw platform statistics older than 30 days are deleted except the counted figure on each clip and its credits (YouTube's 30-day rule, TikTok III.3(h)). On account deletion, a clipper's platform tokens and raw data go at once; payout and fraud records stay (as Clippers Farm and our affiliate records do).
40. **Admin surfaces** in the PrimeReact kit on the `/orders` pattern: a clip terms card on the campaign page; a QA queue; clips per campaign with views, credits, flags; a clipper list with status; the payout worklist reusing ADR-132's page.

### Gates before Accepted and before build

- **TikTok support's written answer** on III.3(c) commercial consent and on Malaysian and Indonesian users. A "no" stops the TikTok half; YouTube alone may not be worth it.
- The grill on decisions 17–40 and the open points marked in them.
- The money code-trace pass (AGENTS.md), one fork per layer: ledger and payout; accounting readers (the three campaign-tag readers, month close, Monthly Accounting Summary, scenario builder); portal and admin readers of `LedgerOwnerType` and `AccountOwnerType`.
- Before the first payout (not the build): decision 15's accountant answers.

## Rationale

- **A campaign component, not a platform:** we are the only brand, the KOL relationship and its accounting home already exist, and the clip cost is an advertising cost of the same campaign.
- **OAuth as ownership:** TikTok can only show views to the video's owner, so the connection that gives us the count also proves the clip is theirs; no bio-code step, no scraper.
- **Ledger, not a table of earnings:** ADR-002 makes every balance ledger-only; the payout, the clawback and the cut-off already work for affiliates on the same seams.
- **Accrual from credits:** the credit is the moment we owe the money, so it is the expense; payouts are only cash, like a KOL fee paid in the next month.
- **Monthly payout:** one cycle with the KOL fees, fewer transfers, and TT fees that make small foreign payouts uneconomic anyway.

## Consequence to track

- A new `LedgerOwnerType` and `AccountOwnerType` case touches every `match` over them (36 and 14 files): the code trace lists each.
- TikTok's app review is on the critical path: build the connect and submit flow in Sandbox first, record the demo, then submit (days to 2 weeks, not guaranteed).
- `view_count` freshness is undocumented; a 12-hour job may lag. Tracking cost: about 2 TikTok calls per clipper per run.
- The budget lock serialises credits per campaign month; fine at today's scale (`ponytail:` one row per campaign month; shard if a campaign ever has thousands of active clips).
- PDPA's "systematic monitoring" DPO trigger and Indonesia's PP 33/2026 (2027-01-16): revisit if the clipper base grows past a few hundred.
