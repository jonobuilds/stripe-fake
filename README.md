<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/jonobuilds/stripe-fake/main/docs/public/logo-dark.svg">
    <img src="https://raw.githubusercontent.com/jonobuilds/stripe-fake/main/docs/public/logo.svg" alt="stripe-fake" height="64">
  </picture>
</h1>

[![Latest version](https://img.shields.io/packagist/v/jonobuilds/stripe-fake)](https://packagist.org/packages/jonobuilds/stripe-fake)
[![Downloads](https://img.shields.io/packagist/dt/jonobuilds/stripe-fake)](https://packagist.org/packages/jonobuilds/stripe-fake)
[![Licence](https://img.shields.io/packagist/l/jonobuilds/stripe-fake)](LICENSE)

Test your Stripe code in Pest or PHPUnit, with no network, no Stripe account and no real API keys.

Your application keeps using the official `stripe/stripe-php` library and its real `StripeClient`. During a test, stripe-fake answers every request in place of the network, and remembers what happened so that you can check it:

```php
use JonoBuilds\StripeFake\StripeFake;

it('does not ship the order when the card is declined', function () {
    $stripe = StripeFake::install();
    $stripe->nextConfirmation()->declines('insufficient_funds');

    $this->post('/orders/1001/pay', ['payment_method' => 'pm_card_visa'])
        ->assertSessionHasErrors('card');

    expect($stripe)->toHaveCapturedTimes(0);
});
```

**[Read the documentation](https://jonobuilds.github.io/stripe-fake/guide/getting-started)** · [Examples](https://jonobuilds.github.io/stripe-fake/examples/) · [Cheat sheet](https://jonobuilds.github.io/stripe-fake/reference/outcomes) · [API reference](https://jonobuilds.github.io/stripe-fake/reference/api/) · [Changelog](https://jonobuilds.github.io/stripe-fake/reference/changelog)

> [!NOTE]
> This is an unofficial package. It is not affiliated with or endorsed by Stripe or Pest. Names and behaviour may still change before version 1.0.

## Installation

You need PHP 8.3 or later, and any stripe-php release from 12.8.1 to 24.0.0.

```bash
composer require --dev jonobuilds/stripe-fake
```

It works with Pest 3, 4 and 5. Pest finds the plugin by itself, and Laravel needs no setup. You need no Stripe keys. Make one up that begins with `sk_test_`, such as `sk_test_example`. Live keys are refused.

In PHPUnit, add the `JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake` trait to your test case.

Tests in [other languages](https://jonobuilds.github.io/stripe-fake/guide/other-languages) can use the fake too, through a [local server](https://jonobuilds.github.io/stripe-fake/guide/local-server) from npm (`npx stripe-fake`) or in [Docker](https://jonobuilds.github.io/stripe-fake/guide/docker). [JavaScript](https://jonobuilds.github.io/stripe-fake/guide/javascript), [Python](https://jonobuilds.github.io/stripe-fake/guide/python), [Ruby](https://jonobuilds.github.io/stripe-fake/guide/ruby), [Go](https://jonobuilds.github.io/stripe-fake/guide/go) and [Rust](https://jonobuilds.github.io/stripe-fake/guide/rust) have a helper that starts it for your tests. That is experimental.

## Usage

Every test follows the same three steps: install the fake, run your code, then check the money.

```php
$stripe = StripeFake::install();

// Run your own code here...

expect($stripe)
    ->toHaveCaptured(10000, 'gbp')
    ->toHaveCapturedOnce();
```

Amounts are in the smallest unit of the currency, so `10000` is £100.00. Everything resets after each test.

### Choosing what goes wrong

Every payment succeeds unless you say otherwise. Plan another outcome before your code runs:

```php
$stripe->nextConfirmation()->declines('insufficient_funds'); // throws a CardException
$stripe->nextConfirmation()->requiresAction();               // the bank asks for authentication
$stripe->nextConfirmation()->succeedsButLosesResponse();     // the money is taken, but the answer is lost
```

### Acting for the customer

Your code makes no request when a customer pays in the browser or on Stripe's page. Your test does it for them:

```php
$stripe->browser($payment->id)->pays();
$stripe->checkout($session->id)->completes();
```

### Skipping ahead in time

Renewals, late refunds and disputes happen days or weeks later. In a test they happen when you say so:

```php
$stripe->timePasses('32 days'); // renewals, retries and everything else that is due

$stripe->subscription($subscription->id)->failsToRenew();
$stripe->lastRefund()->fails('lost_or_stolen_card');
```

### Sending webhooks

The fake records the events that Stripe would have sent. Send them all to your own route, signed and in order. In Laravel:

```php
$stripe->deliverWebhooks(fn ($webhook) => $this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk());
```

Stripe can also send webhooks twice, or in another order. `$stripe->webhooksArrive('reversed')` [tries that](https://jonobuilds.github.io/stripe-fake/guide/webhooks#repeated-events-and-other-orders).

Or pick a single one with `$stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_test')`.

## Documentation

| To test | Read |
| --- | --- |
| Your first payment | [Getting started](https://jonobuilds.github.io/stripe-fake/guide/getting-started) |
| Declines, authentication and captures | [Payments](https://jonobuilds.github.io/stripe-fake/guide/payments) |
| Refunds | [Refunds](https://jonobuilds.github.io/stripe-fake/guide/refunds) |
| Saved cards | [Saved cards](https://jonobuilds.github.io/stripe-fake/guide/saved-cards) |
| Direct debits, Klarna, iDEAL and bank transfers | [Other payment methods](https://jonobuilds.github.io/stripe-fake/guide/payment-methods) |
| Checkout, payment links and the customer portal | [Checkout](https://jonobuilds.github.io/stripe-fake/guide/checkout) |
| Card forms with Stripe Elements, in a browser | [Card forms in a browser](https://jonobuilds.github.io/stripe-fake/guide/card-forms) |
| Payments in person, with Terminal | [Payments in person](https://jonobuilds.github.io/stripe-fake/guide/terminal) |
| Payments by an AI agent | [Payments from AI agents](https://jonobuilds.github.io/stripe-fake/guide/shared-payments) |
| Chargebacks and rules of Radar | [Disputes and fraud](https://jonobuilds.github.io/stripe-fake/guide/disputes) |
| Every test card, with its number | [Test cards](https://jonobuilds.github.io/stripe-fake/guide/test-cards) |
| Subscriptions, trials and renewals | [Subscriptions](https://jonobuilds.github.io/stripe-fake/guide/subscriptions) |
| Meters, credits and tiered prices | [Usage-based billing](https://jonobuilds.github.io/stripe-fake/guide/usage-billing) |
| Invoices, credit notes, quotes and tax | [Invoices and tax](https://jonobuilds.github.io/stripe-fake/guide/invoices) |
| Cash, cheques and other payments outside Stripe | [Payments made elsewhere](https://jonobuilds.github.io/stripe-fake/guide/payment-records) |
| Your catalogue, lists and search | [Products, lists and search](https://jonobuilds.github.io/stripe-fake/guide/products) |
| Webhooks | [Webhooks](https://jonobuilds.github.io/stripe-fake/guide/webhooks) |
| What happens days or months later | [Passing time](https://jonobuilds.github.io/stripe-fake/guide/time) |
| Retries and lost connections | [Connection problems](https://jonobuilds.github.io/stripe-fake/guide/connection-problems) |
| Payouts, fees and exchange rates | [Balance and payouts](https://jonobuilds.github.io/stripe-fake/guide/balance) |
| Connected accounts | [Connect](https://jonobuilds.github.io/stripe-fake/guide/connect) |
| Payouts to other people | [Global Payouts](https://jonobuilds.github.io/stripe-fake/guide/global-payouts) |
| Cards that you issue, and accounts that hold money | [Issued cards](https://jonobuilds.github.io/stripe-fake/guide/issuing) and [Financial accounts](https://jonobuilds.github.io/stripe-fake/guide/treasury) |
| Identity checks and connected bank accounts | [Identity checks](https://jonobuilds.github.io/stripe-fake/guide/identity) and [Bank connections](https://jonobuilds.github.io/stripe-fake/guide/bank-connections) |
| Financial reports, and carbon removal | [Reports and Sigma](https://jonobuilds.github.io/stripe-fake/guide/reports) and [Climate orders](https://jonobuilds.github.io/stripe-fake/guide/climate) |
| A Laravel application, or Laravel Cashier | [Laravel](https://jonobuilds.github.io/stripe-fake/guide/laravel) and [Laravel Cashier](https://jonobuilds.github.io/stripe-fake/guide/cashier) |
| JavaScript, TypeScript and Next.js | [JavaScript and TypeScript](https://jonobuilds.github.io/stripe-fake/guide/javascript) |
| Python, Ruby, Go and Rust | [Python](https://jonobuilds.github.io/stripe-fake/guide/python), [Ruby](https://jonobuilds.github.io/stripe-fake/guide/ruby), [Go](https://jonobuilds.github.io/stripe-fake/guide/go) and [Rust](https://jonobuilds.github.io/stripe-fake/guide/rust) |
| Any other language | [Other languages](https://jonobuilds.github.io/stripe-fake/guide/other-languages) and [Local server](https://jonobuilds.github.io/stripe-fake/guide/local-server) |

You will also find [real-world examples](https://jonobuilds.github.io/stripe-fake/examples/), a [cheat sheet](https://jonobuilds.github.io/stripe-fake/reference/outcomes) of every outcome, and the [API reference](https://jonobuilds.github.io/stripe-fake/reference/api/).

## How close is it to Stripe?

The fake follows Stripe's documentation. Most of it was also compared with Stripe test mode in December 2026, and corrected wherever the two differed.

It is still not Stripe, so **check your code in Stripe test mode before you release**. Before you rely on a passing test, read:

- [What it does not cover](https://jonobuilds.github.io/stripe-fake/reference/limits)
- [Not confirmed against Stripe](https://jonobuilds.github.io/stripe-fake/reference/unconfirmed)
- [Supported endpoints](https://jonobuilds.github.io/stripe-fake/reference/endpoints) and [versions](https://jonobuilds.github.io/stripe-fake/reference/versions)

The fake never guesses. A request that it does not support fails the test and is named in the message.

## Updating

The [changelog](https://jonobuilds.github.io/stripe-fake/reference/changelog) lists what each release changed, and the [upgrade guide](https://jonobuilds.github.io/stripe-fake/guide/upgrade) shows which tests can need a change. Until 1.0, Composer only moves to the next minor version when you ask for it, such as with `composer require --dev jonobuilds/stripe-fake:^0.17`.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for how to run the tests and compare the fake with Stripe.

## Licence

MIT. See [LICENSE](LICENSE).
