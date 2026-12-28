---
description: Sell with Stripe Checkout, and test the customer who pays, tries another card, gives up or opens the thank you page without paying.
---

# Sell with Stripe Checkout

A ticket shop sends its customers to Stripe's own payment page. The shop never sees the card, so a test has to act for the customer.

## The code

<<< ../../tests/Examples/TicketShop.php#code

`fulfil()` asks Stripe whether the session is paid. Coming back to the shop proves nothing.

## A customer is on the payment page

<<< ../../tests/Examples/TicketShopTest.php#setup

## They pay

<<< ../../tests/Examples/TicketShopTest.php#paid

## Somebody opens the thank you page without paying

<<< ../../tests/Examples/TicketShopTest.php#early

## The first card is declined

The page stays open, and the customer tries another one.

<<< ../../tests/Examples/TicketShopTest.php#declined

## Nobody pays in time

<<< ../../tests/Examples/TicketShopTest.php#expired

`completes()` also starts subscriptions and saves cards, and `openPaymentLink()` opens the page of a payment link.
