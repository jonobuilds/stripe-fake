---
description: Build signed Stripe events and test repeats, late arrivals and forged requests.
---

# Fulfil orders from a webhook

The customer pays in their browser with Stripe.js, so your server makes no request and hears of the payment from a webhook. Stripe may send an event twice, or send an older one last.

## The code

<<< ../../tests/Examples/StripeWebhook.php#code

## A signed event, without waiting for Stripe

The fake keeps every event that Stripe would have sent. `signedWith()` signs one, and it passes the real `Webhook::constructEvent()`.

<<< ../../tests/Examples/StripeWebhookTest.php#setup

<<< ../../tests/Examples/StripeWebhookTest.php#paid

## The same event arrives twice

<<< ../../tests/Examples/StripeWebhookTest.php#twice

## An older event arrives last

The first card was declined and the second worked, but the news arrives in the wrong order.

<<< ../../tests/Examples/StripeWebhookTest.php#late

## Someone else sends the request

<<< ../../tests/Examples/StripeWebhookTest.php#forged

The [webhook reference](/reference/webhooks) lists every event that the fake builds, and shows how to describe one that it does not. [The Laravel example](/examples/laravel) sends an event to a real route.
