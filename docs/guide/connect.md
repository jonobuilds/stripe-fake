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

An account that your application makes and fills in itself has the `requirements` that Stripe lists for its country, type and capabilities. When it has everything, Stripe looks at it for about a minute:

```php
$account = $client->accounts->create([
    'type' => 'custom',
    'country' => 'US',
    'business_type' => 'individual',
    'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]],
]);

$account->requirements->currently_due; // ['business_profile.mcc', 'business_profile.url', ...]

// After your application has sent all of it:
$stripe->timePasses('1 minute'); // charges_enabled is true, and account.updated is sent
```

A payout to one of Stripe's [test bank accounts that fail](https://docs.stripe.com/connect/testing#account-numbers), such as `btok_us_verified_noAccount`, is `pending` at first and `failed` ten seconds later.

Stripe refuses payments, card setups and transfers for an account that it still needs information about, and so does the fake. The `connectedAccount` method acts for the owner:

```php
$stripe->connectedAccount($account->id)->finishesOnboarding();                 // charges_enabled is true
$stripe->connectedAccount($account->id)->needsInformation('external_account'); // Stripe asks for more
$stripe->connectedAccount($account->id)->disconnects();                        // they leave your platform
```

To click through the page yourself, or with a browser test, run the [local server](/guide/local-server#connect-onboarding). It has a page at the `url` of an account link.

## Accounts that connect themselves <Badge type="info" text="Since 0.15.0" /> {#oauth}

A business that has a Stripe account already can [let your platform use it](https://docs.stripe.com/connect/oauth-reference). Your application makes a link, the owner agrees at Stripe, and the browser comes back with a code. The `agreeToConnect` method does the part of the owner:

```php
$link = $client->oauth->authorizeUrl(['client_id' => 'ca_123', 'scope' => 'read_write', 'redirect_uri' => 'https://shop.example/connected']);

$back = $stripe->agreeToConnect($link, 'acct_host'); // https://shop.example/connected?scope=read_write&code=ac_...
```

Open `$back` in your application. It asks for the token, and the account is connected:

```php
$token = $client->oauth->token(['grant_type' => 'authorization_code', 'code' => $code]);

$token->stripe_user_id; // acct_host
```

The access token works as a secret key of that account. A code works once and for five minutes, and using it again ends the connection. `refuseToConnect` is for an owner who says no, and `oauth->deauthorize()` disconnects an account.

## Identity documents <Badge type="info" text="Since 0.15.0" /> {#identity-documents}

For a custom account your application collects the [documents](https://docs.stripe.com/connect/handling-api-verification#document-verification) itself. Upload one and name it on the person, or use a test token of Stripe:

```php
$client->accounts->updatePerson($account->id, $person->id, [
    'verification' => ['document' => ['front' => 'file_identity_document_success']],
]);
```

The person is `pending` until the test says what Stripe finds:

```php
$stripe->connectedAccount($account->id)->finishesOnboarding();                             // verified
$stripe->connectedAccount($account->id)->refusesDocument('verification_document_expired'); // Stripe asks for another one
```

## Payouts to debit cards <Badge type="info" text="Since 0.15.0" /> {#payouts-to-debit-cards}

An account can be [paid out to a debit card](https://docs.stripe.com/connect/payouts-debit-cards) as well as to a bank account:

```php
$stripe->fundsBecomeAvailable($account->id); // the account needs money first

$card = $client->accounts->createExternalAccount($account->id, ['external_account' => 'tok_visa_debit']);

$client->payouts->create(
    ['amount' => 1000, 'currency' => 'usd', 'method' => 'instant', 'destination' => $card->id],
    ['stripe_account' => $account->id],
);
```

Use [Stripe's test tokens](https://docs.stripe.com/connect/testing). A credit card is refused, and the payout to a token whose name ends in `_failure` fails when it arrives.

`tokens->create()` makes a token of a bank account with one of Stripe's [test numbers](https://docs.stripe.com/connect/testing#account-numbers).

## Fees and transfers

Take a payment for a seller, keep a fee and send them the rest:

```php
$seller = $stripe->connectAccount(country: 'GB');

$payment = $client->paymentIntents->create([
    'amount' => 10000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'application_fee_amount' => 1500,
    'transfer_data' => ['destination' => $seller->id],
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

$charge = $client->charges->retrieve($payment->latest_charge);

$client->applicationFees->retrieve($charge->application_fee)->amount; // 1500
```

You can also send money later with a transfer of its own, and take a part of it back:

```php
$stripe->fundsBecomeAvailable(); // your balance needs the money first

$transfer = $client->transfers->create([
    'amount' => 1000,
    'currency' => 'gbp',
    'destination' => $seller->id,
]);

$client->transfers->createReversal($transfer->id, ['amount' => 500]);
```

`on_behalf_of` and payouts of the account work too. The account that receives a transfer needs the `transfers` capability.

### What Stripe makes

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

## Webhooks of connected accounts <Badge type="info" text="Since 0.17.0" /> {#webhooks-of-connected-accounts}

At Stripe, a webhook endpoint hears either of your own account or of the accounts connected to it, and never of both. `deliverWebhooks` does the same. By default it sends the events of your own account. Use `connect` for the others:

```php
$stripe->deliverWebhooks($toYourEndpoint);
$stripe->deliverWebhooks($toYourConnectEndpoint, secret: 'whsec_connect', connect: true);
```

If both endpoints have the same address and secret in your application, send them everything in the order in which it happened:

```php
$stripe->deliverWebhooks($deliver, connect: null);
```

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

$card = $client->paymentMethods->attach('pm_card_visa', ['customer_account' => $account->id]);

$client->subscriptions->create([
    'customer_account' => $account->id,
    'items' => [['price' => $price->id]],
    'default_payment_method' => $card->id,
]);
```

Stripe also makes a customer for it, which you find with `/v1/customers`. Its address, invoice settings and test clock come from the account, and changes go both ways.

## Stripe Apps <Badge type="info" text="Since 0.15.0" /> {#stripe-apps}

From stripe-php 22, your code can [install a Stripe App](https://docs.stripe.com/api/apps/installs) on an account. Tell the fake about the app first, because apps are uploaded outside your code:

```php
$app = $stripe->hasApp('app_shop', permissions: ['customer_read']);

$install = $client->apps->installs->create(['app' => 'app_shop'], ['stripe_account' => 'acct_host']);

$install->status; // installing, and installed from then on
```

Stripe sends `apps.install.created` to the account and to yours. Before API version 2026-09-30.endive it is called `app.install.created`.

The app also does what happens in the Dashboard:

```php
$app->isInstalledBy('acct_other');
$app->hasNewVersion(permissions: ['customer_read', 'event_read']); // approval_required is true
$app->isApprovedBy('acct_other');
$app->isUninstalledBy('acct_other');
```

For an [install link](https://docs.stripe.com/stripe-apps/install-links), give it to `agreeToConnect`. The address that comes back has an `install_signature`, signed with `$app->signingSecret`. For an app with `usesOAuth: true` it has a `code` for the access token instead.

Nobody could install an app for a comparison, so this part follows Stripe's documentation.
