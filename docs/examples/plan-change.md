---
description: Show the price of an upgrade, charge the difference at once, and keep the old plan when the card is declined.
---

# Upgrade a subscription

A customer moves from the basic plan to the pro plan in the middle of the week. They pay the difference for the days that are left, and only get the new plan once that payment has worked.

## The code

<<< ../../tests/Examples/PlanChange.php#code

`always_invoice` charges the difference now, not with the next renewal. `pending_if_incomplete` keeps the old plan until it is paid.

## A plan for the basic price

<<< ../../tests/Examples/PlanChangeTest.php#setup

## Two days later, the customer upgrades

`daysPass()` moves the subscription on within its period, so there is something to prorate.

<<< ../../tests/Examples/PlanChangeTest.php#upgrade

## The card is declined

Stripe answers without an exception. The subscription stays `active` with the old plan, and `pending_update` holds the new one for 23 hours.

<<< ../../tests/Examples/PlanChangeTest.php#declined

`$stripe->subscription($id)->expires()` is the end of those 23 hours.

## The next renewal

<<< ../../tests/Examples/PlanChangeTest.php#renewal
