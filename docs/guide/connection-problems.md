---
description: Test lost responses, failed connections, errors of Stripe and rate limits, and answer an endpoint that the fake does not support.
---

# Connection problems

## Introduction

A connection to Stripe can fail before a request arrives, or after Stripe has done the work. stripe-php throws the same `ApiConnectionException` for both, so your code cannot know which of the two happened.

Test both. In the first case your code has to try again, and in the second it must not charge twice.

## Lost responses

Use the `succeedsButLosesResponse` method when Stripe does the work, but the answer never arrives:

```php
$stripe->nextConfirmation()->succeedsButLosesResponse();
$stripe->nextCapture()->succeedsButLosesResponse();
$stripe->nextRefund()->succeedsButLosesResponse();
$stripe->nextSetup()->succeedsButLosesResponse();
```

The money has moved, although your code sees an exception. If it repeats the call with the same idempotency key within 24 hours, it gets the saved answer. If it repeats a payment without a key, the customer pays twice and `toHaveCapturedOnce` fails:

```php
use Stripe\Exception\ApiConnectionException;

$stripe->nextConfirmation()->succeedsButLosesResponse();

$pay = fn () => $client->paymentIntents->create([
    'amount' => 2000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
], ['idempotency_key' => 'order-1001']);

try {
    $pay();
} catch (ApiConnectionException) {
    $pay(); // Try again with the same key...
}

expect($stripe)->toHaveCapturedOnce();
```

## Requests that never arrive

Use the `losesConnectionBeforeSending` method when the connection fails before Stripe receives anything:

```php
$stripe->nextRequest()->losesConnectionBeforeSending();
```

This applies to the next request of any kind, including one that only reads. Nothing happens at Stripe, and nothing is saved for the idempotency key, so your code can send the same request again.

## Rate limits

Use the `isRateLimited` method to have Stripe refuse the next request as one too many:

```php
$stripe->nextRequest()->isRateLimited();
```

Stripe answers with a 429, and stripe-php throws a `RateLimitException`.

## Errors of Stripe <Badge type="info" text="Since 0.14.0" /> {#errors-of-stripe}

Something can go wrong at Stripe itself. Use the `hasServerError` method to have it answer with a 500:

```php
$stripe->nextRequest()->hasServerError();
$stripe->nextRequest()->hasServerError(503);
```

Stripe may have done the work before it failed, and your code cannot tell. Test that too:

```php
$stripe->nextRequest()->hasServerError(afterTheWork: true);
```

## Automatic retries <Badge type="info" text="Since 0.14.0" /> {#automatic-retries}

stripe-php tries a request again by itself when your application sets `max_network_retries`. The fake does the same, without the wait in between. So one lost connection is not enough to make your code see an exception. Say how many attempts fail:

```php
Stripe::setMaxNetworkRetries(2);

$stripe->nextRequest()->losesConnectionBeforeSending(times: 3);
```

The same goes for an answer that gets lost. With one lost answer, stripe-php asks again and gets the saved one, so your code sees a payment that worked. To let your code see the exception, lose the answer to each attempt:

```php
$stripe->nextConfirmation()->succeedsButLosesResponse(times: 3);
```

stripe-php sends the same idempotency key with each attempt, so a payment whose response was lost is not made twice.

### Retries in other languages

In most languages Stripe's library tries again by itself, unless you turn that off. A job that charges a customer twice can then pass its test, because it never sees the lost answer. So say how many answers get lost, such as `succeedsButLosesResponse(3)` in JavaScript, or turn the retries off in the test:

| Language | Attempts without a setting | To turn retries off |
| --- | --- | --- |
| JavaScript | 3 | `new Stripe(key, { maxNetworkRetries: 0 })` |
| Python | 3 | `StripeClient(key, max_network_retries=0)` |
| Ruby | 3 | `Stripe.max_network_retries = 0` |
| Go | 3 | `MaxNetworkRetries: stripe.Int64(0)` in `stripe.BackendConfig` |

stripe-node sends a request once more when a connection closes, even with its retries turned off. The local server treats that attempt as part of the first one.

### Retries that another part of your application turns on

`Stripe::setMaxNetworkRetries()` counts for the whole PHP process. Laravel Cashier calls it when it handles certain webhooks, for example. In a test, that could make a later payment safe that is not safe in production, where the webhook was another process. So the fake puts the setting back:

- after each test, to what it was when you installed the fake
- after each webhook that `deliverWebhooks` sends, to what it was before that webhook

What your application sets when it starts, before `StripeFake::install()`, stays. If it sets retries only once for all tests, do that before you install the fake, such as in the bootstrap file of PHPUnit.

A webhook that your test posts to your route by itself, without `deliverWebhooks`, keeps its setting until the test ends.

## Unsupported endpoints

When your code calls an endpoint that the fake does not support, the test fails, even if your code catches the exception. Use the `respondTo` method to register an answer of your own:

```php
$stripe->respondTo('GET', '/v1/capital/financing_offers', [
    'object' => 'list',
    'data' => [],
]);
```

The answer stays for the rest of the test. For an error, add the HTTP status as the fourth argument.

[Supported endpoints](/reference/endpoints) lists everything that needs no answer of your own.
