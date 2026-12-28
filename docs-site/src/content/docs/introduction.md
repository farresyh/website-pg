---
title: Introduction
description: What the PekanGame Reseller API is, who it is for, and how to get access.
---

The Reseller API lets your own system place game top-up orders against a
**prepaid PekanGame Purchase Balance**. You add balance to it; every order is charged to
it at your account's price; PekanGame fulfils the order and reports the outcome
back to you.

It is a small REST API — five endpoints and an optional delivery webhook. JSON
in, JSON out, one bearer key.

## Who it is for

A reseller account is **prepaid** — you place orders against a balance you have
added, and the balance is never withdrawn as cash. If you resell PekanGame game top-ups through your own
shop, bot, or website and want to automate ordering, this API is for you.

## Base URL

```
https://api.pekangame.space/api/reseller
```

Every endpoint path in this documentation (`/v1/balance`, `/v1/orders`, …) is
relative to that base. A [test key](/testing/) works on the same URLs and
charges nothing. With a live key every order is real and is charged to your
Purchase Balance.

The machine-readable OpenAPI 3.1 spec is at
[`/openapi.json`](/openapi.json), for generating a client or importing into
Postman. It is generated from the API's code, so it matches what the server
sends.

<a id="request-access"></a>

## Getting access

Sign up at **[onboarding.pekangame.space/apply](https://onboarding.pekangame.space/apply)**:

1. Create your account with your name, email, WhatsApp number and a password,
   then confirm the email.
2. Add your details and documents.
3. Choose a tier and pay its first amount. This is your opening **Purchase
   Balance**, not a fee, and the tier sets your prices.

Your account opens when the payment is confirmed. Sign in to the partner portal
with the same email and password to see your balance, orders and receipts.

You can order in three ways, all at your own price and from the same Purchase
Balance: this API, **New order** in the partner portal, or PekanGame's WhatsApp
ordering bot. The portal is ready as soon as your account opens, so you can
order there before your API access does. The first order after you sign in asks
for a code sent to your email. To use the bot, ask PekanGame to link your
WhatsApp group to it.

**You can create a [test key](/testing/) in the portal at once. Live API keys
open once PekanGame has reviewed your documents.** You then create your first
live key in the portal (a `pgrk_` token, shown once), where you also
manage the webhook and add balance.

## What is out of scope

- **Player-ID validation** — there is no "check this player ID" endpoint.
  Validation happens when the order is placed; an invalid ID comes back as a
  failed order.
- **Cash refunds** — a failed order is refunded to your **Purchase Balance**
  ([Refunds](/wallet/#refunds)), never to a card or bank account. Unused balance is refunded
  only if the account is closed.
- **Anything that is not yours** — the API only ever returns your own account's
  data and your own prices. It never exposes another reseller's orders, or how
  a price is composed upstream.
