<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;

// https://docs.stripe.com/payments/payment-intents/verifying-status Bank debits can take days to succeed or fail.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

it('leaves a server confirmation processing, with a 200 and no money yet', function () {
    $this->fake->nextConfirmation()->staysProcessing();

    $payment = stripe()->paymentIntents->create(confirmed());

    expect($payment->getLastResponse()->code)->toBe(200)
        ->and($payment->status)->toBe('processing')
        ->and($payment->amount_received)->toBe(0)
        ->and($this->fake->captures())->toBe([]);
});

it('settles later', function (callable $start) {
    $id = $start($this->fake);
    $this->fake->lastPayment()->settles();

    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('succeeded')
        ->and($this->fake->captured('gbp'))->toBe(10000)
        ->and($this->fake->timesCaptured())->toBe(1);
})->with([
    'server' => [function ($fake) {
        $fake->nextConfirmation()->staysProcessing();

        return stripe()->paymentIntents->create(confirmed())->id;
    }],
    'browser' => [function ($fake) {
        $id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp'])->id;
        $fake->browser($id)->staysProcessing();

        return $id;
    }],
]);

it('fails later, and can then be paid again', function () {
    $this->fake->nextConfirmation()->staysProcessing();
    $id = stripe()->paymentIntents->create(confirmed())->id;
    $this->fake->lastPayment()->failsToSettle();

    $payment = stripe()->paymentIntents->retrieve($id);
    expect($payment->status)->toBe('requires_payment_method')
        ->and($payment->last_payment_error->code)->toBe('payment_intent_payment_attempt_failed')
        ->and($this->fake->captures())->toBe([])
        ->and(stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa'])->status)->toBe('succeeded');
});

it('settles the payment that was attempted last, not the one created last', function () {
    $this->fake->nextConfirmation()->staysProcessing();
    $id = stripe()->paymentIntents->create(confirmed())->id;
    stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp']);
    $this->fake->lastPayment()->settles();

    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('succeeded');
});

it('explains when there is nothing to settle', function () {
    expect(fn () => $this->fake->lastPayment()->settles())->toThrow(StripeFakeException::class, 'No payment');
    stripe()->paymentIntents->create(confirmed());
    expect(fn () => $this->fake->lastPayment()->settles())->toThrow(StripeFakeException::class, 'succeeded')
        ->and(fn () => $this->fake->lastPayment()->failsToSettle())->toThrow(StripeFakeException::class, 'succeeded');
});

it('will not cancel, confirm or hold a processing payment by guesswork', function (callable $operation) {
    $this->fake->nextConfirmation()->staysProcessing();
    $operation();
    expect(StripeFake::finish())->toHaveCount(1);
})->with([
    // Cancelling depends on the payment method: https://docs.stripe.com/payments/paymentintents/lifecycle
    'cancel' => [function () {
        $id = stripe()->paymentIntents->create(confirmed())->id;
        expect(thrownBy(fn () => stripe()->paymentIntents->cancel($id)))->toBeInstanceOf(UnsupportedRequest::class);
    }],
    'manual capture' => [function () {
        expect(thrownBy(fn () => authorised()))->toBeInstanceOf(UnsupportedRequest::class);
    }],
]);
