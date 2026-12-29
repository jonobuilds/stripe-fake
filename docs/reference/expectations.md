---
description: The Pest expectations for money captured and refunded, with their signatures and PHPUnit equivalents.
outline: deep
pageClass: api-reference
---

# Expectations

Check what happened to the money, not which methods were called.

<!--@include: ../../README.md#expectations-->

## Signatures

Each expectation is called on the object that `StripeFake::install()` returns. Any other value throws a [`StripeFakeException`](/reference/api/exceptions#stripe-fake-exception). They can be chained, and `not` works as with every Pest expectation.

`$account` is a connected account, such as `'acct_123'`. Without it, only money on your own account counts.

### toHaveCaptured() {#to-have-captured}

```php
expect($stripe)->toHaveCaptured(int $amount, string $currency, ?string $account = null)
```

The total captured in this currency is exactly `$amount`, in its smallest unit. Refunds are not taken off.

### toHaveCapturedTimes() {#to-have-captured-times}

```php
expect($stripe)->toHaveCapturedTimes(int $times, ?string $account = null)
```

Money was captured this many times, in any currency. Use `0` for a payment that must not go through.

### toHaveCapturedOnce() <Badge type="info" text="Since 0.3.1" /> {#to-have-captured-once}

```php
expect($stripe)->toHaveCapturedOnce(?string $account = null)
```

The same as `toHaveCapturedTimes(1)`.

### toHaveRefunded() {#to-have-refunded}

```php
expect($stripe)->toHaveRefunded(int $amount, string $currency, ?string $account = null)
```

The total refunded in this currency is exactly `$amount`, in its smallest unit. Pending and failed refunds do not count.

### toHaveRefundedTimes() {#to-have-refunded-times}

```php
expect($stripe)->toHaveRefundedTimes(int $times, ?string $account = null)
```

This many refunds succeeded and have not failed since, in any currency.

### toHaveSentNothing() {#to-have-sent-nothing}

```php
expect($stripe)->toHaveSentNothing()
```

Your code made no request to Stripe, on any account.

## In PHPUnit

The same numbers are methods of the fake, for use with PHPUnit's own assertions.

| Method | Returns |
| --- | --- |
| [`$stripe->captured('gbp')`](/reference/api/money#captured) | the total captured in this currency |
| [`$stripe->timesCaptured()`](/reference/api/money#times-captured) | how many times money was captured |
| [`$stripe->refunded('gbp')`](/reference/api/money#refunded) | the total refunded in this currency |
| [`$stripe->timesRefunded()`](/reference/api/money#times-refunded) | how many refunds succeeded |
