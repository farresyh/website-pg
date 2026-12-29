# ADR-159: Ordering in the reseller portal, with an emailed code on the actions that spend or give access

> **Standing (2026-12-29):** In force; the 2026-12-29 addendum covers affiliates (step 5). Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted, 2026-12-28. Grilled with the founder in three rounds and stress-tested against code and read-only production counts the same day. PRD §16 items 239 and 236. Reopens [ADR-076](./ADR-076-reseller-bot-v2.md) PR-G decision 2 (no ordering in the portal) and the MFA descope of [ADR-059](./ADR-059-reseller-portal.md) and [ADR-019](./ADR-019-second-pass-resilience-security-audit.md). A first draft of this file proposed an authenticator app and a 12-hour sign-in; the founder chose an emailed code and a two-day sign-in, and nothing of the draft was built.

## Context

Ordering stayed out of the portal while every reseller was made by an admin. Sign-up is self-serve since [ADR-133](./ADR-133-partner-onboarding.md)'s 2026-12-23 addendum, whose decision 3 says a paid applicant can order at once, before the document review that opens API keys. Today only a WhatsApp group linked by an admin makes that true.

**Read from code and production, 2026-12-28:**
- `ResellerOrderPlacementService::placeOrder()` already owns the active check, the tier price, the price ceiling, the replay check, the locked debit and the dispatch. A Failed wallet order is refunded by `app:refund-failed-wallet-orders`, whatever the channel.
- A portal token lives 12 hours and sits in `sessionStorage`, so each new tab signs in again.
- The Digiflazz panel, the founder's model, keeps a sign-in for 48 hours and renews it on every page (ADR-146 2026-11-28 addendum).
- Impersonation is for affiliates only; an admin cannot act as a reseller.
- Five resellers are active, each with one portal login.

## Decisions

**Signing in (resellers; an affiliate keeps today's 12 hours until step 5)**

1. A sign-in ends after 2 days without use and at most 30 days after it began. Every tab shares it. The server judges both limits.
2. The token goes to the browser in an `HttpOnly`, host-only, `SameSite=Lax` cookie that page scripts cannot read. The API accepts it only from the portal's origin with an `X-Portal` header, which another site cannot send. It stays an ordinary Sanctum token, so a password reset, a deactivation and a sign-out end it exactly as today. A longer token in `localStorage` was rejected for the reason ADR-121 gives.

**The emailed code**

3. **Ordering:** once per sign-in, at the first order. **An API key** (create, change its IP list) **and the webhook** (set, change, new secret): every time. Balance, history, top-up and rebate claims need none. Neither does revoking a key or removing a webhook: they only reduce access.
4. The code has 6 digits, lasts 10 minutes, allows 5 guesses and works once, for the sign-in that asked for it. At most 5 are sent per login per hour. The rules live in one class, `OneTimeCode`, shared with Membership.
5. A code that was accepted for a key or webhook is spent when the change succeeds, not when the form is refused, so a typing error does not cost another email.
6. Existing API keys, webhooks and WhatsApp ordering carry on untouched. Every reseller is covered from the first day, with nothing to set up.
7. An authenticator app stays possible later as another way to answer the same check. It is not built now.

**After a password reset**

8. Portal ordering, new or changed API keys and webhook changes wait 24 hours. The first password of a new account does not start the wait. A super admin can end it early after confirming over the reseller's registered WhatsApp number.
9. The login email, the business's contact email when it differs, and the admins are told of the reset.

**Ordering v1**

10. One order at a time: game, package, player ID, a check of the ID, then a confirmation with the name found, the price and the balance after. No bulk order until resellers ask for it.
11. The portal calls `placeOrder()` with `PlacedVia::ResellerPortal`. The browser sends the product code and the price it showed as `maxPriceSen`, never a price to charge. A higher price is refused and shown again.
12. The confirmation holds one idempotency key and sends the payload hash, so a double click or a retry after a lost reply returns the same order.
13. The same package and ID within 10 minutes, on any channel, shows a warning that can be accepted. It is not a block: buying twice is normal.
14. The ID check is the bot's (`ResellerPlayerCheck`): an invalid ID or wrong region is refused, a provider outage lets the order through.
15. A reseller with a webhook also receives events for portal orders, as it does for bot orders. The partner docs say so, since its system will not know those order numbers.
16. Every reader of `placed_via` gains the new channel in the same PR.
17. Ordering starts closed. It opens for one chosen reseller, then for all, from the admin.

**Telling existing resellers**

18. The portal announces it, and an email goes to each active login. Resellers with a linked WhatsApp group also get one message there. The founder approves text and recipients before anything is sent. The API sends no notice: nothing in it changes.

## Stress test

| Question | Answer |
| --- | --- |
| Stolen password | The code is in the mailbox, not in the password |
| Stolen mailbox | A reset starts the 24-hour wait, tells the admins and signs the owner out. **Accepted:** a thief with both the password and the mailbox is not stopped |
| A script injected into the portal page | It cannot read the token and take it elsewhere. **Accepted:** it can act while the page is open |
| Another site, or an affiliate's own domain, posting to the API | `SameSite=Lax`, the required header, and credentials allowed for the portal's origin only |
| An unlocked shop computer | **Accepted** for orders until sign-out or the limits in decision 1. A key or webhook still asks |
| An open tab nobody uses | Its background refresh counts as use; the 30-day limit ends it |
| Emails do not arrive | Plunk, then Resend. The bot and existing API keys still order |
| Someone asks for codes again and again | The hourly limit is per login, not per browser |
| Two portal orders at once, or portal and bot | The wallet lock in `placeOrder()`, proven on MySQL in separate processes before release |
| Price rises between screen and click | Decision 11 |
| Reseller deactivated while ordering | The active flag is read again under the wallet lock (ADR-142) |
| Supplier fails | The existing automatic refund |
| Many more resellers | One indexed token read per request, as today. The expiry is written at most once an hour per sign-in |

**Kept out of the design on purpose:** a second order service, a second ID check, a second code implementation and a second session system. Each would have been faster to add and would drift later.

## Build order

1. Shared code and shared ID check: two refactors, no behaviour change.
2. The sign-in, the code, the 24-hour wait, and the API key and webhook gates.
3. Ordering, closed.
4. The founder's first real order, the notices, then open for all.
5. Affiliates: the same sign-in and code, for withdrawals and bank details.

## Addendum, 2026-12-28 (step 3, as built)

- **What counts as the same order again (decision 13):** the same product, not the same supplier package, for the same player ID and server. A failed order does not count: it is refunded, and ordering again is right.
- **The ID check runs on the server for every order (decision 14).** An ID that passed in the last 30 minutes, the storefront's window, is not sent to the provider again.
- **A retry is answered before anything else is judged (decision 12):** it returns its order even if the package was withdrawn or ordering was closed in between.
- **The switch (decision 17)** is `resellers.portal_ordering_pilot` for one reseller and `platform_settings.portal_ordering_open` for all, both behind the admin's MFA code. A portal that is open counts as an order channel in the reseller's setup checklist.

### 2026-12-28 addendum — the founder tells the resellers in person

Replaces decision 18. There are five resellers, so the founder messages each one on WhatsApp after ordering opens. No portal announcement, email or group message is built or sent. The partner docs say that the portal takes orders.

### 2026-12-29 addendum — step 5: affiliates

**Context.** Step 5 said "withdrawals and bank details". An affiliate cannot ask for a withdrawal: the platform opens the payout ticket on the 1st and copies the saved bank details ([ADR-132](./ADR-132-affiliate-monthly-auto-payout.md)). So the bank details are the one place where a stolen login moves money.

**Decision (founder, 2026-12-29).**
1. **Sign-in:** decisions 1 and 2 apply to affiliates unchanged. A bearer sign-in opened before the change works until its 12 hours end, and it needs the code too.
2. **The code covers the payout bank details only,** every time, like an API key. Contact name and phone, prices, the store's look and domains need none.
3. **The bank details have their own form and route,** `PUT /api/affiliate/profile/bank`. The contact route refuses the three bank fields instead of ignoring them, so an old open page says to reload and nothing looks saved when it was not.
4. **After a password reset, bank changes wait 24 hours** (decisions 8 and 9). A super admin can end the wait on the affiliate's Manage dialog, behind MFA step-up.
5. **An admin impersonating the login cannot change the bank details or ask for a code,** whatever the reason. The refusal comes before the code, so impersonating never emails the affiliate one. This narrows RES-4 ([ADR-058](./ADR-058-reseller-authentication-admin-reseller.md)).

**Accepted.** A thief with both the password and the mailbox can change the bank details after the wait. The affiliate's logins, its contact email and the admins are told of the reset and of the change, and the Withdrawals page flags a ticket whose details differ from the last approved payout.

**Kept.** `affiliate_bank_changes.impersonation_session_id` stays, and the service still records it, in case another route ever reaches that writer.
