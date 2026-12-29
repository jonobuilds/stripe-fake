---
description: What the fake does not support, and the answers that could not be checked against Stripe.
---

# What it does not cover

Read this before you rely on a passing test.

## Never compared with Stripe

Most of the fake was compared with Stripe test mode, on every [API version that the full suite runs on](/reference/endpoints#versions-of-stripe-php). These follow the documentation only:

- card payments and setups that the customer completes in the browser
- payments that stay `processing`, except direct debits
- payments by Klarna, Pay by Bank and TWINT after the customer has gone to their page
- refunds that fail later
- connected accounts made with `/v1/accounts`, and the fees and transfers of subscriptions, invoices, Checkout and quotes. Those of payments, and accounts below `/v2`, were compared
- the Stripe Tax API, reviews, webhook endpoints, payment method domains and configurations, and balance settings
- payouts that fail or are reversed, and top-ups
- authorisations that expired
- failed connections and rate limits

## Not certain

<!--@include: ../../README.md#unconfirmed-->

## Not supported

<!--@include: ../../README.md#limits-->
