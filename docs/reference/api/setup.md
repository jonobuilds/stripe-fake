---
description: Install the fake, clean up after a test, answer other endpoints and change the settings that apply to a whole test.
outline: deep
pageClass: api-reference
---

# Setup and settings

The class `JonoBuilds\StripeFake\StripeFake` is where everything starts. `install()` returns it, and every other method on these pages is called on that object or on what it returns.

## Setup

### install() {#install}

```php
public static function install(): StripeFake
```

Replaces stripe-php's HTTP client until the test ends. Call it once per test, before your code talks to Stripe.

```php
use JonoBuilds\StripeFake\StripeFake;

$stripe = StripeFake::install();
```

**Throws** [`LiveKeyRefused`](./exceptions#live-key-refused) when `Stripe::setApiKey()` holds a live key, and [`StripeFakeException`](./exceptions#stripe-fake-exception) when a fake is installed already. That one usually means that an earlier PHPUnit test has no [clean-up trait](#cleans-up-stripe-fake).

### finish() {#finish}

```php
public static function finish(): array
```

Puts the previous HTTP client back and forgets everything. The Pest plugin and the PHPUnit trait call it after every test, so you only need it in a test runner of your own.

**Returns** a `list<string>` with the problems that the test should fail on: requests that the fake could not answer, and planned outcomes that were never used. It is empty when there are none, or when no fake is installed.

### CleansUpStripeFake {#cleans-up-stripe-fake}

```php
use JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake;

final class CheckoutTest extends TestCase
{
    use CleansUpStripeFake;
}
```

A trait for PHPUnit test cases. After each test it calls [`finish()`](#finish) and fails the test if there were problems. Pest needs it only for tests kept outside the main tests directory.

## Other endpoints

### respondTo() {#respond-to}

```php
public function respondTo(string $method, string $path, array $body, int $status = 200): void
```

Answers an endpoint that the fake does not support. It also takes priority over one that it does.

| Parameter | Meaning |
| --- | --- |
| `$method` | The HTTP method, such as `'POST'`. |
| `$path` | The exact path, such as `'/v1/issuing/cards'`, without a host or query string. There are no wildcards. |
| `$body` | The JSON that Stripe would answer, as an array. |
| `$status` | The HTTP status. stripe-php throws an exception for 400 and above. |

The answer stays for the rest of the test. A second call for the same method and path replaces it.

```php
$stripe->respondTo('POST', '/v1/issuing/cards', ['id' => 'ic_1', 'object' => 'issuing.card']);
```

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the path could never match.

## Settings for one test

These apply from the call until the test ends.

### acceptsSmallAmounts() <Badge type="info" text="Since 0.6.0" /> {#accepts-small-amounts}

```php
public function acceptsSmallAmounts(): void
```

Turns off [Stripe's minimum amounts](https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts), for tests in which the amount does not matter. Stripe itself still refuses them.

### requiresShippingAddress() <Badge type="info" text="Since 0.6.0" /> {#requires-shipping-address}

```php
public function requiresShippingAddress(): void
```

Makes [`completes()`](./customers#checkout-completes) fail the test when the Checkout page asks for a shipping address and the test gives none. Without it, `completes()` goes on without an address.

### chargesTax() <Badge type="info" text="Since 0.5.0" /> {#charges-tax}

```php
public function chargesTax(float $percentage, string $type = 'vat', ?string $country = null): void
```

Says what [Stripe Tax](https://docs.stripe.com/tax/custom) charges, for tax calculations and for `automatic_tax` on invoices, subscriptions, Checkout, payment links and quotes. The fake knows no tax rates, so without this they fail the test. Call it once for each country in which you collect tax. Customers in other countries then pay no tax (`not_collecting`). Tax rates that your code creates itself do not need it.

| Parameter | Meaning |
| --- | --- |
| `$percentage` | From 0 to 100, such as `20`. |
| `$type` | What Stripe calls the tax, such as `'vat'`, `'gst'` or `'sales_tax'`. |
| `$country` | Where it is charged, such as `'GB'`. Everywhere without it. Since 0.9.0. |

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) for any other percentage.
