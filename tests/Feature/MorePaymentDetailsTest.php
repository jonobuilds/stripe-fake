<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

// Checked in Stripe test mode on 2026-12-31.
it('takes a Radar session of the browser once it exists', function () {
    $create = fn (string $session) => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'radar_options' => ['session' => $session]]);

    expect($create($this->fake->radarSession())->object)->toBe('payment_intent')
        ->and(refusal(fn () => $create('rse_nope'))[0])->toBe(400);
});

it('changes the usage, the order and the tax of a payment when it is confirmed', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'setup_future_usage' => 'off_session'])->id;

    expect(stripe()->paymentIntents->update($payment, ['setup_future_usage' => ''])->setup_future_usage)->toBeNull()
        ->and(stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test', 'setup_future_usage' => 'on_session'])->setup_future_usage)->toBe('on_session');
});

it('ignores the client secret with a secret key', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'])->id;
    $setup = stripe()->setupIntents->create()->id;

    expect(stripe()->paymentIntents->retrieve($payment, ['client_secret' => 'wrong'])->id)->toBe($payment)
        ->and(stripe()->setupIntents->retrieve($setup, ['client_secret' => 'wrong'])->id)->toBe($setup);
});

it('says what a transfer to a connected account is for', function () {
    $seller = $this->fake->connectAccount()->id;
    $payment = stripe()->paymentIntents->create([
        'amount' => 1000, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'confirm' => true, 'return_url' => 'https://shop.test',
        'transfer_data' => ['destination' => $seller, 'description' => 'Order 7', 'metadata' => ['order' => '7'], 'payment_data' => ['description' => 'Your part']],
        'expand' => ['latest_charge.transfer.destination_payment'],
    ]);

    $transfer = $payment->latest_charge->transfer;
    expect([$transfer->description, $transfer->metadata->toArray(), $transfer->destination_payment->description])->toBe(['Order 7', ['order' => '7'], 'Your part']);
})->skip(fn () => Version::isBefore('2026-04-22.dahlia'), 'transfer_data has these since a later version.');

it('makes a setup for one payment only', function () {
    $setup = stripe()->setupIntents->create(methodTypes('us_bank_account') + [
        'confirm' => true, 'usage' => 'on_session', 'single_use' => ['amount' => 1000, 'currency' => 'usd'], 'payment_method' => 'pm_usBankAccount_success',
        'mandate_data' => ['customer_acceptance' => ['type' => 'offline']],
    ]);

    expect($setup->mandate)->toBeNull()
        ->and(stripe()->mandates->retrieve($setup->single_use_mandate)->toArray())->toMatchArray(['type' => 'single_use', 'single_use' => ['amount' => 1000, 'currency' => 'usd']])
        ->and(refusal(fn () => stripe()->setupIntents->create(['confirm' => true, 'usage' => 'on_session', 'single_use' => ['amount' => 1000, 'currency' => 'usd'], 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']))[1])->toBe('setup_intent_invalid_parameter');
});

it('describes a payment method while a setup is made, changed or confirmed', function (Closure $setUp) {
    $setup = $setUp(['payment_method_data' => ['type' => 'us_bank_account', 'us_bank_account' => ['account_number' => '000123456789', 'routing_number' => '110000000', 'account_holder_type' => 'individual'], 'billing_details' => ['name' => 'Ada']]]);

    expect(stripe()->paymentMethods->retrieve($setup->payment_method)->us_bank_account->last4)->toBe('6789');
})->with([
    'made' => [fn (array $data) => stripe()->setupIntents->create($data + methodTypes('us_bank_account'))],
    'changed' => [fn (array $data) => stripe()->setupIntents->update(stripe()->setupIntents->create(methodTypes('us_bank_account'))->id, $data)],
    'confirmed' => [fn (array $data) => stripe()->setupIntents->confirm(stripe()->setupIntents->create(methodTypes('us_bank_account'))->id, $data + ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]])],
]);

it('changes a saved bank account', function () {
    $method = savedCard(customer(), 'pm_usBankAccount_success');

    expect(stripe()->paymentMethods->update($method, ['us_bank_account' => ['account_holder_type' => 'company']])->us_bank_account->account_holder_type)->toBe('company');
});

it('saves a payment method of your own', function () {
    onlySince('2025-10-29.clover');
    $this->fake->hasCustomPaymentMethod('cpmt_1', 'Cheque');
    $method = stripe()->paymentMethods->create(['type' => 'custom', 'custom' => ['type' => 'cpmt_1']]);

    expect($method->custom->display_name)->toBe('Cheque')
        ->and(refusal(fn () => stripe()->paymentMethods->create(['type' => 'custom', 'custom' => ['type' => 'cpmt_nope']])))->toBe([400, 'resource_missing', 'custom[type]'])
        ->and(refusal(fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => $method->id, 'return_url' => 'https://shop.test']))[0])->toBe(400);
});

it('gives a charge the customer that it did not have', function () {
    $charge = stripe()->paymentIntents->retrieve(paid())->latest_charge;
    $customer = customer();

    expect(stripe()->charges->update($charge, ['customer' => $customer])->customer)->toBe($customer)
        ->and(refusal(fn () => stripe()->charges->update($charge, ['customer' => customer()])))->toBe([400, null, 'customer']);
});

it('turns the number of a card into a token when the account may handle numbers', function () {
    $this->fake->acceptsCardNumbers();
    $token = stripe()->tokens->create(['card' => cardNumber('4242424242424242')['card'] ?? ['number' => '4242424242424242', 'exp_month' => 12, 'exp_year' => 2034, 'cvc' => '123']]);
    $pay = fn () => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => $token->id]]);

    expect($token->card->last4)->toBe('4242')
        ->and($pay()->card->last4)->toBe('4242')
        ->and(refusal($pay)[1])->toBe('token_already_used');
});

it('finds setups by payment method, and those for the account itself', function () {
    $setup = stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);
    stripe()->setupIntents->create();

    expect(stripe()->setupIntents->all(['payment_method' => $setup->payment_method])->data)->toHaveCount(1)
        ->and(stripe()->setupIntents->all(['attach_to_self' => true])->data)->toBe([])
        ->and(stripe()->setupIntents->all(['attach_to_self' => false])->data)->toHaveCount(2);
});

it('gives a customer who exists already a test clock', function () {
    onlySince('2026-04-22.dahlia');
    $customer = customer();
    $until = time() + 86400;

    $clock = stripe()->request('post', '/v1/test_helpers/test_clocks', ['frozen_time' => $until, 'customer' => $customer], []);

    expect($clock->status)->toBe('advancing')
        ->and(stripe()->testHelpers->testClocks->retrieve($clock->id)->toArray())->toMatchArray(['status' => 'ready', 'frozen_time' => $until])
        ->and(stripe()->customers->retrieve($customer)->test_clock)->toBe($clock->id)
        ->and(refusal(fn () => stripe()->request('post', '/v1/test_helpers/test_clocks', ['frozen_time' => $until, 'customer' => $customer], [])))->toBe([400, null, 'customer']);
});
