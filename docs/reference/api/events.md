---
description: Find the events that Stripe would have sent, sign them, and describe one of your own.
outline: deep
pageClass: api-reference
---

# Webhook events

The fake keeps the events that Stripe would have sent, and delivers none. [Webhooks](/reference/webhooks) shows how to send one to your application, and lists every type that is built.

## Finding events

### lastEvent() {#last-event}

```php
public function lastEvent(string $type): WebhookEvent
```

**Returns** the last event of one type. `$type` is such as `'payment_intent.succeeded'`, or `'v1.payment_intent.succeeded'` for the [thin event](https://docs.stripe.com/event-destinations#thin-events) about it.

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test');
```

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when there was none, or when the fake does not build that type.

### events() {#events}

```php
public function events(): array
```

**Returns** a list of [`WebhookEvent`](#webhook-event), every event so far, in order. Stripe does not promise to deliver them in order. Events that only `/v2` has are not in this list. Get those with `lastEvent()`.

### customEvent() {#custom-event}

```php
public function customEvent(string $type, array $object, ?string $account = null): WebhookEvent
```

An event that the fake does not build. It is not kept, so `events()` and `lastEvent()` do not return it.

| Parameter | Meaning |
| --- | --- |
| `$type` | Such as `'issuing_card.created'`. |
| `$object` | What goes into `data.object`. It needs an `object` entry that names its type. |
| `$account` | A connected account. Your own when null. |

```php
$stripe->customEvent('issuing_card.created', ['id' => 'ic_123', 'object' => 'issuing.card', 'status' => 'active']);
```

## WebhookEvent {#webhook-event}

An event as Stripe would send it. It never changes, whatever happens to its object later. Read-only.

| Property | Type | Meaning |
| --- | --- | --- |
| `$type` | `string` | Such as `payment_intent.succeeded`. |
| `$payload` | `string` | The JSON body. |
| `$account` | `?string` | The connected account that it belongs to, or null for your own. |

### signedWith() {#signed-with}

```php
public function signedWith(string $secret, ?int $timestamp = null): SignedWebhook
```

Signs the event as Stripe does, so that it passes `Stripe\Webhook::constructEvent()`.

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
