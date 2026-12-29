<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The ID of a payment of 100.00 GBP that can be captured several times. */
function heldForParts(string $card = 'pm_card_visa', array $extra = []): string
{
    return stripe()->paymentIntents->create(confirmed($card, $extra + ['capture_method' => 'manual', 'payment_method_options' => ['card' => ['request_multicapture' => 'if_available']]]))->id;
}

function capturePart(string $id, int $amount, ?bool $isFinal = false): PaymentIntent
{
    return stripe()->paymentIntents->capture($id, ['amount_to_capture' => $amount, 'expand' => ['latest_charge']] + ($isFinal === null ? [] : ['final_capture' => $isFinal]));
}

/** @return array<string, mixed> */
function partsOf(PaymentIntent $payment): array
{
    return [$payment->status, $payment->amount_capturable, $payment->amount_received, $payment->latest_charge->amount_captured, $payment->latest_charge->captured];
}

// https://docs.stripe.com/payments/multicapture
it('captures a payment in parts', function (?bool $isFinal) {
    $id = heldForParts();

    expect(partsOf(capturePart($id, 7000)))->toBe(['requires_capture', 3000, 7000, 7000, false])
        ->and(partsOf(capturePart($id, 1000)))->toBe(['requires_capture', 2000, 8000, 8000, false])
        ->and(partsOf(capturePart($id, 500, $isFinal)))->toBe(['succeeded', 0, 8500, 8500, true])
        ->and($this->fake)->toHaveCaptured(8500, 'gbp')->toHaveCapturedTimes(3)
        ->and(array_sum(array_column(stripe()->balanceTransactions->all()->data, 'amount')))->toBe(8500);
})->with([true, null])->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('releases what is left without another capture', function () {
    $id = heldForParts();
    expect(thrownBy(fn () => capturePart($id, 0, true)))->toBeInstanceOf(InvalidRequestException::class);

    capturePart($id, 7000);
    expect(partsOf(capturePart($id, 0, true)))->toBe(['succeeded', 0, 7000, 7000, true])
        ->and($this->fake)->toHaveCapturedTimes(1);
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('sends the events of every capture', function () {
    $id = heldForParts();
    $sent = count($this->fake->events());
    $since = function () use (&$sent): array {
        $new = array_slice(eventTypes(), $sent);
        $sent += count($new);

        return $new;
    };

    capturePart($id, 7000);
    expect($since())->toBe(['charge.updated', 'payment_intent.amount_capturable_updated'])
        ->and(json_decode($this->fake->lastEvent('payment_intent.amount_capturable_updated')->payload, true)['data']['previous_attributes'])->toBe(['amount_capturable' => 10000]);

    capturePart($id, 1000, true);
    expect($since())->toBe(['charge.updated', 'payment_intent.amount_capturable_updated', 'charge.captured', 'payment_intent.succeeded']);
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('gives money back before the last capture', function () {
    $id = heldForParts();
    expect(thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $id])))->toBeInstanceOf(InvalidRequestException::class);

    $charge = capturePart($id, 7000)->latest_charge->id;
    expect(stripe()->refunds->create(['payment_intent' => $id])->amount)->toBe(7000)
        ->and(stripe()->charges->retrieve($charge)->refunded)->toBeFalse()
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_capture');

    capturePart($id, 0, true);
    expect(stripe()->charges->retrieve($charge)->refunded)->toBeTrue();
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('says whether the card can be captured several times', function () {
    $status = fn (string $id): string => stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card->multicapture->status;

    expect($status(heldForParts()))->toBe('available')
        ->and($status(heldForParts('pm_card_credit_disableEnterpriseCardFeatures')))->toBe('unavailable')
        ->and($status(authorised()))->toBe('unavailable')
        ->and(thrownBy(fn () => capturePart(heldForParts('pm_card_credit_disableEnterpriseCardFeatures'), 1000)))->toBeInstanceOf(InvalidRequestException::class);
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('names what it does not support about several captures', function (Closure $act, string $named) {
    $error = thrownBy($act);

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named)
        ->and(StripeFake::finish())->toHaveCount(1);
})->with([
    'a cancellation' => [function () {
        capturePart($id = heldForParts(), 7000);
        stripe()->paymentIntents->cancel($id);
    }, 'after a part of it was captured'],
    'nothing left' => [fn () => capturePart(heldForParts(), 10000), 'final_capture=false'],
    'a fee' => [fn () => capturePart(heldForParts(extra: ['application_fee_amount' => 100, 'transfer_data' => ['destination' => stripe()->accounts->create(['type' => 'express'])->id]]), 100), 'application_fee_amount'],
    'automatic capture' => [fn () => heldForParts(extra: ['capture_method' => 'automatic']), 'request_multicapture'],
    'more than what is on hold' => [fn () => heldForParts(extra: ['payment_method_options' => ['card' => ['request_overcapture' => 'if_available']]]), 'request_overcapture'],
])->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('does not support several captures in the older API versions', function () {
    expect(thrownBy(fn () => heldForParts()))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1);
})->skip(fn () => ! Version::isBefore('2025-03-31.basil'));

it('takes never as an answer', function () {
    $options = ['request_multicapture' => 'never', 'request_overcapture' => 'never'];
    $id = heldForParts(extra: ['payment_method_options' => ['card' => $options]]);

    expect(stripe()->paymentIntents->capture($id)->payment_method_options->card->toArray())->toMatchArray($options);
});
