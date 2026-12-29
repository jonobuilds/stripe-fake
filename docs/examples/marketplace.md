---
description: Check that money lands in the right connected account, that you keep your fee, and that nobody books a host whom Stripe has not checked.
---

# Take a booking for a host

A holiday site takes deposits straight into each host's own Stripe account, and keeps a tenth. One missing header, and the platform keeps the money.

## The code

<<< ../../tests/Examples/Marketplace.php#code

## The host is paid, and the platform is not

Expectations look at your own account unless you name another. Checking both catches a missing `stripe_account`.

<<< ../../tests/Examples/MarketplaceTest.php#setup

<<< ../../tests/Examples/MarketplaceTest.php#deposit

## The platform keeps its share

<<< ../../tests/Examples/MarketplaceTest.php#fee

## A new host has to be checked first

`finishesOnboarding()` is the owner filling in Stripe's form, and Stripe agreeing.

<<< ../../tests/Examples/MarketplaceTest.php#onboarding

## Refunds come from the host too

<<< ../../tests/Examples/MarketplaceTest.php#refund

Each account has its own payments, customers, cards and idempotency keys. Transfers, payouts and separate charges work as well. Accounts below `/v2` were compared with Stripe. Fees, transfers and the accounts made with `/v1/accounts` follow Stripe's documentation, because they [could not be compared](/reference/limits).
