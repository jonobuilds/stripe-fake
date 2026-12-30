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
    'a higher hold' => [function () {
        $id = heldForParts(extra: ['payment_method_options' => ['card' => ['request_multicapture' => 'if_available', 'request_incremental_authorization' => 'if_available']]]);
        capturePart($id, 7000);
        stripe()->paymentIntents->incrementAuthorization($id, ['amount' => 11000]);
    }, 'an increase after a part was captured'],
    'more than what is on hold' => [fn () => heldForParts(extra: ['payment_method_options' => ['card' => ['request_overcapture' => 'if_available']]]), 'request_overcapture'],
])->skip(fn () => Version::isBefore('2025-03-31.basil'));

// https://docs.stripe.com/payments/multicapture#connect "Multicapture payments don't support source_transaction"
it('refuses a transfer from the charge of a payment with several captures', function () {
    $charge = capturePart(heldForParts(), 7000)->latest_charge->id;

    expect(fn () => stripe()->transfers->create(['amount' => 1000, 'currency' => 'gbp', 'destination' => $this->fake->connectAccount()->id, 'source_transaction' => $charge]))->toThrow(InvalidRequestException::class, 'source_transaction');
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

// Checked in Stripe test mode on 2026-12-30.
it('ignores the wish for several captures when the money is taken at once', function () {
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['payment_method_options' => ['card' => ['request_multicapture' => 'if_available']]]));

    expect([$payment->status, $payment->amount_received])->toBe(['succeeded', 10000]);
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('takes never as an answer', function () {
    $options = ['request_multicapture' => 'never', 'request_overcapture' => 'never'];
    $id = heldForParts(extra: ['payment_method_options' => ['card' => $options]]);

    expect(stripe()->paymentIntents->capture($id)->payment_method_options->card->toArray())->toMatchArray($options);
});

it('takes a single part however small it is, if Stripe takes that from every payment', function () {
    expect(thrownBy(fn () => capturePart(heldForParts(), 29, true))->getStripeCode())->toBe('amount_too_small')
        ->and(partsOf(capturePart(heldForParts(), 30, true)))->toBe(['succeeded', 0, 30, 30, true]);
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

// https://docs.stripe.com/payments/multicapture#capture-the-paymentintent "up to 50 non-final captures", and "one additional final capture"
it('captures fifty parts and the last one', function () {
    $id = heldForParts();
    foreach (range(1, 50) as $part) {
        capturePart($id, 100);
    }

    expect(fn () => capturePart($id, 100))->toThrow(InvalidRequestException::class, '50')
        ->and(partsOf(capturePart($id, 100, true)))->toBe(['succeeded', 0, 5100, 5100, true]);
})->skip(fn () => Version::isBefore('2025-03-31.basil'));

// The same page: "Setting application_fee_amount or transfer_data[amount] on the first capture makes it required for all subsequent captures."
it('shares each capture with a connected account', function (array $first, array $second, int $passed, int $kept) {
    $account = $this->fake->connectAccount()->id;
    $id = heldForParts(extra: ['application_fee_amount' => 500, 'transfer_data' => ['destination' => $account]]);
    $capture = fn (int $amount, bool $isFinal, array $extra) => stripe()->paymentIntents->capture($id, $extra + ['amount_to_capture' => $amount, 'final_capture' => $isFinal]);
    $capture(7000, false, $first);
    if ($first !== []) {
        expect(refusal(fn () => $capture(1000, false, [])))->toBe([400, 'parameter_missing', 'application_fee_amount']);
    }
    $capture(1000, true, $second);
    $charge = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge;

    expect(array_sum(array_column(stripe()->transfers->all()->data, 'amount')))->toBe($passed)
        ->and(array_sum(array_column(stripe()->applicationFees->all()->data, 'amount')))->toBe($kept)
        ->and([$charge->transfer, $charge->application_fee])->each->toBeString();

    stripe()->refunds->create(['payment_intent' => $id, 'reverse_transfer' => true, 'refund_application_fee' => true]);
    expect(array_sum(array_column(stripe()->transfers->all()->data, 'amount_reversed')))->toBe($passed)
        ->and(array_sum(array_column(stripe()->applicationFees->all()->data, 'amount_refunded')))->toBe($kept);
})->with([
    'a fee for each capture' => [['application_fee_amount' => 300], ['application_fee_amount' => 200], 8000, 500],
    'one fee for all of them' => [[], [], 8000, 500],
])->skip(fn () => Version::isBefore('2025-03-31.basil'));

it('keeps what was captured when the rest is canceled', function () {
    capturePart($id = heldForParts(), 7000);
    $payment = stripe()->paymentIntents->cancel($id, ['expand' => ['latest_charge']]);

    expect(partsOf($payment))->toBe(['canceled', 0, 7000, 7000, true])
        ->and(stripe()->refunds->create(['payment_intent' => $id])->amount)->toBe(7000);
});

it('waits for the last capture when nothing is left', function () {
    $id = heldForParts();

    expect(partsOf(capturePart($id, 10000)))->toBe(['requires_capture', 0, 10000, 10000, false])
        ->and(stripe()->paymentIntents->capture($id)->status)->toBe('succeeded')
        ->and($this->fake)->toHaveCapturedTimes(1);
});

it('refuses a part that is smaller than any payment', function (int $before, bool $isFinal) {
    $id = heldForParts();
    if ($before > 0) {
        capturePart($id, $before);
    }

    expect(thrownBy(fn () => capturePart($id, 29, $isFinal))->getStripeCode())->toBe('amount_too_small');
})->with([[0, false], [7000, true]]);

// "CUP multicapture is only available in the United States", where the account of the fake is.
it('captures several times where the network allows it', function (string $card, ?string $country, string $status) {
    $on = $country === null ? [] : ['stripe_account' => $this->fake->connectAccount(country: $country)->id];
    $payment = stripe()->paymentIntents->create(confirmed($card, ['capture_method' => 'manual', 'payment_method_options' => ['card' => ['request_multicapture' => 'if_available']], 'expand' => ['latest_charge']]), $on);

    expect($payment->latest_charge->payment_method_details->card->multicapture->status)->toBe($status);
})->with([
    ['pm_card_jcb', null, 'available'], ['pm_card_unionpay', null, 'available'],
    ['pm_card_jcb', 'CA', 'available'], ['pm_card_unionpay', 'CA', 'unavailable'], ['pm_card_jcb', 'GB', 'unavailable'],
]);

it('makes a refund for what was never captured in the older API versions', function () {
    capturePart($id = heldForParts(), 7000);
    $charge = capturePart($id, 1000, true)->latest_charge;

    expect([$charge->amount_captured, $charge->amount_refunded])->toBe([8000, 2000])
        ->and(array_sum(array_column(stripe()->balanceTransactions->all()->data, 'amount')))->toBe(8000);
})->skip(fn () => ! Version::isBefore('2025-03-31.basil'));

/** The ID of a payment of 100.00 GBP with a fee, whose money went to a seller in a single capture. */
function takenForSeller(): string
{
    $id = heldForParts(extra: ['application_fee_amount' => 1000, 'transfer_data' => ['destination' => test()->fake->connectAccount()->id]]);
    stripe()->paymentIntents->capture($id);

    return $id;
}

// https://docs.stripe.com/payments/multicapture#refunds "Stripe doesn't support partial refunds with refund_application_fee=true or reverse_transfer=true"
it('takes the fee and the transfer back only with all that is left', function (array $ask, string $named) {
    $id = takenForSeller();

    expect(fn () => stripe()->refunds->create(['payment_intent' => $id, 'amount' => 4000] + $ask))->toThrow(InvalidRequestException::class, $named)
        ->and($this->fake->refunded('gbp'))->toBe(0);

    stripe()->refunds->create(['payment_intent' => $id, 'amount' => 4000]);
    $rest = stripe()->refunds->create(['payment_intent' => $id, 'amount' => 6000] + $ask);
    expect($rest->amount)->toBe(6000)->and($rest->transfer_reversal)->toBeString();
})->with([
    'both' => [['reverse_transfer' => true, 'refund_application_fee' => true], 'refund_application_fee'],
    'the transfer' => [['reverse_transfer' => true], 'reverse_transfer'],
])->skip(fn () => Version::isBefore('2025-03-31.basil'));

// The same page: after "the application fee refund or transfer reversal endpoints, Stripe doesn't support any further refunds with" these parameters.
it('does not take the rest of a fee or a transfer back after a part went back by itself', function (Closure $return, array $ask, string $named) {
    $id = takenForSeller();
    $return(stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge);

    expect(fn () => stripe()->refunds->create(['payment_intent' => $id] + $ask))->toThrow(InvalidRequestException::class, $named)
        ->and(stripe()->refunds->create(['payment_intent' => $id])->amount)->toBe(10000);
})->with([
    'the fee' => [fn ($charge) => stripe()->applicationFees->createRefund($charge->application_fee, ['amount' => 100]), ['reverse_transfer' => true, 'refund_application_fee' => true], 'refund_application_fee'],
    'the transfer' => [fn ($charge) => stripe()->transfers->createReversal($charge->transfer, ['amount' => 100]), ['reverse_transfer' => true], 'reverse_transfer'],
])->skip(fn () => Version::isBefore('2025-03-31.basil'));

// https://docs.stripe.com/payments/multicapture "The authorization window expires. At this point, Stripe releases any remaining funds and transitions the PaymentIntent to a succeeded state."
it('keeps what was captured when the hold expires', function (bool $isAsked) {
    capturePart($id = heldForParts(), 7000);
    if ($isAsked) {
        $this->fake->nextCapture()->isRejected();
        expect(thrownBy(fn () => capturePart($id, 1000))->getStripeCode())->toBe('payment_intent_unexpected_state');
    } else {
        $this->fake->timePasses('8 days');
    }
    $payment = stripe()->paymentIntents->retrieve($id);

    expect([$payment->status, $payment->amount_received, $payment->amount_capturable])->toBe(['succeeded', 7000, 0])
        ->and($this->fake->captured('gbp'))->toBe(7000)
        ->and(eventTypes())->toContain('charge.captured');
})->with([true, false])->skip(fn () => Version::isBefore('2025-03-31.basil'));
