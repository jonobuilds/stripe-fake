---
description: Find the events that Stripe would have sent, sign them, and describe one of your own.
outline: deep
pageClass: api-reference
---

# Webhook events

The fake keeps the events that Stripe would have sent, and delivers them when you ask for it. [Webhooks](/guide/webhooks) shows how to send them to your application, and [Webhook event types](/reference/webhooks) lists every type that is built.

## Finding events

### lastEvent() {#last-event}

The `lastEvent` method returns the last event of one type, as a [`WebhookEvent`](#webhook-event):

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test');
```

```php [Signature]
public function lastEvent(string $type): WebhookEvent
```

`$type` is such as `'payment_intent.succeeded'`, or `'v1.payment_intent.succeeded'` for the [thin event](https://docs.stripe.com/event-destinations#thin-events) about it.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when there was none, or when the fake does not build that type.

### events() {#events}

The `events` method returns a list with every [`WebhookEvent`](#webhook-event) so far, in order:

```php
foreach ($stripe->events() as $event) {
    $event->type; // payment_intent.created, ...
}
```

```php [Signature]
public function events(): array
```

Stripe does not promise to deliver them in order. Events that only `/v2` has are not in this list. Get those with `lastEvent`.

### customEvent() {#custom-event}

The `customEvent` method describes an event that the fake does not build:

```php
$event = $stripe->customEvent('reserve.hold.created', [
    'id' => 'resv_123',
    'object' => 'reserve.hold',
    'amount' => 5000,
]);
```

```php [Signature]
public function customEvent(string $type, array|string $object, ?string $account = null): WebhookEvent
```

The event is not kept, so `events` and `lastEvent` do not return it.

| Parameter | Meaning |
| --- | --- |
| `$type` | Such as `'reserve.hold.created'`. |
| `$object` | What goes into `data.object`. It needs an `object` entry that names its type. Since 0.16.0 also the ID of an object that the fake has, which the event shows as it is now. |
| `$account` | A connected account. Your own when null. |

## Delivering events

### deliverWebhooks() <Badge type="info" text="Since 0.14.0" /> {#deliver-webhooks}

The `deliverWebhooks` method hands every event since the last call to your webhook route, in order. That includes the ones that your application causes meanwhile:

```php
$stripe->deliverWebhooks(fn ($webhook) => $this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk());
```

```php [Signature]
public function deliverWebhooks(callable $deliver, string $secret = 'whsec_test', array $types = ['*']): array
```

| Parameter | Meaning |
| --- | --- |
| `$deliver` | Gets the [`SignedWebhook`](#signed-webhook) and the [`WebhookEvent`](#webhook-event) of each. |
| `$secret` | The signing secret that your application checks with. |
| `$types` | The types that your endpoint listens to, such as `['invoice.paid']`. All of them by default. |

When your route or an assertion throws, the next call begins with the same event again. Thin events are not among them.

**Returns** a `list<WebhookEvent>` with the events that were delivered.

### webhooksHaveVersion() <Badge type="info" text="Since 0.14.0" /> {#webhooks-have-version}

The `webhooksHaveVersion` method sets the [API version of your webhook endpoint](https://docs.stripe.com/webhooks/versioning), when it is not the one that your application makes its requests with:

```php
$stripe->webhooksHaveVersion('2025-03-31.basil');
```

```php [Signature]
public function webhooksHaveVersion(string $version): void
```

Events have that version from now on. It can go back to 2017-04-06, further than the versions that your application can make its requests with. One that the fake does not support **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

## WebhookEvent {#webhook-event}

An event as Stripe would send it. It never changes, whatever happens to its object later. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$type` | `string` | Such as `payment_intent.succeeded`. |
| `$payload` | `string` | The JSON body. |
| `$account` | `?string` | The connected account that it belongs to, or null for your own. |

### signedWith() {#signed-with}

The `signedWith` method signs the event as Stripe does, so that it passes `Stripe\Webhook::constructEvent()`. It returns a [`SignedWebhook`](#signed-webhook):

```php
$webhook = $event->signedWith('whsec_test');
```

```php [Signature]
public function signedWith(string $secret, ?int $timestamp = null): SignedWebhook
```

| Parameter | Meaning |
| --- | --- |
| `$secret` | The signing secret that your application checks with. Any text will do, such as `'whsec_test'`. |
| `$timestamp` | When it was signed. Now when null. stripe-php refuses signatures older than five minutes. |

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the secret is empty.

## SignedWebhook {#signed-webhook}

A webhook request, ready to send to your application. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$payload` | `string` | The request body. Send it exactly as it is, because any change breaks the signature. |
| `$signature` | `string` | The `Stripe-Signature` header. |
