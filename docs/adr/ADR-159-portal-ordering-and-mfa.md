# ADR-159: Ordering in the reseller portal, with an authenticator code on the actions that spend or give access

> **Standing (2026-12-28):** Reserved number: design agreed with the founder, not built; decisions 4 and 5 wait for the founder's yes. The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Proposed, 2026-12-28. Grilled with the founder (four answers) and stress-tested against code and read-only production counts the same day. PRD §16 items 239 and 236. Reopens [ADR-076](./ADR-076-reseller-bot-v2.md) PR-G decision 2 (no ordering in the portal) and the MFA descope of [ADR-059](./ADR-059-reseller-portal.md) and [ADR-019](./ADR-019-second-pass-resilience-security-audit.md).

## Context

Ordering stayed out of the portal while every reseller was made by an admin. Sign-up is self-serve since [ADR-133](./ADR-133-partner-onboarding.md)'s 2026-12-23 addendum, whose decision 3 says a paid applicant can order at once, before the document review that opens API keys. Today only a WhatsApp group linked by an admin makes that true.

**Read from code and production, 2026-12-28:**
- `ResellerOrderPlacementService::placeOrder()` already owns the active check, the tier price, the price ceiling, the replay check, the locked debit and the dispatch. A Failed wallet order is refunded by `app:refund-failed-wallet-orders`, whatever the channel.
- A portal token lives 12 hours (`sanctum.default_token_minutes`) and sits in `sessionStorage`, so each new tab signs in again.
- Impersonation is for affiliates only; an admin cannot act as a reseller.
- `AdminMfa` (ADR-121) is written for `AdminUser` and stores its step-up in a cookie session, which the portal does not have.
- Five resellers are active, each with one portal login. Three of them hold API keys, one has a webhook, two have a WhatsApp group.

## Decisions

**The code (founder, 2026-12-28)**

1. **Needed for:** placing an order, creating an API key, changing a key's IP list, and setting or changing the webhook or its secret. Balance, history, top-up and rebate claims need none. Revoking a key and switching off a webhook need none either: they only reduce access.
2. **Existing resellers get the same rule from the first day.** Existing API keys, webhooks and WhatsApp ordering carry on untouched and never ask for a code.
3. **A lost phone:** one of eight recovery codes. Without one, a super admin resets it (behind the admin's own step-up) after confirming over the reseller's registered WhatsApp number. A password reset never clears it.
4. **How often (corrects the first proposal):** once per sign-in for orders, again after 5 minutes for a key or webhook. The sign-in stays at 12 hours. The founder agreed to "7 days" on a wrong statement that a portal sign-in never expires; 7 days would have made it longer.
5. **Setup needs a code sent to the login email** (found by the stress test). Setup guarded by the password alone would let a stolen password enrol the thief's own phone. The login email also gets a notice of every setup, recovery code use and reset.
6. **One mechanism for resellers and affiliates.** TOTP and recovery codes move out of `AdminMfa` into a shared service both account types use; the step-up is stored against the portal token on the server. Affiliates are switched on second, for withdrawals and bank details.

**Ordering v1**

7. One order at a time: game, package, player ID, a check of the ID, then a confirmation with the name found, the price and the balance after. No bulk order until resellers ask for it.
8. The portal calls `placeOrder()` with `PlacedVia::ResellerPortal`. The browser sends the product code and the price it showed as `maxPriceSen`, never a price to charge. A higher price is refused and shown again.
9. The confirmation screen holds one idempotency key and sends the payload hash, so a double click or a retry after a lost reply returns the same order.
10. The same package and ID within 10 minutes, on any channel, shows a warning that can be accepted. It is not a block: buying twice is normal.
11. The ID check uses the bot's rules: an invalid ID or wrong region is refused, a provider outage lets the order through. The bot's private method becomes one shared service first, in its own PR, with no change of behaviour.
12. The server enforces the code and the account state on every order. The screen only explains.
13. A reseller with a webhook also receives events for portal orders, as it does for bot orders. The partner docs will say so, since its system will not know those order numbers.
14. Every reader of `placed_via` gains the new channel in the same PR: Reports, the dashboard, the report assistant's description and the MCP tool.

**Telling existing resellers**

15. The portal shows a banner until the code is set up, naming what needs it. An email goes to each active login. Resellers with a linked WhatsApp group also get one message there. Text and recipients are approved by the founder before sending.
16. The API sends no notice: nothing in it changes. The partner docs get the new text on release.

## Stress test

| Attack or failure | Answer |
| --- | --- |
| Stolen password, no code set up | Decision 5: the thief also needs the mailbox |
| Stolen password and mailbox, code set up | A password reset does not clear the code |
| Stolen password and mailbox, no code set up | **Accepted:** setup would succeed. The notice and the banner push early setup |
| Someone at an unlocked, verified computer | **Accepted** for orders until sign-out or 12 hours; a new key still asks again |
| Many wrong codes | The account lockout already used for passwords |
| One code used in two tabs at once | The accepted time step is written under a row lock |
| Two portal orders at once, or portal and bot | The wallet lock in `placeOrder()`; to be proven on MySQL in separate processes |
| Price rises between screen and click | Decision 8 |
| Reseller deactivated while ordering | The active flag is read again under the wallet lock (ADR-142) |
| Supplier fails | The existing automatic refund |

## Build order

1. Shared ID check and shared TOTP service: two refactors, no behaviour change.
2. The code for resellers: setup, the API key and webhook gates, recovery, admin reset, banner.
3. Ordering, off until the founder has placed a real first order.
4. The code for affiliates.
