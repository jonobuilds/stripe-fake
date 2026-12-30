---
description: Test chargebacks, fraud warnings and reviews, and decide how a dispute ends.
---

# Disputes and fraud

## Introduction

A cardholder can dispute a payment with their bank, weeks after they made it. Your code learns of it from a [webhook](/guide/webhooks). The `disputePayment` method makes that happen at once:

```php
$dispute = $stripe->disputePayment($payment->id, 'product_not_received');

$event = $stripe->lastEvent('charge.dispute.created');
```

Stripe takes the money back straight away. The [API reference](/reference/api/later#dispute-payment) lists every reason, and shows how to test an inquiry.

## Deciding a dispute

`disputePayment` returns the dispute. Say how the bank decides:

```php
$dispute->isWon();  // the money comes back
$dispute->isLost(); // or it stays with the customer
```

### Disputes from a test card

Stripe's test cards for disputes work as well, such as `pm_card_createDispute`. Find the dispute of such a payment, then pass its ID to the `dispute` method:

```php
$id = $client->disputes->all()->data[0]->id;

$stripe->dispute($id)->isWon();
```

The evidence `winning_evidence` and `losing_evidence` decides a dispute too, as in Stripe test mode.

## Direct debits <Badge type="info" text="Since 0.14.0" /> {#direct-debits}

A customer can have their bank take a direct debit back. Such a dispute is `lost` as soon as it begins, and evidence changes nothing:

```php
$stripe->disputePayment($payment->id);
```

The test accounts of Stripe do it as well, such as `pm_usBankAccount_dispute`, once the payment settles.

## Fraud warnings

A bank may warn that a payment is probably fraud, often before a dispute. The `warnOfFraud` method returns the event `radar.early_fraud_warning.created`:

```php
$event = $stripe->warnOfFraud($payment->id);
```

## Reviews

Stripe Radar can hold a payment until somebody looks at it. The `openReview` method returns the event `review.opened`:

```php
$event = $stripe->openReview($payment->id);
```

Your code can then approve the payment through stripe-php, or refund it.
