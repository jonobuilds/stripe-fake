---
description: Small Laravel implementations with their tests, for queued charges, Checkout, refunds, repeated webhooks and trial reminders.
---

# Ideas for Laravel applications

Five things that many applications need, each with an implementation and a test that you can copy. They use Laravel Cashier for customers and webhooks, and the [`tests/Pest.php` of the Cashier guide](/guide/cashier#setting-up-your-tests).

An `Order` has a `user_id`, a `total` in pence, a `status` that begins as `new`, and a `payment_id`.

## Charge a saved card in a queued job

A queue runs a job again when something goes wrong, so a job that takes money needs an idempotency key. With it, Stripe answers the second attempt with the first payment:

```php [app/Jobs/ChargeOrder.php]
<?php

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Stripe\Exception\CardException;
use Stripe\StripeClient;

class ChargeOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public Order $order) {}

    public function handle(StripeClient $stripe): void
    {
        $user = $this->order->user;

        try {
            $payment = $stripe->paymentIntents->create([
                'amount' => $this->order->total,
                'currency' => 'gbp',
                'customer' => $user->stripe_id,
                'payment_method' => $user->defaultPaymentMethod()->id,
                'off_session' => true,
                'confirm' => true,
            ], ['idempotency_key' => "order-{$this->order->id}"]);
        } catch (CardException) {
            $this->order->update(['status' => 'declined']);

            return; // Trying again would not help.
        }

        $this->order->update(['status' => 'paid', 'payment_id' => $payment->id]);
    }
}
```

```php [tests/Feature/IdeasTest.php]
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->user->createAsStripeCustomer();
    $this->user->updateDefaultPaymentMethod('pm_card_visa');
    $this->order = Order::create(['user_id' => $this->user->id, 'total' => 4500]);
});

it('charges once, even when the queue runs the job again', function () {
    ChargeOrder::dispatchSync($this->order);
    $this->order->update(['status' => 'new', 'payment_id' => null]); // as if the worker stopped before it saved the order

    ChargeOrder::dispatchSync($this->order);

    expect($this->order->refresh()->status)->toBe('paid')
        ->and($this->stripe)->toHaveCaptured(4500, 'gbp')->toHaveCapturedOnce();
});

it('goes on when the connection breaks after the payment', function () {
    $this->stripe->nextConfirmation()->succeedsButLosesResponse();

    ChargeOrder::dispatchSync($this->order); // stripe-php tries again with the same idempotency key

    expect($this->stripe)->toHaveCapturedOnce();
});

it('does not try a declined card again', function () {
    $this->stripe->nextConfirmation()->declines('insufficient_funds');

    ChargeOrder::dispatchSync($this->order);

    expect($this->order->refresh()->status)->toBe('declined');
});
```

Take the key out of the job and the first test fails, because the customer pays twice.

## Sell an order with Checkout

Send the customer to Stripe with the ID of the order in `client_reference_id`:

```php [app/Http/Controllers/CheckoutController.php]
<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;

class CheckoutController
{
    public function __invoke(Request $request, Order $order)
    {
        return $request->user()->checkoutCharge($order->total, "Order {$order->id}", 1, [
            'client_reference_id' => $order->id,
            'success_url' => url("/orders/{$order->id}"),
            'cancel_url' => url('/basket'),
        ]);
    }
}
```

The customer may close the browser before they come back, so only the webhook marks the order as paid. This listener handles it, and the next two ideas as well:

```php [app/Listeners/HandleStripeWebhook.php]
<?php

namespace App\Listeners;

use App\Models\Order;
use App\Models\User;
use App\Notifications\PaymentFailed;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Events\WebhookReceived;

class HandleStripeWebhook
{
    public function handle(WebhookReceived $event): void
    {
        DB::transaction(function () use ($event) {
            // Stripe can send an event twice. Only the first one gets past this line.
            if (DB::table('stripe_events')->insertOrIgnore(['id' => $event->payload['id']]) === 0) {
                return;
            }

            $object = $event->payload['data']['object'];

            match ($event->payload['type']) {
                'checkout.session.completed' => Order::where('id', $object['client_reference_id'])
                    ->update(['status' => 'paid', 'payment_id' => $object['payment_intent']]),
                'charge.refunded' => Order::where('payment_id', $object['payment_intent'])
                    ->update(['status' => 'refunded']),
                'invoice.payment_failed' => User::where('stripe_id', $object['customer'])->first()
                    ?->notify(new PaymentFailed($object['hosted_invoice_url'])),
                default => null,
            };
        });
    }
}
```

```php [tests/Feature/IdeasTest.php]
it('marks an order as paid after Checkout', function () {
    $page = $this->actingAs($this->user)->post("/orders/{$this->order->id}/checkout");
    $page->assertRedirectContains('checkout.stripe.com');
    expect($this->order->refresh()->status)->toBe('new');

    $session = Cashier::stripe()->checkout->sessions->all()->data[0];
    $this->stripe->checkout($session->id)->completes();
    deliverStripeWebhooks();

    expect($this->order->refresh()->status)->toBe('paid');
});
```

## Notice refunds from the Stripe Dashboard

Somebody in your team can refund a payment without your application. The listener above follows with `charge.refunded`. In a test, make the refund through Stripe and deliver what happened:

```php [tests/Feature/IdeasTest.php]
it('notices a refund that somebody made in the Stripe Dashboard', function () {
    ChargeOrder::dispatchSync($this->order);

    Cashier::stripe()->refunds->create(['payment_intent' => $this->order->refresh()->payment_id]);
    deliverStripeWebhooks();

    expect($this->order->refresh()->status)->toBe('refunded');
});
```

## Handle a repeated webhook once

Stripe can send an event twice. The listener writes down the ID of each event in the same transaction as its work, in a table with nothing else in it:

```php
Schema::create('stripe_events', function (Blueprint $table) {
    $table->string('id')->primary();
});
```

```php [tests/Feature/IdeasTest.php]
it('handles an event once when Stripe sends it twice', function () {
    Notification::fake();
    $subscription = $this->user->newSubscription('default', monthlyPrice(1500))->create();
    $this->stripe->subscription($subscription->stripe_id)->failsToRenew();

    $webhook = $this->stripe->lastEvent('invoice.payment_failed')->signedWith(config('cashier.webhook.secret'));

    foreach (range(1, 2) as $time) {
        $this->call('POST', '/stripe/webhook', server: [
            'HTTP_STRIPE_SIGNATURE' => $webhook->signature,
            'CONTENT_TYPE' => 'application/json',
        ], content: $webhook->payload)->assertOk();
    }

    Notification::assertCount(1);
});
```

## Remind customers before a trial ends

A scheduled command looks at the clock of your application, and Stripe has a clock of its own. `timeFollows` ties them together, so that `travel` moves both:

```php [app/Console/Commands/RemindTrials.php]
<?php

namespace App\Console\Commands;

use App\Notifications\TrialEnding;
use Illuminate\Console\Command;
use Laravel\Cashier\Subscription;

class RemindTrials extends Command
{
    protected $signature = 'trials:remind';

    protected $description = 'Tell customers whose trial ends within three days';

    public function handle(): void
    {
        Subscription::query()->onTrial()
            ->where('trial_ends_at', '<=', now()->addDays(3))
            ->each(fn (Subscription $subscription) => $subscription->owner->notify(new TrialEnding));
    }
}
```

```php [tests/Feature/IdeasTest.php]
it('reminds a customer three days before the trial ends', function () {
    Notification::fake();
    $this->stripe->timeFollows(now(...));
    $this->user->newSubscription('default', monthlyPrice(1500))->trialDays(14)->create();

    $this->artisan('trials:remind');
    Notification::assertNothingSent();

    $this->travel(12)->days();
    $this->artisan('trials:remind');
    Notification::assertSentTo($this->user, TrialEnding::class);

    $this->travel(3)->days();
    expect($this->stripe)->toHaveCaptured(1500, 'gbp'); // Stripe charged the first month by itself
});
```

## More ideas

| To build | Begin with |
| --- | --- |
| A marketplace that pays its sellers | [Take a booking for a host](/examples/marketplace) and [Connect](/guide/connect#fees-and-transfers) |
| Billing by usage | [Usage-based billing in Cashier](/guide/cashier#usage-based-billing) |
| Direct debits for invoices | [Direct debits](/guide/payment-methods#direct-debits) |
| An alarm for chargebacks | [Answer a chargeback](/examples/disputes) |
| An admin page that refunds by item | [Refund an order](/examples/refunds) |
