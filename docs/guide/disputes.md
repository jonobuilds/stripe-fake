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

Stripe's [test cards for disputes](/guide/test-cards#cards-with-a-dispute) work as well, such as `pm_card_createDispute`. Find the dispute of such a payment, then pass its ID to the `dispute` method:

```php
$id = $client->disputes->all()->data[0]->id;

$stripe->dispute($id)->isWon();
```

Stripe puts what it knows into the evidence of a new dispute, such as the name and email address of the customer and earlier refunds, and so does the fake since 0.18.0. Your application adds the rest.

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

## Rules <Badge type="info" text="Since 0.15.0" /> {#rules}

Rules of [Stripe Radar](https://docs.stripe.com/radar/rules) can block a payment, allow it, send it to review or ask for authentication. They are made in the Dashboard, so tell the fake which ones you have, in the same language:

```php
$rule = $stripe->hasRadarRule("Block if :card_country: = 'FR' and :amount_in_gbp: > 500");

$client->paymentIntents->create([/* ... */]); // throws CardException for such a payment

$charge->outcome->type; // blocked
$charge->outcome->rule; // $rule
```

From then on the rule decides about every payment by card. Counts such as `:total_charges_per_customer_daily:` come from the earlier payments of the test.

Stripe's two rules about scores are always on, so `pm_card_radarBlock` is blocked without a rule of yours.

### What Radar knows

The fake knows the card, the customer, the amounts and the metadata. A payment has a risk score of 20, or of 70 or 80 with a test card such as `pm_card_riskLevelElevated` or `pm_card_riskLevelHighest`. It cannot know where an IP address is, or a score such as `:fraudulent_dispute_score:`. If a rule asks for that, the test stops and says so. Give it before the payment:

```php
$stripe->radarSees(['risk_score' => 80, 'ip_country' => 'BR']);
```

A risk score from 75 on blocks the payment by itself, as at Stripe.

### Allow and block lists

Every account has [lists of Stripe](https://docs.stripe.com/radar/lists#default-lists), such as `email_blocklist`. Your code can put a customer on one:

```php
$list = $client->radar->valueLists->all(['alias' => 'email_blocklist'])->data[0];

$client->radar->valueListItems->create(['value_list' => $list->id, 'value' => 'eve@example.com']);
```

The next payment with that email address is declined with `generic_decline`, and its outcome has the reason `blocklist`. An allow list wins over every block.

::: tip A refund for fraud blocks the customer
As at Stripe, a refund with the reason `fraudulent` puts the card and the email addresses on the block lists. A later payment with the same test card is then blocked too. `fraud_details[user_report]=safe` on a charge does the opposite.
:::

### Payments that you do not process with Stripe

`radar->paymentEvaluations->create()` says what Radar thinks of a payment that another company processes. The score comes from the test card, or from `radarSees()`.

### What rules cannot do here

- They decide about payments by card. Direct debits, payments that open a page, payments in person and saving a card without a payment go through.
- A rule that asks for 3D Secure does nothing for a payment without the customer.
