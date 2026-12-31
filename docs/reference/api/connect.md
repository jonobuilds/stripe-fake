---
description: Connected accounts that exist before the test, what their owners do, and Stripe Apps.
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

**Returns** a `ConnectedAccount`, with the methods below and the ID in its read-only property `$id`.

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

### connectedAccount()->refusesDocument() <Badge type="info" text="Since 0.15.0" /> {#refuses-document}

The `refusesDocument` method makes Stripe ask for another [identity document](/guide/connect#identity-documents), after your application sent one for a custom account:

```php
$stripe->connectedAccount($account->id)->refusesDocument('verification_document_expired');
```

```php [Signature]
public function refusesDocument(string $code = 'verification_document_not_readable', ?string $person = null): void
```

| Parameter | Meaning |
| --- | --- |
| `$code` | [A code](https://docs.stripe.com/connect/handling-api-verification#document-verification) that begins with `verification_document_`. |
| `$person` | The ID of a person, or `'company'` for the document of the company. Null for the representative of the account. |

The account names the reason in `requirements.errors`. Call `finishesOnboarding` for a document that Stripe finds right, also the first one.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when nobody sent a document.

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

## Connecting with a link

### agreeToConnect() <Badge type="info" text="Since 0.15.0" /> {#agree-to-connect}

The `agreeToConnect` method acts for the owner of an account that exists already. They open the link from `oauth->authorizeUrl()` and agree:

```php
$back = $stripe->agreeToConnect($link, 'acct_host');

$this->get($back); // your own route, which asks for the access token
```

```php [Signature]
public function agreeToConnect(string $url, ?string $account = null, string $country = 'US', ?string $returnUrl = null): string
```

| Parameter | Meaning |
| --- | --- |
| `$url` | The link that your application made. It can also be the link that [installs an app](/guide/connect#stripe-apps). |
| `$account` | The ID of their account. A new one when null. |
| `$country` | The two-letter code of its country. |
| `$returnUrl` | The address in the settings of your platform, for a link without `redirect_uri`. |

**Returns** the address that Stripe sends the browser to, with the `code`. The account is connected once your application uses the code, within five minutes.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when Stripe would not open the link.

### refuseToConnect() <Badge type="info" text="Since 0.15.0" /> {#refuse-to-connect}

The `refuseToConnect` method makes the owner say no:

```php
$back = $stripe->refuseToConnect($link); // ...?error=access_denied
```

```php [Signature]
public function refuseToConnect(string $url, ?string $returnUrl = null): string
```

**Returns** the address that Stripe sends the browser to.

## Stripe Apps

### hasApp() <Badge type="info" text="Since 0.15.0" /> {#has-app}

The `hasApp` method adds a [Stripe App](/guide/connect#stripe-apps) that was uploaded before the test, with what its manifest asks for:

```php
$app = $stripe->hasApp('app_shop', permissions: ['customer_read']);
```

```php [Signature]
public function hasApp(?string $id = null, array $permissions = [], array $contentSecurityPolicy = [], array $endpoints = [], bool $isPrivate = false, bool $usesOAuth = false, bool $isYours = true): App
```

| Parameter | Meaning |
| --- | --- |
| `$id` | It has to begin with `app_`. A new one when null. |
| `$permissions` | Such as `['customer_read']`. |
| `$contentSecurityPolicy` | URLs in `connect_src` and `image_src`. |
| `$endpoints` | URLs. |
| `$isPrivate` | Whether only your own account can install it. |
| `$usesOAuth` | Whether it gets an access token for each account that installs it. |
| `$isYours` | `false` for the app of another developer, who lets your platform install it on connected accounts. |

**Returns** an `App`, with the methods below and three read-only properties: its ID in `$id`, the `client_id` for OAuth in `$clientId`, and in `$signingSecret` the secret that signs `install_signature`.

### app() <Badge type="info" text="Since 0.15.0" /> {#app}

The `app` method finds an app from `hasApp`:

```php
$stripe->app('app_shop')->isUninstalledBy('acct_host');
```

```php [Signature]
public function app(string $id): App
```

### app()->isInstalledBy() <Badge type="info" text="Since 0.15.0" /> {#is-installed-by}

The `isInstalledBy` method makes the owner of an account install the app in the Dashboard, and allow what it asks for:

```php
$install = $stripe->app('app_shop')->isInstalledBy('acct_host');
```

```php [Signature]
public function isInstalledBy(?string $account = null): string
```

`$account` is a connected account, or null when your own account installs a private app.

**Returns** the ID of the install.

### app()->failsToInstall() <Badge type="info" text="Since 0.15.0" /> {#fails-to-install}

The `failsToInstall` method makes the next install end with the status `install_failed`:

```php
$stripe->app('app_shop')->failsToInstall();
```

```php [Signature]
public function failsToInstall(): void
```

### app()->hasNewVersion() <Badge type="info" text="Since 0.15.0" /> {#has-new-version}

The `hasNewVersion` method publishes a new version that asks for all that you name:

```php
$stripe->app('app_shop')->hasNewVersion(permissions: ['customer_read', 'event_read']);
```

```php [Signature]
public function hasNewVersion(array $permissions = [], array $contentSecurityPolicy = [], array $endpoints = []): void
```

What an account has not allowed yet is in the pending fields of its install, and `approval_required` is `true`.

### app()->isApprovedBy() <Badge type="info" text="Since 0.15.0" /> {#is-approved-by}

The `isApprovedBy` method makes the owner of an account allow everything that the newest version asks for:

```php
$stripe->app('app_shop')->isApprovedBy('acct_host');
```

```php [Signature]
public function isApprovedBy(?string $account = null): void
```

### app()->isUninstalledBy() <Badge type="info" text="Since 0.15.0" /> {#is-uninstalled-by}

The `isUninstalledBy` method makes the owner of an account remove the app in the Dashboard:

```php
$stripe->app('app_shop')->isUninstalledBy('acct_host');
```

```php [Signature]
public function isUninstalledBy(?string $account = null): void
```

Its access tokens stop working. An account that only an install link had connected is disconnected.
