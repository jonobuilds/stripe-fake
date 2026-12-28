---
description: Take the first payment, open and close access from webhooks, and test a trial and a cancellation without waiting.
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

## The customer leaves

They have paid for the month, so they can watch until it is over. `ends()` takes the subscription to that day.

<<< ../../tests/Examples/VideoPlanTest.php#leave

## An older event arrives last

<<< ../../tests/Examples/VideoPlanTest.php#late

::: warning Renewals are not supported yet
The fake does not renew a subscription, so it cannot show what your code does when the second payment fails. Until then, sign an event of your own with [`customEvent()`](/reference/webhooks).
:::
