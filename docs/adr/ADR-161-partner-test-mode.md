# ADR-161: Test mode for partners: a test key on the same API, player IDs that choose the outcome, and play money

> **Standing (2026-12-28):** In force. Built on [ADR-160](./ADR-160-sandbox-engine.md); settles its decision 8 and its open points. Build and live status: [`prd.md` §15](../prd.md). The text below is a dated record; a later addendum in this file overrides earlier text, including the **Status** line.

**Status:** Accepted — 2026-12-28 (founder; code-traced over every reader of a key, a webhook endpoint, an idempotency key and a rate limit).

## Context

A partner could only try the API with real money: the first order was real, and a failure, a late answer or a cutoff could not be tried at all. PRD §16 item 151. On production that day, one account had ordered through the API in 60 days (20 orders), so this is for new integrations, not for load.

## Decision

1. **The key decides, nothing else.** A test key (`reseller_api_keys.is_test`, prefix `pgrk_test_`) calls the same URLs with the same bodies. Going live is changing the key. No field or header of a request can turn a live key into a test one or back. A partner has at most two, beside its five live ones.
2. **An answer says it is a test.** The order object and the webhook body carry `is_test`; every response to an accepted test key, an error too, carries `X-Test-Mode: true` (a revoked key, a closed account or a refused IP is turned away before that).
3. **The player ID chooses the outcome** (`TestPlayer`, eight fixed IDs of fifteen digits, valid under every game's ID rule; seven play a scenario, one is refused for too little balance). **Any other player ID is refused.** Otherwise a test key left in a live shop would tell customers "delivered" for nothing. Products, codes and prices are the live catalog at the account's own tier. A failure always refunds itself, as a live one does; `PendingFailedRefunded` was added to the scenarios for that.
4. **The two sides cannot touch each other.** Money: ADR-160's `reseller_test_wallet`. Orders: a test key sees only what a test key placed, a live key only live orders. Idempotency: `orders` has one unique index for both, so a test key is stored as a hash longer than any key a channel accepts. Without this, a key first used in a test would have made the same live order fail.
5. **Its own limits:** 20 orders a minute and 500 a day, 60 reads a minute, for each account. The day limit bounds what the 30-day deletion has to hold.
6. **Its own webhook endpoint and secret** (`reseller_webhooks.is_test`, one of each for an account). With no test endpoint nothing is sent; it never falls back to the live one. Test events run on `reseller-test-webhooks`, which the same worker serves only while no live event waits.
7. **Self-service in the portal,** on the same controllers as the live keys and webhook, mounted a second time under `/test-mode`. The route says which side, and each side answers 404 for the other's key: the test side asks for no emailed code (ADR-159), so it must not be a way round it. **The portal only hands out the key and its webhook**, on a Test tab of the API keys page. Test mode belongs to the API (founder, as Digiflazz does it): no test orders, balance or player list in the portal. So the test balance starts again by itself when it cannot pay for an order.
8. **Who may use it:** every active account, from its first payment. A test key does not wait for the document review (founder), a live key still does. A deactivated or closed account is refused, and closing revokes both kinds. A test key or endpoint does not make an account "set up" in the readiness list.
9. **Our own sandbox stays ours.** The admin sees partners' test orders and can move them on; "Delete all" leaves them, since a partner may be in the middle of a test.

## Rationale

- **Rejected: a separate sandbox host.** A second deployment to keep in step, and a catalog that drifts. Digiflazz, Stripe and others use a key on the same host.
- **Rejected: a Test mode page in the portal** (built first, removed the same day). An order placed in the portal has no integration to test, and the API already answers with the balance and the orders.
- **Rejected: `testing: true` in the request.** One forgotten field sells for nothing, or buys for real.
- **Rejected: "delivered" for any player ID.** Easier to try, but see decision 3.
- **Rejected: one endpoint for live and test events.** A partner's live system would receive orders it does not know, and a staging system could not be connected at all.
- **Rejected: a new column in the orders' unique index.** The hash needs no change to the table every sale is written to.

## Consequence to track

- **Test balance entries are never deleted** (ADR-160 decision 7): at most 1,000 rows a day for an account that uses its whole limit. If one ever does, fold old entries into one.
- **A test player ID on a live key is a normal order.** The live path does not know about them. The docs say so.
- `needs_review` stays there for a partner, as nobody works on it. An admin can settle it in the sandbox.
- **Slow test endpoints can delay a live event** by the one request already running, 15 seconds at most.
