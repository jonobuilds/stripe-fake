<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;

/*
 * The customer confirms with Stripe.js, so the application makes no request and learns the result from a lookup.
 * https://docs.stripe.com/payments/payment-intents/verifying-status
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp'])->id;
    $this->lookUp = fn () => stripe()->paymentIntents->retrieve($this->id);
});

it('pays in the browser', function () {
    $requests = count($this->fake->requests());
    $this->fake->browser($this->id)->pays();

    expect($this->fake->requests())->toHaveCount($requests);

    $payment = ($this->lookUp)();
    expect($payment->status)->toBe('succeeded')
        ->and($payment->payment_method)->toStartWith('pm_')
        ->and($this->fake->captured('gbp'))->toBe(10000);
});

it('only authorises when capture is manual', function () {
    $id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp', 'capture_method' => 'manual'])->id;
    $this->fake->browser($id)->pays();

    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_capture')
        ->and($this->fake->captures())->toBe([])
        ->and(stripe()->paymentIntents->capture($id)->status)->toBe('succeeded');
});

it('declines in the browser, which a lookup shows without throwing', function () {
    $this->fake->browser($this->id)->declines('insufficient_funds');

    $payment = ($this->lookUp)();
    expect($payment->getLastResponse()->code)->toBe(200)
        ->and($payment->status)->toBe('requires_payment_method')
        ->and($payment->last_payment_error->decline_code)->toBe('insufficient_funds');

    $this->fake->browser($this->id)->pays();
    expect(($this->lookUp)()->status)->toBe('succeeded')->and(($this->lookUp)()->last_payment_error)->toBeNull();
});

it('leaves the payment waiting when the customer leaves during authentication', function () {
    $this->fake->browser($this->id)->leaves();

    expect(($this->lookUp)()->status)->toBe('requires_action')->and($this->fake->captures())->toBe([]);

    $this->fake->browser($this->id)->completesAuthentication();
    expect(($this->lookUp)()->status)->toBe('succeeded');
});

it('completes the authentication that a server confirmation asked for', function (string $captureMethod, string $status) {
    $id = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['capture_method' => $captureMethod]))->id;
    $this->fake->browser($id)->completesAuthentication();

    $payment = stripe()->paymentIntents->retrieve($id);
    expect($payment->status)->toBe($status)->and($payment->next_action)->toBeNull();
})->with([['automatic', 'succeeded'], ['manual', 'requires_capture']]);

// https://docs.stripe.com/api/payment_intents/confirm With manual confirmation the server has to confirm again.
it('goes back to the server after authentication when confirmation is manual', function () {
    $id = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['confirmation_method' => 'manual', 'return_url' => 'https://shop.test']))->id;
    $this->fake->browser($id)->completesAuthentication();

    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_confirmation')
        ->and($this->fake->captures())->toBe([])
        ->and(stripe()->paymentIntents->confirm($id, ['return_url' => 'https://shop.test'])->status)->toBe('succeeded');
});

// https://docs.stripe.com/payments/3d-secure/authentication-flow
it('fails authentication', function () {
    $this->fake->browser($this->id)->leaves();
    $this->fake->browser($this->id)->failsAuthentication();

    $payment = ($this->lookUp)();
    expect($payment->status)->toBe('requires_payment_method')
        ->and($payment->last_payment_error->code)->toBe('payment_intent_authentication_failure')
        ->and($payment->next_action)->toBeNull()
        ->and($this->fake->captures())->toBe([]);
});

it('explains an action that the customer could not take', function (callable $action, string $why) {
    expect(fn () => $action($this->fake, $this->id))->toThrow(StripeFakeException::class, $why);
})->with([
    'unknown payment' => [fn ($fake) => $fake->browser('pi_nope')->pays(), 'pi_nope'],
    'nothing to authenticate' => [fn ($fake, $id) => $fake->browser($id)->completesAuthentication(), 'requires_payment_method'],
    'nothing to fail' => [fn ($fake, $id) => $fake->browser($id)->failsAuthentication(), 'requires_payment_method'],
    'bad decline code' => [fn ($fake, $id) => $fake->browser($id)->declines('nope'), 'nope'],
    'paying twice' => [function ($fake, $id) {
        $fake->browser($id)->pays();
        $fake->browser($id)->pays();
    }, 'succeeded'],
    'paying while authentication waits' => [function ($fake, $id) {
        $fake->browser($id)->leaves();
        $fake->browser($id)->pays();
    }, 'completesAuthentication'],
    'manual confirmation' => [fn ($fake) => $fake->browser(
        stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'confirmation_method' => 'manual'])->id
    )->pays(), 'confirmation_method'],
]);

it('asks for authentication again when the test plans it or the card changes', function (callable $prepare, array $params) {
    $id = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['confirmation_method' => 'manual', 'return_url' => 'https://shop.test']))->id;
    $this->fake->browser($id)->completesAuthentication();
    $prepare($this->fake);

    expect(stripe()->paymentIntents->confirm($id, $params + ['return_url' => 'https://shop.test'])->status)->toBe('requires_action');
})->with([
    'planned' => [fn ($fake) => $fake->nextConfirmation()->requiresAction(), []],
    'another card' => [fn ($fake) => null, ['payment_method' => 'pm_card_threeDSecure2Required']],
]);
