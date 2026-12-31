---
description: Use stripe-fake in a Laravel application, with webhooks, queues, time travel, Cashier, local development and Boost.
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

## Keys for your tests

You need no real Stripe keys. Make some up in `phpunit.xml`, under the names that your application reads:

```xml
<env name="STRIPE_KEY" value="pk_test_example"/>
<env name="STRIPE_SECRET" value="sk_test_example"/>
<env name="STRIPE_WEBHOOK_SECRET" value="whsec_example"/>
```

They are safe to commit. [Live keys are refused](/guide/getting-started#keys).

## Installing the fake for every test

When most of your tests touch Stripe, install the fake once in `tests/Pest.php`. Each test still gets an empty Stripe of its own:

```php [tests/Pest.php]
use Illuminate\Foundation\Testing\RefreshDatabase;
use JonoBuilds\StripeFake\StripeFake;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)
    ->beforeEach(fn () => $this->stripe = StripeFake::install())
    ->in('Feature');
```

A test then uses `$this->stripe`:

```php
it('asks for another card when the first is declined', function () {
    $this->stripe->nextConfirmation()->declines('insufficient_funds');

    $this->post('/orders/1001/pay', ['payment_method' => 'pm_card_visa'])
        ->assertSessionHasErrors('card');
});
```

With PHPUnit, call `StripeFake::install()` in `setUp()`, and add [the trait](/guide/getting-started#phpunit) to your test case.

## Webhooks

Add a helper that sends your application everything that happened at Stripe since the last call. It goes through your real route, middleware and signature check:

```php [tests/Pest.php]
function deliverStripeWebhooks(): void
{
    test()->stripe->deliverWebhooks(fn ($webhook) => test()->call('POST', '/stripe/webhook', server: [
        'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
        'CONTENT_TYPE' => 'application/json',
    ], content: $webhook->payload)->assertOk(), config('services.stripe.webhook_secret'));
}
```

To find out what your application does when webhooks [repeat, come in another order or stop in the middle](/guide/webhooks#repeated-events-and-other-orders), run a test with each of `StripeFake::WEBHOOK_ARRIVALS`. <Badge type="info" text="Since 0.16.0" />

Use `assertSuccessful()` there if your route answers with `noContent()`. With Cashier, the secret is in `config('cashier.webhook.secret')`.

## Queues, mail and notifications

Laravel's own fakes work next to this one. Use `Notification::fake()`, `Mail::fake()` or `Event::fake()` for what your application does, and stripe-fake for what Stripe does:

```php
it('writes to the customer when a renewal fails', function () {
    Notification::fake();

    $this->stripe->subscription($subscription->stripe_id)->failsToRenew();
    deliverStripeWebhooks();

    Notification::assertSentTo($user, PaymentFailed::class);
});
```

Don't fake the queue when the job is what talks to Stripe. Run it with `dispatchSync`, as in [Charge a saved card in a queued job](/examples/laravel-ideas#charge-a-saved-card-in-a-queued-job).

## Travelling in time

The fake has a clock of its own. Let it follow Laravel's, and `travel` moves both: <Badge type="info" text="Since 0.14.0" />

```php
$this->stripe->timeFollows(now(...));

$this->travel(32)->days(); // subscriptions renew, trials end, Checkout pages expire
```

[Passing time](/guide/time#what-happens-by-itself) lists everything that Stripe then does.

## Laravel Cashier

[Cashier](https://laravel.com/docs/billing) makes its own `StripeClient`, so there is nothing to set up here either:

```php
use Laravel\Cashier\Cashier;

it('subscribes a customer', function () {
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

[Laravel Cashier](/guide/cashier) has trials, plan changes, renewals, Checkout, invoices, usage and tax, and the versions that work.

## Developing without a Stripe account

The [local server](/guide/local-server) lets you click through your application in a browser, with pages for Checkout and the customer portal. Give the `StripeClient` and Cashier an address from your settings:

```php [config/services.php]
'stripe' => [
    'secret' => env('STRIPE_SECRET'),
    'base' => env('STRIPE_BASE', 'https://api.stripe.com'),
],
```

```php [app/Providers/AppServiceProvider.php]
<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Cashier;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StripeClient::class, fn () => new StripeClient([
            'api_key' => config('services.stripe.secret'),
            'api_base' => config('services.stripe.base'),
        ]));
    }

    public function boot(): void
    {
        Cashier::$apiBaseUrl = config('services.stripe.base');
    }
}
```

Leave out the `boot` method if you don't use Cashier. In your local `.env`, use the address of the server. The key and the secret are made up here too:

```ini
STRIPE_BASE=http://127.0.0.1:12111
STRIPE_SECRET=sk_test_local
STRIPE_WEBHOOK_SECRET=whsec_test
```

Then start the server next to `php artisan serve`. It sends its webhooks to your application by itself:

```bash
vendor/bin/stripe-fake --forward-to=http://127.0.0.1:8000/stripe/webhook
```

To let a month go by, or do anything else that a test can:

```bash
curl http://127.0.0.1:12111/_fake -u sk_test_local: -d '[["timePasses", "32 days"]]'
```

Never set `STRIPE_BASE` in production.

## Ideas to build on

| Page | What it has |
| --- | --- |
| [A Laravel checkout and webhook](/examples/laravel) | A card payment through a controller, a service class and a webhook, without Cashier. |
| [A membership with Laravel Cashier](/examples/cashier) | Sign-up, bank checks, failed renewals, cancelling, and a middleware for access. |
| [Ideas for Laravel applications](/examples/laravel-ideas) | Queued charges, Checkout, refunds from the Dashboard, repeated webhooks and trial reminders. |

## Laravel Boost

The package includes a guideline and a skill for [Laravel Boost](https://laravel.com/docs/boost), so that AI assistants test with the fake and do not mock `StripeClient`. Boost offers them when you run its installer:

```bash
php artisan boost:install
```

If your application already uses Boost, run its update command instead:

```bash
php artisan boost:update
```
