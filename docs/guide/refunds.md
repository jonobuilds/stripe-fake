---
description: Test refunds that succeed, are refused, stay pending or fail days later.
---

# Refunds

## Introduction

Refunds work without any planning. Refund a payment through stripe-php, then check how much was refunded:

```php
$client->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]);

expect($stripe)->toHaveRefunded(500, 'gbp');
```

Stripe's rules apply. You can refund a payment in several parts, but never more than was captured.

## Refused refunds

Use the `isRejected` method to make Stripe refuse the next refund, as it does when somebody has already refunded the payment in the Dashboard:

```php
$stripe->nextRefund()->isRejected('charge_already_refunded');
```

stripe-php throws an `InvalidRequestException`, and no money moves. The code can also be `charge_disputed` or `refund_disputed_payment`.

## Pending refunds

A refund can be accepted before any money has moved. Use the `staysPending` method, then finish the refund with `lastRefund`:

```php
$stripe->nextRefund()->staysPending();

// Run your own code here. The refund has the status "pending"...

$stripe->lastRefund()->succeeds();
```

A pending refund does not count as refunded until it succeeds.

## Refunds that fail later

Stripe can report a refund as `succeeded` and still mark it as `failed` days afterwards. Nothing is thrown, so your code learns of it from a [webhook](/guide/webhooks) or by looking the refund up:

```php
$stripe->lastRefund()->fails('lost_or_stolen_card');
```

A failed refund does not count as refunded. The [`fails` method](/reference/api/later#last-refund-fails) lists every reason.

::: tip Stripe's test cards for refunds
`pm_card_pendingRefund` and `pm_card_refundFail` work too. Time does not pass in a test, so call `succeeds` or `fails` yourself to finish them.
:::
