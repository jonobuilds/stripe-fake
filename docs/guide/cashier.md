---
description: Test Laravel Cashier with stripe-fake, from the first subscription to renewals, Checkout, invoices and tax.
---

# Laravel Cashier

## Introduction

[Laravel Cashier](https://laravel.com/docs/billing) sells subscriptions through Stripe. It makes its own `StripeClient`, and the fake answers that one too. You use Cashier in a test exactly as your application does, and there is nothing to mock:

```php
it('subscribes a customer', function () {
    $user = User::factory()->create();

    $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa');

    expect($user->subscribed('default'))->toBeTrue()
        ->and($this->stripe)->toHaveCaptured(1500, 'gbp');
});
```

This page follows the order of Laravel's own page about Cashier. For a whole application with its tests, read [A membership with Laravel Cashier](/examples/cashier).

## Setting up your tests

You need no real Stripe keys. Make some up in `phpunit.xml`. Cashier only checks the signature of a webhook when it has a secret, so set that as well:

```xml
<env name="STRIPE_KEY" value="pk_test_example"/>
<env name="STRIPE_SECRET" value="sk_test_example"/>
<env name="STRIPE_WEBHOOK_SECRET" value="whsec_example"/>
<env name="CASHIER_CURRENCY" value="gbp"/>
```

Then install the fake for every test, and add two helpers that the examples on this page use:

```php [tests/Pest.php]
<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use JonoBuilds\StripeFake\StripeFake;
use Laravel\Cashier\Cashier;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)
    ->beforeEach(fn () => $this->stripe = StripeFake::install())
    ->in('Feature');

/** Sends everything that happened at Stripe since the last call to the application. */
function deliverStripeWebhooks(): void
{
    test()->stripe->deliverWebhooks(fn ($webhook) => test()->call('POST', '/stripe/webhook', server: [
        'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
        'CONTENT_TYPE' => 'application/json',
    ], content: $webhook->payload)->assertOk(), config('cashier.webhook.secret'));
}

/** Makes a monthly price at Stripe, and returns its ID. */
function monthlyPrice(int $amount): string
{
    return Cashier::stripe()->prices->create([
        'currency' => 'gbp',
        'unit_amount' => $amount,
        'recurring' => ['interval' => 'month'],
        'product_data' => ['name' => 'Video plan'],
    ])->id;
}
```

The fake starts empty. That is why a test makes its own price with `Cashier::stripe()`, where your application takes the ID from its settings. To use the IDs in your settings as they are, [copy your own prices](/guide/products#your-own-products-and-prices) from a Stripe sandbox.

## Customers and payment methods

`pm_card_visa` is Stripe's name for the card 4242 4242 4242 4242, which always pays. Use it, or another of Stripe's [test cards](/guide/test-cards), where a customer would type a card:

```php
it('saves a card for a customer', function () {
    $user = User::factory()->create();

    $user->createAsStripeCustomer();
    $user->updateDefaultPaymentMethod('pm_card_visa');

    expect($user->pm_last_four)->toBe('4242')
        ->and($user->paymentMethods())->toHaveCount(1);
});
```

## Single charges

```php
it('charges a card and gives the money back', function () {
    $user = User::factory()->create();

    $payment = $user->charge(2500, 'pm_card_visa', ['return_url' => 'https://shop.example/thanks']);
    expect($this->stripe)->toHaveCaptured(2500, 'gbp');

    $user->refund($payment->id);
    expect($this->stripe)->toHaveRefunded(2500, 'gbp');
});
```

When the bank wants the customer to approve a payment, or declines it, Cashier throws an `IncompletePayment`. Plan that with `nextConfirmation`, then act for the customer:

```php
it('knows when the bank asks the customer to approve a charge', function () {
    $user = User::factory()->create();
    $this->stripe->nextConfirmation()->requiresAction();

    try {
        $user->charge(2500, 'pm_card_visa', ['return_url' => 'https://shop.example/thanks']);
    } catch (IncompletePayment $exception) {
        expect($exception->payment->requiresAction())->toBeTrue();

        $this->stripe->browser($exception->payment->id)->completesAuthentication();
    }

    expect($this->stripe)->toHaveCaptured(2500, 'gbp');
});
```

## Subscriptions

### Declined cards

A first payment that is declined leaves the subscription `incomplete`:

```php
it('does not subscribe a customer whose card is declined', function () {
    $user = User::factory()->create();
    $this->stripe->nextConfirmation()->declines('insufficient_funds');

    expect(fn () => $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa'))
        ->toThrow(IncompletePayment::class);

    expect($user->refresh()->subscribed('default'))->toBeFalse()
        ->and($user->subscription('default')->hasIncompletePayment())->toBeTrue();
});
```

### Trials

The `trialEnds` method goes to the end of the trial, and Stripe charges the card:

```php
it('charges nothing until the trial ends', function () {
    $user = User::factory()->create();
    $subscription = $user->newSubscription('default', monthlyPrice(1500))
        ->trialDays(14)
        ->create('pm_card_visa');

    expect($subscription->onTrial())->toBeTrue()
        ->and($this->stripe)->toHaveCapturedTimes(0);

    $this->stripe->subscription($subscription->stripe_id)->trialEnds();
    deliverStripeWebhooks();

    expect($subscription->refresh()->active())->toBeTrue()
        ->and($this->stripe)->toHaveCaptured(1500, 'gbp');
});
```

### Changing plans

```php
it('charges the difference for a dearer plan', function () {
    $user = User::factory()->create();
    $subscription = $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa');

    $subscription->swapAndInvoice($dearer = monthlyPrice(3000));

    expect($user->subscribedToPrice($dearer))->toBeTrue()
        ->and($this->stripe)->toHaveCaptured(3000, 'gbp');
});
```

To test prorations in the middle of a month, let [some days pass](/guide/subscriptions#changing-a-plan) before the change.

### Coupons

```php
it('takes a coupon off the first payment', function () {
    $user = User::factory()->create();
    $coupon = Cashier::stripe()->coupons->create(['percent_off' => 50, 'duration' => 'once']);

    $user->newSubscription('default', monthlyPrice(1500))->withCoupon($coupon->id)->create('pm_card_visa');

    expect($this->stripe)->toHaveCaptured(750, 'gbp');
});
```

### Cancelling

A cancelled subscription stays active until the paid period is over. Cashier compares that date with the clock of your application, so move both:

```php
it('keeps access until the paid period ends', function () {
    $user = User::factory()->create();
    $subscription = $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa');

    $subscription->cancel();
    expect($subscription->onGracePeriod())->toBeTrue()
        ->and($user->subscribed('default'))->toBeTrue();

    $this->travelTo($subscription->ends_at->addMinute());
    $this->stripe->subscription($subscription->stripe_id)->ends();
    deliverStripeWebhooks();

    expect($user->refresh()->subscribed('default'))->toBeFalse();
});
```

## Webhooks and renewals

Cashier learns of a renewal from a webhook at `/stripe/webhook`. The `deliverStripeWebhooks` helper sends it every event since the last call, signed and in order:

```php
it('ends access when a renewal fails', function () {
    $user = User::factory()->create();
    $subscription = $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa');

    $this->stripe->subscription($subscription->stripe_id)->failsToRenew();
    deliverStripeWebhooks();

    expect($subscription->refresh()->pastDue())->toBeTrue()
        ->and($user->refresh()->subscribed('default'))->toBeFalse();

    // The customer adds another card, and Stripe tries again.
    $user->updateDefaultPaymentMethod('pm_card_mastercard');
    $this->stripe->subscription($subscription->stripe_id)->retries();
    deliverStripeWebhooks();

    expect($user->refresh()->subscribed('default'))->toBeTrue();
});
```

::: tip Look at a fresh model
Cashier keeps the subscriptions that a model has loaded. Call `refresh()` on the user after a webhook, or the test sees the old state.
:::

### Letting months go by

With `timeFollows`, Stripe follows the clock that Laravel's `travel` moves. Everything that is due happens by itself:

```php
it('renews while the months go by', function () {
    $this->stripe->timeFollows(now(...));
    $user = User::factory()->create();
    $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa');

    $this->travel(95)->days();

    expect($this->stripe)->toHaveCapturedTimes(4); // the first payment, and three renewals
});
```

### Who still has access <Badge type="info" text="Since 0.16.0" /> {#who-still-has-access}

One call takes customers through failed renewals, cancellations, refunds and disputes, and fails when Cashier and Stripe disagree about who may come in:

```php
it('gives access to whoever has paid', function () {
    $this->stripe->checkAccess(
        subscribe: fn () => User::factory()->create()
            ->newSubscription('default', monthlyPrice(1500))
            ->create('pm_card_visa')->stripe_id,
        hasAccess: fn (string $customer) => User::firstWhere('stripe_id', $customer)->subscribed('default'),
        deliver: deliverStripeWebhooks(...),
        travel: $this->travelTo(...),
        pastDue: false, // or true, with Cashier::keepPastDueSubscriptionsActive()
    );
});
```

Put your own middleware or policy in `hasAccess` if it asks for more than `subscribed`. [Who still has access](/guide/access) explains the rest.

## Checkout

`checkout()` sends the customer to a page of Stripe. The `checkout` method of the fake acts for them there, and the webhook tells Cashier about the subscription:

```php
it('sells a subscription on a Checkout page', function () {
    $user = User::factory()->create();

    $checkout = $user->newSubscription('default', monthlyPrice(1500))->checkout([
        'success_url' => 'https://shop.example/thanks',
        'cancel_url' => 'https://shop.example/plans',
    ]);
    expect($user->subscribed('default'))->toBeFalse();

    $this->stripe->checkout($checkout->id)->completes();
    deliverStripeWebhooks();

    expect($user->refresh()->subscribed('default'))->toBeTrue();
});
```

## Invoices

```php
it('lists the invoices of a customer', function () {
    $user = User::factory()->create();
    $subscription = $user->newSubscription('default', monthlyPrice(1500))->create('pm_card_visa');
    $this->stripe->subscription($subscription->stripe_id)->renews();

    $user->invoiceFor('Setup', 500);

    expect($user->invoices()->map->total()->all())->toBe(['£5.00', '£15.00', '£15.00']);
});
```

Downloading an invoice as a PDF works as well. Cashier draws it itself, with `dompdf/dompdf`.

## Usage-based billing

`reportMeterEvent` reports what a customer used, and the next renewal bills it:

```php
it('bills what a customer used', function () {
    $user = User::factory()->create();
    $meter = Cashier::stripe()->billing->meters->create([
        'display_name' => 'API calls',
        'event_name' => 'api_calls',
        'default_aggregation' => ['formula' => 'sum'],
    ]);
    $price = Cashier::stripe()->prices->create([
        'currency' => 'gbp',
        'unit_amount' => 10,
        'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter->id],
        'product_data' => ['name' => 'API calls'],
    ]);
    $subscription = $user->newSubscription('default')->meteredPrice($price->id)->create('pm_card_visa');

    $user->reportMeterEvent('api_calls', quantity: 250);
    $this->stripe->subscription($subscription->stripe_id)->renews();

    expect($this->stripe)->toHaveCaptured(2500, 'gbp');
});
```

`reportUsage` of Cashier 15 works too, and so does `anchorBillingCycleOn`, also in Checkout.

## Tax

Say what Stripe Tax charges, because the fake knows no tax rates:

```php
it('adds the tax that Stripe works out', function () {
    Cashier::calculateTaxes();
    $this->stripe->chargesTax(20);
    $user = User::factory()->create();
    $user->createAsStripeCustomer(['address' => ['line1' => '1 High Street', 'postal_code' => 'LS1 1AA', 'country' => 'GB']]);

    $price = Cashier::stripe()->prices->create([
        'currency' => 'gbp',
        'unit_amount' => 1000,
        'tax_behavior' => 'exclusive',
        'recurring' => ['interval' => 'month'],
        'product_data' => ['name' => 'Video plan'],
    ]);
    $user->newSubscription('default', $price->id)->create('pm_card_visa');

    expect($this->stripe)->toHaveCaptured(1200, 'gbp');
})->after(fn () => Cashier::$calculatesTaxes = false);
```

[Automatic tax](/guide/invoices#automatic-tax) has more, such as rates for each country.

## Clicking through it yourself

The [local server](/guide/local-server) has Stripe's pages, such as Checkout and the customer portal, so you can try your billing by hand without a Stripe account. Give Cashier its address while you develop:

```php [app/Providers/AppServiceProvider.php]
public function boot(): void
{
    Cashier::$apiBaseUrl = config('services.stripe.base');
}
```

[Developing without a Stripe account](/guide/laravel#developing-without-a-stripe-account) has the settings and the command.

## Supported versions

Cashier 15 and 16 work with the fake. Their subscriptions, single charges, invoices, Checkout sessions, billing portal and webhooks were tried with these versions:

| Cashier | with stripe-php |
| --- | --- |
| 16.12 | 21.3.3 |
| 15.8 | 16.6.1 |
| 15.5 | 16.2.0 |
| 15.4 | 13.18.1 |
| 15.0 | 13.0.0 |

Composer cannot install Cashier 14 or older next to the fake, because they need an older stripe-php. The examples on this page ran with Cashier 16.12 on Laravel 13. `reportMeterEvent` came with a later release of Cashier 15.
