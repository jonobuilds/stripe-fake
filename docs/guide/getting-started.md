---
description: Install stripe-fake and write a first test that takes a payment without touching the network.
---

# Getting started

stripe-fake answers every request that the official `stripe/stripe-php` library makes in your tests. Your application keeps using its real `StripeClient`. There is no network, no Stripe account and no extra server.

## Install

You need PHP 8.3 or later, and stripe-php 12.8.1 or 24.0.0.

```bash
composer require --dev jonobuilds/stripe-fake
```

If Composer cannot find the package, it is not on Packagist yet. Add the repository, then run the command above again:

```bash
composer config repositories.stripe-fake vcs https://github.com/jonobuilds/stripe-fake
```

## Write a first test

Call `StripeFake::install()`, run your code, then check the money.

<<< ../../tests/Examples/FirstPaymentTest.php#code

Amounts are in the smallest currency unit, as in Stripe, so `10000` is £100.00. The key can be any test key. Live keys are refused.

## Make something go wrong

A payment succeeds unless you say otherwise. Plan the outcome before your code runs:

```php
$stripe->nextConfirmation()->declines('insufficient_funds');
```

stripe-php now throws the same `CardException` that it throws for a real decline. If your code never makes that payment, the test fails, because a plan that was never used usually means that the test checks nothing.

## Use it with PHPUnit

Add one trait, which resets the fake after each test and reports hidden problems.

<<< ../../tests/Examples/PhpUnitTest.php#code

Pest needs no setup. Only Pest tests kept outside the main tests directory need the trait too.

## Where to go next

- [How it works](/guide/how-it-works) explains what the fake remembers and when it fails a test for you.
- [Real-world examples](/examples/) has whole features with their tests, ready to adapt.
- [Supported endpoints](/reference/endpoints) lists what the fake can answer.
