---
description: Test declines, bank authentication and payments that take days at an online checkout.
---

# Take a card payment

A customer pays at the checkout. Most payments go through at once. Some are declined, some wait for the customer to approve them with their bank, and some take days.

## The code

<<< ../../tests/Examples/CardPayment.php#code

## The card is declined

Stripe answers with an error, so stripe-php throws. The customer should learn what to do next.

<<< ../../tests/Examples/CardPaymentTest.php#setup

<<< ../../tests/Examples/CardPaymentTest.php#declined

## The bank wants to check with the customer

Nothing is thrown here. The customer leaves for their bank's page, and `browser()` plays their part. Your code only learns the result by asking Stripe.

<<< ../../tests/Examples/CardPaymentTest.php#authentication

## The customer gives up

This is the test that catches an order shipped for free.

<<< ../../tests/Examples/CardPaymentTest.php#gives-up

## The money takes days

Bank debits are accepted at first and settle later. `settles()` moves time forward for the last payment, and `failsToSettle()` does the opposite.

<<< ../../tests/Examples/CardPaymentTest.php#processing
