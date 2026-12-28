---
description: Answer a chargeback with evidence, and test what happens when the bank decides for you or against you.
---

# Answer a chargeback

A customer tells their bank that a parcel never came. The bank takes the money back at once, and the shop has some days to prove that it was delivered.

## The code

<<< ../../tests/Examples/ChargebackDesk.php#code

## A payment that will be disputed

<<< ../../tests/Examples/ChargebackDeskTest.php#setup

## The bank believes the shop

`disputePayment()` disputes any payment, and `isWon()` is the bank's decision, which takes weeks at Stripe.

<<< ../../tests/Examples/ChargebackDeskTest.php#won

## The bank believes the customer

<<< ../../tests/Examples/ChargebackDeskTest.php#lost

## There is no proof

<<< ../../tests/Examples/ChargebackDeskTest.php#accept

Stripe's own test cards work too. A payment with `pm_card_createDispute` is disputed at once, and the evidence `winning_evidence` or `losing_evidence` decides it.
