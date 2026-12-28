---
description: Save a card once, charge it every month, and handle a bank that says no.
---

# Charge a member every month

A gym saves a card when someone joins, then charges it every month while the member is not there. A bank can still ask for approval, and then only the member can give it.

::: tip This is not Stripe Billing
The gym runs its own monthly job. To let Stripe do it, read [Sell a subscription](/examples/subscription).
:::

## The code

<<< ../../tests/Examples/Membership.php#code

A bank can also ask for approval when the card is first saved. Then the setup's status is `requires_action`, as in [Take a card payment](/examples/card-payment), and the card is not saved until the member approves.

## Nothing on joining, then the fee every month

<<< ../../tests/Examples/MembershipTest.php#setup

<<< ../../tests/Examples/MembershipTest.php#monthly

## The job runs twice

The key contains the month, so Stripe treats the second request as the first one again.

<<< ../../tests/Examples/MembershipTest.php#twice

## The bank says no

<<< ../../tests/Examples/MembershipTest.php#emails

## Use Stripe's own test cards

This card can be saved, but every charge is declined. The [test cards for saved cards](/reference/outcomes#test-cards-for-saved-cards) work as they do in Stripe.

<<< ../../tests/Examples/MembershipTest.php#test-card
