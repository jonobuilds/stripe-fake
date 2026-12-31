<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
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
        $id = stripe()->paymentIntents->create($extra + ['amount' => 100, 'currency' => 'gbp'])->id;
        stripe()->paymentIntents->confirm($id, ['payment_method' => $card, 'return_url' => 'https://shop.test']);
    }],
    'update' => [function (string $card, array $extra) {
        $id = stripe()->paymentIntents->create($extra + ['amount' => 100, 'currency' => 'gbp'])->id;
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

// The two tables on the testing page disagree. Checked in Stripe test mode on 2026-12-30.
it('asks for authentication on session, even when the card was set up before', function () {
    $id = customer();
    $setup = stripe()->setupIntents->create(['customer' => $id, 'confirm' => true, 'payment_method' => 'pm_card_authenticationRequiredOnSetup', 'return_url' => 'https://shop.test']);
    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $pay = fn (array $extra) => stripe()->paymentIntents->create(confirmed($setup->payment_method, ['customer' => $id] + $extra))->status;

    expect($pay([]))->toBe('requires_action')->and($pay(['off_session' => true]))->toBe('succeeded');
});

// Checked in Stripe test mode on 2026-12-30.
it('asks for authentication off session when a card was set up for on-session use', function () {
    $id = customer();
    $card = stripe()->paymentIntents->create(['customer' => $id, 'setup_future_usage' => 'on_session'] + confirmed('pm_card_authenticationRequiredOnSetup'));
    $this->fake->browser($card->id)->completesAuthentication();

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card->payment_method, ['customer' => $id, 'off_session' => true])))->getStripeCode())->toBe('authentication_required');
});

it('takes a card of nobody for one payment only, even when that is unfinished', function () {
    $card = stripe()->paymentMethods->retrieve('pm_card_visa')->id;
    stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'payment_method' => $card]);

    expect(refusal(fn () => stripe()->paymentIntents->create(confirmed($card))))->toBe([400, null, null])
        ->and($this->fake->timesCaptured())->toBe(0);
});

// https://docs.stripe.com/api/payment_methods/detach "can no longer be used for payments"
it('never uses a card that was removed after the payment or setup was created', function (Closure $remove, Closure $use) {
    $id = customer();
    $card = savedCard($id);
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $id, 'payment_method' => $card])->id;
    $setup = stripe()->setupIntents->create(['customer' => $id, 'payment_method' => $card])->id;
    $remove($id, $card);

    expect(thrownBy(fn () => $use($payment, $setup))::class)->toBeIn([InvalidRequestException::class, StripeFakeException::class])
        ->and($this->fake->timesCaptured())->toBe(0)
        ->and(stripe()->setupIntents->retrieve($setup)->status)->not->toBe('succeeded');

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
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->update($payment, ['customer' => customer(), 'payment_method' => savedCard(customer()), 'amount' => 500]));

    $later = stripe()->paymentIntents->retrieve($payment);
    expect($later->customer)->toBeNull()->and($later->amount)->toBe(100)->and($later->payment_method)->toBeNull();
});

it('can add the customer and the wish to save the card later', function () {
    $id = customer();
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;
    stripe()->paymentIntents->update($payment, ['customer' => $id]);
    $paid = stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa', 'setup_future_usage' => 'on_session', 'return_url' => 'https://shop.test']);

    expect($paid->customer)->toBe($id)->and(stripe()->paymentMethods->retrieve($paid->payment_method)->customer)->toBe($id);
});

// Stripe test mode, checked on 2026-12-28.
it('takes a removed card off the payment when it is confirmed', function () {
    $id = customer();
    $card = savedCard($id);
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $id, 'payment_method' => $card])->id;
    stripe()->paymentMethods->detach($card);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment, ['return_url' => 'https://shop.test']));

    expect($error->getStripeCode())->toBe('payment_method_unexpected_state')
        ->and($error->getError()->payment_intent->id)->toBe($payment);
    $later = stripe()->paymentIntents->retrieve($payment);
    expect($later->status)->toBe('requires_payment_method')
        ->and($later->payment_method)->toBeNull()
        ->and($later->last_payment_error->code)->toBe('payment_method_unexpected_state');
});

it('never uses a card again once it was tried without being saved', function (Closure $try, Closure $again) {
    $error = thrownBy(fn () => $again($try()));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param ?? null])->toBe([400, null, null]);
})->with([
    'paid' => [fn () => stripe()->paymentIntents->create(confirmed())->payment_method],
    'declined' => [function () {
        $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)));

        return $card;
    }],
    'declined for a customer' => [function () {
        $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card, ['customer' => customer()])));

        return $card;
    }],
    'declined in a setup' => [function () {
        $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        thrownBy(fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => $card, 'return_url' => 'https://shop.test']));

        return $card;
    }],
])->with([
    'pay' => [fn (string $card) => stripe()->paymentIntents->create(confirmed($card))],
    'pay for a customer' => [fn (string $card) => stripe()->paymentIntents->create(confirmed($card, ['customer' => customer()]))],
    'set up' => [fn (string $card) => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => $card, 'return_url' => 'https://shop.test'])],
    'attach' => [fn (string $card) => stripe()->paymentMethods->attach($card, ['customer' => customer()])],
]);

it('only lets a card be attached after a setup without a customer', function (Closure $again) {
    $card = stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])->payment_method;

    expect(thrownBy(fn () => $again($card))->getHttpStatus())->toBe(400)
        ->and(stripe()->paymentMethods->attach($card, ['customer' => $id = customer()])->customer)->toBe($id);
})->with([
    'pay' => [fn (string $card) => stripe()->paymentIntents->create(confirmed($card))],
    'pay for a customer' => [fn (string $card) => stripe()->paymentIntents->create(confirmed($card, ['customer' => customer()]))],
    'set up' => [fn (string $card) => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => $card, 'return_url' => 'https://shop.test'])],
]);

it('keeps the first decline on the payment when the same card is sent again', function () {
    $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
    $before = thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)))->getError()->payment_intent->toArray();

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($before['id'], ['payment_method' => $card]));

    expect([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and($error->getError()->payment_intent->toArray())->toBe($before)
        ->and($before['last_payment_error']['code'])->toBe('card_declined');
});

it('refuses the card of a deleted customer', function (Closure $use) {
    $error = thrownBy(fn () => $use(cardOfDeletedCustomer()));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param ?? null])->toBe([400, null, null]);
})->with([
    'pay for another customer' => [fn (string $card) => stripe()->paymentIntents->create(confirmed($card, ['customer' => customer()]))],
    'set up' => [fn (string $card) => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => $card, 'return_url' => 'https://shop.test'])],
]);

it('refuses a new card for a payment whose customer was deleted', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $customer = customer()]);
    stripe()->customers->delete($customer);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']));

    expect([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and($error->getError()->payment_intent->toArray())->toBe($payment->toArray());
});

it('refuses the saved card in a setup whose customer was deleted', function () {
    $id = customer();
    $setup = stripe()->setupIntents->create(['customer' => $id, 'payment_method' => savedCard($id)]);
    stripe()->customers->delete($id);

    $error = thrownBy(fn () => stripe()->setupIntents->confirm($setup->id, ['return_url' => 'https://shop.test']));

    expect([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and($error->getError()->setup_intent->toArray())->toBe($setup->toArray());
});

// Surprising, but it is what Stripe test mode did on 2026-12-28.
it('sets up a new card for a deleted customer', function () {
    $setup = stripe()->setupIntents->create(['customer' => $id = customer()])->id;
    stripe()->customers->delete($id);

    $done = stripe()->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);

    expect($done->status)->toBe('succeeded')
        ->and(stripe()->paymentMethods->retrieve($done->payment_method)->customer)->toBe($id)
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($done->payment_method)))->getStripeCode())->toBe('parameter_missing');
});

it('refuses a payment whose customer was deleted, and leaves it as it was', function () {
    $id = customer();
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $id, 'payment_method' => savedCard($id)]);
    stripe()->customers->delete($id);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['return_url' => 'https://shop.test']));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode()])->toBe([400, null])
        ->and($error->getError()->payment_intent->status)->toBe('requires_confirmation')
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
});

it('describes the payment when it is confirmed with the card of another customer', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => customer()]);

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => savedCard(customer()), 'return_url' => 'https://shop.test']));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([400, null, 'payment_method'])
        ->and($error->getError()->payment_intent->toArray())->toBe($payment->toArray())
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
});

it('does not let a deleted customer pay in the browser', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $id = customer()])->id;
    stripe()->customers->delete($id);

    expect(fn () => $this->fake->browser($payment)->pays())->toThrow(StripeFakeException::class, 'deleted');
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

// Compared with accounts in the United States, Great Britain and four other countries on 2026-12-31.
it('tells the network that the customer is not there, except in Europe', function (string $country, string $expected) {
    onlySince('2026-10-28.endive');
    $seller = ['stripe_account' => $this->fake->connectAccount(country: $country)->id];
    $customer = stripe()->customers->create([], $seller)->id;
    $card = stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $customer], $seller)->id;

    $indicator = fn (array $params): ?string => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'customer' => $customer, 'payment_method' => $card, 'confirm' => true, 'return_url' => 'https://shop.test', 'expand' => ['latest_charge']] + $params, $seller)
        ->latest_charge->payment_method_details->card->electronic_commerce_indicator;

    expect($indicator(['off_session' => true]))->toBe($expected)->and($indicator([]))->toBe('07');
})->with([['US', '02'], ['JP', '02'], ['GB', '07'], ['FR', '07']]);
