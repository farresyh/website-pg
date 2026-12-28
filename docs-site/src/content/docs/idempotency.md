---
title: Idempotency & retries
description: How idempotency_key prevents duplicate orders, and how to retry safely.
---

`POST /v1/orders` requires an `idempotency_key`. It is the mechanism that stops
a network retry from charging your Purchase Balance twice.

## The rule

**Generate one fresh UUID per logical order.** Reuse the *same* key for every
retry of *that* order; never reuse a key for a different order.

```json
{
  "product_code": "MLMY-86",
  "player_id": "123456789",
  "idempotency_key": "8f2b8c4e-1d3a-4a9c-9b1e-2f6a7c0d5e11"
}
```

The key must be 8–100 characters. A UUID v4 is the recommended form.

## What each outcome looks like

| You send | You get back |
| --- | --- |
| A **new** key | **HTTP 201** + the newly-created order. Purchase Balance charged once. |
| The **same** key **and the same** `product_code` / `player_id` / `server_id` | **HTTP 200** + the **original** order, plus a header `Idempotent-Replayed: true`. Purchase Balance **not** charged again. |
| The **same** key but a **different** payload | **HTTP 409 `IDEMPOTENCY_KEY_CONFLICT`**. Nothing happens. Use a fresh key. |

The 200-with-`Idempotent-Replayed` response is how a safe retry looks: you get
the real order, and you can tell it was a replay.

`max_price_sen` is **not** part of the payload compared above. It guards a new
charge only:

- An order refused with `422 PRICE_CHANGED` was never created, so you may retry
  with the **same** key and a higher `max_price_sen`.
- A replay of an order that already went through returns that original order,
  whatever `max_price_sen` the replay carries. Nothing is charged again.

## How to retry

If a `POST /v1/orders` call times out or returns a `5xx`, **retry it with the
exact same body, including the same `idempotency_key`.** One of three things is
true:

- The first attempt never landed → the retry creates the order (201).
- The first attempt landed → the retry returns that order
  (200, `Idempotent-Replayed: true`).
- You accidentally changed the payload → 409, and you know to investigate.

Back off between retries (for example 1s, 2s, 4s) and give up after a few
attempts, then reconcile with `GET /v1/orders`.

`POST /v1/orders` does not wait for delivery: it returns once the order is
charged and accepted, and delivery continues in the background. If you get no
response within 30 seconds, treat it as a timeout and retry as above.

## Two keys are two orders

The server does not merge orders that look alike. Two requests with
**different** keys and the same `product_code` and `player_id` are two
orders, charged twice — a player buying the same pack twice is normal. Only
the `idempotency_key` tells a retry from a new order, so generate the key
once, when your customer places the order, and store it with that order
before the first attempt.

## Retention

Idempotency keys are kept for the life of the order (indefinitely). There is no
window after which a key "expires" and a replay becomes a new charge. Keys used
with a [test key](/testing/) are separate, and go with the test order after 30
days.
