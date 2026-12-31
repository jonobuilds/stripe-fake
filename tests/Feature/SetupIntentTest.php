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
    'an account that is no test one' => [fn () => stripe()->setupIntents->create(methodTypes('us_bank_account') + ['confirm' => true, 'payment_method_data' => [
        'type' => 'us_bank_account', 'us_bank_account' => ['account_number' => '1', 'routing_number' => '110000000', 'account_holder_type' => 'individual'], 'billing_details' => ['name' => 'Ada'],
    ]]), 'a bank account that is none of those'],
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

// https://docs.stripe.com/api/setup_intents/update
it('updates a setup before it is confirmed', function () {
    $customer = customer();
    $id = stripe()->setupIntents->create(['metadata' => ['a' => 'b']])->id;

    $setup = stripe()->setupIntents->update($id, ['description' => 'Card', 'metadata' => ['c' => 'd'], 'customer' => $customer, 'payment_method' => savedCard($customer)]);

    expect($setup->toArray())->toMatchArray(['status' => 'requires_confirmation', 'customer' => $customer, 'description' => 'Card', 'metadata' => ['a' => 'b', 'c' => 'd']])
        ->and(stripe()->setupIntents->update($id, ['customer' => $customer])->customer)->toBe($customer)
        ->and(stripe()->setupIntents->update($id, ['payment_method' => ''])->toArray())->toMatchArray(['status' => 'requires_payment_method', 'payment_method' => null]);
});

// Checked in Stripe test mode on 2026-12-28.
it('starts again with a new card while a setup waits for authentication, but keeps waiting for a new customer', function () {
    $id = newSetup(['payment_method' => 'pm_card_authenticationRequired'])->id;

    expect(stripe()->setupIntents->update($id, ['customer' => customer(), 'metadata' => ['a' => 'b']])->status)->toBe('requires_action')
        ->and(stripe()->setupIntents->update($id, ['payment_method' => 'pm_card_visa'])->toArray())->toMatchArray(['status' => 'requires_confirmation', 'next_action' => null])
        ->and(stripe()->setupIntents->confirm($id, ['return_url' => 'https://shop.test'])->status)->toBe('succeeded');
});

it('lets only the description and metadata of a finished setup change', function (bool $isCanceled) {
    $id = $isCanceled ? stripe()->setupIntents->create()->id : newSetup()->id;
    $isCanceled && stripe()->setupIntents->cancel($id);

    expect(stripe()->setupIntents->update($id, ['description' => 'x', 'metadata' => ['a' => 'b']])->status)->toBe($isCanceled ? 'canceled' : 'succeeded');
    foreach ([['payment_method' => 'pm_card_visa'], ['customer' => customer()]] as $params) {
        $error = thrownBy(fn () => stripe()->setupIntents->update($id, $params));
        expect($error->getStripeCode())->toBe('setup_intent_unexpected_state')->and($error->getError()->setup_intent->id)->toBe($id);
    }
})->with(['canceled' => true, 'succeeded' => false]);

it('refuses to change the customer of a setup, and changes nothing else then', function (Closure $params, ?string $code, ?string $param) {
    $customer = customer();
    $id = stripe()->setupIntents->create(['customer' => $customer])->id;

    $error = thrownBy(fn () => stripe()->setupIntents->update($id, $params() + ['description' => 'Changed']));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getStripeCode(), $error->getError()->param])->toBe([$code, $param])
        ->and($error->getError()->setup_intent->id)->toBe($id)
        ->and(stripe()->setupIntents->retrieve($id)->toArray())->toMatchArray(['customer' => $customer, 'description' => null, 'payment_method' => null]);
})->with([
    'another customer' => [fn () => ['customer' => customer()], null, null],
    'no customer' => [fn () => ['customer' => ''], 'parameter_invalid_empty', 'customer'],
    'the card of another customer' => [fn () => ['payment_method' => savedCard(customer())], null, 'payment_method'],
]);

// https://docs.stripe.com/api/setup_intents/cancel
it('cancels a setup that is not finished', function (array $params) {
    $id = stripe()->setupIntents->create($params)->id;

    $setup = stripe()->setupIntents->cancel($id, ['cancellation_reason' => 'abandoned']);

    expect($setup->toArray())->toMatchArray(['status' => 'canceled', 'cancellation_reason' => 'abandoned', 'next_action' => null])
        ->and($this->fake->lastEvent('setup_intent.canceled')->type)->toBe('setup_intent.canceled');

    foreach ([
        fn () => stripe()->setupIntents->cancel($id),
        fn () => stripe()->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']),
    ] as $call) {
        expect(thrownBy($call)->getStripeCode())->toBe('setup_intent_unexpected_state');
    }
})->with([
    'without a card' => [[]],
    'with a card' => [['payment_method' => 'pm_card_visa']],
    'waiting for authentication' => [['confirm' => true, 'payment_method' => 'pm_card_authenticationRequired', 'return_url' => 'https://shop.test']],
]);

it('does not cancel a setup that succeeded', function () {
    $id = newSetup()->id;

    expect(thrownBy(fn () => stripe()->setupIntents->cancel($id))->getStripeCode())->toBe('setup_intent_unexpected_state')
        ->and(stripe()->setupIntents->retrieve($id)->status)->toBe('succeeded');
});

it('forgets the last error when a declined setup is canceled', function () {
    $id = stripe()->setupIntents->create()->id;
    thrownBy(fn () => stripe()->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined', 'return_url' => 'https://shop.test']));

    expect(stripe()->setupIntents->cancel($id)->last_setup_error)->toBeNull();
});

it('spends the card of a canceled setup', function () {
    $card = stripe()->paymentMethods->retrieve('pm_card_visa')->id;
    stripe()->setupIntents->cancel(stripe()->setupIntents->create(['payment_method' => $card])->id);

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card))))->toBeInstanceOf(InvalidRequestException::class);
});

it('does not let a customer use a canceled setup in the browser', function () {
    $id = stripe()->setupIntents->create()->id;
    stripe()->setupIntents->cancel($id);

    expect(thrownBy(fn () => $this->fake->browserSetup($id)->savesCard()))->toBeInstanceOf(StripeFakeException::class)
        ->and(stripe()->setupIntents->retrieve($id)->status)->toBe('canceled');
});

// Treasury asks for it when a bank account is saved. Compared with Stripe test mode on 2026-12-29.
it('knows which way the money of a saved account goes', function () {
    $save = fn (array $directions) => stripe()->setupIntents->create(['customer' => stripe()->customers->create()->id, ...methodTypes('card'), 'payment_method' => 'pm_card_visa', 'confirm' => true, 'flow_directions' => $directions, 'expand' => ['latest_attempt']]);

    expect($save(['inbound'])->flow_directions)->toBe(['inbound'])
        ->and($save(['inbound', 'outbound'])->latest_attempt->flow_directions)->toBe(['inbound', 'outbound'])
        ->and(fn () => $save(['nope']))->toThrow(InvalidRequestException::class, 'inbound or outbound');
});
