---
description: Test cards that your application issues with Stripe Issuing, from purchases and real-time requests to disputes.
---

# Issued cards

## Introduction <Badge type="info" text="Since 0.12.0" />

With [Stripe Issuing](https://docs.stripe.com/issuing), your application gives cards to people, such as your staff, and decides what they can buy. In a test, the `issuedCard` method uses the card in a shop:

```php
$event = $stripe->issuedCard($card->id)->requests(5000);

$event->type; // issuing_authorization.request
```

::: warning Not compared with Stripe
Issuing follows Stripe's documentation only. The account used for comparing the fake with Stripe does not have it.
:::

## Issuing a card

Make the cardholder and the card through stripe-php:

```php
$cardholder = $client->issuing->cardholders->create([
    'name' => 'Jenny Rosen',
    'email' => 'jenny@example.com',
    'billing' => ['address' => [
        'line1' => '123 Main Street', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111', 'country' => 'US',
    ]],
]);

$card = $client->issuing->cards->create([
    'cardholder' => $cardholder->id,
    'currency' => 'usd',
    'type' => 'virtual',
    'status' => 'active',
]);
```

Send physical cards with Stripe's test helpers, such as `testHelpers->issuing->cards->shipCard()` and `deliverCard()`.

## Approving purchases

At each purchase, Stripe asks your application whether it is all right. The `requests` method returns that event. Send it to your webhook route, and tell the fake what your application answered:

```php
$card = $stripe->issuedCard($cardId);

$webhook = $card->requests(5000)->signedWith('whsec_test');
// Send it to your route, and read "approved" in the answer...

$card->answers(approved: true);
```

Your application can also call `issuing->authorizations->approve()` or `decline()`. In both cases, Stripe then sends `issuing_authorization.created`.

When your application takes longer than two seconds, Stripe decides without it:

```php
$stripe->issuedCard($card->id)->timesOut();
$stripe->issuedCard($card->id)->timesOut(isApproved: true); // if your settings at Stripe say so
```

### Purchases that Stripe refuses

Stripe does not ask your application when the card is inactive or a spending control says no. The `requests` method then returns `issuing_authorization.created`, with an authorisation that was declined:

```php
$client->issuing->cards->update($card->id, [
    'spending_controls' => ['blocked_categories' => ['bakeries']],
]);

$event = $stripe->issuedCard($card->id)->requests(500, ['merchant_data' => ['category' => 'bakeries']]);

$event->type; // issuing_authorization.created
```

For a refusal that the fake cannot work out, such as too little money, call `isDeclined`:

```php
$stripe->issuedCard($card->id)->isDeclined(5000, 'insufficient_funds');
```

## Taking the money

An approved purchase only holds the money. Stripe's test helpers do the rest, and make the transactions:

```php
$helpers = $client->testHelpers->issuing;

$authorization = $helpers->authorizations->create(['card' => $card->id, 'amount' => 2500]);
$helpers->authorizations->capture($authorization->id);

$client->issuing->transactions->all(['card' => $card->id])->data[0]->amount; // -2500
```

`increment()`, `reverse()`, `expire()` and refunds work in the same way. A purchase that nobody captures expires after seven days when [time passes](/guide/time).

## Disputes

Your application disputes a purchase with `issuing->disputes->create()` and `submit()`. The card network then decides:

```php
$stripe->issuedDispute($dispute->id)->isWon();                          // the money comes back
$stripe->issuedDispute($dispute->id)->isLost('transaction_authorized'); // the seller keeps it
```

A dispute that you make but never submit ends with `expires`.

## Phone wallets

To see a card arrive in a wallet, and to read its `issuing_token.created` event:

```php
$stripe->issuedCard($card->id)->isAddedTo('apple_pay');
```

## What is not supported

- A balance for Issuing. Purchases do not use up any money, so say so with `isDeclined`.
- Currency conversion, fraud challenges and `lifecycle_controls`, which are kept but not used.
- Cards that spend from a [financial account](/guide/treasury). You can link one, but its balance does not change.
