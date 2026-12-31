---
description: Test connected accounts, onboarding, application fees and transfers, and check that money reached the right account.
---

# Connect

## Introduction

With Stripe Connect, your platform takes payments for other businesses. Each connected account has its own payments, refunds, customers, cards, subscriptions and idempotency keys.

Expectations check your own account unless you name another one. Money that was taken on the wrong account therefore fails the test:

```php
$client->paymentIntents->create([
    'amount' => 10000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
], ['stripe_account' => 'acct_123']);

expect($stripe)->toHaveCaptured(10000, 'gbp', account: 'acct_123');
```

An account ID that your code only names, such as `acct_123`, is an account that is ready to use.

## Accounts that already exist

Use the `connectAccount` method when an account needs an ID or a country of your choice. It is ready at once, and your code makes no request:

```php
$stripe->connectAccount('acct_host', country: 'GB');
```

## Onboarding

To test what comes before an account is ready, create it through stripe-php:

```php
$account = $client->accounts->create(['type' => 'express', 'country' => 'GB']);

$account->charges_enabled; // false
```

Stripe refuses payments, card setups and transfers for an account that it still needs information about, and so does the fake. The `connectedAccount` method acts for the owner:

```php
$stripe->connectedAccount($account->id)->finishesOnboarding();                 // charges_enabled is true
$stripe->connectedAccount($account->id)->needsInformation('external_account'); // Stripe asks for more
$stripe->connectedAccount($account->id)->disconnects();                        // they leave your platform
```

To click through the page yourself, or with a browser test, run the [local server](/guide/local-server#connect-onboarding). It has a page at the `url` of an account link.

## Fees and transfers

Application fees, transfers, `transfer_data`, `on_behalf_of`, reversals and payouts move money between the balances. The account that receives a transfer needs the `transfers` capability.

A payment with a destination makes three objects:

1. the payment
2. the transfer
3. a payment of its own on the connected account, whose ID begins with `py_`

Reversing the transfer gives that last payment a refund, whose ID begins with `pyr_`. Find it with `refunds->retrieve()` and `stripe_account`.

::: warning Read the transfer and fee from the webhook
For an `automatic_async` payment, Stripe makes the transfer and the fee a moment after the payment. The fake shows `transfer` and `application_fee` on the charge at once, where Stripe leaves them empty at first. Let your application read them when the webhook arrives, or later.
:::

Stripe sends `application_fee.created` after `payment_intent.succeeded`, and so does the fake. For an `automatic_async` payment, `transfer.created` comes after it too.

Reversing a transfer works even when the connected account has paid the money out already, because most platforms have connected reserves. If yours has none, call `$stripe->connectedAccount($id)->hasNoReserves()`, and the reversal fails with `balance_insufficient`.

## Two platforms <Badge type="info" text="Since 0.14.0" /> {#two-platforms}

An application can use two Stripe accounts, each with its own secret key. Without more, all keys share the same data. The `accountWithKey` method keeps one apart, and returns a fake for it:

```php
$second = $stripe->accountWithKey('sk_test_second');

expect($second)->toHaveCaptured(2000, 'eur');
```

## Accounts in the v2 API

From stripe-php 19.1, `/v2/core/accounts` makes one account that can be a customer, take payments (`merchant`) and receive transfers (`recipient`):

```php
$account = $client->v2->core->accounts->create([
    'contact_email' => 'host@example.com',
    'dashboard' => 'none',
    'identity' => ['country' => 'gb'],
    'defaults' => [
        'responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'stripe'],
    ],
    'configuration' => [
        'merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]],
        'recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]],
    ],
    'include' => ['configuration.merchant', 'requirements'],
]);

$account->configuration->merchant->capabilities->card_payments->status; // restricted
```

The same method finishes its onboarding:

```php
$stripe->connectedAccount($account->id)->finishesOnboarding(); // active from now on

$stripe->lastEvent('v2.core.account[configuration.merchant].capability_status_updated');
```

The account works with `stripe_account`, `transfer_data` and `on_behalf_of` too. Keep these rules in mind:

- Most fields are null unless `include` names them, as at Stripe.
- An empty object has to be `new stdClass`.
- Persons and accounts can have [documents](https://docs.stripe.com/connect/handling-api-verification). Upload the file to `/v1/files` first, and Stripe's [test images](https://docs.stripe.com/connect/testing#test-file-tokens) work too. <Badge type="info" text="Since 0.15.0" />

### One account in both APIs <Badge type="info" text="Since 0.15.0" /> {#one-account-in-both-apis}

An account is the same one in `/v1/accounts` and `/v2/core/accounts`, whichever of them made it. What you change in one also changes in the other:

```php
$account = $client->accounts->create(['type' => 'express', 'country' => 'GB']);

$client->v2->core->accounts->update($account->id, ['contact_email' => 'host@example.com']);

$client->accounts->retrieve($account->id)->email; // host@example.com
```

Three things differ, as at Stripe:

- A person has one ID in `/v1` and another below `/v2`.
- Deleting an account with `/v1` closes it below `/v2`. An account that is also a customer has to be closed with `/v2/core/accounts/{id}/close`.
- Stripe needs up to ten minutes before a new account of `/v1` works below `/v2`. In the fake it works at once.

### Accounts as customers <Badge type="info" text="Since 0.15.0" /> {#accounts-as-customers}

An account with the `customer` configuration can pay you. Send its ID as `customer_account` where you would send a `customer`:

```php
$client->v2->core->accounts->update($account->id, [
    'configuration' => ['customer' => new stdClass],
]);

$client->subscriptions->create([
    'customer_account' => $account->id,
    'items' => [['price' => $price->id]],
]);
```

Stripe also makes a customer for it, which you find with `/v1/customers`. Its address, invoice settings and test clock come from the account, and changes go both ways.
