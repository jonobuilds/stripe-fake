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

### Payments without the customer

`off_session` says that the customer is not there. Besides `true`, it takes the kind of payment: `one_off`, or `recurring` for a payment that comes back. A bank that wants to ask the customer something then declines the payment with `authentication_required`, and stripe-php throws a `CardException`:

```php
$card = $client->paymentMethods->attach('pm_card_authenticationRequired', ['customer' => $customer->id]);

$client->paymentIntents->create([
    'amount' => 2500,
    'currency' => 'gbp',
    'customer' => $customer->id,
    'payment_method' => $card->id,
    'off_session' => 'recurring',
    'confirm' => true,
]); // throws a CardException
```

### Options of the card

These `payment_method_options[card]` say how your application saves and uses a card. The fake acts on them as Stripe does:

| Option | What it does |
| --- | --- |
| `request_three_d_secure` | With `any` or `challenge`, a payment or setup asks for [authentication](/guide/payments#authentication) although the bank does not. Without the customer it fails with `authentication_required`. |
| `setup_future_usage` | It goes before the `setup_future_usage` of the payment. `none` does not save the card. |
| `setup_credential_usage` | How you will use the card once it is saved. The charge shows it. |
| `stored_credential_usage` | How you use a saved card now. It needs `off_session=true` and a payment that is confirmed. The charge shows it. |
| `network` | The network that is charged, for a card that has two. |

Subscriptions and invoices take `request_three_d_secure` in `payment_settings`, and Checkout takes it with `setup_future_usage`. A subscription that always asks cannot renew by itself, because the customer is not there.

### Cards past their expiry date {#expired-cards}

A saved card can still be charged after its expiry date. Stripe leaves that to the bank, which has often sent a new card with the same number by then. The fake does the same, so a renewal does not fail because time has passed. To test an expired card, plan the decline:

```php
$stripe->nextConfirmation()->declines('expired_card');
```

Use [`failsToRenew('expired_card')`](/guide/subscriptions#every-step) for the renewal of a subscription, or [`renewCard`](#cards-that-the-bank-replaces) for a bank that sends a new card.

### Cards from India {#cards-from-india}

India has [rules of its own](https://docs.stripe.com/india-recurring-payments) for charging a card without the customer. `pm_card_in` follows them as in Stripe's test mode:

- Every payment with the customer, and every setup, asks for authentication.
- With `off_session` set to `true` or `recurring`, Stripe refuses the payment with an `InvalidRequestException`, because it names no mandate. With `one_off` the card is declined with `authentication_required`.
- A subscription starts as `incomplete` until the customer authenticates. Every renewal waits for them again: the subscription is `past_due`, and its payment is at `requires_action`.

You can ask for a mandate with `payment_method_options[card][mandate_options]` on a payment that saves the card, or on a setup. Subscriptions fill it in by themselves. The mandate of a test card stays `pending`, so a payment that names it fails with `payment_intent_mandate_invalid`.

```php
$payment = $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'inr',
    'customer' => $customer->id,
    'payment_method' => 'pm_card_in',
    'setup_future_usage' => 'off_session',
    'confirm' => true,
    'return_url' => 'https://example.com',
]);

$payment->status; // requires_action
$stripe->browser($payment->id)->completesAuthentication();
```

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

## Test cards

To create a card, use a test token such as `tok_visa`, or attach a test card such as `pm_card_visa`. Card numbers are refused, because Stripe refuses them too unless your account may handle them. If yours may, call [`acceptsCardNumbers()`](/reference/api/setup#accepts-card-numbers) first.

These test cards behave differently once they are saved:

| Test card | What it does |
| --- | --- |
| `pm_card_chargeCustomerFail` | It can be attached, but every charge is declined. |
| `pm_card_in` | It was issued in [India](#cards-from-india). It asks for authentication, and cannot be charged without the customer. |
| `pm_card_authenticationRequired` | It always asks for authentication, so off-session charges fail with `authentication_required`. |
| `pm_card_authenticationRequiredOnSetup` | The same, until it has been set up for off-session use. On-session charges still ask for authentication. |
| `pm_card_authenticationRequiredSetupForOffSession` | Off-session charges succeed, and on-session ones ask for authentication. |
