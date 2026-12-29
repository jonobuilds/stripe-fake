---
description: Find the event that Stripe would have sent, sign it, and send it to your own webhook route.
---

# Webhooks

## Introduction

The fake records every event that Stripe would have sent, but in PHP it delivers none. In a test you take an event, sign it, and send it to your own webhook route. The [local server](/guide/local-server#receiving-webhooks) for other languages can send them by itself.

## Sending an event to your application

Find the last event of a type with `lastEvent`, and sign it with the secret that your application checks:

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test');

$webhook->payload;   // the request body, to send unchanged
$webhook->signature; // the Stripe-Signature header
```

The result passes `Stripe\Webhook::constructEvent()`. In a Laravel test, send it like this:

```php
$this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk();
```

An event keeps its object as it was at that moment, whatever happens to the object later.

[Webhook event types](/reference/webhooks) lists every type that the fake builds.

## Events for things that happen later

Methods for something that happens later return their event directly, so you don't have to look it up:

```php
$event = $stripe->lastRefund()->fails('lost_or_stolen_card'); // refund.failed
$event = $stripe->lastRefund()->succeeds();                   // refund.updated
$event = $stripe->lastPayment()->settles();                   // payment_intent.succeeded
$event = $stripe->lastPayment()->failsToSettle();             // payment_intent.payment_failed

$webhook = $event->signedWith('whsec_test');
```

::: info Older API versions
Before API version 2024-10-28.acacia (stripe-php 16.2), both refund events are `charge.refund.updated`.
:::

## Repeated events and other orders

Stripe may send an event twice, or send events in another order. The `events` method returns all of them, so a test can do the same:

```php
foreach (array_reverse($stripe->events()) as $event) {
    $webhook = $event->signedWith('whsec_test');

    // Send it to your application...
}
```

## Old signatures

stripe-php refuses a signature that is older than five minutes. Pass a time to `signedWith` to test that:

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test', time() - 600);
```

## Thin events

An event destination can receive thin events, which only name the object. Put `v1.` before the type to get one:

```php
$stripe->lastEvent('v1.payment_intent.succeeded');
```

`$client->v2->core->events->retrieve()` reads the whole event, with what changed.

## Events of your own

Asking for a type that the fake does not build fails with an explanation. Describe the event yourself if you need one:

```php
$event = $stripe->customEvent('issuing_card.created', [
    'id' => 'ic_123',
    'object' => 'issuing.card',
    'status' => 'active',
]);
```
