---
description: Test lost responses, failed connections and rate limits, and answer an endpoint that the fake does not support.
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

The money has moved, although your code sees an exception. If it repeats the call with the same idempotency key, it gets the saved answer. If it repeats a payment without a key, the customer pays twice and `toHaveCapturedOnce` fails:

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

::: info Automatic retries
stripe-php can retry requests by itself. Its own HTTP client does that, and the fake replaces it, so the fake makes one attempt only.
:::

## Unsupported endpoints

When your code calls an endpoint that the fake does not support, the test fails, even if your code catches the exception. Use the `respondTo` method to register an answer of your own:

```php
$stripe->respondTo('POST', '/v1/forwarding/requests', [
    'id' => 'fwdreq_1',
    'object' => 'forwarding.request',
]);
```

The answer stays for the rest of the test. For an error, add the HTTP status as the fourth argument.

[Supported endpoints](/reference/endpoints) lists everything that needs no answer of your own.
