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

A failed refund does not count as refunded, and Stripe takes no other refund of that payment. Give the money back in another way. The [`fails` method](/reference/api/later#last-refund-fails) lists every reason.

## Refunds that need the customer <Badge type="info" text="Since 0.14.0" /> {#refunds-that-need-the-customer}

Money that came by bank transfer, Boleto, Konbini or PromptPay cannot simply go back. Stripe asks the customer by email for a bank account, and the refund waits at `requires_action`. The customer needs an email address, or the refund `instructions_email`:

```php
$refund = $client->refunds->create(['payment_intent' => $payment->id]);

$refund->status; // requires_action

$stripe->lastRefund()->getsBankDetails(); // pending
$stripe->lastRefund()->succeeds();
```

Until the customer answers, your code can still cancel the refund.

If the customer never answers, the refund fails after 45 days. Stripe has an endpoint in test mode that does this at once, and so does the fake <Badge type="info" text="Since 0.15.0" />:

```php
$client->testHelpers->refunds->expire($refund->id); // failed
```

## Money left with you <Badge type="info" text="Since 0.15.0" /> {#money-left-with-you}

A customer can send more by bank transfer than they owe. Refund that from their cash balance, without a payment:

```php
$client->refunds->create([
    'origin' => 'customer_balance',
    'customer' => $customer->id,
    'amount' => 2000,
    'currency' => 'gbp',
]);

$stripe->lastRefund()->getsBankDetails();
$stripe->lastRefund()->succeeds();
```

Stripe asks for the bank account here too. The money leaves the cash balance at once, and comes back when the refund fails or is cancelled.

## Refunds of direct debits

Your code can refund a direct debit while it is still `processing`. The refund waits until the money has arrived:

```php
$refund = $client->refunds->create(['payment_intent' => $payment->id]);

$refund->status; // pending

$stripe->lastPayment()->settles();
$stripe->lastRefund()->succeeds();
```

When the bank refuses the debit, call `lastPayment()->failsToSettle()` instead. The refund then fails too.

## Reference numbers <Badge type="info" text="Since 0.14.0" /> {#reference-numbers}

A customer can ask their bank for a refund by its reference number. Stripe adds that to `destination_details` a while after the refund, and sends `refund.updated`:

```php
$event = $stripe->lastRefund()->getsReference();
```

::: tip When time passes
Refunds also move on by themselves with [`timePasses`](/guide/time): a pending one succeeds, one with `pm_card_refundFail` fails, and the refund of a card gets its reference number.
:::
