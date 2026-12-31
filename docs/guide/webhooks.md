---
description: Find the event that Stripe would have sent, sign it, and send it to your own webhook route.
---

# Webhooks

## Introduction

The fake records every event that Stripe would have sent. In a test you send them to your own webhook route, all of them in order or one at a time. The [local server](/guide/local-server#receiving-webhooks) for other languages can send them by itself.

## Sending every event <Badge type="info" text="Since 0.14.0" /> {#sending-every-event}

Use the `deliverWebhooks` method to hand your application everything that happened since the last call, signed and in order. In a Laravel test:

```php
$stripe->deliverWebhooks(fn ($webhook) => $this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk());
```

If your application calls Stripe while it handles a webhook, the events of that follow in the same call. When an assertion fails, the next call begins with the same event again.

Name the events that your endpoint listens to if it does not get all of them:

```php
$stripe->deliverWebhooks($deliver, types: ['invoice.paid', 'customer.subscription.deleted']);
```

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

What the settings of your account decide, such as when an invoice is [overdue](/guide/invoices#invoices-that-are-late), has a method as well. <Badge type="info" text="Since 0.15.0" />

::: info Older API versions
Before API version 2024-10-28.acacia (stripe-php 16.2), both refund events are `charge.refund.updated`.
:::

## The version of your endpoint <Badge type="info" text="Since 0.14.0" /> {#the-version-of-your-endpoint}

Events have the API version of stripe-php. A real endpoint has [a version of its own](https://docs.stripe.com/webhooks/versioning), which can be older. If yours is, say so:

```php
$stripe->webhooksHaveVersion('2025-03-31.basil');
```

Old endpoints keep the version that they were made with, so this goes back to 2017-04-06. A webhook endpoint that your code creates with an `api_version` gets its events in that version too.

## Repeated events and other orders <Badge type="info" text="Since 0.16.0" /> {#repeated-events-and-other-orders}

Stripe [does not promise](https://docs.stripe.com/webhooks#event-ordering) that events come in order, or that each comes once. An application that works in every other test can still give credits twice, or let a customer in whose subscription has ended.

Use the `webhooksArrive` method to try that. It changes what `deliverWebhooks` does from then on:

```php
$stripe->webhooksArrive('reversed');
```

Give your test every way as a dataset, and it runs once for each. What your test already checks has to be true every time:

```php
use JonoBuilds\StripeFake\StripeFake;

it('takes access away when the subscription is over', function (string $how) {
    $this->stripe->webhooksArrive($how);

    // Subscribe, cancel, and call deliverWebhooks()...

    expect($user->refresh()->has_access)->toBeFalse();
})->with(StripeFake::WEBHOOK_ARRIVALS);
```

| Webhooks arrive | What happens | What it finds |
| --- | --- | --- |
| `in_order` | Each comes once, as it happened. This is the default. | |
| `repeated` | Each comes twice in a row. | Work that is done again for the same event. |
| `repeated_later` | All of them come, and then all of them again. | An old event that undoes a newer one. |
| `reversed` | The last one comes first. | Code that relies on the order. |
| `shuffled` | They come in another order, the same each time. A second argument, such as `webhooksArrive('shuffled', 2)`, gives another one. | The same. |
| `interrupted` | Your application [stops in the middle](#interrupted), and gets the webhook again. | Work that is half done, or done twice. |
| `at_once` | Each comes twice at the same moment, only from the [local server](#two-at-once). | Code that looks whether an event is new, and saves it later. |

`StripeFake::WEBHOOK_ARRIVALS` has all but the last. In PHPUnit, return them from a data provider.

::: tip Your application may refuse a webhook
An application can answer with an error when it gets an update before it knows the object, because Stripe sends the webhook again. So does the fake: with all but `in_order`, a webhook that failed comes again after the others, as long as that helps. The test only fails when it never succeeds.
:::

### When your application stops in the middle {#interrupted}

A deploy or a crash can stop your application while it handles a webhook. Stripe hears no answer and sends the webhook again, and your application begins with whatever it had saved.

With `interrupted`, the fake stops it after its first request to Stripe and delivers the webhook again. Then it stops it after the second, and so on until it gets to the end. Last, the webhook comes once more, as if Stripe had not heard the answer.

What your application saves in its own database matters as much. Call `mayBeInterrupted` after each query to stop it there too. In Laravel, once for all tests:

```php [tests/Pest.php]
DB::listen(fn () => $this->stripe->mayBeInterrupted());
```

This finds an application that notes an event as done and stops before it has done the work. When the webhook comes again, it does nothing. Put both in one transaction:

```php
DB::transaction(function () use ($event, $user) {
    if (DB::table('stripe_events')->insertOrIgnore(['id' => $event->id]) === 0) {
        return; // Seen before.
    }

    $user->increment('credits', 100);
});
```

To stop, the fake throws an `Interrupted` error. Your code should not catch it. If it does, its next request to Stripe throws again, and the webhook still comes again.

### Two at the same moment {#two-at-once}

Two copies of a webhook can reach your application together. If it looks whether the event is new and saves it a moment later, both copies are new.

A PHP test does one thing at a time, so this needs the [local server](/guide/local-server#the-order-of-webhooks) and an application that handles several requests at once. PHP's built-in web server does with `PHP_CLI_SERVER_WORKERS=4`, and Node.js always does:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_anything: -d '[["webhooksArrive", "at_once"]]'
```

### An order of your own

The `events` method returns every event, so a test can send them in any other way:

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

Some thin events have no counterpart in `/v1`, because they say what changed about the object: <Badge type="info" text="Since 0.15.0" />

```php
$client->prices->update($price->id, ['active' => false]);

$stripe->lastEvent('v1.price.deactivated');
```

`$client->v2->core->events->retrieve()` reads the whole event, with what changed.

## Amazon EventBridge and Azure Event Grid <Badge type="info" text="Since 0.15.0" /> {#amazon-eventbridge-and-azure-event-grid}

Stripe can send events to [Amazon EventBridge](https://docs.stripe.com/event-destinations/eventbridge) or [Azure Event Grid](https://docs.stripe.com/event-destinations/eventgrid) instead of a webhook endpoint. Your code creates the event destination, and your test does what you do at Amazon or Azure:

```php
$destination = $client->v2->core->eventDestinations->create([
    'name' => 'Orders',
    'type' => 'amazon_eventbridge',
    'event_payload' => 'snapshot',
    'enabled_events' => ['checkout.session.completed'],
    'amazon_eventbridge' => ['aws_account_id' => '012345678910', 'aws_region' => 'us-east-1'],
]);

$stripe->eventDestination($destination->id)->connects();
```

From then on it gets events. `received` returns them in the envelope of Amazon or Azure, so you can hand one to the function that handles it:

```php
foreach ($stripe->eventDestination($destination->id)->received() as $event) {
    $handler->handle($event); // Stripe's own event is in $event['detail'], or in $event['data'] at Azure
}
```

When nobody connects the destination within seven days, Stripe disables it. This also happens in the fake while [time passes](/guide/time). To disconnect it yourself, call `disconnects`.

## Events of your own

Asking for a type that the fake does not build fails with an explanation. Describe the event yourself if you need one:

```php
$event = $stripe->customEvent('topup.reversed', [
    'id' => 'tu_123',
    'object' => 'topup',
    'status' => 'reversed',
]);
```
