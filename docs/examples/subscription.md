---
description: Take the first payment, open and close access from webhooks, and test renewals, failed payments and a cancellation without waiting.
---

# Sell a subscription

A video service lets a customer watch while their subscription is running. Stripe takes the payments, so the service only needs to know when to open the films and when to close them.

## The code

<<< ../../tests/Examples/VideoPlan.php#code

`default_incomplete` leaves the first payment to the customer. The subscription stays `incomplete` until they have paid.

## The first payment opens the films

<<< ../../tests/Examples/VideoPlanTest.php#setup

<<< ../../tests/Examples/VideoPlanTest.php#join

## The card is declined

<<< ../../tests/Examples/VideoPlanTest.php#declined

## A free trial

A trial takes no money. Stripe sends a reminder three days before it ends, and `trialWillEnd()` sends it at once.

<<< ../../tests/Examples/VideoPlanTest.php#trial

## The next month

`renews()` takes the subscription to the end of the month. Stripe makes a new invoice and charges the card.

<<< ../../tests/Examples/VideoPlanTest.php#renew

## The next payment fails

The subscription is `past_due`, and Stripe tries again after some days. `retries()` is that day.

<<< ../../tests/Examples/VideoPlanTest.php#past-due

To let the bank ask for approval instead, use `renewalRequiresAction()`.

## Stripe stops trying

The settings of your Stripe account decide what happens after the last retry, so the test names it: `canceled`, `unpaid` or `past_due`.

<<< ../../tests/Examples/VideoPlanTest.php#give-up

## The customer leaves

They have paid for the month, so they can watch until it is over. `ends()` takes the subscription to that day.

<<< ../../tests/Examples/VideoPlanTest.php#leave

## An older event arrives last

<<< ../../tests/Examples/VideoPlanTest.php#late

## Everything else that time can do

[Renewals and failed payments](/reference/outcomes#renewals-and-failed-payments) lists every step, such as a trial that ends without a card and a first payment that is never made.
