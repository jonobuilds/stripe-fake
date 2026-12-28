<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription;

/*
 * Which card a subscription uses, and what happens when it changes.
 *
 * Stripe's documentation leaves much of this open. The answers come from Stripe test mode, checked on 2026-12-28.
 */

const SAVE = ['payment_settings' => ['save_default_payment_method' => 'on_subscription']];
const TRIAL = ['trial_period_days' => 14];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function pendingSetup(Subscription $subscription): ?string
{
    $id = stripe()->subscriptions->retrieve($subscription->id)->pending_setup_intent;

    return $id === null ? null : stripe()->setupIntents->retrieve($id)->status;
}

it('charges the card of the subscription before the default card of the customer', function () {
    $customer = member('pm_card_chargeCustomerFail');
    $card = savedCard($customer);

    $subscription = subscribe(extra: ['customer' => $customer, 'default_payment_method' => $card]);

    expect($subscription->status)->toBe('active')
        ->and($subscription->default_payment_method)->toBe($card)
        ->and(paymentOf($subscription)->payment_method)->toBe($card);
});

it('keeps the card that paid only when it is asked to', function (?string $card, array $extra, bool $isKept) {
    expect(subscribe($card, $extra)->default_payment_method !== null)->toBe($isKept);
})->with([
    'asked' => ['pm_card_visa', SAVE, true],
    'not asked' => ['pm_card_visa', [], false],
    'declined' => ['pm_card_chargeCustomerFail', SAVE, false],
    'trial' => ['pm_card_visa', SAVE + TRIAL, false],
]);

it('needs a card unless the payment is left to the customer', function (array $extra) {
    $customer = member(null);
    $error = thrownBy(fn () => subscribe(extra: ['customer' => $customer] + $extra));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and(stripe()->subscriptions->all(['customer' => $customer, 'status' => 'all'])->data)->toBe([]);
})->with(['by default' => [[]], 'or fail' => [['payment_behavior' => 'error_if_incomplete']]]);

it('takes a payment off session in the way that the card allows', function (string $card, bool $offSession, string $status) {
    expect(subscribe($card, ['off_session' => $offSession])->status)->toBe($status);
})->with([
    'set up for it' => ['pm_card_authenticationRequiredSetupForOffSession', true, 'active'],
    'set up for it, on session' => ['pm_card_authenticationRequiredSetupForOffSession', false, 'incomplete'],
    'not set up for it' => ['pm_card_authenticationRequiredOnSetup', true, 'incomplete'],
]);

it('lets the customer authenticate after all when the subscription started without them', function (string $card, int $attempts) {
    $customer = member($card);
    $price = monthly();
    $before = count($this->fake->events());

    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'off_session' => true]);
    $payment = paymentOf($subscription);

    expect([$payment->status, $payment->last_payment_error, $payment->setup_future_usage])->toBe(['requires_action', null, null])
        ->and($payment->payment_method)->not->toBeNull()
        ->and(invoiceOf($subscription)->attempt_count)->toBe($attempts)
        ->and(array_slice(sentAfter($before), 0, 5 + $attempts))->toBe(['payment_intent.created', ...($attempts === 1 ? ['charge.failed'] : []), 'payment_intent.payment_failed', 'payment_intent.requires_action', 'invoice.payment_failed', 'invoice.payment_action_required']);

    $this->fake->browser($payment->id)->completesAuthentication();
    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('active');
})->with(['Stripe asks' => ['pm_card_authenticationRequired', 0], 'the bank asks' => ['pm_card_authenticationRequiredOnSetup', 1]]);

it('declines the payment of a subscription when it is tried again without the customer', function () {
    $subscription = subscribe('pm_card_chargeCustomerFail', ['off_session' => true]);
    $card = savedCard($subscription->customer, 'pm_card_authenticationRequired');

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => $card, 'off_session' => true]));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and($error->getStripeCode())->toBe('authentication_required')
        ->and(paymentOf($subscription)->status)->toBe('requires_payment_method')
        ->and(paymentOf($subscription)->latest_charge)->not->toBeNull(); // That of the first attempt.
});

it('waits for the card during a trial', function (string $card, array $extra, ?string $setup) {
    $subscription = subscribe($card, $extra + TRIAL);

    expect($subscription->status)->toBe('trialing')->and(pendingSetup($subscription))->toBe($setup);
})->with([
    'saved at once' => ['pm_card_visa', [], null],
    'needs authentication' => ['pm_card_authenticationRequired', [], 'requires_action'],
    'left to the customer' => ['pm_card_visa', ['payment_behavior' => 'default_incomplete'], 'requires_confirmation'],
    'never an error' => ['pm_card_authenticationRequired', ['payment_behavior' => 'error_if_incomplete'], 'requires_action'],
]);

it('uses the card that is saved during the trial', function (callable $save) {
    $subscription = subscribe(null, TRIAL);
    $before = count($this->fake->events());

    $save($subscription->pending_setup_intent);

    $after = stripe()->subscriptions->retrieve($subscription->id);
    expect($after->status)->toBe('trialing')
        ->and($after->pending_setup_intent)->toBeNull()
        ->and($after->default_payment_method)->toBe(stripe()->setupIntents->retrieve($subscription->pending_setup_intent)->payment_method)
        ->and(array_slice(sentAfter($before), -1))->toBe(['customer.subscription.updated'])
        ->and(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['request']['id'])->toBeNull();
})->with([
    'by the application' => [fn (string $id) => stripe()->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa'])],
    'in the browser' => [fn (string $id) => test()->fake->browserSetup($id)->savesCard()],
]);

it('goes on waiting when the card is declined during the trial', function () {
    $subscription = subscribe(null, TRIAL);

    expect(thrownBy(fn () => stripe()->setupIntents->confirm($subscription->pending_setup_intent, ['payment_method' => 'pm_card_visa_chargeDeclined'])))->toBeInstanceOf(CardException::class)
        ->and(pendingSetup($subscription))->toBe('requires_payment_method')
        ->and(stripe()->subscriptions->retrieve($subscription->id)->default_payment_method)->toBeNull();
});

it('changes the card', function () {
    $subscription = subscribe();
    $card = savedCard($subscription->customer, 'pm_card_mastercard');
    $before = count($this->fake->events());

    $changed = stripe()->subscriptions->update($subscription->id, ['default_payment_method' => $card]);

    expect($changed->default_payment_method)->toBe($card)
        ->and($changed->pending_setup_intent)->toBeNull()
        ->and(sentAfter($before))->toBe(['setup_intent.created', 'setup_intent.succeeded', 'customer.subscription.updated'])
        ->and($this->fake->timesCaptured())->toBe(1);

    $before = count($this->fake->events());
    stripe()->subscriptions->update($subscription->id, ['default_payment_method' => $card]);

    expect(sentAfter($before))->toBe([]);
});

it('gives up the setup that a new card replaces', function () {
    $subscription = subscribe(null, TRIAL);
    $old = $subscription->pending_setup_intent;

    stripe()->subscriptions->update($subscription->id, ['default_payment_method' => savedCard($subscription->customer)]);

    expect(stripe()->setupIntents->retrieve($old)->status)->toBe('canceled')
        ->and(stripe()->subscriptions->retrieve($subscription->id)->pending_setup_intent)->toBe($old);
});

it('waits for the new card when it needs authentication', function () {
    $subscription = subscribe();
    $card = savedCard($subscription->customer, 'pm_card_authenticationRequired');

    $changed = stripe()->subscriptions->update($subscription->id, ['default_payment_method' => $card]);

    expect([$changed->status, $changed->default_payment_method])->toBe(['active', $card])
        ->and(pendingSetup($changed))->toBe('requires_action');
});

it('goes back to the default card of the customer when its own is removed', function () {
    $customer = member();
    $subscription = subscribe(extra: ['customer' => $customer, 'default_payment_method' => savedCard($customer, 'pm_card_mastercard')]);

    $changed = stripe()->subscriptions->update($subscription->id, ['default_payment_method' => '']);

    expect([$changed->default_payment_method, $changed->pending_setup_intent])->toBe([null, null]);
});

it('refuses a card that the customer does not have', function (Closure $card, ?string $code, string $param) {
    $subscription = subscribe();
    $id = $card();

    foreach ([
        fn () => stripe()->subscriptions->update($subscription->id, ['default_payment_method' => $id, 'description' => 'New']),
        fn () => subscribe(extra: ['default_payment_method' => $id]),
    ] as $call) {
        $error = thrownBy($call);
        expect($error)->toBeInstanceOf(InvalidRequestException::class)
            ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, $code, $param]);
    }
    expect(stripe()->subscriptions->retrieve($subscription->id)->toArray())->toBe($subscription->toArray());
})->with([
    'unknown' => [fn () => 'pm_nope', 'resource_missing', 'default_payment_method'],
    'test card' => [fn () => 'pm_card_visa', 'resource_missing', 'default_payment_method'],
    'not saved' => [fn () => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id, null, 'payment_method'],
    'of another customer' => [fn () => savedCard(customer()), null, 'payment_method'],
]);

it('says that the subscription changed when its card is detached', function () {
    $subscription = subscribe(extra: SAVE);
    $before = count($this->fake->events());

    stripe()->paymentMethods->detach($subscription->default_payment_method);

    expect(sentAfter($before))->toContain('customer.subscription.updated')
        ->and(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['data']['previous_attributes'])->toBe(['default_payment_method' => $subscription->default_payment_method])
        ->and(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['request']['id'])->toBeNull()
        ->and(json_decode($this->fake->lastEvent('payment_method.detached')->payload, true)['request']['id'])->not->toBeNull();
});

it('refuses to confirm the payment off session, because the card is kept for later', function () {
    $payment = paymentOf(subscribe(null, ['payment_behavior' => 'default_incomplete']));

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa', 'off_session' => true]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('requires_payment_method');
});

it('takes the first payment even when the response is lost, and repeats it for the same key', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();
    $params = ['customer' => member(), 'items' => [['price' => monthly()]]];
    $start = fn () => stripe()->subscriptions->create($params, ['idempotency_key' => 'plan-1']);

    expect(thrownBy($start))->toBeInstanceOf(ApiConnectionException::class);
    $subscription = $start();

    expect($subscription->status)->toBe('active')
        ->and(stripe()->subscriptions->all(['customer' => $params['customer']])->data)->toHaveCount(1)
        ->and($this->fake)->toHaveCapturedTimes(1);
});

it('does not guess what an open first payment does while the bank decides', function () {
    $this->fake->nextConfirmation()->staysProcessing();

    expect(thrownBy(fn () => subscribe()))->toBeInstanceOf(UnsupportedRequest::class);
    StripeFake::finish();
});
