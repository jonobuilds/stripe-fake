<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/payments/place-a-hold-on-a-payment-method
it('captures the full amount by default', function () {
    $payment = stripe()->paymentIntents->capture(authorised());

    expect($payment->status)->toBe('succeeded')
        ->and($payment->amount_received)->toBe(10000)
        ->and($payment->amount_capturable)->toBe(0)
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
});

it('releases the rest after a partial capture', function () {
    $payment = stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 4000]);

    expect($payment->status)->toBe('succeeded')
        ->and($payment->amount)->toBe(10000)
        ->and($payment->amount_received)->toBe(4000)
        ->and($payment->amount_capturable)->toBe(0)
        ->and($this->fake->captured('gbp'))->toBe(4000);
});

it('answers with a Stripe error, not a library failure, when capturing more than was authorised', function () {
    $id = authorised();

    $error = thrownBy(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 10001]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBe('amount_too_large')
        ->and($error->getError()->param)->toBeNull()
        ->and($error->getMessage())->not->toContain('unconfirmed')
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_capture')
        ->and($this->fake->captures())->toBe([])
        ->and(StripeFake::finish())->toBe([]);
});

it('answers with a Stripe error, not a library failure, when capturing twice', function () {
    $id = authorised();
    stripe()->paymentIntents->capture($id, ['amount_to_capture' => 4000]);

    $error = thrownBy(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 1000]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getStripeCode())->toBe('payment_intent_unexpected_state')
        ->and($error->getMessage())->not->toContain('unconfirmed')
        ->and($error->getError()->payment_intent->status)->toBe('succeeded')
        ->and($this->fake->captured('gbp'))->toBe(4000)
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and(StripeFake::finish())->toBe([]);
});

// https://docs.stripe.com/error-codes#payment-intent-unexpected-state
it('will not capture a payment that was never authorised', function () {
    $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;

    expect(thrownBy(fn () => stripe()->paymentIntents->capture($id))->getStripeCode())->toBe('payment_intent_unexpected_state')
        ->and($this->fake->captures())->toBe([]);
});

// https://docs.stripe.com/payments/place-a-hold-on-a-payment-method An expired authorisation releases the funds and cancels the payment.
it('refuses the next capture', function () {
    $this->fake->nextCapture()->isRejected();
    $id = authorised();

    $error = thrownBy(fn () => stripe()->paymentIntents->capture($id));
    $later = stripe()->paymentIntents->retrieve($id);

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe('charge_expired_for_capture')
        ->and($error->getMessage())->toContain('unconfirmed')
        ->and($later->status)->toBe('canceled')
        ->and($later->canceled_at)->toBeInt()
        ->and($later->cancellation_reason)->toBe(Version::isBefore('2025-03-31.basil') ? 'automatic' : 'expired')
        ->and($later->amount_capturable)->toBe(0)
        ->and($later->amount_received)->toBe(0)
        ->and($this->fake->captures())->toBe([])
        ->and(stripe()->paymentIntents->capture(authorised())->status)->toBe('succeeded');
})->group('unconfirmed');

// https://docs.stripe.com/changelog/basil/2025-03-31/remove-refund-from-partial-capture-and-payment-cancellation-flow
it('sends the events of an authorisation that expired', function () {
    $id = authorised();
    $charge = stripe()->paymentIntents->retrieve($id)->latest_charge;
    $this->fake->nextCapture()->isRejected();
    $sent = listenTo(fn () => thrownBy(fn () => stripe()->paymentIntents->capture($id)));
    $isOlder = Version::isBefore('2025-03-31.basil');

    expect($sent)->toContain('charge.expired')->toContain('payment_intent.canceled')
        ->and(in_array('charge.refunded', $sent, true))->toBe($isOlder)
        ->and([contentOf('charge.expired')->id, contentOf('charge.expired')->captured])->toBe([$charge, false])
        ->and(contentOf('payment_intent.canceled')->cancellation_reason)->toBe($isOlder ? 'automatic' : 'expired')
        ->and(stripe()->refunds->all(['payment_intent' => $id])->data)->toHaveCount($isOlder ? 1 : 0);
})->group('unconfirmed');

it('sends no charge.expired when the application cancels a payment', function () {
    $id = authorised();

    expect(listenTo(fn () => stripe()->paymentIntents->cancel($id)))->not->toContain('charge.expired');
});

it('does not use up a planned capture on a request that Stripe would not process', function () {
    $this->fake->nextCapture()->isRejected();
    $id = authorised();

    thrownBy(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 99999]));

    expect(StripeFake::finish())->toHaveCount(1)->{0}->toContain('nextCapture()->isRejected()');
});

// The codes and params come from Stripe test mode, checked on 2026-12-28. The documentation gives only the rule.
it('rejects a bad amount and leaves the payment alone', function (mixed $amount, ?string $code, string $param) {
    $id = authorised();

    $error = thrownBy(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => $amount]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe($code)
        ->and($error->getError()->param)->toBe($param)
        ->and($error->getError()->payment_intent->status)->toBe('requires_capture')
        ->and(stripe()->paymentIntents->retrieve($id)->amount_capturable)->toBe(10000);
})->with([
    'zero' => [0, 'parameter_invalid_integer', 'amount'],
    'negative' => [-1, null, 'amount_to_capture'],
    'decimals' => [40.5, 'parameter_invalid_integer', 'amount_to_capture'],
]);

it('merges metadata sent with a capture', function () {
    $id = stripe()->paymentIntents->create(confirmed(extra: ['capture_method' => 'manual', 'metadata' => ['order' => '7', 'note' => 'gift']]))->id;

    // https://docs.stripe.com/api/metadata An empty value removes the key.
    $payment = stripe()->paymentIntents->capture($id, ['metadata' => ['shipped' => 'yes', 'note' => '']]);

    expect($payment->metadata->toArray())->toBe(['order' => '7', 'shipped' => 'yes']);
});

it('keeps metadata keys that are numbers', function () {
    $id = stripe()->paymentIntents->create(confirmed(extra: ['capture_method' => 'manual', 'metadata' => ['42' => 'mug']]))->id;

    expect(stripe()->paymentIntents->capture($id, ['metadata' => ['7' => 'cup']])->metadata->toArray())->toBe([42 => 'mug', 7 => 'cup']);
});

it('explains that a payment takes one capture only', function () {
    $id = authorised();

    foreach ([true, false] as $isFinal) {
        $error = thrownBy(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 1000, 'final_capture' => $isFinal]));
        expect($error)->toBeInstanceOf(InvalidRequestException::class)
            ->and($error->getStripeCode())->toBeNull()
            ->and($error->getError()->message)->toStartWith("The PaymentIntent doesn't support multi-capture.");
    }
    expect(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_capture');
});

it('lists every capture, including automatic ones', function () {
    $automatic = stripe()->paymentIntents->create(confirmed(extra: ['amount' => 700, 'currency' => 'usd']))->id;
    $manual = stripe()->paymentIntents->capture(authorised(), ['amount_to_capture' => 4000])->id;

    expect(array_map(fn ($capture) => [$capture->paymentIntent, $capture->amount, $capture->currency], $this->fake->captures()))
        ->toBe([[$automatic, 700, 'usd'], [$manual, 4000, 'gbp']])
        ->and($this->fake->captured('usd'))->toBe(700)
        ->and($this->fake->captured('eur'))->toBe(0)
        ->and($this->fake->timesCaptured())->toBe(2);
});
