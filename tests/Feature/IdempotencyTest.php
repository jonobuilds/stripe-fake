<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;

/*
 * https://docs.stripe.com/api/idempotent_requests
 * https://docs.stripe.com/error-low-level#idempotency
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

it('does the work once for one key and returns the first answer again', function () {
    $first = stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']);
    $again = stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']);

    expect($again->toArray())->toBe($first->toArray())
        ->and($first->getLastResponse()->headers['Idempotent-Replayed'] ?? null)->toBeNull()
        ->and($again->getLastResponse()->headers['Idempotent-Replayed'])->toBe('true')
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and($this->fake->requests())->toHaveCount(2);
});

it('does the work twice without a key or with another one', function () {
    stripe()->paymentIntents->create(confirmed());
    stripe()->paymentIntents->create(confirmed());
    stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'a']);
    stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'b']);

    expect($this->fake->timesCaptured())->toBe(4);
});

it('recovers a lost capture without taking the money twice', function () {
    $this->fake->nextCapture()->succeedsButLosesResponse();
    $id = authorised();
    $capture = fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4000], ['idempotency_key' => 'capture-7']);

    expect(thrownBy($capture))->toBeInstanceOf(ApiConnectionException::class);

    $payment = $capture();
    expect($payment->status)->toBe('succeeded')
        ->and($payment->amount_received)->toBe(4000)
        ->and($this->fake->captured('gbp'))->toBe(4000)
        ->and($this->fake->timesCaptured())->toBe(1);
});

it('charges twice when a lost confirmation is repeated without a key', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();

    thrownBy(fn () => stripe()->paymentIntents->create(confirmed()));
    stripe()->paymentIntents->create(confirmed());

    expect($this->fake->timesCaptured())->toBe(2);
});

it('returns the saved answer even after the payment has moved on', function () {
    $create = fn () => stripe()->paymentIntents->create(confirmed(extra: ['capture_method' => 'manual']), ['idempotency_key' => 'k']);
    stripe()->paymentIntents->capture($create()->id);

    expect($create()->status)->toBe('requires_capture');
});

it('repeats a saved decline, and does not use up another planned outcome', function () {
    $this->fake->nextConfirmation()->declines('insufficient_funds');
    $pay = fn () => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'k']);

    $first = thrownBy($pay);
    $this->fake->nextConfirmation()->requiresAction();
    $again = thrownBy($pay);

    expect($again)->toBeInstanceOf(CardException::class)
        ->and($again->getError()->payment_intent->id)->toBe($first->getError()->payment_intent->id)
        ->and($again->getHttpHeaders()['Idempotent-Replayed'])->toBe('true')
        ->and(stripe()->paymentIntents->create(confirmed())->status)->toBe('requires_action');
});

it('repeats a refused capture', function () {
    $this->fake->nextCapture()->isRejected();
    $id = authorised();
    $capture = fn () => stripe()->paymentIntents->capture($id, [], ['idempotency_key' => 'k']);

    expect(thrownBy($capture)->getStripeCode())->toBe('charge_expired_for_capture')
        ->and(thrownBy($capture)->getStripeCode())->toBe('charge_expired_for_capture');
});

it('refuses a key that was used for something else', function (callable $second) {
    $id = authorised();
    stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4000], ['idempotency_key' => 'k']);

    $error = thrownBy(fn () => $second($id));

    expect($error)->toBeInstanceOf(IdempotencyException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getError()->type)->toBe('idempotency_error')
        ->and($this->fake->timesCaptured())->toBe(1);
})->with([
    'other parameters' => [fn (string $id) => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4001], ['idempotency_key' => 'k'])],
    'another endpoint' => [fn (string $id) => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'k'])],
]);

it('ignores the order of the parameters', function () {
    stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'metadata' => ['a' => 1, 'b' => 2]], ['idempotency_key' => 'k']);
    $again = stripe()->paymentIntents->create(['metadata' => ['b' => 2, 'a' => 1], 'currency' => 'gbp', 'amount' => 100], ['idempotency_key' => 'k']);

    expect($again->getLastResponse()->headers['Idempotent-Replayed'])->toBe('true');
});

it('does not save a request that failed validation', function () {
    thrownBy(fn () => stripe()->paymentIntents->create(['currency' => 'gbp'], ['idempotency_key' => 'k']));

    expect(stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'], ['idempotency_key' => 'k'])->amount)->toBe(100);
});

// Stripe test mode does this, checked on 2026-12-28.
it("repeats an error about the payment's state, even once the state has changed", function () {
    $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'capture_method' => 'manual'])->id;
    $capture = fn () => stripe()->paymentIntents->capture($id, [], ['idempotency_key' => 'k']);
    thrownBy($capture);
    stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test/done']);

    $error = thrownBy($capture);

    expect($error->getStripeCode())->toBe('payment_intent_unexpected_state')
        ->and($error->getHttpHeaders()['Idempotent-Replayed'])->toBe('true')
        ->and($error->getError()->payment_intent->status)->toBe('requires_payment_method')
        ->and(stripe()->paymentIntents->capture($id)->status)->toBe('succeeded');
});

// Stripe test mode does this, checked on 2026-12-28. Only a request that failed validation leaves its key free.
it('ties a key to its parameters even when the first request asked for too much', function (Closure $attempt) {
    $id = paid();
    $authorised = authorised();
    $call = fn (int $amount) => $attempt($id, $authorised, $amount);
    expect(thrownBy(fn () => $call(10001)))->toBeInstanceOf(InvalidRequestException::class);

    expect(thrownBy(fn () => $call(10000)))->toBeInstanceOf(IdempotencyException::class);
})->with([
    'capture' => [fn (string $paid, string $authorised, int $amount) => stripe()->paymentIntents->capture($authorised, ['amount_to_capture' => $amount], ['idempotency_key' => 'k'])],
    'refund' => [fn (string $paid, string $authorised, int $amount) => stripe()->refunds->create(['payment_intent' => $paid, 'amount' => $amount], ['idempotency_key' => 'k'])],
]);

it('stops the test when it does not know what a reused key would return', function () {
    $card = stripe()->paymentMethods->retrieve('pm_card_visa')->id;
    $detach = fn () => stripe()->paymentMethods->detach($card, [], ['idempotency_key' => 'k']);

    // The same request gets the same answer whether or not Stripe saved the error.
    expect(thrownBy($detach))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy($detach))->toBeInstanceOf(InvalidRequestException::class);

    stripe()->paymentMethods->attach($card, ['customer' => customer()]);
    $error = thrownBy($detach);

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)
        ->and($error->getMessage())->toContain('idempotency key')
        ->and(StripeFake::finish())->toHaveCount(1);
});

// Stripe test mode does this, checked on 2026-12-28.
it('repeats the error for refunding an unpaid payment, even once it is paid', function () {
    $id = authorised();
    $refund = fn () => stripe()->refunds->create(['payment_intent' => $id], ['idempotency_key' => 'k']);
    thrownBy($refund);
    stripe()->paymentIntents->capture($id);

    expect(thrownBy($refund)->getHttpHeaders()['Idempotent-Replayed'])->toBe('true')
        ->and($this->fake->timesRefunded())->toBe(0);
});

it('refuses a key longer than Stripe allows', function () {
    expect(thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'], ['idempotency_key' => str_repeat('k', 256)])))
        ->toBeInstanceOf(UnsupportedRequest::class);
    expect(StripeFake::finish())->toHaveCount(1);
});

// https://docs.stripe.com/api/idempotent_requests
it('forgets a key after a day', function () {
    $pay = fn () => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'k']);
    $pay();
    $this->fake->timePasses('23 hours');
    $pay();

    expect($this->fake->timesCaptured())->toBe(1);

    $this->fake->timePasses('1 hour');
    $pay();
    $this->fake->timePasses('23 hours');
    $pay();

    expect($this->fake->timesCaptured())->toBe(2);
});
