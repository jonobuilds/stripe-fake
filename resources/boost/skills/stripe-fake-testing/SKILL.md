---
name: stripe-fake-testing
description: Test Stripe payments, refunds, saved cards, SetupIntents, products, prices, subscriptions and webhooks in Pest or PHPUnit with jonobuilds/stripe-fake. Use when writing or changing tests for code that calls stripe-php.
---

# Testing Stripe with stripe-fake

## When to use this skill

Use it for any test of code that calls Stripe through `Stripe\StripeClient` or receives Stripe webhooks.

## Rules

- Call `StripeFake::install()` once per test, before the application calls Stripe. Pest cleans up by itself. PHPUnit test cases need the `JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake` trait.
- Never mock `StripeClient`, its services or stripe-php's HTTP client.
- Use a test key such as `sk_test_example`. Live keys are refused.
- Success needs no planning. Plan an outcome before the call that should have it. A planned outcome that is never used fails the test.
- An unsupported endpoint or parameter fails the test, even if the application catches the exception. Register an answer with `respondTo()`. Never remove the call to make the test pass.
- Stripe reports problems in two ways. Test both: an exception, such as `CardException`, and a normal response whose `status` is not `succeeded`.

## Install and assert

```php
use JonoBuilds\StripeFake\StripeFake;

$stripe = StripeFake::install();

// Run the application code, then check the money. Amounts are in the smallest currency unit.
expect($stripe)->toHaveCaptured(10000, 'gbp');
expect($stripe)->toHaveCapturedOnce(); // or toHaveCapturedTimes(2)
expect($stripe)->toHaveRefunded(2500, 'gbp');
expect($stripe)->toHaveRefundedTimes(1);
expect($stripe)->toHaveSentNothing();
expect($stripe)->toHaveCaptured(10000, 'gbp', account: 'acct_123'); // a connected account
```

In PHPUnit, use `$stripe->captured('gbp')`, `$stripe->timesCaptured()`, `$stripe->refunded('gbp')` and `$stripe->timesRefunded()`.

## Plan what Stripe does next

```php
$stripe->nextConfirmation()->declines('insufficient_funds');    // throws CardException
$stripe->nextConfirmation()->requiresAction();                  // status requires_action
$stripe->nextConfirmation()->staysProcessing();                 // status processing
$stripe->nextConfirmation()->succeedsButLosesResponse();        // charged, then throws ApiConnectionException
$stripe->nextCapture()->isRejected();                           // the authorisation expired
$stripe->nextRefund()->isRejected('charge_already_refunded');   // throws InvalidRequestException
$stripe->nextRefund()->staysPending();                          // status pending
$stripe->nextSetup()->declines('insufficient_funds');           // throws CardException
$stripe->nextRequest()->losesConnectionBeforeSending();         // nothing charged, throws ApiConnectionException
$stripe->nextRequest()->isRateLimited();                        // throws RateLimitException
```

## Act for the customer or the bank

The application makes no request for these, so it learns the result by retrieving the object or from a webhook.

```php
$stripe->browser($paymentIntentId)->pays();
$stripe->browser($paymentIntentId)->completesAuthentication();
$stripe->browser($paymentIntentId)->failsAuthentication();
$stripe->browserSetup($setupIntentId)->savesCard();
$stripe->lastPayment()->settles();
$stripe->lastPayment()->failsToSettle();
$stripe->lastRefund()->fails('lost_or_stolen_card');
```

Time does not pass in a test either. `subscription()` moves one subscription on:

```php
$subscription = $stripe->subscription($subscriptionId);
$subscription->renews();                           // new period and invoice, paid with the default card
$subscription->failsToRenew('insufficient_funds'); // past_due
$subscription->renewalRequiresAction();            // past_due, and the payment waits at requires_action
$subscription->retries();                          // Stripe tries the open invoice again with the current card
$subscription->retryFails();                       // still past_due
$subscription->stopsRetrying('canceled');          // or 'unpaid' or 'past_due', as the Stripe account is set
$subscription->trialEnds();                        // charges the card, or follows trial_settings without one
$subscription->expires();                          // incomplete_expired: the first payment was never made
$subscription->trialWillEnd();                     // returns customer.subscription.trial_will_end
$subscription->ends();                             // returns customer.subscription.deleted, after cancel_at_period_end
```

Read what they sent with `$stripe->lastEvent('invoice.payment_failed')` or `$stripe->events()`.

## Test a webhook

Nothing is delivered. Sign the event with the secret that the application checks, and send it to the route.

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith(config('services.stripe.webhook_secret'));

$this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk();
```

Send the same event twice as well, because Stripe can. For an event that the fake does not build, use `$stripe->customEvent('charge.succeeded', ['id' => 'ch_123', 'object' => 'charge'])`.

## Test that a retry is safe

```php
$stripe->nextConfirmation()->succeedsButLosesResponse();

// Run the application code twice, as a queue would.
expect($stripe)->toHaveCapturedOnce(); // only true with a stable idempotency_key
```

## Subscriptions

`nextConfirmation()` and the test cards decide how the first payment goes. A declined first payment is not an exception: the status is `incomplete`. It is only one with `payment_behavior` set to `error_if_incomplete`.

```php
$subscription = $client->subscriptions->create([
    'customer' => $customerId, 'items' => [['price' => $priceId]],
    'payment_behavior' => 'default_incomplete', 'expand' => ['latest_invoice.confirmation_secret'],
]);
$stripe->browser(explode('_secret_', $subscription->latest_invoice->confirmation_secret->client_secret)[0])->pays();
$client->subscriptions->retrieve($subscription->id)->status; // active
```

Nothing renews by itself: call `renews()` or one of the others above. Changes of plan or quantity, and proration, are not supported yet.

## Products, prices, lists and expand

These work without planning, and only contain what the test or the application created first.

```php
$price = $client->prices->create(['currency' => 'gbp', 'unit_amount' => 1200, 'lookup_key' => 'mug', 'product_data' => ['name' => 'Mug']]);
$client->prices->all(['lookup_keys' => ['mug'], 'expand' => ['data.product']]);
$client->customers->allPaymentMethods($customerId); // newest first, ten at a time
$client->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card->last4;
```

Create cards from test tokens such as `tok_visa`, or attach test cards such as `pm_card_visa`. Never use card numbers.

## Not supported

Changes of plan or quantity, one-off invoices, Checkout Sessions, coupons, searching, and lists of payments, refunds or customers are not supported. Laravel Cashier depends on several of these. Check the README's list of supported endpoints before planning a test.
