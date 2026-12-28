---
description: Show a customer their saved cards, remove or renew one, and never touch the card of somebody else.
---

# Let customers manage their cards

An account page lists the saved cards of a customer, and lets them remove one or enter its new expiry date. The card ID comes from the browser, so it could belong to anyone.

## The code

<<< ../../tests/Examples/Wallet.php#code

## Start with one saved card

<<< ../../tests/Examples/WalletTest.php#setup

## Every card, newest first

Stripe answers with ten cards at a time. The second test fails if your code reads only the first page.

<<< ../../tests/Examples/WalletTest.php#list

## Remove a card

<<< ../../tests/Examples/WalletTest.php#remove

## Someone else's card

Stripe itself would remove it, because your key may change every customer. Only your own check prevents that.

<<< ../../tests/Examples/WalletTest.php#stranger

## A new expiry date

A date in the past is a `CardException`, like a decline, although no money was involved.

<<< ../../tests/Examples/WalletTest.php#renew
