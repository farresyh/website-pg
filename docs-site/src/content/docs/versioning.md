---
title: Versioning & changelog
description: The API's versioning policy and a dated log of changes.
---

## Policy

The API version is the **`/v1`** in the path.

**Additive, backward-compatible changes ship without a version bump.** That
includes:

- new endpoints,
- new optional request fields,
- new fields in a response object,
- new `error` codes,
- new `delivery_status` values and new webhook event types.

Write your integration to tolerate these — ignore response fields you do not
recognise, treat an unknown `error` code by its HTTP status, and treat an
unknown `delivery_status` or webhook event as "fetch the order and check".

**A breaking change means a new version, `/v2`.** When that happens:

- `/v1` keeps working for **at least 6 months** after `/v2` is generally
  available,
- `/v1` responses carry a `Sunset` header with the retirement date,
- this page gets a deprecation notice with the migration guide.

The version number on this documentation (shown in the API Reference) is the
**docs revision**, not the API version.

## Changelog

### 2026-12 — v1.8.1

Documentation only; the API and the webhook did not change.

- The examples use `MLMY-70`, a product code that is in the catalogue.

### 2026-12 — v1.8.0

Test mode, and one new response field; nothing removed or renamed.

- A **test key** (`pgrk_test_`) works on the same API without charging or
  delivering anything. The `player_id` chooses the result
  ([Testing](/testing/)). Create one in the portal under **API Keys → Test**.
- The `Order` object (responses and the webhook body) has `is_test`. It is
  `false` for every order made with a live key.
- Every response to an accepted test key has the header `X-Test-Mode: true`.

### 2026-12 — v1.7.1

Documentation only; the API and the webhook did not change.

- Orders can now also be placed in the partner portal, under **New order**
  ([Getting access](/introduction/#request-access)). They use the same Purchase
  Balance and price, appear in `GET /v1/orders`, and send your webhook the same
  events as any other order ([Webhooks](/webhooks/#setup)).

### 2026-11 — v1.7.0

New response fields; nothing removed or renamed.

- `GET /v1/catalog`: each package has `available_at`, `null` or the time
  (UTC) a scheduled supplier cutoff on it ends. The package can still be
  ordered; its delivery may wait until then.
- The `Order` object (responses and the webhook body) has `held_until`: while
  a paid order waits for a supplier's scheduled cutoff to end, it stays
  `not_started` and `held_until` says until when (UTC). Delivery then starts
  on its own; no webhook is sent for the wait.
- An order can return to `not_started` once, without a webhook, when its
  first seller is unavailable and PekanGame sends the same product through
  another. The price you were charged does not change
  ([Your first order](/first-order/#order-status-values)).

### 2026-11 — v1.6.2

The `error` code is unchanged; only its `message` is new.

- An account with no order and no added balance for a set number of days
  (7 by default) is warned by email and in its WhatsApp group, then
  deactivated until PekanGame reactivates it. Every call then answers
  `403 RESELLER_INACTIVE`, and the `message` says why and how to ask for
  reactivation ([Errors](/errors/)). The Purchase Balance is kept.

### 2026-11 — v1.6.1

Documentation only; the API and the webhook did not change.

- The OpenAPI spec now gives the order responses their real type: one shared
  `Order` schema with the `delivery_status` and `payment_status` values and
  `date-time` formats. Before, `POST /v1/orders` was typed as a string.
- The spec now lists the response headers (`X-RateLimit-Limit`,
  `X-RateLimit-Remaining`, `Retry-After`, `Idempotent-Replayed`) and example
  request values. The spec is linked from [Introduction](/introduction/).
- Example order numbers now have the real length (`PG-` and 12 characters).
  Treat `order_number` as an opaque string.
- New guidance: what to do while an order is `needs_review`
  ([Your first order](/first-order/#order-status-values)), why two keys make
  two orders, and a timeout for `POST /v1/orders`
  ([Idempotency & retries](/idempotency/)).
- "Test credentials" were never available; the docs no longer suggest them.
- Adding balance is described from the partner portal only.

### 2026-11 — v1.6.0

- A `failed` order is now refunded to your Purchase Balance **automatically**,
  usually within a minute, followed by its `order.refunded` webhook. Before,
  each refund waited for PekanGame to decide on a retry. A refunded order is
  never re-attempted, so `failed` is final. See [Refunds](/wallet/#refunds),
  including the one exception.
- `partially_delivered` is unchanged: PekanGame decides whether to re-attempt
  the rest before refunding the undelivered share.
- The response shapes and webhook events are unchanged.

### 2026-10 — v1.5.0

- Rate limits are now **per account**, not per API key, in two buckets:
  orders (`POST /v1/orders`, 60 per minute) and reads (every `GET`, 120 per
  minute). All your keys share them, and polling no longer uses up the
  capacity you need to place orders. See [Rate limits](/rate-limits/).
- The response shape and the `429 RATE_LIMITED` error are unchanged.

### 2026-10 — v1.4.0

- `POST /v1/orders` accepts an optional `max_price_sen`. If your current
  price is above it, the order is refused with the new
  `422 PRICE_CHANGED` (`details.current_price_sen`) and nothing is charged.
  Omitting it keeps the old behaviour. See
  [Your first order](/first-order/#prices-change--send-max_price_sen).
- `details` on an error is now documented as code-specific; see
  [Errors](/errors/).

### 2026-10 — v1.3.0

- `GET /v1/catalog`: `checkout_input` gains `player_id_format` (`numeric` or
  `text`).
- `POST /v1/orders` now checks each game's full input contract (see
  [Your first order](/first-order/)). **Input that used to be accepted can now
  be rejected** with `422 VALIDATION_FAILED`: a `server_id` on a game whose
  `checkout_input.field` is `null`, a non-digit `player_id` on a `numeric`
  game, a non-digit Server ID, a value with spaces, or one over 64
  characters. Before, such an order was charged and then failed at the
  supplier. The response shape and error code are unchanged.

### 2026-10 — v1.2.0

- New final `delivery_status`: `partially_delivered` — part of an order was
  delivered and the rest failed. The undelivered share is refunded to the
  Purchase Balance as a separate action; `wallet_refund.amount_sen` shows how much.
- New webhook event `order.partially_delivered`. `order.refunded` now also
  covers a partially delivered order, for the undelivered share only.
- The additive-change list above now names new status values and new webhook
  events.

### 2026-09 — v1.1.0

- Order responses (create/replay, get, and list) and delivery webhooks now
  include `wallet_refunded` and `wallet_refund` (amount in sen and refund time).
  These are additive fields; the API path remains `/v1`.
- Clarified that `delivery_status: failed` does not itself mean a Purchase Balance refund
  has occurred. `order.refunded` announces the separate Purchase Balance credit.

### 2026-09 — v1.0.0

Initial public documentation of the `/v1` API.

- `GET /v1/balance`, `GET /v1/catalog`, `POST /v1/orders`,
  `GET /v1/orders/{order_number}`.
- `GET /v1/orders` — cursor-paginated order history with `?status=` and
  `?created_after=` filters.
- Delivery webhook — `order.delivered` / `order.failed` / `order.refunded`,
  signed `X-Hub-Signature-256`.
- Stable `error` codes on every 4xx; `422` carries `details`.
- Idempotency: a replay returns the original order with HTTP 200 and
  `Idempotent-Replayed: true`; a key reused with a different payload is a
  `409`.
- `price_sen` is an integer (sen) everywhere.
- Optional per-key IP allowlist.
