---
description: Connected accounts that exist before the test, and what their owners do.
outline: deep
pageClass: api-reference
---

# Connected accounts

What the owner of a connected account does, and what Stripe finds out about them, where your application makes no request. [Connected accounts](/reference/outcomes#connected-accounts) shows how they work with payments and transfers.

## Accounts

### connectAccount() <Badge type="info" text="Since 0.5.0" /> {#connect-account}

```php
public function connectAccount(?string $id = null, string $country = 'US'): ConnectedAccount
```

A connected account that your platform made before the test. It has given Stripe everything, and can take payments.

| Parameter | Meaning |
| --- | --- |
| `$id` | Such as the one in your database. It has to begin with `acct_`. A new one when null. |
| `$country` | The two-letter code, which also decides the currency that the account is paid out in. |

**Returns** a `ConnectedAccount`, with the three methods below and the ID in its read-only property `$id`.

```php
$host = $stripe->connectAccount('acct_host', country: 'GB');
```

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the ID is not one of a connected account, or exists already.

### connectedAccount() <Badge type="info" text="Since 0.5.0" /> {#connected-account}

```php
public function connectedAccount(string $id): ConnectedAccount
```

A connected account that exists already, made with `/v1/accounts`, with `/v2/core/accounts` or with `connectAccount()`.

## What happens to them

### finishesOnboarding() <Badge type="info" text="Since 0.5.0" /> {#finishes-onboarding}

```php
public function finishesOnboarding(): void
```

The owner has given Stripe everything on the page of the account link, and Stripe has checked it. The capabilities that you asked for become active. Stripe sends `account.updated` and `capability.updated`, or for an account that you only send payouts to, the events of `/v2`.

### needsInformation() <Badge type="info" text="Since 0.5.0" /> {#needs-information}

```php
public function needsInformation(string $requirement, string ...$requirements): void
```

Stripe [needs more information](https://docs.stripe.com/connect/handling-api-verification), and stops payments and payouts until it has that. Give one or more names, such as `'individual.verification.document'`. Call `finishesOnboarding()` for the moment when the owner has given it.

### disconnects() <Badge type="info" text="Since 0.5.0" /> {#disconnects}

```php
public function disconnects(): WebhookEvent
```

The owner disconnects the account from your platform, which cannot use it any more.

**Returns** the event `account.application.deauthorized`.
