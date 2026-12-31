---
description: Make the money of payments available, and test payouts and top-ups that succeed or fail.
---

# Balance and payouts

## Introduction

Money that a payment takes is `pending` at first. Until it is available, a payout or transfer fails with `balance_insufficient`. The `fundsBecomeAvailable` method lets the days pass:

```php
$stripe->fundsBecomeAvailable();
```

## Fees and other currencies <Badge type="info" text="Since 0.14.0" /> {#fees-and-other-currencies}

By itself the fake takes no fees and converts nothing, so the whole amount arrives in the currency of the payment. Your own prices and rates decide that at Stripe. Name them when your code reads the fee or the net amount:

```php
$stripe->chargesFees(1.5, 20);
$stripe->settlesIn('gbp', ['usd' => 0.79], conversionFee: 2);

$money = $client->balanceTransactions->all()->data[0];

$money->fee;           // in pence
$money->exchange_rate; // 0.79 for a payment in dollars
```

The fake then rounds as Stripe does. See [`chargesFees`](/reference/api/setup#charges-fees) and [`settlesIn`](/reference/api/setup#settles-in).

### Reading exchange rates <Badge type="info" text="Since 0.15.0" /> {#reading-exchange-rates}

`exchangeRates` has the rates of your test, those of `settlesIn()` and of [`hasExchangeRate()`](/reference/api/v2#has-exchange-rate):

```php
$stripe->settlesIn('gbp', ['usd' => 0.79]);

$client->exchangeRates->retrieve('usd')->rates['gbp']; // 0.79
```

Without any, the test stops. Stripe no longer opens this list to new accounts, and recommends another way to read rates.

`countrySpecs->retrieve('GB')` answers what Stripe supports in a country, with Stripe's own data.

## Payouts

A payout sends money from your Stripe balance to your bank account. Create it through stripe-php, then say what the bank does:

```php
$payout = $client->payouts->create(['amount' => 2000, 'currency' => 'gbp']);

$stripe->payout($payout->id)->arrives();
$stripe->payout($payout->id)->fails('account_closed'); // the bank can send it back later
```

The [API reference](/reference/api/later#bank-failure-codes) lists every reason.

Stripe can also pay out by itself. With `paysOutAutomatically`, it does so on every weekday while [time passes](/guide/time), or on the days of the payout schedule that your application sets:

```php
$stripe->paysOutAutomatically();

$stripe->timePasses('1 week');
```

To pay other people from a financial account, see [Global Payouts](/guide/global-payouts).

## Top-ups

A top-up adds money to your Stripe balance. Create it through stripe-php, then say how it ends:

```php
$topUp = $client->topups->create([
    'amount' => 50000,
    'currency' => 'gbp',
    'description' => 'Money for refunds',
]);

$stripe->topUp($topUp->id)->succeeds();
$stripe->topUp($topUp->id)->fails(); // or this
```
