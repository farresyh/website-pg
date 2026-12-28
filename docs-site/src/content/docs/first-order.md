---
title: Your first order
description: An end-to-end walkthrough — read the catalogue, place an order, and get the result.
---

This walkthrough places one order from start to finish. Try it with a
[test key](/testing/) and player ID `999000000000001` first: nothing is charged. Paths are shown
relative to the [base URL](/introduction/#base-url) — prepend
`https://api.pekangame.space/api/reseller`. Every request needs the
`Authorization: Bearer` header from [Authentication](/authentication/); it is
omitted below for brevity.

## 1. Check your balance

```http
GET /v1/balance
```

```json
{ "balance_sen": 125000 }
```

All money is in **sen** (RM 1.00 = `100`). `125000` is RM 1,250.00.

## 2. Read the catalogue

```http
GET /v1/catalog
```

```json
{
  "games": [
    {
      "code": "MLMY",
      "name": "Mobile Legends (Malaysia)",
      "checkout_input": { "field": "server_id", "options": null, "player_id_format": "numeric" },
      "packages": [
        { "code": "MLMY-14", "name": "14 Diamonds", "price_sen": 1200, "available_at": null },
        { "code": "MLMY-70", "name": "70 Diamonds", "price_sen": 6300, "available_at": null }
      ]
    }
  ]
}
```

`price_sen` is **your** price for that package, in sen. Order against
`packages[].code` — see [Product codes](/product-codes/). `available_at` is
`null`, or the time (UTC) a scheduled supplier cutoff on that package ends: you
can still order it, but delivery may wait until then.

`checkout_input` is each game's input contract. Check it programmatically
rather than hardcoding per game:

| Key | Value | What to send |
| --- | --- | --- |
| `player_id_format` | `numeric` | `player_id` is digits only |
| | `text` | `player_id` is letters, digits and `# . _ -` (e.g. a Riot ID, `JettMain#1234`) |
| `field` | `null` | **no** `server_id` — sending one is rejected |
| | `server_id` | `server_id` is required, digits only |
| | `zone_id` | `server_id` is required and must be one of `options` |

The request field is always named `server_id`, even for a zone. `options` is
the exact picklist when present; a zone game with `options: null` accepts any
value. No value may contain spaces, and each is at most 64 characters. A value
that breaks the contract gets a `422 VALIDATION_FAILED` naming the field —
nothing is charged.

## 3. Place the order

```http
POST /v1/orders
Content-Type: application/json

{
  "product_code": "MLMY-70",
  "player_id": "123456789",
  "server_id": "2201",
  "idempotency_key": "8f2b8c4e-1d3a-4a9c-9b1e-2f6a7c0d5e11",
  "max_price_sen": 6300
}
```

- `server_id` only when the game's `checkout_input.field` is not `null`
  (Mobile Legends needs one; many games don't).
- `idempotency_key` is a **fresh UUID you generate per order**. See
  [Idempotency & retries](/idempotency/).
- `max_price_sen` (optional, **recommended**) is the most you agree to pay,
  in sen — usually the `price_sen` you last read from the catalogue.

### Prices change — send `max_price_sen`

Prices can change whenever PekanGame updates its catalogue, so a `price_sen`
you read earlier may no longer be current. You are always charged the
**current** price at the moment of the order:

- current price ≤ `max_price_sen` → the order goes through at the current
  price (lower, if it has dropped);
- current price > `max_price_sen` → `422 PRICE_CHANGED`, nothing is charged,
  and `details.current_price_sen` tells you the new price;
- no `max_price_sen` → the order goes through at whatever the current price
  is.

Don't retry a `PRICE_CHANGED` automatically at `current_price_sen` — that is
the same as not sending a ceiling. Check the new price against your own margin
first.

On success you get **HTTP 201** and the order:

```json
{
  "order_number": "PG-7QK2M9X4RJ8T",
  "product_code": "MLMY-70",
  "player_id": "123456789",
  "server_id": "2201",
  "price_sen": 6300,
  "payment_status": "paid",
  "delivery_status": "not_started",
  "wallet_refunded": false,
  "wallet_refund": null,
  "created_at": "2026-09-10T09:14:52+00:00",
  "held_until": null,
  "delivered_at": null,
  "is_test": false
}
```

Your Purchase Balance is charged `price_sen` at this moment. `payment_status` is `paid`
straight away (it is a Purchase Balance debit). `delivery_status` then progresses on its
own — see the table below.

### Order status values

`payment_status` is always `paid` for a Purchase Balance order.

| `delivery_status` | Meaning |
| --- | --- |
| `not_started` | Accepted, not yet submitted for fulfilment. It can come back here once: when the first seller is unavailable and PekanGame sends the same product through another, or while delivery waits for a supplier's scheduled cutoff to end (`held_until` then says until when, in UTC). It starts again on its own. |
| `processing` | Being fulfilled. |
| `pending` | Submitted; awaiting the final result. |
| `delivered` | Done. `delivered_at` is set. |
| `failed` | Delivery failed. The whole amount is refunded to your Purchase Balance automatically, usually within a minute. |
| `needs_review` | The outcome is ambiguous and PekanGame is confirming it by hand. Rare. See below. |
| `partially_delivered` | Part of the order was delivered and the rest failed. PekanGame may re-attempt the rest; otherwise the undelivered share is refunded. Rare. |

**`needs_review`** means the top-up may or may not have reached the player.
PekanGame checks it by hand; the order then moves to `delivered`, or to
`failed` and is refunded, and you get that webhook. No webhook is sent for
`needs_review` itself. While it lasts, tell your customer the top-up is being
checked, and **do not place the order again**: the first one may still be
delivered, and the player would receive it twice.

`delivered` and `failed` are final. `partially_delivered` is usually final too,
but if PekanGame re-attempts the part that failed, it can still reach
`delivered` (you get an `order.delivered` webhook if so). Poll or use the
webhook until the order is `delivered`, `failed` or `partially_delivered`.
The refund rules, with their one exception, are in
[Purchase Balance → Refunds](/wallet/#refunds).
For a failed or partially delivered order, check `wallet_refunded` separately
to learn whether the Purchase Balance has actually been credited, and
`wallet_refund.amount_sen` for how much — for a partial delivery it is only
the undelivered share. Do not infer a refund from the status alone.

## 4. Get the result

Delivery is asynchronous. Two ways to learn the outcome:

- **Poll** `GET /v1/orders/{order_number}` until `delivery_status`
  is `delivered`, `failed` or `partially_delivered`.
- **Webhook** — register an endpoint once and receive a signed
  `order.delivered` / `order.failed` / `order.partially_delivered` callback.
  See [Delivery notifications](/webhooks/).

```http
GET /v1/orders/PG-7QK2M9X4RJ8T
```

```json
{
  "order_number": "PG-7QK2M9X4RJ8T",
  "product_code": "MLMY-70",
  "player_id": "123456789",
  "server_id": "2201",
  "price_sen": 6300,
  "payment_status": "paid",
  "delivery_status": "delivered",
  "wallet_refunded": false,
  "wallet_refund": null,
  "created_at": "2026-09-10T09:14:52+00:00",
  "held_until": null,
  "delivered_at": "2026-09-10T09:15:07+00:00",
  "is_test": false
}
```

Once a failed order is refunded to your Purchase Balance, it still reports
`payment_status: paid` and `delivery_status: failed`, but `wallet_refunded` becomes `true` and
`wallet_refund` supplies the actual credited amount and time. See
[Purchase Balance](/wallet/).
