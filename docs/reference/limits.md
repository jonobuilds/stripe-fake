---
description: What the fake does not support, and the answers that could not be checked against Stripe.
---

# What it does not cover

Read this before you rely on a passing test.

## Never compared with Stripe

Most of the fake was compared with Stripe test mode, on both API versions. These follow the documentation only:

- payments and setups that the customer completes in the browser
- payments that stay `processing`
- refunds that fail later
- connected accounts, application fees and transfers
- Stripe Tax, reviews, webhook endpoints, payment method domains and configurations, and balance settings
- payouts that fail or are reversed, and top-ups
- authorisations that expired
- failed connections and rate limits

## Not certain

<!--@include: ../../README.md#unconfirmed-->

## Not supported

<!--@include: ../../README.md#limits-->
