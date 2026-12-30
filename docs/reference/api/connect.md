---
description: Connected accounts that exist before the test, and what their owners do.
outline: deep
pageClass: api-reference
---

# Connected accounts

What the owner of a connected account does, and what Stripe finds out about them, where your application makes no request. [Connect](/guide/connect) shows how they work with payments and transfers.

## Accounts

### connectAccount() <Badge type="info" text="Since 0.5.0" /> {#connect-account}

The `connectAccount` method adds a connected account that your platform made before the test. It has given Stripe everything, and can take payments:

```php
$host = $stripe->connectAccount('acct_host', country: 'GB');

$host->id; // acct_host
```

```php [Signature]
public function connectAccount(?string $id = null, string $country = 'US'): ConnectedAccount
```

| Parameter | Meaning |
| --- | --- |
| `$id` | Such as the one in your database. It has to begin with `acct_`. A new one when null. |
| `$country` | The two-letter code, which also decides the currency that the account is paid out in. |

**Returns** a `ConnectedAccount`, with the three methods below and the ID in its read-only property `$id`.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the ID is not one of a connected account, or exists already.

### connectedAccount() <Badge type="info" text="Since 0.5.0" /> {#connected-account}

The `connectedAccount` method finds a connected account that exists already, so that you can act for its owner:

```php
$stripe->connectedAccount($account->id)->finishesOnboarding();
```

```php [Signature]
public function connectedAccount(string $id): ConnectedAccount
```

The account can be made with `/v1/accounts`, with `/v2/core/accounts` or with `connectAccount`.

## What happens to them

### connectedAccount()->finishesOnboarding() <Badge type="info" text="Since 0.5.0" /> {#finishes-onboarding}

The `finishesOnboarding` method makes the owner give Stripe everything on the page of the account link. Stripe has checked it, and the capabilities that you asked for become active:

```php
$stripe->connectedAccount($account->id)->finishesOnboarding();
```

```php [Signature]
public function finishesOnboarding(): void
```

Stripe sends `account.updated` and `capability.updated`, or for an account that you only send payouts to, the events of `/v2`.

### connectedAccount()->needsInformation() <Badge type="info" text="Since 0.5.0" /> {#needs-information}

The `needsInformation` method makes Stripe [ask for more information](https://docs.stripe.com/connect/handling-api-verification). Payments and payouts stop until it has that:

```php
$stripe->connectedAccount($account->id)->needsInformation('individual.verification.document');
```

```php [Signature]
public function needsInformation(string $requirement, string ...$requirements): void
```

Give one or more names. Call `finishesOnboarding` for the moment when the owner has given it.

### connectedAccount()->hasNoReserves() <Badge type="info" text="Since 0.14.0" /> {#has-no-reserves}

The `hasNoReserves` method is for a platform without [connected reserves](https://docs.stripe.com/connect/account-balances#understanding-connected-reserve-balances), as some platforms from before 2017 are. Reversing a transfer, or refunding a payment with `reverse_transfer`, then fails with `balance_insufficient` when the account has too little available:

```php
$stripe->connectedAccount($account->id)->hasNoReserves();
```

```php [Signature]
public function hasNoReserves(): void
```

Without this call the reversal works, and the balance of the account goes below zero.

### connectedAccount()->disconnects() <Badge type="info" text="Since 0.5.0" /> {#disconnects}

The `disconnects` method makes the owner disconnect the account from your platform, which cannot use it any more:

```php
$event = $stripe->connectedAccount($account->id)->disconnects();
```

```php [Signature]
public function disconnects(): WebhookEvent
```

**Returns** the event `account.application.deauthorized`.
