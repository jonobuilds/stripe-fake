---
description: Test payments that were made without Stripe, such as cash and cheques, and invoices that are paid in parts.
---

# Payments made elsewhere

## Introduction <Badge type="info" text="Since 0.15.0" /> {#introduction}

Some customers pay in cash, by cheque or through another company. Your code tells Stripe about such a payment with a [payment record](https://docs.stripe.com/payments/payment-records), and the fake keeps it as Stripe does:

```php
$record = $client->paymentRecords->reportPayment([
    'amount_requested' => ['value' => 5000, 'currency' => 'gbp'],
    'customer_details' => ['customer' => $customer->id],
    'payment_method_details' => ['type' => 'custom', 'custom' => ['display_name' => 'Cash']],
    'processor_details' => ['type' => 'custom', 'custom' => ['payment_reference' => 'till-7']],
    'initiated_at' => time(),
    'outcome' => 'guaranteed',
    'guaranteed' => ['guaranteed_at' => time()],
]);

$record->amount_guaranteed->value; // 5000
```

Nothing needs planning. Your code reports what happened, also later: another attempt, how an attempt ended, or a refund. Stripe has payment records from API version 2025-10-29.clover on, and sends no events for them.

## Paying an invoice

Attach the record to an open invoice. When it covers what is left, the invoice is paid:

```php
$client->invoices->attachPayment($invoice->id, ['payment_record' => $record->id]);

$client->invoices->retrieve($invoice->id)->status; // paid
```

The record needs the same customer as the invoice. If the payment is still open, the invoice waits until your code reports that it failed or attaches another one.

An invoice that you mark as paid with `paid_out_of_band` gets a payment record by itself, as at Stripe.

## Paying in parts

An invoice can have several payments, by card or made elsewhere. `amount_remaining` says what is left:

```php
$client->invoices->attachPayment($invoice->id, ['payment_intent' => $deposit->id]);

$client->invoices->retrieve($invoice->id)->amount_remaining; // 4000

$client->invoices->pay($invoice->id); // charges the rest
```

The invoice of a subscription that Stripe collects by itself takes only a payment of the whole amount.

An invoice of which a part was paid can no longer be voided. A credit note can lower the rest, give money back, or do both.

## Refunds

Report a refund that you gave yourself. Name it in a credit note if the payment was for an invoice:

```php
$client->paymentRecords->reportRefund($record->id, [
    'processor_details' => ['type' => 'custom', 'custom' => ['refund_reference' => 'till-7-back']],
    'outcome' => 'refunded',
    'refunded' => ['refunded_at' => time()],
]);
```

## Custom payment methods

A [custom payment method](https://docs.stripe.com/payments/payment-methods/custom-payment-methods) that you made in the Dashboard has an ID. Tell the fake its name, and a record can use it:

```php
$stripe->hasCustomPaymentMethod('cpmt_cheque', 'Paper cheque');
```

## Records of payments through Stripe

A payment with a [shared payment token](/guide/shared-payments) has a payment record too, which `payment_record` names. Any other payment by card has none, as in Stripe test mode.
