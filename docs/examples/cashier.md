---
description: Sell a video membership with Laravel Cashier, and test sign-ups, bank checks, failed renewals and cancellations.
---

# A membership with Laravel Cashier

A video site sells a monthly membership. A customer signs up with a card, loses access when a renewal fails, and keeps it until the end of the month after cancelling.

## The application

Add Cashier's `Billable` trait to the `User` model, as in [Laravel's documentation](https://laravel.com/docs/billing#billable-model). The controller then starts and cancels the membership:

```php [app/Http/Controllers/SubscriptionController.php]
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Cashier\Exceptions\IncompletePayment;
use Stripe\Exception\CardException;

class SubscriptionController
{
    public function store(Request $request)
    {
        try {
            $request->user()
                ->newSubscription('default', $request->input('price'))
                ->create($request->input('payment_method'));
        } catch (IncompletePayment $exception) {
            // The bank wants the customer to approve the payment, or declined it. Cashier has a page for both.
            return redirect()->route('cashier.payment', [$exception->payment->id, 'redirect' => '/videos']);
        } catch (CardException) {
            return back()->withErrors(['card' => 'Your card could not be saved. Try another card.']);
        }

        return redirect('/videos');
    }

    public function destroy(Request $request)
    {
        $request->user()->subscription('default')->cancel();

        return redirect('/plans');
    }
}
```

A middleware keeps everybody else out:

```php [app/Http/Middleware/EnsureUserIsSubscribed.php]
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsSubscribed
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->subscribed('default')) {
            return redirect('/plans');
        }

        return $next($request);
    }
}
```

```php [routes/web.php]
Route::middleware('auth')->group(function () {
    Route::post('/subscription', [SubscriptionController::class, 'store']);
    Route::delete('/subscription', [SubscriptionController::class, 'destroy']);

    Route::get('/videos', fn () => 'Your videos')->middleware(EnsureUserIsSubscribed::class);
});
```

Cashier has the webhook route already, and keeps the subscription up to date. What it does not do is write to the customer when a renewal fails. A listener does that, and Laravel finds it by itself:

```php [app/Listeners/WriteAboutFailedPayment.php]
<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\PaymentFailed;
use Laravel\Cashier\Events\WebhookReceived;

class WriteAboutFailedPayment
{
    public function handle(WebhookReceived $event): void
    {
        if ($event->payload['type'] !== 'invoice.payment_failed') {
            return;
        }

        $invoice = $event->payload['data']['object'];

        User::where('stripe_id', $invoice['customer'])->first()
            ?->notify(new PaymentFailed($invoice['hosted_invoice_url']));
    }
}
```

```php [app/Notifications/PaymentFailed.php]
<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentFailed extends Notification
{
    public function __construct(public string $invoiceUrl) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('We could not take your payment')
            ->action('Pay now', $this->invoiceUrl);
    }
}
```

## The tests

These use `$this->stripe`, `monthlyPrice()` and `deliverStripeWebhooks()` from the [`tests/Pest.php` of the Cashier guide](/guide/cashier#setting-up-your-tests).

```php [tests/Feature/MembershipTest.php]
<?php

use App\Models\User;
use App\Notifications\PaymentFailed;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    // A new model for each visit, because Cashier keeps the subscriptions that it has loaded.
    $this->visitVideos = fn () => $this->actingAs($this->user->fresh())->get('/videos');
});

it('opens the videos to a customer who subscribes', function () {
    ($this->visitVideos)()->assertRedirect('/plans');

    $this->post('/subscription', ['price' => monthlyPrice(1500), 'payment_method' => 'pm_card_visa'])
        ->assertRedirect('/videos');

    ($this->visitVideos)()->assertOk();
    expect($this->stripe)->toHaveCaptured(1500, 'gbp');
});

it('sends the customer to approve the payment when the bank asks', function () {
    $this->stripe->nextConfirmation()->requiresAction();

    $this->post('/subscription', ['price' => monthlyPrice(1500), 'payment_method' => 'pm_card_visa'])
        ->assertRedirectContains('/stripe/payment/pi_');
    ($this->visitVideos)()->assertRedirect('/plans');

    $this->stripe->browser($this->user->subscription('default')->latestPayment()->id)->completesAuthentication();
    deliverStripeWebhooks();

    ($this->visitVideos)()->assertOk();
});

it('asks for another card when the first cannot be saved', function () {
    $this->post('/subscription', ['price' => monthlyPrice(1500), 'payment_method' => 'pm_card_chargeDeclined'])
        ->assertSessionHasErrors('card');

    expect($this->stripe)->toHaveCapturedTimes(0);
});

it('writes to the customer when a renewal fails', function () {
    Notification::fake();
    $this->post('/subscription', ['price' => monthlyPrice(1500), 'payment_method' => 'pm_card_visa']);

    $this->stripe->subscription($this->user->subscription('default')->stripe_id)->failsToRenew();
    deliverStripeWebhooks();

    Notification::assertSentToTimes($this->user, PaymentFailed::class, 1);
    ($this->visitVideos)()->assertRedirect('/plans');
});

it('keeps the videos open until the paid month is over', function () {
    $this->post('/subscription', ['price' => monthlyPrice(1500), 'payment_method' => 'pm_card_visa']);
    $this->delete('/subscription')->assertRedirect('/plans');

    ($this->visitVideos)()->assertOk();

    $this->stripe->subscription($this->user->subscription('default')->stripe_id)->ends();
    deliverStripeWebhooks();

    ($this->visitVideos)()->assertRedirect('/plans');
});
```

## What the tests prove

- **A customer in the middle of a bank check has no access yet.** Without that test, it is easy to let in everybody who has a subscription, also an `incomplete` one.
- **The signature is checked.** `deliverStripeWebhooks` signs each event with your secret, and Cashier refuses it if the secret is wrong.
- **Access ends at the right moment.** `cancel()` alone changes nothing for the customer until Stripe says that the period is over.
