---
description: Test payments in person with Stripe Terminal, from a card on the reader to a decline, a tip and a lost connection.
---

# Payments in person

## Introduction <Badge type="info" text="Since 0.12.0" />

With [Stripe Terminal](https://docs.stripe.com/terminal), your application sends a payment to a card reader, and the customer holds their card against it. In a test there is no reader and no customer, so the `reader` method does what they do:

```php
$client->terminal->readers->processPaymentIntent($reader->id, [
    'payment_intent' => $payment->id,
]);

$stripe->reader($reader->id)->presentsCard();

expect($stripe)->toHaveCaptured(1000, 'gbp');
```

The answer to your request only says that the reader is busy. Your application learns the result from a webhook or by looking the payment up, as it does at Stripe.

## Setting up a reader

Make a location and a reader first. The code `simulated-wpe` gives you one of Stripe's simulated readers:

```php
$location = $client->terminal->locations->create([
    'display_name' => 'Shop',
    'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB'],
]);

$reader = $client->terminal->readers->create([
    'registration_code' => 'simulated-wpe',
    'location' => $location->id,
]);
```

The payment has to allow the type `card_present`:

```php
$payment = $client->paymentIntents->create([
    'amount' => 1000,
    'currency' => 'gbp',
    'allowed_payment_method_types' => ['card_present'],
]);
```

That is its name since API version 2026-09-30.endive (stripe-php 22). Before that it is `payment_method_types`.

## Taking a payment

Each of these methods returns the webhook event that Stripe would send about the reader, ready to [sign and send to your application](/guide/webhooks):

```php
$event = $stripe->reader($reader->id)->presentsCard();

$event->type; // terminal.reader.action_succeeded
```

Pass the number of one of [Stripe's test cards](https://docs.stripe.com/terminal/references/testing#simulated-test-cards) to choose another card, and `tip` when the customer adds something to the amount:

```php
$stripe->reader($reader->id)->presentsCard('5555555555554444', tip: 200);
```

Stripe's own test helper `testHelpers->terminal->readers->presentPaymentMethod()` works too.

### Declined cards

The `declines` method makes the bank say no. The payment goes back to `requires_payment_method`, and your code can send it to the reader again:

```php
$stripe->reader($reader->id)->declines('insufficient_funds');

$client->terminal->readers->retrieve($reader->id)->action->failure_code; // card_declined
```

### Customers who change their mind

The reader shows a cancel button when your request had `enable_customer_cancellation`. The `cancels` method presses it:

```php
$stripe->reader($reader->id)->cancels();
```

To stop from your side, call `cancelAction()` on the reader through stripe-php.

### Collecting first and confirming later

With `collectPaymentMethod()`, the reader reads the card and waits. Your application then looks at the card, and confirms the payment with `confirmPaymentIntent()`:

```php
$client->terminal->readers->collectPaymentMethod($reader->id, ['payment_intent' => $payment->id]);
$stripe->reader($reader->id)->presentsCard(); // terminal.reader.action_updated

$client->terminal->readers->confirmPaymentIntent($reader->id, ['payment_intent' => $payment->id]);
```

## Connection problems

A reader without power or internet refuses everything that your code asks of it, with the code `terminal_reader_offline`:

```php
$stripe->reader($reader->id)->goesOffline();
$stripe->reader($reader->id)->comesOnline();
```

The `losesConnection` method breaks the connection while the reader asks the bank, so the payment fails:

```php
$stripe->reader($reader->id)->losesConnection();
```

## Saving a card

A card on a reader cannot be charged again by itself. Stripe makes a second one from it, for payments without the reader. Send a SetupIntent to the reader for that:

```php
$setup = $client->setupIntents->create([
    'customer' => $customer->id,
    'allowed_payment_method_types' => ['card_present'],
]);
$client->terminal->readers->processSetupIntent($reader->id, [
    'setup_intent' => $setup->id,
    'allow_redisplay' => 'always',
]);
$stripe->reader($reader->id)->presentsCard();

$client->terminal->readers->retrieve($reader->id)
    ->action->process_setup_intent->generated_card; // pm_...
```

A payment with `setup_future_usage` saves its card too, when the `process_config` of the request has `allow_redisplay`.

## Asking questions

With `collectInputs()`, a reader asks for a choice, a signature, an email address or a text. Give the answers in the order of the questions. A choice is answered with its ID, and null skips a question:

```php
$stripe->reader($reader->id)->entersInputs(['large', null]);
```

A question that you leave out gets an answer of the reader's own. When nobody answers, call `timesOut`:

```php
$stripe->reader($reader->id)->timesOut();
```

## What is not supported

- Interac, and refunds on a reader, which only Interac needs. Refund other payments [as usual](/guide/refunds).
- Test cards of eftpos, girocard and Cartes Bancaires, and the ones that ask for a PIN after a first try.
- Files, groups and plans for updating readers, and addresses in Japan without their Latin form.
- Readers that you connect with one of Stripe's SDKs. The fake makes the connection token, and the rest happens outside your PHP code.
