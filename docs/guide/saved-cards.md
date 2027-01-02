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

A card works until the end of the month in which it expires. After that, Stripe's test mode declines it with `expired_card`, for payments, setups, invoices and renewals. Since 0.18.1, the fake does the same once [time has passed](/guide/time). Before that, it still charged the card:

```php
$client->paymentMethods->update($card->id, ['card' => ['exp_month' => date('n'), 'exp_year' => date('Y')]]); // this month

$stripe->timePasses('2 months');

$client->paymentIntents->create([/* … */ 'off_session' => true]); // throws a CardException with expired_card
```

The card is authenticated first, when the bank or your code asks for that. A subscription with a trial still starts, and its `pending_setup_intent` needs another card.

Only the time of the whole fake counts. As at Stripe, a card does not expire on a [test clock](/guide/subscriptions#test-clocks), and not by `renews()` either. To decline a card as expired without letting time pass, plan it:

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

## Cards for a connected account <Badge type="info" text="Since 0.15.0" /> {#cards-for-a-connected-account}

A platform can keep the cards of its customers, and [share one](https://docs.stripe.com/connect/direct-charges-multiple-accounts) with a connected account to charge it there:

```php
$copy = $client->paymentMethods->create(
    ['customer' => $customer->id, 'payment_method' => $card->id],
    ['stripe_account' => 'acct_host'],
);
```

The copy has an ID of its own. It pays once, or again and again when you attach it to a customer of the connected account first.

## Older cards and bank accounts <Badge type="info" text="Since 0.15.0" /> {#older-cards-and-bank-accounts}

Before payment methods, customers had [sources](https://docs.stripe.com/api/cards): cards with an ID that starts with `card_`, and bank accounts in the United States that start with `ba_`. If your application still has some, you can test it with `createSource`, `allSources`, `retrieveSource`, `updateSource`, `deleteSource` and `verifySource`.

Stripe no longer saves cards from tokens such as `tok_visa` in this way, except for accounts that may still do it. If yours may, call [`acceptsCardTokens()`](/reference/api/setup#accepts-card-tokens) first:

```php
$stripe->acceptsCardTokens();

$customer = $client->customers->create(['source' => 'tok_visa']);
$second = $client->customers->createSource($customer->id, ['source' => 'tok_mastercard']);

$client->customers->update($customer->id, ['default_source' => $second->id]);
```

A payment that is confirmed at once and names no payment method takes the `default_source` of the customer. Subscriptions and invoices take the first of these that is there:

1. the `default_payment_method` of the invoice, and then its `default_source`
2. the `default_payment_method` of the subscription, and then its `default_source`
3. the `invoice_settings.default_payment_method` of the customer, and then their `default_source`

Bank accounts can be saved in every account. The token `btok_us` gives one that has to be verified with the amounts 32 and 45, and `btok_us_verified` one that is verified:

```php
$bank = $client->customers->createSource($customer->id, ['source' => 'btok_us']);

$client->customers->verifySource($customer->id, $bank->id, ['amounts' => [32, 45]]);
```

Stripe does not debit these bank accounts any more. Charges and invoices refuse them, a new subscription stays `incomplete`, and a renewal fails without another attempt. To test direct debits that work, use [`us_bank_account`](/guide/payment-methods).

## Test cards

To create a card, use a test token such as `tok_visa`, or attach a test card such as `pm_card_visa`. Card numbers are refused, because Stripe refuses them too unless your account may handle them. If yours may, call [`acceptsCardNumbers()`](/reference/api/setup#accepts-card-numbers) first.

[Test cards](/guide/test-cards) lists them all with their numbers. These behave differently once they are saved:

| Test card | What it does |
| --- | --- |
| `pm_card_chargeCustomerFail` | It can be attached, but every charge is declined. |
| `pm_card_in` | It was issued in [India](#cards-from-india). It asks for authentication, and cannot be charged without the customer. |
| `pm_card_authenticationRequired` | It always asks for authentication, so off-session charges fail with `authentication_required`. |
| `pm_card_authenticationRequiredOnSetup` | The same, until it has been set up for off-session use. On-session charges still ask for authentication. |
| `pm_card_authenticationRequiredSetupForOffSession` | Off-session charges succeed, and on-session ones ask for authentication. |
