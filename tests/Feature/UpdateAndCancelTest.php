<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $extra */
function unpaid(array $extra = []): string
{
    return stripe()->paymentIntents->create($extra + ['amount' => 10000, 'currency' => 'gbp'])->id;
}

// https://docs.stripe.com/api/payment_intents/update
it('changes what will be charged', function () {
    $id = unpaid(['payment_method' => 'pm_card_visa']);

    $payment = stripe()->paymentIntents->update($id, ['amount' => 2500, 'currency' => 'usd', 'description' => 'Mug', 'capture_method' => 'manual']);

    expect([$payment->amount, $payment->currency, $payment->description, $payment->capture_method, $payment->status])
        ->toBe([2500, 'usd', 'Mug', 'manual', 'requires_confirmation'])
        ->and(stripe()->paymentIntents->retrieve($id)->toArray())->toBe($payment->toArray());

    stripe()->paymentIntents->confirm($id, ['return_url' => 'https://shop.test/done']);
    expect(stripe()->paymentIntents->capture($id)->amount_received)->toBe(2500)
        ->and($this->fake->captured('usd'))->toBe(2500);
});

it('sets and removes the payment method without confirming', function () {
    $id = unpaid();

    expect(stripe()->paymentIntents->update($id, ['payment_method' => 'pm_card_visa'])->status)->toBe('requires_confirmation');

    $payment = stripe()->paymentIntents->update($id, ['payment_method' => '']);
    expect($payment->status)->toBe('requires_payment_method')
        ->and($payment->payment_method)->toBeNull()
        ->and($this->fake->captures())->toBe([]);
});

// https://docs.stripe.com/api/metadata
it('merges metadata, and clears it with an empty value', function () {
    $id = unpaid(['metadata' => ['order' => '7', 'note' => 'gift']]);

    expect(stripe()->paymentIntents->update($id, ['metadata' => ['note' => '', 'vip' => 'yes']])->metadata->toArray())->toBe(['order' => '7', 'vip' => 'yes'])
        ->and(stripe()->paymentIntents->update($id, ['metadata' => ''])->metadata->toArray())->toBe([]);
});

it('works through save() on the object', function () {
    $payment = stripe()->paymentIntents->retrieve(unpaid());
    $payment->description = 'Mug';
    $payment->save();

    expect(stripe()->paymentIntents->retrieve($payment->id)->description)->toBe('Mug');
});

it('lets metadata and description change after the payment', function () {
    $id = stripe()->paymentIntents->create(confirmed())->id;

    expect(stripe()->paymentIntents->update($id, ['metadata' => ['shipped' => 'yes'], 'description' => 'Sent'])->status)->toBe('succeeded');
});

// Stripe test mode, checked on 2026-12-28.
it('will not change the amount of a payment that is authorised or paid', function (Closure $payment) {
    $id = $payment();

    $error = thrownBy(fn () => stripe()->paymentIntents->update($id, ['amount' => 1]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe('payment_intent_unexpected_state')
        ->and($error->getError()->param)->toBe('amount')
        ->and(stripe()->paymentIntents->retrieve($id)->amount)->toBe(10000);
})->with(['paid' => [fn () => paid()], 'authorised' => [fn () => authorised()]]);

// Stripe test mode, checked on 2026-12-30.
it('lets some fields change after an attempt, and refuses the others', function (Closure $payment, array $allowed, array $refused) {
    $changes = ['receipt_email' => 'sam@example.com', 'statement_descriptor_suffix' => 'TEA', 'transfer_group' => 'tea', 'currency' => 'eur', 'setup_future_usage' => 'off_session', 'capture_method' => 'manual'];
    foreach ($allowed as $name) {
        expect(stripe()->paymentIntents->update($payment(), [$name => $changes[$name]])->{$name})->toBe($changes[$name]);
    }
    foreach ($refused as $name) {
        $error = thrownBy(fn () => stripe()->paymentIntents->update($payment(), [$name => $changes[$name]]));
        expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getStripeCode())->toBe('payment_intent_unexpected_state');
    }
})->with([
    'waiting' => [fn () => stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'))->id, ['receipt_email', 'transfer_group', 'currency', 'setup_future_usage'], ['statement_descriptor_suffix', 'capture_method']],
    'authorised' => [fn () => authorised(), ['receipt_email', 'transfer_group', 'statement_descriptor_suffix'], ['currency', 'setup_future_usage', 'capture_method']],
    'paid' => [fn () => paid(), ['receipt_email', 'transfer_group'], ['statement_descriptor_suffix', 'currency', 'setup_future_usage', 'capture_method']],
]);

it('stops the test when it does not know if a field can still change', function () {
    $this->fake->nextConfirmation()->staysProcessing();
    $id = stripe()->paymentIntents->create(confirmed())->id;

    expect(thrownBy(fn () => stripe()->paymentIntents->update($id, ['transfer_group' => 'x'])))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain('transfer_group')->toContain('processing');
});

it('changes nothing when one parameter of an update is wrong', function (array $params) {
    $id = unpaid();

    thrownBy(fn () => stripe()->paymentIntents->update($id, ['description' => 'Changed'] + $params));

    expect(stripe()->paymentIntents->retrieve($id)->description)->toBeNull();
})->with([[['amount' => 1.5]], [['payment_method' => 'pm_nope']], [['colour' => 'red']]]);

// https://docs.stripe.com/api/payment_intents/cancel
it('cancels a payment in each status that allows it', function (callable $prepare) {
    $id = $prepare();

    $payment = stripe()->paymentIntents->cancel($id, ['cancellation_reason' => 'abandoned']);

    expect($payment->status)->toBe('canceled')
        ->and($payment->cancellation_reason)->toBe('abandoned')
        ->and($payment->canceled_at)->toBeInt()
        ->and($payment->amount_capturable)->toBe(0)
        ->and($payment->next_action)->toBeNull()
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe('canceled')
        ->and($this->fake->captures())->toBe([]);
})->with([
    'requires_payment_method' => [fn () => unpaid()],
    'requires_confirmation' => [fn () => unpaid(['payment_method' => 'pm_card_visa'])],
    'requires_capture' => [fn () => authorised()],
    'requires_action' => [fn () => stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'))->id],
]);

it('cancels without a reason', function () {
    expect(stripe()->paymentIntents->cancel(unpaid())->cancellation_reason)->toBeNull();
});

it('will not cancel a payment that is paid or already canceled', function () {
    $paid = stripe()->paymentIntents->create(confirmed())->id;
    $canceled = stripe()->paymentIntents->cancel(unpaid())->id;

    foreach ([$paid, $canceled] as $id) {
        $error = thrownBy(fn () => stripe()->paymentIntents->cancel($id));
        expect($error)->toBeInstanceOf(InvalidRequestException::class)
            ->and($error->getStripeCode())->toBe('payment_intent_unexpected_state');
    }
    expect(stripe()->paymentIntents->retrieve($paid)->status)->toBe('succeeded');
});

// The documentation says that every operation on a canceled payment fails. Stripe test mode allowed these.
it('lets metadata and description change on a canceled payment', function () {
    $id = stripe()->paymentIntents->cancel(unpaid())->id;

    $payment = stripe()->paymentIntents->update($id, ['metadata' => ['a' => 'b'], 'description' => 'Changed']);

    expect($payment->status)->toBe('canceled')->and($payment->description)->toBe('Changed');
});

it('refuses to confirm or capture a canceled payment', function (callable $operation) {
    $id = stripe()->paymentIntents->cancel(unpaid())->id;

    expect(thrownBy(fn () => $operation($id))->getStripeCode())->toBe('payment_intent_unexpected_state');
})->with([
    'confirm' => [fn (string $id) => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])],
    'capture' => [fn (string $id) => stripe()->paymentIntents->capture($id)],
]);

// Stripe test mode, checked on 2026-12-28.
it('stops waiting for authentication when the amount changes', function () {
    $id = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'))->id;

    $payment = stripe()->paymentIntents->update($id, ['amount' => 500]);

    expect($payment->status)->toBe('requires_confirmation')
        ->and($payment->amount)->toBe(500)
        ->and($payment->next_action)->toBeNull()
        ->and(stripe()->paymentIntents->confirm($id)->status)->toBe('requires_action');
});

// Checked in Stripe test mode on 2026-12-29, on 2026-12-16.endive.
it('forgets the last error of a payment when anything of it changes', function (array $change) {
    $id = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
    thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined']));

    expect(stripe()->paymentIntents->retrieve($id)->last_payment_error->code)->toBe('card_declined')
        ->and(stripe()->paymentIntents->update($id, $change)->last_payment_error)->toBeNull();
})->with(['metadata' => [['metadata' => ['a' => 'b']]], 'description' => [['description' => 'x']], 'amount' => [['amount' => 1100]]]);
