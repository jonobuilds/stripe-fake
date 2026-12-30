---
description: Test Stripe Financial Connections, with bank accounts that customers connect, their balances, owners and transactions.
---

# Bank connections

## Introduction <Badge type="info" text="Since 0.12.0" />

With [Financial Connections](https://docs.stripe.com/financial-connections), customers show your application their bank account. Your code makes a session, and the customer signs in to their bank on Stripe's page. In a test, the `connectBank` method does that for them:

```php
$session = $client->financialConnections->sessions->create([
    'account_holder' => ['type' => 'customer', 'customer' => $customer->id],
    'permissions' => ['balances', 'ownership', 'transactions'],
]);

$bank = $stripe->connectBank($session->id);

$client->financialConnections->accounts->retrieve($bank->id)->status; // active
```

::: warning Partly compared with Stripe
Sessions were compared with Stripe test mode. Everything about accounts follows the documentation only, because a person has to sign in to connect one.
:::

## Describing the account

It is a current account at Stripe's test bank, unless you say something else:

```php
$bank = $stripe->connectBank($session->id, [
    'institution_name' => 'My Bank',
    'last4' => '1234',
]);
```

To find it again later in the test, use the `connectedBank` method with its ID.

## Balances, owners and transactions

Your application asks for fresh data with `accounts->refresh()`, and the bank answers later. Until then the refresh is `pending`:

```php
$client->financialConnections->accounts->refresh($bank->id, ['features' => ['balance']]);

$bank->refreshesBalance(6000, available: 5000);
```

There is one method for each kind of data, after your code has asked for it with `refresh()` or with `prefetch` in the session:

```php
$bank->refreshesOwnership([['name' => 'Jenny Rosen', 'email' => 'jenny@example.com']]);

$bank->refreshesTransactions([
    ['amount' => -1200, 'description' => 'Coffee', 'status' => 'pending'],
    ['amount' => 5000, 'description' => 'Salary'],
]);
```

Each returns its event, such as `financial_connections.account.refreshed_balance`. A bank that does not answer:

```php
$bank->failsToRefresh('balance');
```

After `accounts->subscribe()`, Stripe fetches transactions every day. In a test you call `refreshesTransactions`, without a request from your code. Give the `id` of an earlier transaction to change it, for example from `pending` to `posted`.

## Paying with the account <Badge type="info" text="Since 0.14.0" />

With the permission `payment_method`, the account can pay. Make a payment method from it:

```php
$method = $client->paymentMethods->create([
    'type' => 'us_bank_account',
    'us_bank_account' => ['financial_connections_account' => $bank->id],
    'billing_details' => ['name' => 'Jenny Rosen'],
]);
```

You can also name the account in `payment_method_data` of a payment or a setup, without a payment method.

Its payments go like those of [Stripe's test account that succeeds](/guide/payment-methods#direct-debits).

## Accounts that are lost

```php
$bank->isDeactivated();  // Stripe lost access, for example after a new password
$bank->isReactivated();  // the customer connected it again
$bank->isDisconnected(); // the customer took it back
```

Your application can disconnect an account too, with `accounts->disconnect()`. The fake then clears its balance and owners.

### Warnings before the end <Badge type="info" text="Since 0.14.0" />

Some banks end a connection after a while. Stripe knows the day, and warns your application 30 days before:

```php
$bank->willBeDeactivated(days: 40);

$stripe->timePasses('10 days'); // financial_connections.account.upcoming_deactivation
$stripe->timePasses('30 days'); // financial_connections.account.deactivated
```

### Account numbers that end <Badge type="info" text="Since 0.14.0" />

Some banks give Stripe a [tokenized account number](https://docs.stripe.com/financial-connections/tokenized-account-numbers) instead of the real one. When the customer takes it back, payment methods made from the account are blocked, and a payment fails with `bank_account_unusable`:

```php
$bank->hasTokenizedNumber('deactivated');
$bank->hasTokenizedNumber('transactable'); // the customer connected it again

$bank->numberExpires(days: 60);
```

A connected account can use the bank account for its payouts. The `givesToken` method returns the token that `stripe.collectBankAccountToken()` gives in the browser:

```php
$client->accounts->createExternalAccount($account->id, [
    'external_account' => $bank->givesToken(),
]);
```

When the number ends, payouts to that external account fail.

## What is not supported

- The account numbers themselves, which Stripe does not show either.
