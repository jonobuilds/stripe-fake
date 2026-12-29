---
description: What stripe-fake replaces, what it remembers during a test, and the problems it reports for you.
---

# How it works

## Introduction

stripe-php sends its requests through a small HTTP client that can be replaced. The fake replaces that client and nothing else:

```text
your code  →  StripeClient  →  stripe-php  →  the fake, in place of the network
```

stripe-php still checks your parameters, builds its own objects and throws its own exceptions. Your code runs just as it does in production.

## Why not mock the client?

A mocked `StripeClient` returns whatever the test told it to, even when Stripe never would. The fake keeps track of each payment instead. It refuses to capture more than was authorised, to refund more than was paid, and to charge a card that belongs to someone else.

A mistake in your code therefore fails the test, as it would fail at Stripe.

## What the fake remembers

Payments, customers, subscriptions, invoices and everything else exist until the test ends. One part of your code can create a payment, and another part can capture it:

```php
$payment = $client->paymentIntents->create([
    'amount' => 10000,
    'currency' => 'gbp',
    'payment_method' => 'pm_card_visa',
    'capture_method' => 'manual',
    'confirm' => true,
    'return_url' => 'https://shop.example/thanks',
]);

// Later, somewhere else in your application...
$client->paymentIntents->capture($payment->id);

expect($stripe)->toHaveCaptured(10000, 'gbp');
```

When the test ends, everything is cleared and stripe-php gets its normal client back.

## Two kinds of failure

Stripe reports problems in two ways. Your code has to handle both, and the second is easy to forget:

| | What happens | Example |
| --- | --- | --- |
| **An error response** | stripe-php throws an exception | A declined card throws `CardException`. |
| **A normal response** | Nothing is thrown, and `status` says that the payment is not complete | The bank wants the customer to authenticate, so the status is `requires_action`. |

Code that only catches exceptions treats the second kind as paid. [Payments](/guide/payments) shows how to test each of them.

## When the fake fails your test

The fake fails a test by itself in three cases:

- **Your code made a request that the fake does not support.** The fake never guesses. It names the endpoint or parameter, and you can [register an answer of your own](/guide/connection-problems#unsupported-endpoints).
- **You planned an outcome that was never used.** Your code did not do what the test expected.
- **Your code used a live key.** The key is refused, and never printed in full.

These are reported at the end of the test even if your code catches the exception, so a broad `catch` cannot hide them.

If a test fails for its own reason and also had one of these problems, the problem is printed below the failure. Parallel runs do not show that note, so run the test on its own to see it.

## How close is it to Stripe?

The same scenarios were run against the fake and against Stripe test mode, and the fake was corrected wherever the two differed. Some of what Stripe does is not documented, so those cases are listed in [Where Stripe surprises you](/reference/differences).

Some things could not be compared. They are listed in [What it does not cover](/reference/limits).

::: warning Still check in Stripe test mode before you release
The fake is not Stripe. It makes your tests fast and lets you cause failures on purpose, but it cannot replace a last check against the real service.
:::
