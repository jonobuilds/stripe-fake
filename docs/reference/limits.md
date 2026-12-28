---
description: What the fake does not support, and the answers that could not be checked against Stripe.
---

# What it does not cover

Read this before you rely on a passing test.

## Never compared with Stripe

PaymentIntents, refunds, customers, saved cards, SetupIntents, products, prices, subscriptions, their invoices and renewals, `expand` and the events were compared with Stripe test mode. These follow the documentation only:

- payments and setups that the customer completes in the browser
- payments that stay `processing`
- refunds that fail later
- connected accounts
- authorisations that expired
- failed connections and rate limits

## Not certain

<!--@include: ../../README.md#unconfirmed-->

## Not supported

<!--@include: ../../README.md#limits-->
