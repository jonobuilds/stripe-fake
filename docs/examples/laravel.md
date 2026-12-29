---
description: A Laravel checkout and webhook route, tested from the HTTP request to the database.
---

# A Laravel checkout and webhook

A shop takes a card payment through a controller. Stripe confirms it through a webhook. The tests send real HTTP requests to the application, and none leave the machine.

## Give Laravel the Stripe client

Bind the client once, so that every class can ask for it.

```php [app/Providers/AppServiceProvider.php]
<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StripeClient::class, fn () => new StripeClient(config('services.stripe.secret')));
    }
}
```

Add the keys to `config/services.php`:

```php
'stripe' => [
    'secret' => env('STRIPE_SECRET'),
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
],
```

Give the tests keys of their own in `phpunit.xml`. The fake refuses live keys, so a real one in `.env` can never be used by mistake.

```xml
<env name="STRIPE_SECRET" value="sk_test_example"/>
<env name="STRIPE_WEBHOOK_SECRET" value="whsec_example"/>
```

## The application

The controller never trusts the browser about whether the order was paid. It looks at the payment's status.

```php [app/Http/Controllers/PayOrderController.php]
<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;
use Stripe\Exception\CardException;
use Stripe\StripeClient;

class PayOrderController
{
    public function __invoke(Request $request, Order $order, StripeClient $stripe)
    {
        try {
            $payment = $stripe->paymentIntents->create([
                'amount' => $order->total,
                'currency' => 'gbp',
                'payment_method' => $request->input('payment_method'),
                'confirm' => true,
                'return_url' => url("/orders/{$order->id}"),
            ]);
        } catch (CardException) {
            return back()->withErrors(['card' => 'Your card was declined. Try another card.']);
        }

        $order->update([
            'payment_id' => $payment->id,
            'status' => $payment->status === 'succeeded' ? 'paid' : 'pending',
        ]);

        return redirect("/orders/{$order->id}");
    }
}
```

```php [app/Http/Controllers/StripeWebhookController.php]
<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

class StripeWebhookController
{
    public function __invoke(Request $request)
    {
        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                config('services.stripe.webhook_secret'),
            );
        } catch (SignatureVerificationException) {
            abort(400);
        }

        if ($event->type === 'payment_intent.succeeded') {
            Order::where('payment_id', $event->data->object->id)->update(['status' => 'paid']);
        }

        return response()->noContent();
    }
}
```

```php [routes/web.php]
<?php

use App\Http\Controllers\PayOrderController;
use App\Http\Controllers\StripeWebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::post('/orders/{order}/pay', PayOrderController::class);

// Stripe cannot send a CSRF token. The signature protects this route instead.
Route::post('/stripe/webhook', StripeWebhookController::class)
    ->withoutMiddleware(PreventRequestForgery::class);
```

On Laravel 12 the middleware is called `ValidateCsrfToken`.

## The tests

`StripeFake::install()` works for every `StripeClient` in the process, so nothing has to be swapped in the container.

```php [tests/Feature/PayOrderTest.php]
<?php

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use JonoBuilds\StripeFake\StripeFake;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->order = Order::create(['total' => 4500, 'status' => 'new']);
});

it('pays for an order', function () {
    $this->post("/orders/{$this->order->id}/pay", ['payment_method' => 'pm_card_visa'])
        ->assertRedirect("/orders/{$this->order->id}");

    expect($this->order->refresh()->status)->toBe('paid')
        ->and($this->stripe)->toHaveCaptured(4500, 'gbp');
});

it('asks for another card when the first is declined', function () {
    $this->stripe->nextConfirmation()->declines('insufficient_funds');

    $this->post("/orders/{$this->order->id}/pay", ['payment_method' => 'pm_card_visa'])
        ->assertSessionHasErrors('card');

    expect($this->order->refresh()->status)->toBe('new');
});

it('marks the order as paid once the webhook says so', function () {
    $this->stripe->nextConfirmation()->requiresAction();
    $this->post("/orders/{$this->order->id}/pay", ['payment_method' => 'pm_card_visa']);
    expect($this->order->refresh()->status)->toBe('pending');

    $this->stripe->browser($this->order->payment_id)->completesAuthentication();
    $webhook = $this->stripe->lastEvent('payment_intent.succeeded')
        ->signedWith(config('services.stripe.webhook_secret'));

    $this->call('POST', '/stripe/webhook', server: [
        'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
        'CONTENT_TYPE' => 'application/json',
    ], content: $webhook->payload)->assertNoContent();

    expect($this->order->refresh()->status)->toBe('paid');
});

it('refuses a webhook that Stripe did not sign', function () {
    $this->postJson('/stripe/webhook', ['type' => 'payment_intent.succeeded'])->assertBadRequest();
});
```

## Your own service class

Many applications keep their Stripe code in one class. Test that class with the fake as well, through the container, just as the application uses it.

```php [app/Services/OrderPayments.php]
<?php

namespace App\Services;

use App\Models\Order;
use Stripe\StripeClient;

class OrderPayments
{
    public function __construct(private StripeClient $stripe) {}

    public function take(Order $order, string $card): bool
    {
        $payment = $this->stripe->paymentIntents->create([
            'amount' => $order->total,
            'currency' => 'gbp',
            'payment_method' => $card,
            'confirm' => true,
            'return_url' => url("/orders/{$order->id}"),
        ], ['idempotency_key' => "order-{$order->id}"]);

        $order->update(['payment_id' => $payment->id]);

        return $payment->status === 'succeeded';
    }
}
```

```php [tests/Feature/OrderPaymentsTest.php]
<?php

use App\Models\Order;
use App\Services\OrderPayments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use JonoBuilds\StripeFake\StripeFake;

uses(RefreshDatabase::class);

it('takes the payment once', function () {
    $stripe = StripeFake::install();
    $order = Order::create(['total' => 4500, 'status' => 'new']);

    app(OrderPayments::class)->take($order, 'pm_card_visa');
    app(OrderPayments::class)->take($order, 'pm_card_visa');

    expect($stripe)->toHaveCaptured(4500, 'gbp')->toHaveCapturedOnce();
});
```

### Which binding to use

The fake works with all of them, even when Laravel made the object before the test called `StripeFake::install()`. Choose what suits the application:

- **No binding** is enough for a class like `OrderPayments`. Laravel sees that it needs a `StripeClient` and passes in the one you bound.
- **`singleton`** suits the `StripeClient`, which needs your key and can be shared.
- **`bind`** suits a service that needs a setting of its own, such as a currency from `config()`.

### Do not mock the service to test it

`$this->mock(OrderPayments::class)` replaces the code that talks to Stripe, so a wrong amount or a missing idempotency key goes unnoticed. The fake replaces only the connection, and your class still runs.

## Laravel Boost

The package includes guidance for [Laravel Boost](https://laravel.com/docs/boost), so that AI assistants test with the fake and do not mock `StripeClient`. Boost offers it when you run its installer:

```bash
php artisan boost:install
```

If your application already uses Boost, its update command finds the new package:

```bash
php artisan boost:update
```

## Laravel Cashier

[Cashier](https://laravel.com/docs/billing) makes its own `StripeClient`, so there is nothing to set up. Install the fake at the start of the test and use Cashier as your application does:

```php
it('subscribes a customer', function () {
    $stripe = StripeFake::install();

    $user->newSubscription('default', $priceId)->create('pm_card_visa');

    expect($user->subscribed())->toBeTrue();

    $stripe->subscription($user->subscription()->stripe_id)->failsToRenew();
});
```

`$priceId` is a price that the test created first, with `Cashier::stripe()->prices->create()`. Cashier learns of a renewal by webhook, so sign the event with `signedWith()` and send it to `/stripe/webhook`.

Cashier 15 and 16 work with the fake. Cashier 14 and older cannot be installed next to it, because they need an older stripe-php.

Cashier 16 asks for the billing mode `classic`, which the fake supports. `reportMeterEvent()` works, and the next `renews()` bills what was reported. `anchorBillingCycleOn()` works too, also in Checkout.
