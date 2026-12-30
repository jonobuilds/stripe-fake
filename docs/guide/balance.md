---
description: Make the money of payments available, and test payouts and top-ups that succeed or fail.
---

# Balance and payouts

## Introduction

Money that a payment takes is `pending` at first. Until it is available, a payout or transfer fails with `balance_insufficient`. The `fundsBecomeAvailable` method lets the days pass:

```php
$stripe->fundsBecomeAvailable();
```

The fake charges no Stripe fees, so the whole amount arrives.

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

A top-up adds money to your Stripe balance:

```php
$stripe->topUp($topUp->id)->succeeds();
$stripe->topUp($topUp->id)->fails(); // or this
```
