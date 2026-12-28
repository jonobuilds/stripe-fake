<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/customers/create
it('creates, updates and finds a customer', function () {
    $id = stripe()->customers->create(['email' => 'sam@shop.test', 'name' => 'Sam', 'phone' => '1', 'metadata' => ['a' => 'b'], 'address' => ['city' => 'Leeds']])->id;
    stripe()->customers->update($id, ['name' => 'Sam Lee', 'phone' => '', 'metadata' => ['c' => 'd']]);

    $customer = stripe()->customers->retrieve($id);

    expect($customer->name)->toBe('Sam Lee')
        ->and($customer->email)->toBe('sam@shop.test')
        ->and($customer->phone)->toBeNull()
        ->and($customer->address->city)->toBe('Leeds')
        ->and($customer->address->line1)->toBeNull()
        ->and($customer->metadata->toArray())->toBe(['a' => 'b', 'c' => 'd']);
});

// https://docs.stripe.com/api/customers/delete
it('remembers that a customer was deleted, along with their cards', function () {
    $id = customer();
    $card = savedCard($id);

    expect(stripe()->customers->delete($id)->deleted)->toBeTrue()
        ->and(stripe()->customers->retrieve($id)->toArray())->toBe(['id' => $id, 'object' => 'customer', 'deleted' => true])
        ->and(stripe()->paymentMethods->retrieve($card)->customer)->toBe($id);

    foreach ([
        fn () => stripe()->customers->update($id, ['name' => 'x']),
        fn () => stripe()->customers->delete($id),
        fn () => stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => $id]),
        fn () => stripe()->setupIntents->create(['customer' => $id]),
        fn () => stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $id]),
    ] as $call) {
        expect(thrownBy($call)->getStripeCode())->toBe('resource_missing');
    }
});

it('attaches a card to a customer and takes it off again', function () {
    $id = customer();
    $card = stripe()->paymentMethods->attach('pm_card_mastercard', ['customer' => $id]);

    expect($card->id)->toStartWith('pm_')->not->toBe('pm_card_mastercard')
        ->and($card->customer)->toBe($id)
        ->and($card->card->brand)->toBe('mastercard')
        ->and($card->card->last4)->toBe('4444')
        ->and(stripe()->paymentMethods->retrieve($card->id)->customer)->toBe($id)
        ->and($card->detach()->customer)->toBeNull();

    expect(thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'payment_method' => $card->id])))->toBeInstanceOf(InvalidRequestException::class);

    // https://docs.stripe.com/api/payment_methods/detach "can no longer be used for payments or re-attached"
    expect(thrownBy(fn () => stripe()->paymentMethods->attach($card->id, ['customer' => $id])))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card->id, ['customer' => $id]))))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy(fn () => stripe()->paymentMethods->detach($card->id)))->toBeInstanceOf(InvalidRequestException::class)
        ->and($this->fake->timesCaptured())->toBe(0);
});

it('attaches a card while creating a customer, and keeps the default card', function () {
    $card = stripe()->paymentMethods->retrieve('pm_card_visa')->id;
    $customer = stripe()->customers->create(['payment_method' => $card, 'invoice_settings' => ['default_payment_method' => $card]]);

    expect($customer->invoice_settings->default_payment_method)->toBe($card)
        ->and(stripe()->paymentMethods->retrieve($card)->customer)->toBe($customer->id);

    $other = savedCard($customer->id);
    $updated = stripe()->customers->update($customer->id, ['invoice_settings' => ['default_payment_method' => $other]]);
    expect($updated->invoice_settings->default_payment_method)->toBe($other);

    stripe()->paymentMethods->detach($other);
    expect(stripe()->customers->retrieve($customer->id)->invoice_settings->default_payment_method)->toBeNull();
});

it('will not attach a card that belongs to someone else', function () {
    $card = savedCard(customer());

    expect(thrownBy(fn () => stripe()->paymentMethods->attach($card, ['customer' => customer()])))->toBeInstanceOf(InvalidRequestException::class);
});

// https://docs.stripe.com/testing "You can't attach cards that simulate issuer declines to a Customer object."
it('declines to attach a card that always declines', function () {
    $error = thrownBy(fn () => stripe()->paymentMethods->attach('pm_card_visa_chargeDeclinedStolenCard', ['customer' => customer()]));

    expect($error)->toBeInstanceOf(CardException::class)->and($error->getDeclineCode())->toBe('stolen_card');
});

it('answers unknown IDs as Stripe does', function (Closure $call) {
    expect(thrownBy($call)->getStripeCode())->toBe('resource_missing');
})->with([
    'customer' => [fn () => stripe()->customers->retrieve('cus_nope')],
    'payment method' => [fn () => stripe()->paymentMethods->retrieve('pm_nope')],
    'customer of a card' => [fn () => stripe()->paymentMethods->attach('pm_card_visa', ['customer' => 'cus_nope'])],
    'customer of a payment' => [fn () => stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => 'cus_nope'])],
]);

it('keeps customers and cards on their own account', function () {
    $account = ['stripe_account' => 'acct_1'];
    $id = stripe()->customers->create([], $account)->id;
    $card = stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $id], $account)->id;

    $setup = stripe()->setupIntents->create([], $account)->id;

    expect(thrownBy(fn () => stripe()->customers->retrieve($id))->getStripeCode())->toBe('resource_missing')
        ->and(thrownBy(fn () => stripe()->setupIntents->retrieve($setup))->getStripeCode())->toBe('resource_missing')
        ->and(thrownBy(fn () => stripe()->paymentMethods->retrieve($card))->getStripeCode())->toBe('resource_missing')
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)))->getStripeCode())->toBe('resource_missing');
});

it('stops the test rather than guess', function (Closure $call, string $names) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain($names);
})->with([
    'list of customers' => [fn () => stripe()->customers->all(), 'GET /v1/customers'],
    'unknown test card' => [fn () => stripe()->paymentMethods->retrieve('pm_card_nope'), 'pm_card_nope'],
    'default card that does not exist' => [fn () => stripe()->customers->update(customer(), ['invoice_settings' => ['default_payment_method' => 'pm_nope']]), 'default_payment_method'],
    'attached after a declined payment' => [function () {
        $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)));
        stripe()->paymentMethods->attach($card, ['customer' => customer()]);
    }, 'did not succeed'],
]);

// The rest of this file follows what Stripe test mode did on 2026-12-28, where the documentation says nothing.

it('replaces the whole address', function () {
    $id = stripe()->customers->create(['address' => ['city' => 'Leeds', 'line1' => '1 High Street']])->id;

    $address = stripe()->customers->update($id, ['address' => ['city' => 'York']])->address;

    expect($address->city)->toBe('York')->and($address->line1)->toBeNull();
});

it('changes nothing when a card is attached to its own customer again', function () {
    $id = customer();
    $card = savedCard($id);

    expect(stripe()->paymentMethods->attach($card, ['customer' => $id])->customer)->toBe($id);
});

it('can still detach the card of a deleted customer', function () {
    $card = cardOfDeletedCustomer();

    expect(stripe()->paymentMethods->detach($card)->customer)->toBeNull()
        ->and($this->fake->lastEvent('payment_method.detached')->payload)->toContain($card)
        ->and(thrownBy(fn () => stripe()->paymentMethods->detach($card))->getHttpStatus())->toBe(400)
        ->and(thrownBy(fn () => stripe()->setupIntents->create(['payment_method' => $card])))->toBeInstanceOf(InvalidRequestException::class);
});

it('checks the security code once a card is used', function () {
    $check = fn (string $id) => stripe()->paymentMethods->retrieve($id)->card->checks->cvc_check;

    expect($check('pm_card_visa'))->toBe('unchecked')
        ->and($check(savedCard(customer())))->toBe('pass')
        ->and($check(stripe()->paymentIntents->create(confirmed())->payment_method))->toBe('pass');
});

it('refuses requests with the details that Stripe gives', function (Closure $call, int $status, ?string $code, ?string $param) {
    $error = thrownBy($call);

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param ?? null])->toBe([$status, $code, $param]);
})->with([
    'update after delete' => [function () {
        $id = customer();
        stripe()->customers->delete($id);
        stripe()->customers->update($id, ['name' => 'x']);
    }, 400, 'resource_missing', 'id'],
    'delete twice' => [function () {
        $id = customer();
        stripe()->customers->delete($id);
        stripe()->customers->delete($id);
    }, 404, 'resource_missing', 'id'],
    'attach the card of a deleted customer' => [fn () => stripe()->paymentMethods->attach(cardOfDeletedCustomer(), ['customer' => customer()]), 400, null, null],
    'pay with the card of a deleted customer' => [fn () => stripe()->paymentIntents->create(confirmed(cardOfDeletedCustomer())), 400, null, null],
    'pay after a setup without a customer' => [fn () => stripe()->paymentIntents->create(confirmed(stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])->payment_method)), 400, null, null],
    'pay after a declined payment' => [function () {
        $card = stripe()->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)));
        stripe()->paymentIntents->create(confirmed($card));
    }, 400, null, null],
    'default card that nobody has' => [fn () => stripe()->customers->update(customer(), ['invoice_settings' => ['default_payment_method' => stripe()->paymentMethods->retrieve('pm_card_visa')->id]]), 400, null, 'payment_method'],
    'set up a saved card without its customer' => [fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => savedCard(customer()), 'return_url' => 'https://shop.test']), 400, null, 'payment_method'],
    'attach without a customer' => [fn () => stripe()->paymentMethods->attach('pm_card_visa'), 400, 'parameter_missing', null],
    'attach a declining card' => [fn () => stripe()->paymentMethods->attach('pm_card_visa_chargeDeclined', ['customer' => customer()]), 402, 'card_declined', ''],
    'attach after a payment' => [fn () => stripe()->paymentMethods->attach(stripe()->paymentIntents->create(confirmed())->payment_method, ['customer' => customer()]), 400, null, null],
    'default card of someone else' => [fn () => stripe()->customers->update(customer(), ['invoice_settings' => ['default_payment_method' => savedCard(customer())]]), 400, null, 'payment_method'],
    'card of someone else' => [fn () => stripe()->paymentIntents->create(confirmed(savedCard(customer()), ['customer' => customer()])), 400, null, 'payment_method'],
    'saved card without its customer' => [fn () => stripe()->paymentIntents->create(confirmed(savedCard(customer()))), 400, 'parameter_missing', 'source'],
    'card used before' => [fn () => stripe()->paymentIntents->create(confirmed(stripe()->paymentIntents->create(confirmed())->payment_method)), 400, null, null],
    'saving a card off session' => [fn () => stripe()->paymentIntents->create(confirmed(extra: ['customer' => customer(), 'off_session' => true, 'setup_future_usage' => 'off_session'])), 400, null, null],
    'another customer for the same payment' => [function () {
        $payment = stripe()->paymentIntents->create(['amount' => 1, 'currency' => 'gbp', 'customer' => customer()])->id;
        stripe()->paymentIntents->update($payment, ['customer' => customer()]);
    }, 400, 'payment_intent_unexpected_state', null],
]);
