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
public function deliverWebhooks(callable $deliver, string $secret = 'whsec_test', array $types = ['*'], ?bool $connect = false): array
```

| Parameter | Meaning |
| --- | --- |
| `$deliver` | Gets the [`SignedWebhook`](#signed-webhook) and the [`WebhookEvent`](#webhook-event) of each. |
| `$secret` | The signing secret that your application checks with. |
| `$types` | The types that your endpoint listens to, such as `['invoice.paid']`. All of them by default. |
| `$connect` | `true` for an endpoint that listens to [connected accounts](/guide/connect#webhooks-of-connected-accounts), and `null` when one address serves both. By default only events of your own account are sent. <Badge type="info" text="Since 0.17.0" /> |

When your route or an assertion throws, the next call begins with the same event again. Thin events are not among them. Automatic retries that your application turns on during a webhook [end with it](/guide/connection-problems#automatic-retries).

**Returns** a `list<WebhookEvent>` with the events that were delivered.

### webhooksArrive() <Badge type="info" text="Since 0.16.0" /> {#webhooks-arrive}

The `webhooksArrive` method sets how webhooks arrive from now on, with `deliverWebhooks` and from the local server, because Stripe promises neither their order nor that each comes once:

```php
$stripe->webhooksArrive('reversed');
```

```php [Signature]
public function webhooksArrive(string $how, int $seed = 1): void
```

| Parameter | Meaning |
| --- | --- |
| `$how` | `in_order`, `repeated`, `repeated_later`, `reversed`, `shuffled`, `interrupted`, or `at_once` from the local server only. [What each one does](/guide/webhooks#repeated-events-and-other-orders). |
| `$seed` | Another number gives another order for `shuffled`. |

`StripeFake::WEBHOOK_ARRIVALS` is a list of all that work in a PHP test, to use as a dataset.

With all but `in_order`, a webhook that your route refuses comes again after the others, as long as that helps. When it does not, `deliverWebhooks` throws what your route threw, and the next call begins again with all webhooks of the failed one. A way that does not exist **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### mayBeInterrupted() <Badge type="info" text="Since 0.16.0" /> {#may-be-interrupted}

The `mayBeInterrupted` method marks a point where your application can [stop in the middle of a webhook](/guide/webhooks#interrupted). Call it after each write to your database. Requests to Stripe are such points by themselves:

```php
DB::listen(fn () => $stripe->mayBeInterrupted());
```

```php [Signature]
public function mayBeInterrupted(): void
```

It only does something while webhooks arrive as `interrupted`. Then it **throws** [`Interrupted`](./exceptions#interrupted).

### webhooksHaveVersion() <Badge type="info" text="Since 0.14.0" /> {#webhooks-have-version}

The `webhooksHaveVersion` method sets the [API version of your webhook endpoint](https://docs.stripe.com/webhooks/versioning), when it is not the one that your application makes its requests with:

```php
$stripe->webhooksHaveVersion('2025-03-31.basil');
```

```php [Signature]
public function webhooksHaveVersion(string $version): void
```

Events have that version from now on. It can go back to 2017-04-06, further than the versions that your application can make its requests with. One that the fake does not support **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception).

### webhookUpgrade() <Badge type="info" text="Since 0.16.0" /> {#webhook-upgrade}

The `webhookUpgrade` method compares your webhooks with what Stripe would have sent in another API version:

```php
$upgrade = $stripe->webhookUpgrade('2025-03-31.basil');

// Your application does its work...

echo $upgrade->report();
```

```php [Signature]
public function webhookUpgrade(string $version, array $types = ['*']): WebhookUpgrade
```

| Parameter | Meaning |
| --- | --- |
| `$version` | The API version to compare with. It takes the same versions as [`webhooksHaveVersion`](#webhooks-have-version). |
| `$types` | The types that your endpoint listens to, such as `['invoice.paid']`. All of them by default. |

The first call for a version begins to compare, so make it before your application does anything. Later calls for the same version continue with the same events. What your application receives stays the same.

**Returns** a [`WebhookUpgrade`](#webhook-upgrade-result).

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

## WebhookUpgrade <Badge type="info" text="Since 0.16.0" /> {#webhook-upgrade-result}

What your webhooks lose in another API version. [Upgrading the version of your endpoint](/guide/webhooks#upgrading-the-version-of-your-endpoint) explains how to use it. Each method **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when there was no event to compare.

### report() {#webhook-upgrade-report}

The `report` method returns everything as text:

```php
file_put_contents('webhook-upgrade.txt', $upgrade->report());
```

```php [Signature]
public function report(): string
```

### lostFields() {#lost-fields}

The `lostFields` method returns the fields that are gone, those with a value first:

```php
foreach ($upgrade->lostFields() as $field) {
    $field->path;  // data.object.current_period_end
    $field->nowIn; // data.object.items.data[].current_period_end
}
```

```php [Signature]
public function lostFields(): array
```

**Returns** a `list<LostField>`. Each is read-only:

| Property | Type | Meaning |
| --- | --- | --- |
| `$path` | `string` | Where it was in the event. Every entry of a list is `[]`. |
| `$events` | `array` | The types of the events that had it. |
| `$value` | `mixed` | What it was in one of these events. Null when it was empty in all of them. |
| `$nowIn` | `?string` | Where the other version has the same value, or the ID of the same object. Null when it is nowhere else. |
| `$since` | `?string` | The API version that took it away. Null when Stripe's specification does not say. |

### changedFields() {#changed-fields}

The `changedFields` method returns the fields that are still there, but say something else:

```php
foreach ($upgrade->changedFields() as $field) {
    echo "{$field->path} was {$field->before} and is {$field->after}";
}
```

```php [Signature]
public function changedFields(): array
```

**Returns** a `list<ChangedField>`. Each is read-only:

| Property | Type | Meaning |
| --- | --- | --- |
| `$path` | `string` | Where it is in the event. |
| `$events` | `array` | The types of the events in which it differs. |
| `$before` | `mixed` | What it is in one of these events now. |
| `$after` | `mixed` | What it is in the same event in the other version. |

### lostEvents() {#lost-events}

The `lostEvents` method returns the types that your endpoint no longer gets, each with its new name, or null when Stripe does not send it:

```php
$upgrade->lostEvents(); // ['app.install.created' => 'apps.install.created']
```

```php [Signature]
public function lostEvents(): array
```
