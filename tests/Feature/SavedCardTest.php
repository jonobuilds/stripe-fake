<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/payments/save-and-reuse
it('charges a saved card more than once', function () {
    $id = customer();
    $card = savedCard($id);

    foreach ([1, 2] as $time) {
        $payment = stripe()->paymentIntents->create(confirmed($card, ['customer' => $id, 'off_session' => true]));
        expect($payment->status)->toBe('succeeded')
            ->and($payment->customer)->toBe($id)
            ->and($payment->payment_method)->toBe($card);
    }

    expect($this->fake->timesCaptured())->toBe(2);
});

// https://docs.stripe.com/api/payment_intents/create "Payment methods attached to other Customers cannot be used"
it('never charges a card that belongs to another customer', function (?Closure $customer, Closure $call) {
    $card = savedCard(customer());

    $error = thrownBy(fn () => $call($card, $customer === null ? [] : ['customer' => $customer()]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($this->fake->timesCaptured())->toBe(0);
})->with([
    'another customer' => [fn () => customer()],
    'no customer' => [null],
])->with([
    'create' => [fn (string $card, array $extra) => stripe()->paymentIntents->create(confirmed($card, $extra))],
    'confirm' => [function (string $card, array $extra) {
        $id = stripe()->paymentIntents->create($extra + ['amount' => 1, 'currency' => 'gbp'])->id;
        stripe()->paymentIntents->confirm($id, ['payment_method' => $card, 'return_url' => 'https://shop.test']);
    }],
    'update' => [function (string $card, array $extra) {
        $id = stripe()->paymentIntents->create($extra + ['amount' => 1, 'currency' => 'gbp'])->id;
        stripe()->paymentIntents->update($id, ['payment_method' => $card]);
    }],
    'set up' => [fn (string $card, array $extra) => stripe()->setupIntents->create($extra + ['payment_method' => $card])],
]);

it('saves the card of a payment, but only when it succeeds', function () {
    $id = customer();
    $pay = fn (string $card) => stripe()->paymentIntents->create(confirmed($card, ['customer' => $id, 'setup_future_usage' => 'off_session']));
    thrownBy(fn () => $pay('pm_card_visa_chargeDeclined'));

    $payment = $pay('pm_card_visa');

    expect($payment->setup_future_usage)->toBe('off_session')
        ->and(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($id)
        ->and(stripe()->paymentIntents->create(confirmed($payment->payment_method, ['customer' => $id]))->status)->toBe('succeeded');
});

it('saves the card once the customer has authenticated', function () {
    $id = customer();
    $payment = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequiredOnSetup', ['customer' => $id, 'setup_future_usage' => 'off_session']));
    expect(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBeNull();

    $this->fake->browser($payment->id)->completesAuthentication();

    expect(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($id)
        ->and(stripe()->paymentIntents->create(confirmed($payment->payment_method, ['customer' => $id, 'off_session' => true]))->status)->toBe('succeeded');
});

it('saves the card of a payment that takes days', function () {
    $id = customer();
    $this->fake->nextConfirmation()->staysProcessing();
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['customer' => $id, 'setup_future_usage' => 'off_session']));

    expect($payment->status)->toBe('processing')
        ->and(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($id);
});

it('does not save the card of an ordinary payment', function () {
    $id = customer();
    $card = stripe()->paymentIntents->create(confirmed(extra: ['customer' => $id]))->payment_method;

    expect(stripe()->paymentMethods->retrieve($card)->customer)->toBeNull();
});

// https://docs.stripe.com/testing#authentication-and-setup
it('follows the test cards for saved cards', function (string $name, bool $offSession, string $result) {
    $id = customer();
    $card = savedCard($id, $name);
    $pay = fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => $id] + ($offSession ? ['off_session' => true] : [])));

    if ($result === 'succeeded' || $result === 'requires_action') {
        expect($pay()->status)->toBe($result);
    } else {
        $error = thrownBy($pay);
        expect($error)->toBeInstanceOf(CardException::class)->and($error->getDeclineCode())->toBe($result);
    }
    // The card stays saved, whatever happened to the payment.
    expect(stripe()->paymentMethods->retrieve($card)->customer)->toBe($id);
})->with([
    ['pm_card_chargeCustomerFail', false, 'generic_decline'],
    ['pm_card_chargeCustomerFail', true, 'generic_decline'],
    ['pm_card_authenticationRequired', true, 'authentication_required'],
    ['pm_card_authenticationRequired', false, 'requires_action'],
    ['pm_card_authenticationRequiredOnSetup', true, 'authentication_required'],
    ['pm_card_authenticationRequiredOnSetup', false, 'requires_action'],
    ['pm_card_authenticationRequiredSetupForOffSession', true, 'succeeded'],
    ['pm_card_authenticationRequiredSetupForOffSession', false, 'requires_action'],
]);

it('lets the test choose the outcome for a saved card', function () {
    $id = customer();
    $card = savedCard($id);
    $this->fake->nextConfirmation()->declines('insufficient_funds');
    $pay = fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => $id, 'off_session' => true]));

    expect(thrownBy($pay)->getDeclineCode())->toBe('insufficient_funds')->and($pay()->status)->toBe('succeeded');
});

it('stops the test rather than guess', function (Closure $call, string $names) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain($names);
})->with([
    // The two tables on the testing page disagree.
    'on session after setup' => [function () {
        $id = customer();
        $setup = stripe()->setupIntents->create(['customer' => $id, 'confirm' => true, 'payment_method' => 'pm_card_authenticationRequiredOnSetup', 'return_url' => 'https://shop.test']);
        test()->fake->browserSetup($setup->id)->completesAuthentication();
        stripe()->paymentIntents->create(confirmed($setup->payment_method, ['customer' => $id]));
    }, 'pm_card_authenticationRequiredOnSetup'],
    'off session after setup for on-session use' => [function () {
        $id = customer();
        $card = stripe()->paymentIntents->create(['customer' => $id, 'setup_future_usage' => 'on_session'] + confirmed('pm_card_authenticationRequiredOnSetup'));
        test()->fake->browser($card->id)->completesAuthentication();
        stripe()->paymentIntents->create(confirmed($card->payment_method, ['customer' => $id, 'off_session' => true]));
    }, 'pm_card_authenticationRequiredOnSetup'],
    'with a customer, after a setup without one' => [function () {
        $card = stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])->payment_method;
        stripe()->paymentIntents->create(confirmed($card, ['customer' => customer()]));
    }, 'attach it to a customer first'],
    'the same payment again with the card that was declined' => [function () {
        $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        $id = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)))->getError()->payment_intent->id;
        stripe()->paymentIntents->confirm($id, ['payment_method' => $card]);
    }, 'did not succeed'],
    'set up the card of a deleted customer' => [fn () => stripe()->setupIntents->create(['payment_method' => cardOfDeletedCustomer()]), 'deleted'],
    'a new card for a deleted customer' => [function () {
        $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => $customer = customer()])->id;
        stripe()->customers->delete($customer);
        stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);
    }, 'deleted'],
    'a new card set up for a deleted customer' => [function () {
        $setup = stripe()->setupIntents->create(['customer' => $customer = customer()])->id;
        stripe()->customers->delete($customer);
        stripe()->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);
    }, 'deleted'],
]);

// https://docs.stripe.com/api/payment_methods/detach "can no longer be used for payments"
it('never uses a card that was removed after the payment or setup was created', function (Closure $remove, Closure $use) {
    $id = customer();
    $card = savedCard($id);
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => $id, 'payment_method' => $card])->id;
    $setup = stripe()->setupIntents->create(['customer' => $id, 'payment_method' => $card])->id;
    $remove($id, $card);

    expect(thrownBy(fn () => $use($payment, $setup))::class)->toBeIn([InvalidRequestException::class, StripeFakeException::class, UnsupportedRequest::class])
        ->and($this->fake->timesCaptured())->toBe(0)
        ->and(stripe()->setupIntents->retrieve($setup)->status)->not->toBe('succeeded');

    // The fake stops the test for the cases that Stripe has not answered.
    StripeFake::finish();
})->with([
    'detached' => [fn (string $id, string $card) => stripe()->paymentMethods->detach($card)],
    'customer deleted' => [fn (string $id) => stripe()->customers->delete($id)],
])->with([
    'confirm' => [fn (string $payment) => stripe()->paymentIntents->confirm($payment, ['return_url' => 'https://shop.test'])],
    'set up' => [fn (string $payment, string $setup) => stripe()->setupIntents->confirm($setup, ['return_url' => 'https://shop.test'])],
    'pay in the browser' => [fn (string $payment) => test()->fake->browser($payment)->pays()],
    'save in the browser' => [fn (string $payment, string $setup) => test()->fake->browserSetup($setup)->savesCard()],
]);

it('leaves a payment as it was when an update is refused', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->update($payment, ['customer' => customer(), 'payment_method' => savedCard(customer()), 'amount' => 5]));

    $later = stripe()->paymentIntents->retrieve($payment);
    expect($later->customer)->toBeNull()->and($later->amount)->toBe(1)->and($later->payment_method)->toBeNull();
});

it('can add the customer and the wish to save the card later', function () {
    $id = customer();
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp'])->id;
    stripe()->paymentIntents->update($payment, ['customer' => $id]);
    $paid = stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa', 'setup_future_usage' => 'on_session', 'return_url' => 'https://shop.test']);

    expect($paid->customer)->toBe($id)->and(stripe()->paymentMethods->retrieve($paid->payment_method)->customer)->toBe($id);
});

// Stripe test mode, checked on 2026-12-28.
it('takes a removed card off the payment when it is confirmed', function () {
    $id = customer();
    $card = savedCard($id);
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => $id, 'payment_method' => $card])->id;
    stripe()->paymentMethods->detach($card);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment, ['return_url' => 'https://shop.test']));

    expect($error->getStripeCode())->toBe('payment_method_unexpected_state')
        ->and($error->getError()->payment_intent->id)->toBe($payment);
    $later = stripe()->paymentIntents->retrieve($payment);
    expect($later->status)->toBe('requires_payment_method')
        ->and($later->payment_method)->toBeNull()
        ->and($later->last_payment_error->code)->toBe('payment_method_unexpected_state');
});

it('refuses a payment whose customer was deleted, and leaves it as it was', function () {
    $id = customer();
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => $id, 'payment_method' => savedCard($id)]);
    stripe()->customers->delete($id);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['return_url' => 'https://shop.test']));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and($error->getError()->payment_intent->status)->toBe('requires_confirmation')
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
});

it('describes the payment when it is confirmed with the card of another customer', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => customer()]);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => savedCard(customer()), 'return_url' => 'https://shop.test']));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, null, 'payment_method'])
        ->and($error->getError()->payment_intent->toArray())->toBe($payment->toArray())
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
});

it('does not let a deleted customer pay or save a card in the browser', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => $id = customer()])->id;
    $setup = stripe()->setupIntents->create(['customer' => $id])->id;
    stripe()->customers->delete($id);

    expect(fn () => $this->fake->browser($payment)->pays())->toThrow(StripeFakeException::class, 'deleted')
        ->and(fn () => $this->fake->browserSetup($setup)->savesCard())->toThrow(StripeFakeException::class, 'deleted');
});

it('makes a charge when the bank wants authentication, but not when Stripe already knows', function (string $card, bool $hasCharge) {
    $id = customer();
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed(savedCard($id, $card), ['customer' => $id, 'off_session' => true])));

    expect($error->getDeclineCode())->toBe('authentication_required')
        ->and($error->getError()->payment_intent->latest_charge !== null)->toBe($hasCharge);
})->with([['pm_card_authenticationRequiredOnSetup', true], ['pm_card_authenticationRequired', false]]);

it('declines pm_card_chargeCustomerFail without a customer too', function () {
    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_chargeCustomerFail')))->getDeclineCode())->toBe('generic_decline');
});
