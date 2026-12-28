---
description: Check that money lands in the right connected account and never on your platform.
---

# Take a booking for a host

A holiday site takes deposits straight into each host's own Stripe account. One missing header, and the platform keeps the money.

## The code

<<< ../../tests/Examples/Marketplace.php#code

## The host is paid, and the platform is not

Expectations look at your own account unless you name another. Checking both catches a missing `stripe_account`.

<<< ../../tests/Examples/MarketplaceTest.php#setup

<<< ../../tests/Examples/MarketplaceTest.php#deposit

## Refunds come from the host too

<<< ../../tests/Examples/MarketplaceTest.php#refund

Each account has its own payments, customers, cards and idempotency keys. The fake accepts any account ID, and does not check that the account is connected to you. Application fees and transfers are not supported yet.
