---
description: Install the fake, clean up after a test, answer other endpoints and change the settings that apply to a whole test.
outline: deep
pageClass: api-reference
---

# Setup and settings

The class `JonoBuilds\StripeFake\StripeFake` is where everything starts. `install` returns it. Every other method in this reference is called on that object, which the examples name `$stripe`, or on what one of its methods returns.

## Setup

### StripeFake::install() {#install}

The `install` method replaces the network until the test ends, and returns the fake. Call it once per test, before your code talks to Stripe:

```php
use JonoBuilds\StripeFake\StripeFake;

$stripe = StripeFake::install();
```

```php [Signature]
public static function install(): StripeFake
```

**Throws** [`LiveKeyRefused`](./exceptions#live-key-refused) when `Stripe::setApiKey()` holds a live key, and [`StripeFakeException`](./exceptions#stripe-fake-exception) when a fake is installed already. That one usually means that an earlier PHPUnit test has no [clean-up trait](#cleans-up-stripe-fake).

### StripeFake::finish() {#finish}

The `finish` method puts the previous HTTP client back and forgets everything. It also puts back the API key, client ID, account, API version and number of retries that the `Stripe` class of stripe-php had when you installed the fake. The Pest plugin and the PHPUnit trait call it after every test, so you only need it in a test runner of your own:

```php
$problems = StripeFake::finish();
```

```php [Signature]
public static function finish(): array
```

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

The `respondTo` method answers an endpoint that the fake does not support. It also takes priority over one that it does:

```php
$stripe->respondTo('GET', '/v1/capital/financing_offers', ['object' => 'list', 'data' => []]);
```

```php [Signature]
public function respondTo(string $method, string $path, array $body, int $status = 200): void
```

| Parameter | Meaning |
| --- | --- |
| `$method` | The HTTP method, such as `'POST'`. |
| `$path` | The exact path, such as `'/v1/capital/financing_offers'`, without a host or query string. There are no wildcards. |
| `$body` | The JSON that Stripe would answer, as an array. |
| `$status` | The HTTP status. stripe-php throws an exception for 400 and above. |

The answer stays for the rest of the test. A second call for the same method and path replaces it. A test fails when it was never used and your application asked for nearly the same path, such as `/v1/coupons` instead of `/v1/coupon`.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when the path could never match.

## Settings for one test

These apply from the call until the test ends.

### acceptsSmallAmounts() <Badge type="info" text="Since 0.6.0" /> {#accepts-small-amounts}

The `acceptsSmallAmounts` method turns off [Stripe's minimum amounts](https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts), for tests in which the amount does not matter. Stripe itself still refuses them:

```php
$stripe->acceptsSmallAmounts();
```

```php [Signature]
public function acceptsSmallAmounts(): void
```

### requiresShippingAddress() <Badge type="info" text="Since 0.6.0" /> {#requires-shipping-address}

The `requiresShippingAddress` method makes [`completes`](./customers#checkout-completes) fail the test when a Checkout page asks for a shipping address and the test gives none. Without it, `completes` goes on without an address:

```php
$stripe->requiresShippingAddress();
```

```php [Signature]
public function requiresShippingAddress(): void
```

### chargesTax() <Badge type="info" text="Since 0.5.0" /> {#charges-tax}

The `chargesTax` method says what [Stripe Tax](https://docs.stripe.com/tax/custom) charges. The fake knows no tax rates, so tax calculations and `automatic_tax` fail the test without it:

```php
$stripe->chargesTax(20);                // everywhere
$stripe->chargesTax(20, country: 'GB'); // in one country
$stripe->chargesTax(6.5, 'sales_tax', 'US', state: 'WA');                    // in one state
$stripe->chargesTax(10.35, 'sales_tax', 'US', state: 'WA', city: 'Seattle'); // in one city, with the tax of the state
$stripe->chargesTax(0, country: 'GB', taxCode: 'txcd_35010000');             // for books
```

```php [Signature]
public function chargesTax(float $percentage, string $type = 'vat', ?string $country = null, ?string $state = null, ?string $city = null, ?string $taxCode = null): void
```

It applies to tax calculations, and to `automatic_tax` on invoices, subscriptions, subscription schedules, Checkout, payment links and quotes. Tax rates that your code creates itself do not need it.

Call it once for each place in which you collect tax. Customers anywhere else then pay no tax (`not_collecting`). When several calls fit, one that names the tax code of the product comes first, and then the one with the closest place.

| Parameter | Meaning |
| --- | --- |
| `$percentage` | From 0 to 100, such as `20`. |
| `$type` | What Stripe calls the tax, such as `'vat'`, `'gst'` or `'sales_tax'`. |
| `$country` | Where it is charged, such as `'GB'`. Everywhere without it. Since 0.9.0. |
| `$state` | The code of a state or province, such as `'WA'`. Since 0.14.0. |
| `$city` | Such as `'Seattle'`. The percentage is the whole one there. Since 0.14.0. |
| `$taxCode` | Only for products with this [tax code](https://docs.stripe.com/tax/tax-codes), such as `'txcd_35010000'`. Since 0.14.0. |

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) for any other percentage.

### chargesSalesTax() <Badge type="info" text="Since 0.15.0" /> {#charges-sales-tax}

The `chargesSalesTax` method says what a state of the United States, its county, its city and its districts charge, one by one:

```php
$stripe->chargesSalesTax('NY', 4, county: ['Nassau' => 4.25], districts: ['Commuter District' => 0.375], in: 'Garden City');
$stripe->chargesSalesTax('NY', 0, taxCode: 'txcd_30011000'); // the state has no tax on clothes, and the others do
```

```php [Signature]
public function chargesSalesTax(string $state, float $percentage, array $county = [], array $city = [], array $districts = [], ?string $in = null, ?string $taxCode = null): void
```

The places are in `tax_breakdown` of the lines of a [tax calculation](https://docs.stripe.com/api/tax/calculations/line_items), when your code expands it, and in the [reports](/guide/reports) about tax. An invoice shows one tax with the sum, as with Stripe. It shows two when only some of the places tax the product.

| Parameter | Meaning |
| --- | --- |
| `$state` | The code of the state, such as `'NY'`. |
| `$percentage` | Of the state alone, such as `4`. |
| `$county` | Its name and percentage, such as `['Nassau' => 4.25]`. With `0`, Stripe shows it as `not_subject_to_tax`. |
| `$city` | The same for a city, such as `['New York (New York)' => 4.5]`. |
| `$districts` | The same for each district. |
| `$in` | The city in the address of the customer, such as `'Garden City'`. The whole state without it. |
| `$taxCode` | Only for products with this [tax code](https://docs.stripe.com/tax/tax-codes). Places that you leave out charge what they charge for other products. |

You can use it together with [`chargesTax()`](#charges-tax). For the same place and tax code, the last call counts. A tax code with 0% there is exempt in every place.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) for an unknown state, a place without a name, or a percentage below 0 or above 100 in all.

### chargesFees() <Badge type="info" text="Since 0.14.0" /> {#charges-fees}

The `chargesFees` method says what Stripe keeps of each payment. Your prices are in your contract with Stripe, so the fake takes nothing without it:

```php
$stripe->chargesFees(1.5, 20);                // 1.5% and 20 pence of each payment
$stripe->chargesFees(1.5, 20, dispute: 2000); // and £20.00 for a dispute
```

```php [Signature]
public function chargesFees(float $percentage, int $fixed = 0, int $dispute = 0, int $failedDebit = 0): void
```

| Parameter | Meaning |
| --- | --- |
| `$percentage` | Of each payment, from 0 to 100. |
| `$fixed` | For each payment, in the smallest unit of the currency in which your account is paid out. |
| `$dispute` | For each dispute, in the same unit. |
| `$failedDebit` | For each direct debit that fails days later, in the same unit. |

The fee is in `fee` and `fee_details` of the balance transaction. A refund gives none of it back.

### settlesIn() <Badge type="info" text="Since 0.14.0" /> {#settles-in}

The `settlesIn` method names the currency in which your account is paid out, which is `usd` without it. Payments in another currency are [converted](https://docs.stripe.com/currencies/conversions) to it, at the rates of your test:

```php
$stripe->settlesIn('gbp', ['usd' => 0.79, 'eur' => 0.83], conversionFee: 2);
```

```php [Signature]
public function settlesIn(string $currency, array $rates = [], float $conversionFee = 0.0): void
```

| Parameter | Meaning |
| --- | --- |
| `$currency` | In lowercase, such as `'gbp'`. |
| `$rates` | The `exchange_rate` of every other currency that the test uses, for amounts in the smallest unit of both. So 100 yen that are 48 pence have the rate `0.48`. Null for a currency that your account keeps. |
| `$conversionFee` | The percentage that Stripe takes for a conversion. |

A payment in a currency without a rate fails the test. So does a transfer to a connected account whose currency has none. Stripe converts such a payment to your currency, and the transfer to the account's.

### allowsOvercapture() <Badge type="info" text="Since 0.14.0" /> {#allows-overcapture}

The `allowsOvercapture` method lets your account [capture more than a card holds](https://docs.stripe.com/payments/overcapture), for payments that ask for it with `request_overcapture`. How much more depends on the brand of the card, your country and what your business sells, so the test names it:

```php
$stripe->allowsOvercapture(15); // 15% more
```

```php [Signature]
public function allowsOvercapture(float $percentage): void
```

Without it, `request_overcapture=if_available` fails the test.

### acceptsCardNumbers() <Badge type="info" text="Since 0.14.0" /> {#accepts-card-numbers}

The `acceptsCardNumbers` method lets your application send card numbers, which Stripe [refuses from most accounts](https://support.stripe.com/questions/enabling-access-to-raw-card-data-apis). The fake then takes the numbers of Stripe's common [test cards](/guide/test-cards), also those by country. Any other number fails the test:

```php
$stripe->acceptsCardNumbers();
```

```php [Signature]
public function acceptsCardNumbers(): void
```

### acceptsCardTokens() <Badge type="info" text="Since 0.15.0" /> {#accepts-card-tokens}

The `acceptsCardTokens` method lets your application save cards in the older way, with `createSource()` or the `source` of a customer. Stripe refused card tokens there in every account in which we tried it, so without this method the fake refuses them too:

```php
$stripe->acceptsCardTokens();
```

```php [Signature]
public function acceptsCardTokens(): void
```

Read [Older cards and bank accounts](/guide/saved-cards#older-cards-and-bank-accounts) for what works with them.

### switchesOff() <Badge type="info" text="Since 0.14.0" /> {#switches-off}

The `switchesOff` method names payment methods that are not switched on [in your Dashboard](https://dashboard.stripe.com/settings/payment_methods). Payments, setups, subscriptions and Checkout then refuse them as Stripe does. Without it, the fake takes every payment method that it knows:

```php
$stripe->switchesOff('klarna', 'sepa_debit');
```

```php [Signature]
public function switchesOff(string ...$types): void
```

A second call replaces the types of the first one.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) for `card` and for a type that the fake does not know.

### locatesIpAddress() <Badge type="info" text="Since 0.14.0" /> {#locates-ip-address}

The `locatesIpAddress` method says where Stripe finds an IP address. Stripe Tax uses it for a customer who has `tax[ip_address]` and no address:

```php
$stripe->locatesIpAddress('8.8.8.8', 'US', 'CA');
$stripe->locatesIpAddress('9.9.9.9', null); // Stripe cannot tell
```

```php [Signature]
public function locatesIpAddress(string $address, ?string $country, ?string $state = null): void
```

Without it, automatic tax by a public IP address stops the test. A private address, such as `10.0.0.1`, has no place, as at Stripe.

### hasCatalogue() <Badge type="info" text="Since 0.16.0" /> {#has-catalogue}

The `hasCatalogue` method gives your account the products and prices that you [copied from a Stripe sandbox](/guide/products#your-own-products-and-prices), with their real IDs. Call it before your code needs them:

```php
$stripe->hasCatalogue(__DIR__.'/stripe-catalogue.json');
```

```php [Signature]
public function hasCatalogue(array|string $catalogue): void
```

| Parameter | Meaning |
| --- | --- |
| `$catalogue` | The path of the file, or an array with `products`, `prices` and `meters`, each a list of objects as Stripe shows them. |

No events are recorded for them, and the test can still choose its day with [`timeStartsAt()`](./later#time-starts-at).

It **throws** a [`StripeFakeException`](./exceptions#stripe-fake-exception) when something is missing, such as the product of a price, or when the fake has one of the IDs already. Then nothing is added.

### hasRadarRule() <Badge type="info" text="Since 0.15.0" /> {#has-radar-rule}

The `hasRadarRule` method adds a rule of [Stripe Radar](/guide/disputes#rules), as you wrote it in the Dashboard. It decides about every payment by card from now on:

```php
$rule = $stripe->hasRadarRule("Block if :card_country: = 'FR'");
```

```php [Signature]
public function hasRadarRule(string $rule): string
```

`$rule` begins with `Block if`, `Allow if`, `Review if` or `Request 3D Secure if`. Stripe explains [the rest](https://docs.stripe.com/radar/rules/reference).

**Returns** the ID of the rule, which the charge names in `outcome.rule`.

**Throws** [`StripeFakeException`](./exceptions#stripe-fake-exception) when Radar could not read the rule.

### radarSees() <Badge type="info" text="Since 0.15.0" /> {#radar-sees}

The `radarSees` method gives what Radar knows about the payments from now on, and the fake cannot find out:

```php
$stripe->radarSees(['risk_score' => 80, 'ip_country' => 'BR']);
```

```php [Signature]
public function radarSees(array $attributes): void
```

`$attributes` has [Stripe's names](https://docs.stripe.com/radar/rules/supported-attributes). Null is for what Radar does not know either. Each call replaces the one before, and an empty array takes it back.

### radarSession() <Badge type="info" text="Since 0.16.0" /> {#radar-session}

The `radarSession` method returns the ID that `stripe.createRadarSession()` gives your page in the browser. Your application sends it as `radar_options[session]`:

```php
$session = $stripe->radarSession();

$client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'radar_options' => ['session' => $session],
]);
```

```php [Signature]
public function radarSession(?string $account = null): string
```

`$account` is a connected account, or your own when null. Any other ID is refused, as at Stripe.

### forwardsRequests() <Badge type="info" text="Since 0.16.0" /> {#forwards-requests}

The `forwardsRequests` method lets your account [forward a card](https://docs.stripe.com/payments/forwarding) to another payment processor, and says what that one answers. No request leaves the test:

```php
$stripe->forwardsRequests('https://pay.example/charges', '{"id":"ch_7"}', status: 201);
```

```php [Signature]
public function forwardsRequests(string $url, string $body = '{}', int $status = 200, array $headers = []): void
```

| Parameter | Meaning |
| --- | --- |
| `$url` | Where your application sends the card. |
| `$body` | What the other side answers. |
| `$status` | The HTTP status of the answer. |
| `$headers` | The headers of the answer, by name. |

Without it, `/v1/forwarding/requests` is refused with `forwarding_api_inactive`, as in an account that did not ask Stripe for access.

### hasCustomPaymentMethod() <Badge type="info" text="Since 0.15.0" /> {#has-custom-payment-method}

The `hasCustomPaymentMethod` method names a [custom payment method](https://docs.stripe.com/payments/payment-methods/custom-payment-methods) that you made in the Dashboard, so that a [payment record](/guide/payment-records) can use it:

```php
$stripe->hasCustomPaymentMethod('cpmt_cheque', 'Paper cheque');
```

```php [Signature]
public function hasCustomPaymentMethod(string $id, string $name): void
```

| Parameter | Meaning |
| --- | --- |
| `$id` | Its ID, which begins with `cpmt_`. |
| `$name` | What customers see. |

## Several Stripe accounts

### accountWithKey() <Badge type="info" text="Since 0.14.0" /> {#account-with-key}

The `accountWithKey` method adds another Stripe account of your own, for an application that uses two secret keys. Requests with this key go there, and all others to the first account. It returns a fake with the same methods:

```php
$second = $stripe->accountWithKey('sk_test_second');

expect($second)->toHaveCaptured(2000, 'eur');
```

```php [Signature]
public function accountWithKey(string $secretKey): StripeFake
```

Each account has its own customers, money, events and planned outcomes. The accounts share the time.

A live key **throws** [`LiveKeyRefused`](./exceptions#live-key-refused).
