# ADR-148: Campaign clippers — clippers clip a KOL campaign's content and are paid per 1,000 verified views, from a clip budget on the campaign

> **Standing (2026-11-24):** In force as a proposal only (Status: Proposed); nothing here is decided for build. Would extend [ADR-118](./ADR-118-marketing-campaigns.md) (a clip budget as the campaign's third component), [ADR-002](./ADR-002-ledger-based-balance-not-a-mutable-column.md) (a `clipper` ledger owner), [ADR-132](./ADR-132-affiliate-monthly-auto-payout.md) (the monthly payout ticket), [ADR-072](./ADR-072-reseller-system-split.md) and [ADR-133](./ADR-133-partner-onboarding.md) (a third account type and a third host of the partner portal), and [ADR-083](./ADR-083-internal-accounting-financial-reconciliation.md) (its own expense lines). Grilled 2026-11-24; needs the money code-trace pass and TikTok's written answer before Accepted.

**Status:** Proposed, 2026-11-24. PRD §16 item 203 (group E). Researched with the founder in Malay on 2026-11-24 (R1–R6, below). Decisions 1–16 are the founder's, from the research. Decisions 17–44 were Claude's draft, grilled with the founder in five rounds the same day and settled. Still open before Accepted: TikTok's written answer and the money code-trace pass (gates below).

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
- Partner portal (`reseller/`): `affiliate_users` with polymorphic owner (`AccountOwnerType`: affiliate | reseller, 14 files), Sanctum bearer, MFA (ADR-131), `EnsureAccountType` on every endpoint; `proxy.ts` splits hosts (portal vs `onboarding.`, ADR-133).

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
14. **Minimum compliance, simple procedures** as long as nothing crucial is breached: clipper Terms and Privacy pages; bank details encrypted and admin-only (the affiliate pattern); no DPO now.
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

### Gates before Accepted and before build

- **TikTok support's written answer** on III.3(c) commercial consent and on Malaysian and Indonesian users. A "no" stops the TikTok half; YouTube alone may not be worth it.
- The money code-trace pass (AGENTS.md), one fork per layer: ledger and payout; accounting readers (the three campaign-tag readers, month close, Monthly Accounting Summary, scenario builder); portal and admin readers of `LedgerOwnerType` and `AccountOwnerType`.
- Before the first payout (not the build): decision 15's accountant answers.

## Rationale

- **A campaign component, not a platform:** we are the only brand, the KOL relationship and its accounting home already exist, and the clip cost is an advertising cost of the same campaign.
- **OAuth as ownership:** TikTok can only show views to the video's owner, so the connection that gives us the count also proves the clip is theirs; no bio-code step, no scraper.
- **Ledger, not a table of earnings:** ADR-002 makes every balance ledger-only; the payout, the clawback and the cut-off already work for affiliates on the same seams.
- **Accrual from credits:** the credit is the moment we owe the money, so it is the expense; payouts are only cash, like a KOL fee paid in the next month.
- **System review first:** the view count is already verified by the platform's API; only content (the disclosure label, the brief) needs a person, and that risk grows with reach, so review is targeted at new clippers, big earners, flags and a sample.
- **Monthly payout:** one cycle with the KOL fees, fewer transfers, and TT fees that make small foreign payouts uneconomic anyway.

## Consequence to track

- A new `LedgerOwnerType` and `AccountOwnerType` case touches every `match` over them (36 and 14 files): the code trace lists each.
- TikTok's app review is on the critical path: build the connect and submit flow in Sandbox first, record the demo, then submit (days to 2 weeks, not guaranteed).
- `view_count` freshness is undocumented; a 12-hour job may lag. Tracking cost: about 2 TikTok calls per clipper per run.
- The budget lock serialises credits per campaign; fine at today's scale (one row per campaign; revisit if a campaign ever has thousands of active clips).
- Unreviewed small clips can carry a missing TikTok disclosure label; accepted by the founder as a reach-weighted risk (decision 30). Review the sample rate after the first month.
- PDPA's "systematic monitoring" DPO trigger and Indonesia's PP 33/2026 (2027-01-16): revisit if the clipper base grows past a few hundred.
