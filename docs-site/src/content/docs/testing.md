---
title: Testing
description: Try the API with a test key before you go live. Nothing is charged and nothing reaches a player.
---

A **test key** works on the same URLs, with the same requests and the same
answers as a live key. Nothing is charged to your Purchase Balance and nothing
reaches a player. **To go live, change the key.** Nothing else in your code
changes.

## Get a test key

In the partner portal, open **API Keys → Test** and issue a key. It starts with
`pgrk_test_` and is shown once. You can hold up to 2, beside your 5 live keys.

You can do this as soon as your account opens. Only live keys wait for the
review of your documents.

## Choose the result with the player ID

Use any `product_code` from your catalogue. The `player_id` decides what
happens to the order:

| `player_id` | What happens |
| --- | --- |
| `999000000000001` | `delivered` at once. |
| `999000000000002` | `failed`, then refunded within a few minutes. |
| `999000000000003` | `pending` for a minute or two, then `delivered`. |
| `999000000000004` | `pending` for a minute or two, then `failed` and refunded. |
| `999000000000005` | `needs_review`, and it stays there. No webhook is sent. |
| `999000000000006` | `not_started` with `held_until` set, then `delivered` about two minutes later. |
| `999000000000007` | `partially_delivered`. Only for a package made of several parts. |
| `999000000000008` | Refused with `422 INSUFFICIENT_BALANCE`. No order is made. |

A test key refuses **every other player ID** with `422 VALIDATION_FAILED`, so a
test key left in a live shop can never look as if it delivers. The first six
work with most packages. If one does not fit the package, the answer says so.

The codes and prices in these examples can change, so take a code from your own
`GET /v1/catalog`.

If the game needs a `server_id`, send one that meets its `checkout_input`, as
for a live order.

```bash
curl https://api.pekangame.space/api/reseller/v1/orders \
  -H "Authorization: Bearer pgrk_test_XXXXXXXX" \
  -H "Content-Type: application/json" \
  -d '{
    "product_code": "MLMY-70",
    "player_id": "999000000000001",
    "server_id": "2201",
    "idempotency_key": "8f2b8c4e-1d3a-4a9c-9b1e-2f6a7c0d5e11"
  }'
```

:::caution
The test player IDs mean nothing to a **live** key. An order for one with a
live key is a normal, paid order.
:::

## Tell a test from a live answer

- Every response to an accepted test key has the header `X-Test-Mode: true`,
  errors too.
- Every order, and every webhook body, has `is_test`: `true` for a test order.

## Balance and prices

`GET /v1/catalog` returns your real products at your real prices.

`GET /v1/balance` returns a **test balance**. It goes down with each order and
up with each refund, and it fills up again by itself when it cannot pay for an
order. There is nothing to top up. To see an order refused for too little
balance, use player ID `999000000000008`.

## Test webhook

Set the endpoint for test orders under **API Keys → Test**. It has its own URL
and its own signing secret, and works as described in
[Delivery notifications](/webhooks/). Test orders are only ever sent there,
never to your live endpoint. With no test endpoint, nothing is sent.

## What is separate from live

- **Orders.** A test key sees only orders made with a test key, and a live key
  only live ones.
- **Idempotency keys.** One used in a test can still be used for a live order.
- **Limits.** 20 orders per minute, 500 orders per day and 60 reads per minute
  ([Rate limits](/rate-limits/)).

Test orders are deleted after 30 days, and they do not appear in the portal.

## Before you go live

1. Your system handles `delivered`, `failed` with its refund, and `pending`.
2. A retry uses the **same** `idempotency_key`.
3. Your webhook checks the signature.
4. Your live key and live webhook secret are in place of the test ones.
5. Your first live order is a small one.
