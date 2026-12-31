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

### Purchases that ask by themselves <Badge type="info" text="Since 0.14.0" />

With `asksAboutPurchases`, every purchase asks your application, also those of Stripe's test helpers. Send the event to your route, and return its answer:

```php
$stripe->asksAboutPurchases(function ($event) {
    $webhook = $event->signedWith('whsec_test');

    return $this->call('POST', '/stripe/webhook', server: [
        'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
        'CONTENT_TYPE' => 'application/json',
    ], content: $webhook->payload)->json(); // ['approved' => true]
});
```

Return null when your application would take longer than two seconds.

On the [local server](/guide/local-server), pass `true` instead of a function. The server then sends the event to your webhook endpoint, and reads the answer from its response.

### Purchases that Stripe refuses

Stripe does not ask your application when the card is inactive or a spending control says no. The `requests` method then returns `issuing_authorization.created`, with an authorisation that was declined:

```php
$client->issuing->cards->update($card->id, [
    'spending_controls' => ['blocked_categories' => ['bakeries']],
]);

$event = $stripe->issuedCard($card->id)->requests(500, ['merchant_data' => ['category' => 'bakeries']]);

$event->type; // issuing_authorization.created
```

For a refusal that the fake cannot work out, call `isDeclined`:

```php
$stripe->issuedCard($card->id)->isDeclined(5000, 'insufficient_funds');
```

### PINs <Badge type="info" text="Since 0.14.0" />

The `entersPin` method pays with the card and its PIN. The third wrong PIN in a row blocks the card, until your application makes it active again:

```php
$person = $stripe->issuedCard($card->id);

$person->entersPin(5000); // approved
$person->entersPin(5000, isRight: false); // declined with verification_failed
```

In the United Kingdom, Ireland and France, terminals check the PIN by themselves. With `isOffline`, a wrong PIN is null the first two times, because Stripe does not hear of it. The third blocks only the PIN, until your application changes it.

### Cardholders whom Stripe asks for more <Badge type="info" text="Since 0.14.0" />

Stripe can need more information about a cardholder. Until your application sends it, all their cards are declined:

```php
$stripe->issuedCardholder($cardholder->id)->needs('individual.verification.document');

$client->issuing->cardholders->retrieve($cardholder->id)->requirements->past_due;
```

Some programs need the name of a person, and when they accepted the terms for authorized users. After `checksCardholders`, the fake looks for those itself, and lists what is missing in `requirements`:

```php
$stripe->checksCardholders();
```

A new cardholder is `under_review` for a few seconds first, as at Stripe. Let time pass with `$stripe->timePasses('10 seconds')` to see what is missing in the `issuing_cardholder.updated` event.

### Fraud challenges <Badge type="info" text="Since 0.14.0" />

After `challengesFraud`, a purchase with a high risk is declined, and Stripe asks the cardholder in a text message. Give the risk with `risk_assessment` in the test helper, and answer for the cardholder with `testHelpers->issuing->authorizations->respond()`. A cardholder without a phone number in a country that Stripe can reach gets no message.

```php
$stripe->challengesFraud();
```

## The balance of Issuing <Badge type="info" text="Since 0.14.0" />

Purchases use no money until your test puts some into the Issuing balance. From then on, a purchase that costs more is declined with `insufficient_funds`. Move money there with a top-up or a payout that names the balance, or with Stripe's test helper `test_helpers/issuing/fund_balance` in euros and pounds:

```php
$topUp = $client->topups->create([
    'amount' => 50000, 'currency' => 'usd', 'description' => 'Cards', 'destination_balance' => 'issuing',
]);
$stripe->topUp($topUp->id)->succeeds();

$client->balance->retrieve()->issuing->available[0]->amount; // 50000
```

A card with a `financial_account` spends the money of that [financial account](/guide/treasury) instead. As soon as your account has an open one that may issue cards, every new card has to name it.

## Taking the money

An approved purchase only holds the money. Stripe's test helpers do the rest, and make the transactions:

```php
$helpers = $client->testHelpers->issuing;

$authorization = $helpers->authorizations->create(['card' => $card->id, 'amount' => 2500]);
$helpers->authorizations->capture($authorization->id);

$client->issuing->transactions->all(['card' => $card->id])->data[0]->amount; // -2500
```

`increment()`, `reverse()`, `expire()` and refunds work in the same way. A purchase that nobody captures expires after seven days when [time passes](/guide/time).

### Other currencies <Badge type="info" text="Since 0.14.0" />

The fake knows no exchange rates, and Stripe's test helper declines a purchase in another currency with `not_allowed`. To see one that goes well, give both amounts to the `requests` method. The rest of its life uses that rate:

```php
$purchase = $stripe->issuedCard($card->id);

$purchase->requests(1100, ['merchant_amount' => 1000, 'merchant_currency' => 'eur']);
$purchase->answers(approved: true);
```

`createForceCapture()` takes money in another currency without asking. Give the rate with [`hasExchangeRate()`](/reference/api/v2#has-exchange-rate) first.

### Cards that end by themselves <Badge type="info" text="Since 0.14.0" />

A virtual card with `lifecycle_controls` is cancelled after the number of payments that you set:

```php
$card = $client->issuing->cards->create([
    'cardholder' => $cardholder->id,
    'currency' => 'usd',
    'type' => 'virtual',
    'status' => 'active',
    'lifecycle_controls' => ['cancel_after' => ['payment_count' => 1]],
]);
```

## Disputes

Your application disputes a purchase with `issuing->disputes->create()` and `submit()`. The card network then decides:

```php
$stripe->issuedDispute($dispute->id)->isWon();                          // the money comes back
$stripe->issuedDispute($dispute->id)->isLost('transaction_authorized'); // the seller keeps it
```

A dispute that you make but never submit ends with `expires`.

Stripe's own words for its test mode work too. With the explanation `winning_evidence` or `losing_evidence`, the dispute ends as soon as you submit it. Each reason needs its own evidence, and `submit()` says which part is missing.

## Phone wallets

To see a card arrive in a wallet, and to read its `issuing_token.created` event:

```php
$stripe->issuedCard($card->id)->isAddedTo('apple_pay');
```

## What is not supported

- What a `pin` is, which Stripe never shows. Its test mode uses 0000 for every card, and your test says whether the right one was entered.
- Fraud challenges by email, which Stripe has in a private preview.
- How risky a cardholder or a purchase is. Your test says so with `issuedCardholder()` and `risk_assessment`.
- Exchange rates. A purchase in another currency needs both amounts, or a rate from `hasExchangeRate()`.
