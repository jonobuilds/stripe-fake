---
description: Save a card, charge it later, set one up with a SetupIntent, and list or change a customer's cards.
---

# Saved cards

## Introduction

The fake remembers customers and their cards. Your code can save a card in one step and charge it in another, without any planning:

```php
$customer = $client->customers->create(['email' => 'sam@example.com']);
$card = $client->paymentMethods->attach('pm_card_visa', ['customer' => $customer->id]);

$client->paymentIntents->create([
    'amount' => 2500,
    'currency' => 'gbp',
    'customer' => $customer->id,
    'payment_method' => $card->id,
    'off_session' => true,
    'confirm' => true,
]);

expect($stripe)->toHaveCaptured(2500, 'gbp');
```

You can also save a card with a SetupIntent, or during a payment with `setup_future_usage`. Either way, the card is attached only once that succeeds.

### Cards that cannot be charged

As at Stripe, stripe-php throws an `InvalidRequestException` when your code charges a card that:

- belongs to another customer
- was detached
- was used once already without a customer

## Setting up a card

A SetupIntent saves a card without taking money. Use `nextSetup` to decide how the next one ends:

```php
$stripe->nextSetup()->declines('insufficient_funds'); // throws a CardException
$stripe->nextSetup()->requiresAction();               // the status is requires_action
$stripe->nextSetup()->succeedsButLosesResponse();     // the card is saved, but your code never hears of it
```

### In the browser

When the customer saves their card with Stripe.js, your application makes no request. The `browserSetup` method acts for that customer. Pass it the ID of the SetupIntent:

```php
$setup = $client->setupIntents->create(['customer' => $customer->id]);

$stripe->browserSetup($setup->id)->savesCard();

$client->setupIntents->retrieve($setup->id)->status; // succeeded
```

The customer can also do any of these:

```php
$stripe->browserSetup($setup->id)->savesBankAccount('pm_bacsDebit_success');
$stripe->browserSetup($setup->id)->declines('insufficient_funds');
$stripe->browserSetup($setup->id)->leaves();                  // they close the page during authentication
$stripe->browserSetup($setup->id)->completesAuthentication(); // they approve a setup at requires_action
$stripe->browserSetup($setup->id)->failsAuthentication();     // or they fail to
```

## Listing and changing cards

List a customer's cards as you would at Stripe. They come newest first and ten at a time, so a test shows whether your code reads every page:

```php
$client->customers->allPaymentMethods($customer->id);
```

You can change the details of a card too:

```php
$client->paymentMethods->update($card->id, ['card' => ['exp_month' => 5, 'exp_year' => 2031]]);
```

## Cards that the bank replaces <Badge type="info" text="Since 0.14.0" /> {#cards-that-the-bank-replaces}

When a bank gives your customer a new card, Stripe can update the saved one without a request of yours. The `renewCard` method does that, and returns the event `payment_method.automatically_updated`:

```php
$event = $stripe->renewCard($card->id, expMonth: 4, expYear: 2031, last4: '1881');
```

## Cards for a connected account <Badge type="info" text="Since 0.15.0" /> {#cards-for-a-connected-account}

A platform can keep the cards of its customers, and [share one](https://docs.stripe.com/connect/direct-charges-multiple-accounts) with a connected account to charge it there:

```php
$copy = $client->paymentMethods->create(
    ['customer' => $customer->id, 'payment_method' => $card->id],
    ['stripe_account' => 'acct_host'],
);
```

The copy has an ID of its own. It pays once, or again and again when you attach it to a customer of the connected account first.

## Test cards

To create a card, use a test token such as `tok_visa`, or attach a test card such as `pm_card_visa`. Card numbers are refused, because Stripe refuses them too unless your account may handle them. If yours may, call [`acceptsCardNumbers()`](/reference/api/setup#accepts-card-numbers) first.

These test cards behave differently once they are saved:

| Test card | What it does |
| --- | --- |
| `pm_card_chargeCustomerFail` | It can be attached, but every charge is declined. |
| `pm_card_authenticationRequired` | It always asks for authentication, so off-session charges fail with `authentication_required`. |
| `pm_card_authenticationRequiredOnSetup` | The same, until it has been set up for off-session use. On-session charges still ask for authentication. |
| `pm_card_authenticationRequiredSetupForOffSession` | Off-session charges succeed, and on-session ones ask for authentication. |
