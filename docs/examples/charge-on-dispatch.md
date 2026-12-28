---
description: Hold the money when the order is placed and take it when the warehouse ships.
---

# Charge when the order ships

A shop holds the money when the customer orders, and takes it when the parcel leaves. If something is out of stock, the customer pays for less. If the shop waits too long, the hold on the card expires.

## The code

<<< ../../tests/Examples/WarehouseCheckout.php#code

## The money moves at the right moment

<<< ../../tests/Examples/WarehouseCheckoutTest.php#setup

<<< ../../tests/Examples/WarehouseCheckoutTest.php#ships

## Part of the order is out of stock

<<< ../../tests/Examples/WarehouseCheckoutTest.php#partial

## The hold expired

The hold on an online card payment usually lasts about a week. `isRejected()` makes the next capture fail as it does then: no money is taken, and the payment becomes canceled.

<<< ../../tests/Examples/WarehouseCheckoutTest.php#expired

## The customer cancels

<<< ../../tests/Examples/WarehouseCheckoutTest.php#canceled
