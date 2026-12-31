---
description: Install stripe-fake, write a first test that takes a payment, and make that payment fail.
---

# Getting started

## Introduction

stripe-fake lets you test code that talks to Stripe, without talking to Stripe. Your application keeps using the official `stripe/stripe-php` library and its real `StripeClient`. During a test, the fake answers every request in place of the network, and remembers what happened so that you can check it.

You don't need a Stripe account, real API keys, an internet connection or an extra server.

This page is about PHP. For Go, Rust, JavaScript, Python, Ruby and the rest, read [Other languages](/guide/other-languages).

## Installation

You need PHP 8.3 or later, and any stripe-php release from 12.8.1 to 24.0.0. Pest 3, 4 and 5 all work, and Pest 5 itself needs PHP 8.4 or later. [Supported versions](/reference/versions) lists what is tested.

Install the package with Composer as a development dependency:

```bash
composer require --dev jonobuilds/stripe-fake
```

If you use Pest, that is all. Pest finds the plugin by itself, and Laravel needs no setup either. If you use PHPUnit, [add one trait](#phpunit) to your test case.

## You don't need real keys {#keys}

stripe-php wants a key before it sends anything, so your tests need one. It does not have to exist at Stripe. Make one up that begins with `sk_test_`:

```php
$client = new StripeClient('sk_test_example');
```

If your application reads its keys from the environment, set made-up ones for your tests in `phpunit.xml`. Use the names that your application uses:

```xml
<php>
    <env name="STRIPE_KEY" value="pk_test_example"/>
    <env name="STRIPE_SECRET" value="sk_test_example"/>
    <env name="STRIPE_WEBHOOK_SECRET" value="whsec_example"/>
</php>
```

These are safe to commit, because they open nothing. Your CI needs no Stripe secrets either.

::: warning Live keys are refused
A key that begins with `sk_live_` stops the test, and nothing is sent to Stripe. A real key can therefore never be used by mistake.
:::

## Your first test

Every test follows the same three steps: install the fake, run your code, then check the money.

<<< ../../tests/Examples/FirstPaymentTest.php#code

`StripeFake::install()` replaces the network until the test ends. After that, everything is reset for you.

`pm_card_visa` is Stripe's name for its test card 4242 4242 4242 4242, which always pays. [Test cards](/guide/test-cards) lists every card, with its number and what it does.

The `toHaveCaptured` expectation passes when exactly this much money was taken. Amounts are in the smallest unit of the currency, as they are at Stripe, so `10000` is £100.00. You will find the other expectations in [Expectations](/reference/expectations).

## Making a payment fail

Every payment succeeds unless you say otherwise. To make the next one fail, plan it before your code runs:

```php
use JonoBuilds\StripeFake\StripeFake;

it('does not mark the order as paid when the card is declined', function () {
    $stripe = StripeFake::install();
    $stripe->nextConfirmation()->declines('insufficient_funds');

    // Run your own code here...

    expect($stripe)->toHaveCapturedTimes(0);
});
```

When your code makes the payment, stripe-php throws the same `CardException` that a real decline would cause.

If your code never makes that payment, the test fails. A plan that was never used usually means that the test isn't checking what you think it is.

## PHPUnit

In PHPUnit, add the `CleansUpStripeFake` trait to your test case. It resets the fake after each test and reports problems that your code may have hidden. Instead of Pest's expectations, use the methods of the fake with PHPUnit's own assertions:

<<< ../../tests/Examples/PhpUnitTest.php#code

Pest tests need this trait only when they are kept outside your main tests directory.

## The names used in these pages

Two variables appear in almost every example:

| Variable | What it is |
| --- | --- |
| `$stripe` | The fake, which `StripeFake::install()` returns. Only your tests use it. |
| `$client` | Stripe's own `StripeClient`. Your application uses it, and the examples use it to stand in for your code. |

## Next steps

- [How it works](/guide/how-it-works) explains what the fake remembers, and when it fails a test for you.
- [Test cards](/guide/test-cards) has a card for every outcome, from a payment that succeeds to a dispute.
- [Payments](/guide/payments) covers declines, bank authentication and payments that take days.
- [Real-world examples](/examples/) has whole features with their tests, ready to adapt.
