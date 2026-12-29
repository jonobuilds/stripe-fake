---
description: The Pest expectations for money captured and refunded, with their signatures and PHPUnit equivalents.
outline: deep
pageClass: api-reference
---

# Expectations

## Introduction

Your tests should check what happened to the money, not which methods were called. The package adds these expectations to Pest:

| Expectation | Passes when |
| --- | --- |
| [`toHaveCaptured(10000, 'gbp')`](#to-have-captured) | Exactly this total was captured in this currency. |
| [`toHaveCapturedOnce()`](#to-have-captured-once) | Money was captured one time, in any currency. |
| [`toHaveCapturedTimes(2)`](#to-have-captured-times) | Money was captured this many times, in any currency. |
| [`toHaveRefunded(2500, 'gbp')`](#to-have-refunded) | Exactly this total was refunded in this currency. |
| [`toHaveRefundedTimes(1)`](#to-have-refunded-times) | This many refunds succeeded, in any currency. |
| [`toHaveSentNothing()`](#to-have-sent-nothing) | Your code made no request to Stripe. |

Call them on the object that `StripeFake::install()` returns. They can be chained:

```php
expect($stripe)
    ->toHaveCaptured(10000, 'gbp')
    ->toHaveCapturedOnce();
```

Amounts are in the smallest unit of the currency, so `10000` is £100.00. `not` works as with every Pest expectation. Any value but the fake throws a [`StripeFakeException`](/reference/api/exceptions#stripe-fake-exception).

### Connected accounts

Without an account, only money on your own Stripe account counts. Name a connected account to check its money instead:

```php
expect($stripe)->toHaveCaptured(10000, 'gbp', account: 'acct_123');
```

## Captures

### toHaveCaptured() {#to-have-captured}

The `toHaveCaptured` expectation passes when the total captured in a currency is exactly this amount. Automatic captures count, and refunds are not taken off:

```php
expect($stripe)->toHaveCaptured(10000, 'gbp');
```

```php [Signature]
expect($stripe)->toHaveCaptured(int $amount, string $currency, ?string $account = null)
```

### toHaveCapturedOnce() <Badge type="info" text="Since 0.3.1" /> {#to-have-captured-once}

The `toHaveCapturedOnce` expectation passes when money was captured exactly one time. Use it to test that a retry does not charge twice:

```php
expect($stripe)->toHaveCapturedOnce();
```

```php [Signature]
expect($stripe)->toHaveCapturedOnce(?string $account = null)
```

### toHaveCapturedTimes() {#to-have-captured-times}

The `toHaveCapturedTimes` expectation passes when money was captured this many times, in any currency. Use `0` for a payment that must not go through:

```php
expect($stripe)->toHaveCapturedTimes(0);
```

```php [Signature]
expect($stripe)->toHaveCapturedTimes(int $times, ?string $account = null)
```

## Refunds

### toHaveRefunded() {#to-have-refunded}

The `toHaveRefunded` expectation passes when the total refunded in a currency is exactly this amount. Pending and failed refunds do not count:

```php
expect($stripe)->toHaveRefunded(2500, 'gbp');
```

```php [Signature]
expect($stripe)->toHaveRefunded(int $amount, string $currency, ?string $account = null)
```

### toHaveRefundedTimes() {#to-have-refunded-times}

The `toHaveRefundedTimes` expectation passes when this many refunds succeeded and have not failed since, in any currency:

```php
expect($stripe)->toHaveRefundedTimes(1);
```

```php [Signature]
expect($stripe)->toHaveRefundedTimes(int $times, ?string $account = null)
```

## Requests

### toHaveSentNothing() {#to-have-sent-nothing}

The `toHaveSentNothing` expectation passes when your code made no request to Stripe, on any account:

```php
expect($stripe)->toHaveSentNothing();
```

```php [Signature]
expect($stripe)->toHaveSentNothing()
```

## PHPUnit

In PHPUnit, use these methods of the fake with PHPUnit's own assertions:

```php
$this->assertSame(10000, $stripe->captured('gbp'));
$this->assertSame(1, $stripe->timesCaptured());
```

| Method | Returns |
| --- | --- |
| [`$stripe->captured('gbp')`](/reference/api/money#captured) | The total captured in this currency. |
| [`$stripe->timesCaptured()`](/reference/api/money#times-captured) | How many times money was captured. |
| [`$stripe->refunded('gbp')`](/reference/api/money#refunded) | The total refunded in this currency. |
| [`$stripe->timesRefunded()`](/reference/api/money#times-refunded) | How many refunds succeeded. |

To check something else, `$stripe->requests()` returns [every request that your code made](/reference/api/money#requests).
