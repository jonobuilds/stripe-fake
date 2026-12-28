<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/refunds/create
it('refunds a payment in full by default', function (string $by) {
    $payment = stripe()->paymentIntents->create(confirmed());

    $refund = stripe()->refunds->create([$by => $by === 'charge' ? $payment->latest_charge : $payment->id]);

    expect($refund->status)->toBe('succeeded')
        ->and($refund->amount)->toBe(10000)
        ->and($refund->currency)->toBe('gbp')
        ->and($refund->payment_intent)->toBe($payment->id)
        ->and($refund->charge)->toBe($payment->latest_charge)
        ->and($this->fake->refunded('gbp'))->toBe(10000)
        ->and($this->fake->captured('gbp'))->toBe(10000)
        ->and(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('succeeded');
})->with(['payment_intent', 'charge']);

it('keeps the reason and metadata, and finds the refund again', function () {
    $refund = stripe()->refunds->create(['payment_intent' => paid(), 'reason' => 'duplicate', 'metadata' => ['order' => '7', 'note' => 'x']]);

    // https://docs.stripe.com/api/refunds/update Only metadata can change.
    $updated = stripe()->refunds->update($refund->id, ['metadata' => ['note' => '', 'by' => 'Sam']]);

    expect($refund->reason)->toBe('duplicate')
        ->and($updated->metadata->toArray())->toBe(['order' => '7', 'by' => 'Sam'])
        ->and(stripe()->refunds->retrieve($refund->id)->toArray())->toBe($updated->toArray())
        ->and(stripe()->refunds->update($refund->id, ['metadata' => ''])->metadata->toArray())->toBe([]);
});

// "You can do so multiple times, until the entire charge has been refunded."
it('refunds in parts until nothing is left', function () {
    $id = paid();
    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 2500]);

    expect(stripe()->refunds->create(['payment_intent' => $id])->amount)->toBe(7500)
        ->and($this->fake->refunded('gbp'))->toBe(10000)
        ->and($this->fake->timesRefunded())->toBe(2);

    // https://docs.stripe.com/error-codes#charge-already-refunded
    $error = thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id, 'amount' => 1]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe('charge_already_refunded')
        ->and($this->fake->refunded('gbp'))->toBe(10000);
});

it('refunds no more than was captured', function () {
    $id = authorised();
    stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4000]);

    $error = thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id, 'amount' => 4001]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        // No code, as in Stripe test mode on 2026-12-28.
        ->and($error->getStripeCode())->toBeNull()
        ->and($error->getError()->param)->toBe('amount')
        ->and($error->getMessage())->not->toContain('unconfirmed')
        ->and($this->fake->refunded('gbp'))->toBe(0)
        ->and(stripe()->refunds->create(['payment_intent' => $id])->amount)->toBe(4000);
});

// https://docs.stripe.com/refunds "the charge remains uncaptured and can't be refunded directly"
it('refuses to refund a payment that took no money', function (Closure $payment) {
    $error = thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $payment()]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBeNull()
        ->and($error->getError()->param)->toBeNull()
        ->and($this->fake->timesRefunded())->toBe(0);
})->with([
    'authorised' => [fn () => authorised()],
    'never confirmed' => [fn () => stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp'])->id],
    'canceled' => [fn () => stripe()->paymentIntents->cancel(authorised())->id],
]);

it('rejects bad parameters and refunds nothing', function (array $params, ?string $param) {
    $error = thrownBy(fn () => stripe()->refunds->create($params + ['payment_intent' => paid()]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->param)->toBe($param)
        ->and($this->fake->timesRefunded())->toBe(0);
})->with([
    'zero' => [['amount' => 0], 'amount'],
    'negative' => [['amount' => -1], 'amount'],
    'decimals' => [['amount' => 10.5], 'amount'],
    // Stripe test mode names the param "id", checked on 2026-12-28.
    'unknown payment' => [['payment_intent' => 'pi_nope'], 'id'],
    'both targets' => [['charge' => 'ch_1'], 'charge'],
    'unknown parameter' => [['ammount' => 1], 'ammount'],
]);

it('needs to be told what to refund', function () {
    $error = thrownBy(fn () => stripe()->refunds->create(['amount' => 1]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBeNull()
        ->and(thrownBy(fn () => stripe()->refunds->create(['charge' => 'ch_nope']))->getStripeCode())->toBe('resource_missing')
        ->and(thrownBy(fn () => stripe()->refunds->retrieve('re_nope'))->getStripeCode())->toBe('resource_missing');
});

// https://docs.stripe.com/refunds "Only Dashboard cancellations are currently supported for card refunds."
it('refuses to cancel a card refund', function () {
    $id = stripe()->refunds->create(['payment_intent' => paid()])->id;

    $error = thrownBy(fn () => stripe()->refunds->cancel($id));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBeNull()
        ->and($this->fake->refunded('gbp'))->toBe(10000)
        ->and(thrownBy(fn () => stripe()->refunds->cancel('re_nope'))->getStripeCode())->toBe('resource_missing');
});

it('stops the test rather than guess', function (Closure $call, string $names) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain($names);
})->with([
    'unknown reason' => [fn () => stripe()->refunds->create(['payment_intent' => paid(), 'reason' => 'bored']), 'reason=bored'],
    'application fee' => [fn () => stripe()->refunds->create(['payment_intent' => paid(), 'refund_application_fee' => true]), 'refund_application_fee'],
    // Documented on the API page but missing from the OpenAPI specification.
    'transfer_data' => [fn () => stripe()->refunds->create(['payment_intent' => paid(), 'transfer_data' => ['amount' => 1]]), 'transfer_data'],
    'list' => [fn () => stripe()->refunds->all(), 'GET /v1/refunds'],
    'processing payment' => [function () {
        test()->fake->nextConfirmation()->staysProcessing();
        stripe()->refunds->create(['payment_intent' => paid()]);
    }, 'processing'],
]);

it('rejects the next refund with the chosen code, and again after that', function (string $code) {
    $this->fake->nextRefund()->isRejected($code);
    $id = paid();

    foreach ([1, 2] as $attempt) {
        $error = thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id]));
        expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getStripeCode())->toBe($code);
    }

    expect($this->fake->refunded('gbp'))->toBe(0)
        ->and(stripe()->refunds->create(['payment_intent' => paid()])->status)->toBe('succeeded')
        ->and(StripeFake::finish())->toBe([]);
})->with(['charge_already_refunded', 'charge_disputed', 'refund_disputed_payment']);

it('refuses to plan a code that Stripe does not document for refunds', function () {
    expect(fn () => $this->fake->nextRefund()->isRejected('nope'))->toThrow(StripeFakeException::class, 'charge_already_refunded');
});

it('reports a planned refund outcome that was never used', function () {
    $this->fake->nextRefund()->staysPending();

    expect(StripeFake::finish())->toHaveCount(1)->{0}->toContain('nextRefund()->staysPending()');
});

it('refunds the money but loses the response', function () {
    $this->fake->nextRefund()->succeedsButLosesResponse();
    $id = paid();
    $refund = fn () => stripe()->refunds->create(['payment_intent' => $id, 'amount' => 2500], ['idempotency_key' => 'k']);

    expect(thrownBy($refund))->toBeInstanceOf(ApiConnectionException::class)
        ->and($this->fake->refunded('gbp'))->toBe(2500)
        ->and($refund()->amount)->toBe(2500)
        ->and($this->fake->timesRefunded())->toBe(1);
});

it('refunds twice when a partial refund is repeated without an idempotency key', function () {
    $this->fake->nextRefund()->succeedsButLosesResponse();
    $id = paid();
    $refund = fn () => stripe()->refunds->create(['payment_intent' => $id, 'amount' => 2500]);
    thrownBy($refund);
    $refund();

    expect($this->fake->timesRefunded())->toBe(2)->and($this->fake->refunded('gbp'))->toBe(5000);
});
