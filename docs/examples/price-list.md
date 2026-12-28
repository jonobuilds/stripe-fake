---
description: Keep your prices in Stripe, charge the right one after it changes, and name the card on the receipt.
---

# Sell at the price in Stripe

A shop keeps its products and prices in Stripe. The amount must come from there and never from the browser, and a price that changed must not be charged by mistake.

## The code

<<< ../../tests/Examples/PriceList.php#code

`expand` asks Stripe for a whole object in the place of its ID. Here it saves two more requests: one for the name of the product, and one for the card that was charged.

## Start with one price

<<< ../../tests/Examples/PriceListTest.php#setup

## The right amount, and a receipt

<<< ../../tests/Examples/PriceListTest.php#receipt

## The price goes up

The amount of a price can never change in Stripe. The lookup key moves to a new price, so your code keeps asking for `mug`.

<<< ../../tests/Examples/PriceListTest.php#change

## The bank waits for the customer

Without a finished payment there is no charge to read, so code that goes straight to `latest_charge` fails here.

<<< ../../tests/Examples/PriceListTest.php#bank

## Something that is not for sale

<<< ../../tests/Examples/PriceListTest.php#unknown
