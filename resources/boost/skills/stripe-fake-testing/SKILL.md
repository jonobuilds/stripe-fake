---
name: stripe-fake-testing
description: Test Stripe payments, refunds, saved cards, Checkout, subscriptions, invoices, disputes, connected accounts and webhooks in Pest or PHPUnit with jonobuilds/stripe-fake. Use when writing or changing tests for code that calls stripe-php.
---

# Testing Stripe with stripe-fake

## When to use this skill

Use it for any test of code that calls Stripe through `Stripe\StripeClient` or receives Stripe webhooks.

## Rules

- Call `StripeFake::install()` once per test, before the application calls Stripe. Pest cleans up by itself. PHPUnit test cases need the `JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake` trait.
- Never mock `StripeClient`, its services or stripe-php's HTTP client.
- Use a test key such as `sk_test_example`. Live keys are refused.
- The fake starts empty. When the application has price IDs in its settings, call `$stripe->hasCatalogue($path)` with the file that `vendor/bin/stripe-fake copy-catalogue` made from the user's Stripe sandbox. Ask the user to run that command, because it needs their secret key. Without the file, create prices in the test.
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
$stripe->nextRequest()->hasServerError();                       // a 500 of Stripe. With afterTheWork: true, the money has moved
```

## Act for the customer or the bank

The application makes no request for these, so it learns the result by retrieving the object or from a webhook.

```php
$stripe->browser($paymentIntentId)->pays();
$stripe->browser($paymentIntentId)->completesAuthentication();
$stripe->browser($paymentIntentId)->failsAuthentication();
$stripe->browser($paymentIntentId)->pays('klarna');               // or another type that opens a page: ideal, paypal, bancontact
$stripe->browserAuthentication($authenticationId)->completes();   // 3D Secure without a payment. Or fails()
$stripe->browser($paymentIntentId)->staysProcessing('pm_bacsDebit_success');
$stripe->browserSetup($setupIntentId)->savesCard();
$stripe->browserSetup($setupIntentId)->savesBankAccount('pm_bacsDebit_success');
$stripe->lastPayment()->settles();
$stripe->lastPayment()->failsToSettle();                          // lastPayment($paymentIntentId) when several are processing
$stripe->lastRefund()->fails('lost_or_stolen_card');
$stripe->renewCard($paymentMethodId, 4, 2031, '1881');            // the bank replaced the card: payment_method.automatically_updated
```

Time does not pass in a test either, until `$stripe->timePasses('32 days')`. The card for a renewal is charged an hour after the period ends, so exactly one month is not enough. With `$stripe->timeFollows(now(...))`, the fake follows the clock of Laravel instead, so `$this->travel(1)->month()` is enough. `$stripe->timeStartsAt('2027-01-31')` chooses the first day. `subscription()` moves one subscription on:

```php
$subscription = $stripe->subscription($subscriptionId);
$subscription->renews();                           // new period and invoice, paid with the default card
$subscription->failsToRenew('insufficient_funds'); // past_due
$subscription->renewalRequiresAction();            // past_due, and the payment waits at requires_action
$subscription->retries();                          // Stripe tries the open invoice again with the current card
$subscription->retryFails();                       // still past_due
$subscription->stopsRetrying('canceled');          // or 'unpaid' or 'past_due', as the Stripe account is set
$subscription->trialEnds();                        // charges the card, or follows trial_settings without one
$subscription->daysPass(10);                       // time goes by within the period, for proration
$subscription->expires();                          // the first payment, or the one for a change of plan, was never made
$subscription->trialWillEnd();                     // returns customer.subscription.trial_will_end
$subscription->willRenew();                        // returns invoice.upcoming, which Stripe sends some days before
$subscription->ends();                             // returns customer.subscription.deleted, after cancel_at_period_end or cancel_at
```

To test who the application lets in through trials, failed renewals, cancellations, refunds and disputes, use one call. It fails the test where the application and Stripe disagree:

```php
$stripe->checkAccess(
    subscribe: fn () => User::factory()->create()->newSubscription('default', $priceId)->create('pm_card_visa')->stripe_id, // a new customer each time
    hasAccess: fn (string $customer) => User::firstWhere('stripe_id', $customer)->subscribed(),
    deliver: fn () => deliverStripeWebhooks(), // calls deliverWebhooks(), see below
    travel: $this->travelTo(...),              // for an application that compares dates, as Cashier does
    pastDue: false,                            // whether they keep access while Stripe retries. Also refunded: and disputed:
);
```

Test clocks work as well: create one with `testHelpers->testClocks`, create the customer on it, and `advance()` it. It sends `invoice.upcoming` seven days before a renewal, or as many as `$stripe->announcesRenewals(3)` says.

These act for the customer on Stripe's pages, for the bank and for Stripe:

```php
$stripe->checkout($sessionId)->completes();                  // or declines('insufficient_funds') or expires()
$stripe->checkout($sessionId)->completes('pm_bacsDebit_success'); // or 'klarna'. A debit is unpaid until lastPayment()->settles()
$stripe->checkout($sessionId)->entersPromotionCode('SPRING25'); // before completes(), with allow_promotion_codes
$stripe->checkout($sessionId)->choosesShipping('Courier');   // the name or ID of a shipping option
$stripe->checkout($sessionId)->choosesAmount(2500);          // for a price with custom_unit_amount
$stripe->checkout($sessionId)->choosesQuantity($lineItemId, 3); // also addsOptionalItem($priceId) and choosesCurrency('eur')
$stripe->openPaymentLink($linkId)->completes();
$stripe->requiresShippingAddress();                          // completes() then fails without a shipping address that the page asks for
$stripe->disputePayment($paymentId, 'product_not_received')->isLost(); // or isWon()
$stripe->warnOfFraud($paymentId);
$stripe->subscriptionSchedule($scheduleId)->phaseEnds();
$stripe->invoice($invoiceId)->becomesOverdue();               // or willBeDue() or isOverpaid(500). They return the event
$stripe->connectedAccount($accountId)->finishesOnboarding(); // or needsInformation() or disconnects(). Also for accounts of /v2/core/accounts
// Until then, payments on the account and transfers to it are refused, as at Stripe. connectAccount() makes one that is ready.
$stripe->agreeToConnect($authorizeUrl, 'acct_host');          // OAuth: the owner says yes. Returns the address with the code. Or refuseToConnect()
// Stripe adds transfer and application_fee to a charge a moment after the payment. Read them in the webhook, not right after confirming.
$from = $stripe->hasFinancialAccount(['usd' => 50000]);      // for payouts of /v2/money_management. Returns its ID
$stripe->payoutIntent($payoutIntentId)->posts();             // or starts(), fails() or isReturned()
$stripe->outboundPayment($outboundPaymentId)->posts();       // or isReviewed(), fails() or isReturned()
$stripe->inboundTransfer($transferId)->succeeds();           // or fails() or isReturned()
$stripe->catalogueImport($importId)->succeeds();             // or starts(), succeedsWithErrors() or fails()
$stripe->claimableSandbox($sandboxId)->isClaimed();          // then finishesOnboarding() and installsApp(). Or expires()
$stripe->accountEvaluation($evaluationId)->finds('user_multi_accounting', 'highest');
$stripe->hasAccountSignal($accountId, 'fraudulent_merchant', 'elevated');
$stripe->sharedPaymentToken($tokenId)->expires();            // a shared payment token of an AI agent. A preview of Stripe
$stripe->reader($readerId)->presentsCard();                  // Terminal, after processPaymentIntent(). Or declines(), cancels(), losesConnection(), entersInputs()
$stripe->verification($sessionId)->verifies(['first_name' => 'Ada']); // Identity. Or submits(), fails('document_expired') or isAbandoned()
$stripe->issuedCard($cardId)->requests(5000);                // Issuing. Returns issuing_authorization.request. Then answers(true) or timesOut()
$stripe->issuedDispute($disputeId)->isWon();                 // or isLost()
$bank = $stripe->connectBank($connectionsSessionId);         // Financial Connections. Then $bank->refreshesBalance(6000) and others
$stripe->reportRun($runId)->succeeds();                      // or fails(). fileContent($id) reads the CSV. runScheduledQuery($title, $sql) runs the SQL of Sigma on the test
$stripe->climateOrder($orderId)->isDelivered();              // or isDelayed(), isSubstituted() or isCanceled()
$stripe->fundsBecomeAvailable();
$stripe->payout($payoutId)->arrives();                       // or fails()
$stripe->chargesTax(20);                                     // for automatic_tax and the Stripe Tax API. Or (20, country: 'GB') for one country, also with state:, city: or taxCode:
```

Read what they sent with `$stripe->lastEvent('invoice.payment_failed')` or `$stripe->events()`.

## Test a webhook

Nothing is delivered until the test asks for it. `deliverWebhooks` hands every event since the last call to the route, in order, also the ones that the application causes meanwhile:

```php
$stripe->deliverWebhooks(fn ($webhook) => $this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk(), config('services.stripe.webhook_secret'));
```

This sends events of your own account only, as an endpoint at Stripe does. For the endpoint of connected accounts, call it with `connect: true` and that endpoint's secret. When one address takes both, use `connect: null`.

Stripe can repeat webhooks and send them in any order. Run a test about what a webhook does once for each way, and call `mayBeInterrupted()` after each query, so that the application also stops in the middle:

```php
it('gives the credits once', function (string $how) {
    $stripe = StripeFake::install();
    DB::listen(fn () => $stripe->mayBeInterrupted());
    $stripe->webhooksArrive($how);

    // Pay, call deliverWebhooks(), and check the credits...
})->with(StripeFake::WEBHOOK_ARRIVALS);
```

For a single event, sign it with the secret that the application checks, and send it to the route.

```php
$webhook = $stripe->lastEvent('payment_intent.succeeded')->signedWith(config('services.stripe.webhook_secret'));

$this->call('POST', '/stripe/webhook', server: [
    'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
    'CONTENT_TYPE' => 'application/json',
], content: $webhook->payload)->assertOk();
```

If the application takes thin events, put `v1.` before the type: `$stripe->lastEvent('v1.payment_intent.succeeded')`.

Send the same event twice as well, because Stripe can. For an event that the fake does not build, use `$stripe->customEvent('reserve.hold.created', ['id' => 'resv_123', 'object' => 'reserve.hold'])`.

Before the webhook endpoint moves to a newer API version, call `$upgrade = $stripe->webhookUpgrade('2025-03-31.basil')` at the start of a test, and read `$upgrade->report()` at the end. It lists the fields that the events lose and where each value is now. Then run the tests with `$stripe->webhooksHaveVersion('2025-03-31.basil')`.

## Test that a retry is safe

```php
$stripe->nextConfirmation()->succeedsButLosesResponse(); // times: 3 when the application sets max_network_retries to 2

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

Invoice items that wait for the customer go on the first invoice of a new subscription, as at Stripe, but not with Checkout or a quote.

Nothing renews by itself: call `renews()` or one of the others above. Changes of plan are prorated to the second, so call `daysPass()` before one. With `payment_behavior` set to `pending_if_incomplete`, a change whose payment fails is not an exception: the old plan stays, and `pending_update` is set until the invoice is paid.

## Products, prices, lists and expand

These work without planning, and only contain what the test or the application created first.

```php
$price = $client->prices->create(['currency' => 'gbp', 'unit_amount' => 1200, 'lookup_key' => 'mug', 'product_data' => ['name' => 'Mug']]);
$client->prices->all(['lookup_keys' => ['mug'], 'expand' => ['data.product']]);
$client->customers->allPaymentMethods($customerId); // newest first, ten at a time
$client->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card->last4;
```

For US sales tax by state, county, city and district, as in `tax_breakdown`, call `$stripe->chargesSalesTax('NY', 4, county: ['Nassau' => 4.25], in: 'Garden City')`.

Call `chargesTax()` before a request with `automatic_tax`, give the customer an address and the price a `tax_behavior`. A Checkout page with automatic tax needs the `address` detail in `completes()`, unless its customer already has an address. For `tax[ip_address]`, call `$stripe->locatesIpAddress('8.8.8.8', 'US', 'CA')`.

Coupons, tax rates, one-off invoices, credit notes, quotes, usage and searching work in the same way. Search finds new objects at once.

Create cards from test tokens such as `tok_visa`, or attach test cards such as `pm_card_visa`. Never use card numbers, unless the application sends them to Stripe itself: then call `$stripe->acceptsCardNumbers()`. When a test reads a fee or a net amount, call `$stripe->chargesFees(1.5, 20)` and `$stripe->settlesIn('gbp', ['usd' => 0.79])`. Name payment methods that the account does not have with `$stripe->switchesOff('klarna')`. Amounts have to reach Stripe's minimum, such as 30 for GBP and 50 for USD or EUR. When the amount does not matter to the test, call `$stripe->acceptsSmallAmounts()`.

## Payments from AI agents

Shared payment tokens are a preview of Stripe, and stable stripe-php has no classes for them. Create one with `$client->request('post', '/v1/test_helpers/shared_payment/granted_tokens', ['payment_method' => 'pm_card_visa', 'usage_limits' => ['currency' => 'usd', 'max_amount' => 5000, 'expires_at' => time() + 3600]], [])`, and pay with `payment_method_data[shared_payment_granted_token]`. One payment uses it up. Never send `return_url` or `setup_future_usage` with it.

## Laravel Cashier

Cashier 15 and 16 work without any setup. Cashier 14 and older cannot be installed next to the fake. Install the fake first, and create prices with `Cashier::stripe()`. `reportMeterEvent()` works, and the next `renews()` bills what was reported. `anchorBillingCycleOn()` works too, also in Checkout.

## Settings of the Stripe account

The fake cannot know these, so tell it when a test depends on them:

```php
$stripe->hasRadarRule("Block if :card_country: = 'FR'");  // a rule from the Dashboard. radarSees(['risk_score' => 80]) says what Radar knows
$stripe->acceptsCardTokens();                             // an older account that saves cards from tok_visa for customers
$stripe->forwardsRequests('https://pay.example', '{}');    // another processor that gets a card with /v1/forwarding/requests, and what it answers
$stripe->hasDelays();                                     // search and some events lag behind, until timePasses('1 minute')
$second = $stripe->accountWithKey('sk_test_second');      // another Stripe account. Without this, all secret keys share the same data
```

## Not supported

`/v1/sources`, which Stripe has ended, and creating charges directly: `POST /v1/charges` refuses every source, as Stripe test mode does, so create a PaymentIntent instead. A direct debit is `processing` until `lastPayment()->settles()`, and a subscription is `active` meanwhile. Every stripe-php release from 12.8.1 to 24.0.0 works.

Before planning a test, check https://jonobuilds.github.io/stripe-fake/reference/endpoints for what works and https://jonobuilds.github.io/stripe-fake/reference/limits for what does not. The payment methods are in https://jonobuilds.github.io/stripe-fake/guide/payment-methods.
