---
description: Use stripe-fake in a Laravel application, with Laravel Cashier and with Laravel Boost.
---

# Laravel

## Introduction

The fake works in a Laravel application without any setup. `StripeFake::install()` works for every `StripeClient` in the process, so you don't have to swap anything in the container:

```php
use JonoBuilds\StripeFake\StripeFake;

it('pays for an order', function () {
    $stripe = StripeFake::install();

    $this->post('/orders/1001/pay', ['payment_method' => 'pm_card_visa'])
        ->assertRedirect('/orders/1001');

    expect($stripe)->toHaveCaptured(4500, 'gbp');
});
```

[A Laravel checkout and webhook](/examples/laravel) has the whole application behind this test, from the service provider to the webhook route.

::: warning Http::fake() does not reach Stripe
stripe-php does not use Laravel's HTTP client, so `Http::fake()` has no effect on it.
:::

## Laravel Cashier

[Cashier](https://laravel.com/docs/billing) makes its own `StripeClient`, so there is nothing to set up here either. Install the fake at the start of the test, create a price, and use Cashier as your application does:

```php
use Laravel\Cashier\Cashier;

it('subscribes a customer', function () {
    $stripe = StripeFake::install();
    $user = User::factory()->create();

    $price = Cashier::stripe()->prices->create([
        'currency' => 'gbp',
        'unit_amount' => 1500,
        'recurring' => ['interval' => 'month'],
        'product_data' => ['name' => 'Video plan'],
    ]);

    $user->newSubscription('default', $price->id)->create('pm_card_visa');

    expect($user->subscribed())->toBeTrue();
});
```

To test a renewal that fails, use the [`subscription` method](/guide/subscriptions#moving-through-time) with the Stripe ID of the subscription:

```php
$stripe->subscription($user->subscription()->stripe_id)->failsToRenew();
```

Cashier learns of a renewal by webhook. [Sign the event](/guide/webhooks) with `signedWith` and send it to `/stripe/webhook`.

### Supported versions

Cashier 15 and 16 work with the fake. Their subscriptions, single charges, invoices, Checkout sessions, billing portal and webhooks were tried with these versions:

| Cashier | with stripe-php |
| --- | --- |
| 16.12 | 21.3.3 |
| 15.8 | 16.6.1 |
| 15.5 | 16.2.0 |
| 15.4 | 13.18.1 |
| 15.0 | 13.0.0 |

Composer cannot install Cashier 14 or older next to the fake, because they need an older stripe-php.

### Usage and billing dates

`reportMeterEvent`, which came with a later release of Cashier 15, works. So does `reportUsage` of Cashier 15. The next `renews` bills what was reported.

`anchorBillingCycleOn` works too, also in Checkout.

## Laravel Boost

The package includes a guideline and a skill for [Laravel Boost](https://laravel.com/docs/boost), so that AI assistants test with the fake and do not mock `StripeClient`. Boost offers them when you run its installer:

```bash
php artisan boost:install
```

If your application already uses Boost, run its update command instead:

```bash
php artisan boost:update
```
