<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\SetupIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function newSetup(array $extra = []): SetupIntent
{
    return stripe()->setupIntents->create($extra + ['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);
}

// https://docs.stripe.com/api/setup_intents/create
it('saves a card without taking money', function () {
    $id = customer();
    $setup = stripe()->setupIntents->create(['customer' => $id, 'metadata' => ['a' => 'b']]);
    expect($setup->status)->toBe('requires_payment_method')->and($setup->usage)->toBe('off_session');

    $setup = stripe()->setupIntents->confirm($setup->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);

    expect($setup->status)->toBe('succeeded')
        ->and($setup->latest_attempt)->toStartWith('setatt_')
        ->and(stripe()->setupIntents->retrieve($setup->id)->toArray())->toBe($setup->toArray())
        ->and(stripe()->paymentMethods->retrieve($setup->payment_method)->customer)->toBe($id)
        ->and(stripe()->paymentIntents->create(confirmed($setup->payment_method, ['customer' => $id, 'off_session' => true]))->status)->toBe('succeeded')
        ->and($this->fake->timesCaptured())->toBe(1);
});

it('waits for confirmation when it already has a card', function () {
    expect(stripe()->setupIntents->create(['payment_method' => 'pm_card_visa'])->status)->toBe('requires_confirmation');
});

// https://docs.stripe.com/payments/paymentintents/lifecycle "You can now attach this payment method to a Customer object"
it('lets a card that was set up alone be attached later', function () {
    $id = customer();
    $card = newSetup()->payment_method;

    expect(stripe()->paymentMethods->retrieve($card)->customer)->toBeNull()
        ->and(stripe()->paymentMethods->attach($card, ['customer' => $id])->customer)->toBe($id);
});

it('declines the setup and can then be tried again', function (bool $planned) {
    $planned && $this->fake->nextSetup()->declines('insufficient_funds');
    $id = customer();
    $setup = stripe()->setupIntents->create(['customer' => $id]);
    $confirm = fn (string $card) => stripe()->setupIntents->confirm($setup->id, ['payment_method' => $card, 'return_url' => 'https://shop.test']);

    $error = thrownBy(fn () => $confirm($planned ? 'pm_card_visa' : 'pm_card_visa_chargeDeclinedInsufficientFunds'));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getHttpStatus())->toBe(402)
        ->and($error->getDeclineCode())->toBe('insufficient_funds')
        ->and($error->getError()->setup_intent->id)->toBe($setup->id);

    $later = stripe()->setupIntents->retrieve($setup->id);
    expect($later->status)->toBe('requires_payment_method')
        ->and($later->last_setup_error->decline_code)->toBe('insufficient_funds')
        ->and($confirm('pm_card_visa')->toArray())->toMatchArray(['status' => 'succeeded', 'last_setup_error' => null]);
})->with([true, false]);

it('asks for authentication, and saves the card only after it', function (bool $planned) {
    $planned && $this->fake->nextSetup()->requiresAction();
    $id = customer();
    $setup = newSetup(['customer' => $id] + ($planned ? [] : ['payment_method' => 'pm_card_authenticationRequired']));

    expect($setup->status)->toBe('requires_action')
        ->and($setup->next_action->type)->toBe('redirect_to_url')
        ->and(stripe()->paymentMethods->retrieve($setup->payment_method)->customer)->toBeNull();

    $this->fake->browserSetup($setup->id)->completesAuthentication();

    expect(stripe()->setupIntents->retrieve($setup->id)->status)->toBe('succeeded')
        ->and(stripe()->paymentMethods->retrieve($setup->payment_method)->customer)->toBe($id);
})->with([true, false]);

it('goes back when authentication fails', function () {
    $setup = newSetup(['payment_method' => 'pm_card_authenticationRequired']);
    $this->fake->browserSetup($setup->id)->failsAuthentication();

    $later = stripe()->setupIntents->retrieve($setup->id);

    // https://docs.stripe.com/error-codes#setup-intent-authentication-failure
    expect($later->status)->toBe('requires_payment_method')
        ->and($later->last_setup_error->code)->toBe('setup_intent_authentication_failure');
});

it('learns what the customer did in the browser', function (string $action, string $status) {
    $id = customer();
    $setup = stripe()->setupIntents->create(['customer' => $id]);

    $this->fake->browserSetup($setup->id)->{$action}();

    $later = stripe()->setupIntents->retrieve($setup->id);
    expect($later->status)->toBe($status)
        ->and($status !== 'succeeded' || stripe()->paymentMethods->retrieve($later->payment_method)->customer === $id)->toBeTrue()
        ->and($this->fake->timesCaptured())->toBe(0);
})->with([['savesCard', 'succeeded'], ['declines', 'requires_payment_method'], ['leaves', 'requires_action']]);

it('refuses browser actions that cannot happen', function (Closure $act) {
    expect(fn () => $act($this->fake))->toThrow(StripeFakeException::class);
})->with([
    'unknown' => [fn ($fake) => $fake->browserSetup('seti_nope')->savesCard()],
    'finished' => [fn ($fake) => $fake->browserSetup(newSetup()->id)->savesCard()],
    'not waiting' => [fn ($fake) => $fake->browserSetup(stripe()->setupIntents->create()->id)->completesAuthentication()],
]);

it('saves the card but loses the response', function () {
    $this->fake->nextSetup()->succeedsButLosesResponse();
    $setup = stripe()->setupIntents->create(['payment_method' => 'pm_card_visa']);

    expect(thrownBy(fn () => stripe()->setupIntents->confirm($setup->id, ['return_url' => 'https://shop.test'])))->toBeInstanceOf(ApiConnectionException::class)
        ->and(stripe()->setupIntents->retrieve($setup->id)->status)->toBe('succeeded');
});

it('reports a planned setup that was never used', function () {
    $this->fake->nextSetup()->declines();

    expect(StripeFake::finish())->toHaveCount(1)->{0}->toContain("nextSetup()->declines('generic_decline')");
});

it('answers mistakes as Stripe does', function (Closure $call, ?string $code) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getStripeCode())->toBe($code);
})->with([
    'unknown' => [fn () => stripe()->setupIntents->retrieve('seti_nope'), 'resource_missing'],
    'no card' => [fn () => stripe()->setupIntents->confirm(stripe()->setupIntents->create()->id), 'setup_intent_unexpected_state'],
    'confirmed twice' => [fn () => stripe()->setupIntents->confirm(newSetup()->id), 'setup_intent_unexpected_state'],
    'no return_url' => [fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa']), null],
    'return_url without confirm' => [fn () => stripe()->setupIntents->create(['return_url' => 'https://shop.test']), 'setup_intent_invalid_parameter'],
]);

it('stops the test rather than guess', function (Closure $call, string $names) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain($names);
})->with([
    'cancel' => [fn () => stripe()->setupIntents->cancel(stripe()->setupIntents->create()->id), '/cancel'],
    'waiting' => [fn () => stripe()->setupIntents->confirm(newSetup(['payment_method' => 'pm_card_authenticationRequired'])->id, ['payment_method' => 'pm_card_visa']), 'authentication'],
    'single_use' => [fn () => newSetup(['single_use' => ['amount' => 1, 'currency' => 'gbp']]), 'single_use'],
]);

// Stripe test mode, checked on 2026-12-28.
it('sets up the other test cards as Stripe does', function (string $card, string $status) {
    expect(newSetup(['payment_method' => $card])->status)->toBe($status);
})->with([
    ['pm_card_chargeCustomerFail', 'succeeded'],
    ['pm_card_threeDSecure2Required', 'requires_action'],
    ['pm_card_authenticationRequiredSetupForOffSession', 'requires_action'],
]);

it('changes nothing when a setup that waits for authentication is confirmed again', function () {
    $setup = newSetup(['payment_method' => 'pm_card_authenticationRequired']);

    expect(stripe()->setupIntents->confirm($setup->id)->toArray())->toBe($setup->toArray());
});

it('answers with an error when the card was detached before the setup was confirmed', function () {
    $id = customer();
    $card = savedCard($id);
    $setup = stripe()->setupIntents->create(['customer' => $id, 'payment_method' => $card])->id;
    stripe()->paymentMethods->detach($card);

    $error = thrownBy(fn () => stripe()->setupIntents->confirm($setup, ['return_url' => 'https://shop.test']));

    // Stripe test mode leaves the setup as it was, checked on 2026-12-28.
    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and($error->getMessage())->not->toContain('unconfirmed')
        ->and($error->getError()->setup_intent->status)->toBe('requires_confirmation')
        ->and($error->getError()->setup_intent->payment_method)->toBe($card);
});
