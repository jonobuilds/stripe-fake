---
description: Test partial refunds, refunds that Stripe refuses, and refunds that fail days later.
---

# Refund an order

Support staff refund an order, or part of it. Stripe can refuse, and it can also accept a refund that fails days later because the customer's card was closed. Many applications never notice the last one.

## The code

<<< ../../tests/Examples/Refunds.php#code

## One item goes back

<<< ../../tests/Examples/RefundsTest.php#setup

<<< ../../tests/Examples/RefundsTest.php#partial

## The total can never exceed what was paid

This needs no planning. The fake knows how much is left.

<<< ../../tests/Examples/RefundsTest.php#too-much

## Someone was faster in the Dashboard

<<< ../../tests/Examples/RefundsTest.php#dashboard

## The refund fails days later

Stripe reported success at first, so nothing was thrown. A failed refund no longer counts as refunded.

<<< ../../tests/Examples/RefundsTest.php#fails-later
