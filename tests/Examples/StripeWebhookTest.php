<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\Order;
use JonoBuilds\StripeFake\Tests\Examples\StripeWebhook;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->order = new Order('1001', total: 4500);

    // The customer's browser will confirm this payment, so your code only hears of it from the webhook.
    $payment = (new StripeClient('sk_test_example'))->paymentIntents->create(['amount' => 4500, 'currency' => 'gbp']);
    $this->paymentId = $payment->id;
    $this->webhook = new StripeWebhook('whsec_example', [$payment->id => $this->order]);
});

function deliver(StripeWebhook $webhook, WebhookEvent $event): int
{
    $request = $event->signedWith('whsec_example');

    return $webhook->handle($request->payload, $request->signature);
}
// #endregion setup

// #region paid
it('marks the order as paid', function () {
    $this->stripe->browser($this->paymentId)->pays();

    $status = deliver($this->webhook, $this->stripe->lastEvent('payment_intent.succeeded'));

    expect($status)->toBe(200)
        ->and($this->order->status)->toBe('paid');
});
// #endregion paid

// #region twice
it('sends one receipt when Stripe sends the event twice', function () {
    $this->stripe->browser($this->paymentId)->pays();
    $event = $this->stripe->lastEvent('payment_intent.succeeded');

    deliver($this->webhook, $event);
    deliver($this->webhook, $event);

    expect($this->order->receiptsSent)->toBe(1);
});
// #endregion twice

// #region late
it('keeps the order paid when an older failure arrives late', function () {
    $this->stripe->browser($this->paymentId)->declines('insufficient_funds');
    $this->stripe->browser($this->paymentId)->pays();

    deliver($this->webhook, $this->stripe->lastEvent('payment_intent.succeeded'));
    deliver($this->webhook, $this->stripe->lastEvent('payment_intent.payment_failed'));

    expect($this->order->status)->toBe('paid');
});
// #endregion late

// #region forged
it('refuses a request that Stripe did not sign', function () {
    $this->stripe->browser($this->paymentId)->pays();
    $forged = $this->stripe->lastEvent('payment_intent.succeeded')->signedWith('whsec_someone_else');

    expect($this->webhook->handle($forged->payload, $forged->signature))->toBe(400)
        ->and($this->order->status)->toBe('new');
});
// #endregion forged
