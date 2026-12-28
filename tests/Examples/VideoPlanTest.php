<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Examples\VideoPlan;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\StripeClient;

// #region setup
beforeEach(function () {
    $this->stripe = StripeFake::install();
    $client = new StripeClient('sk_test_example');
    $this->client = $client;

    $this->customer = $client->customers->create(['email' => 'sam@example.com'])->id;
    $this->price = $client->prices->create([
        'currency' => 'gbp', 'unit_amount' => 899, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Films'],
    ])->id;
    $this->plan = new VideoPlan($client, 'whsec_test');

    // Stripe would send each event to the webhook route.
    $this->deliver = function (WebhookEvent $event) {
        $webhook = $event->signedWith('whsec_test');
        $this->plan->hear($webhook->payload, $webhook->signature);
    };
});
// #endregion setup

// #region join
it('opens the films once the first payment succeeds', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.created'));
    expect($this->plan->canWatch)->toBeFalse();

    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->pays();
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.updated'));

    expect($this->plan->canWatch)->toBeTrue();
    expect($this->stripe)->toHaveCaptured(899, 'gbp');
});
// #endregion join

// #region declined
it('keeps the films closed while the card is declined', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);

    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->declines('insufficient_funds');

    expect($this->client->subscriptions->retrieve($this->plan->subscriptionId)->status)->toBe('incomplete');
    expect($this->plan->canWatch)->toBeFalse();
    expect($this->stripe)->toHaveCapturedTimes(0);
});
// #endregion declined

// #region trial
it('opens the films during a trial, and gives notice before it ends', function () {
    $card = $this->client->paymentMethods->attach('pm_card_visa', ['customer' => $this->customer])->id;
    $this->client->customers->update($this->customer, ['invoice_settings' => ['default_payment_method' => $card]]);

    $this->plan->tryForTwoWeeks($this->customer, $this->price);
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.created'));
    ($this->deliver)($this->stripe->subscription($this->plan->subscriptionId)->trialWillEnd());

    expect($this->plan->canWatch)->toBeTrue()
        ->and($this->plan->emails)->toBe(['Your free trial ends in three days.']);
    expect($this->stripe)->toHaveCapturedTimes(0);
});
// #endregion trial

// #region renew
it('takes the next payment when the month is over', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);
    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->pays();

    $this->stripe->subscription($this->plan->subscriptionId)->renews();
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.updated'));

    expect($this->plan->canWatch)->toBeTrue();
    expect($this->stripe)->toHaveCapturedTimes(2)->toHaveCaptured(1798, 'gbp');
});
// #endregion renew

// #region past-due
it('closes the films when a renewal fails, and opens them once Stripe gets the money', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);
    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->pays();
    $subscription = $this->stripe->subscription($this->plan->subscriptionId);

    $subscription->failsToRenew('insufficient_funds');
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.updated'));
    ($this->deliver)($this->stripe->lastEvent('invoice.payment_failed'));
    expect($this->plan->canWatch)->toBeFalse();
    expect($this->plan->emails)->toBe(['We could not take your payment. Please check your card.']);

    $subscription->retries();
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.updated'));
    expect($this->plan->canWatch)->toBeTrue();
});
// #endregion past-due

// #region give-up
it('keeps the films closed when Stripe stops trying', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);
    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->pays();
    $subscription = $this->stripe->subscription($this->plan->subscriptionId);

    $subscription->failsToRenew();
    $subscription->stopsRetrying('canceled');
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.deleted'));

    expect($this->plan->canWatch)->toBeFalse();
    expect($this->stripe)->toHaveCapturedOnce();
});
// #endregion give-up

// #region leave
it('keeps the films open until the end of the month that was paid for', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);
    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->pays();

    $this->plan->leave();
    ($this->deliver)($this->stripe->lastEvent('customer.subscription.updated'));
    expect($this->plan->canWatch)->toBeTrue();

    ($this->deliver)($this->stripe->subscription($this->plan->subscriptionId)->ends());
    expect($this->plan->canWatch)->toBeFalse();
});
// #endregion leave

// #region late
it('does not open the films again when an older event arrives late', function () {
    $clientSecret = $this->plan->join($this->customer, $this->price);
    $this->stripe->browser(explode('_secret_', $clientSecret)[0])->pays();
    $paid = $this->stripe->lastEvent('customer.subscription.updated');
    $this->client->subscriptions->cancel($this->plan->subscriptionId);

    ($this->deliver)($this->stripe->lastEvent('customer.subscription.deleted'));
    ($this->deliver)($paid);

    expect($this->plan->canWatch)->toBeFalse();
});
// #endregion late
