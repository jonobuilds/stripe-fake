<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/cash_balance Checked in Stripe test mode on 2026-12-28.
it('keeps the money that a customer sent', function () {
    $customer = customer();

    expect(stripe()->customers->retrieveCashBalance($customer)->available)->toBeNull()
        ->and(stripe()->customers->updateCashBalance($customer, ['settings' => ['reconciliation_mode' => 'manual']])->settings->reconciliation_mode)->toBe('manual');

    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => 5000, 'currency' => 'gbp']);
    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => 1000, 'currency' => 'gbp']);
    $movements = stripe()->customers->allCashBalanceTransactions($customer)->data;

    expect(stripe()->customers->retrieveCashBalance($customer)->available->gbp)->toBe(6000)
        ->and($movements[0]->ending_balance)->toBe(6000)
        ->and($movements[0]->net_amount)->toBe(1000)
        ->and(contentOf('customer_cash_balance_transaction.created')->id)->toBe($movements[0]->id);
});

// https://docs.stripe.com/api/customers/create_funding_instructions Checked in Stripe test mode on 2026-12-28.
it('says where a customer can send money', function () {
    $customer = customer();
    $of = fn (string $currency, string $type) => stripe()->customers->createFundingInstructions($customer, ['bank_transfer' => ['type' => $type], 'currency' => $currency, 'funding_type' => 'bank_transfer']);

    expect($of('gbp', 'gb_bank_transfer')->bank_transfer->financial_addresses[0]->type)->toBe('sort_code')
        ->and(thrownBy(fn () => $of('gbp', 'us_bank_transfer'))->getHttpStatus())->toBe(400);
});

// Checked in Stripe test mode on 2026-12-28.
it('makes tokens and ephemeral keys', function () {
    $token = stripe()->tokens->create(['cvc_update' => ['cvc' => '123']]);
    $key = stripe()->ephemeralKeys->create(['customer' => customer()], ['stripe_version' => '2023-08-16']);

    expect($token->type)->toBe('cvc_update')
        ->and(stripe()->tokens->retrieve('tok_visa')->card->last4)->toBe('4242')
        ->and($key->secret)->toStartWith('ek_test_')
        ->and($key->expires - $key->created)->toBe(HOUR)
        ->and(isset(stripe()->ephemeralKeys->delete($key->id)->secret))->toBeFalse()
        ->and(thrownBy(fn () => stripe()->ephemeralKeys->delete('ephkey_nope'))->getHttpStatus())->toBe(404)
        ->and(thrownBy(fn () => stripe()->tokens->create([]))->getHttpStatus())->toBe(400);
});

// https://docs.stripe.com/api/customer_sessions Checked in Stripe test mode on 2026-12-28.
it('opens a session for the browser of a customer', function () {
    $session = stripe()->customerSessions->create(['customer' => customer(), 'components' => ['buy_button' => ['enabled' => true]]]);

    expect($session->client_secret)->toStartWith('cuss_secret_')
        ->and($session->components->buy_button->enabled)->toBeTrue()
        ->and($session->components->pricing_table->enabled)->toBeFalse();
})->skip(! Version::has('CustomerSession'), 'Customer sessions are newer than this version.');

// https://docs.stripe.com/payments/finalize-payments-on-the-server Checked in Stripe test mode on 2026-12-28.
it('pays with a confirmation token, once', function () {
    $token = stripe()->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])->id;
    $pay = fn () => stripe()->paymentIntents->create(['amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'confirmation_token' => $token]);
    $payment = $pay();
    $error = thrownBy($pay);

    expect($payment->status)->toBe('succeeded')
        ->and(stripe()->confirmationTokens->retrieve($token)->payment_intent)->toBe($payment->id)
        ->and($error->getStripeCode())->toBe('payment_intent_confirmation_token_invalid')
        ->and(thrownBy(fn () => stripe()->confirmationTokens->retrieve('ctoken_nope'))->getHttpStatus())->toBe(404);
})->skip(! Version::has('ConfirmationToken'), 'Confirmation tokens are newer than this version.');

it('saves a card with a confirmation token, once', function () {
    $token = stripe()->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test', 'setup_future_usage' => 'off_session'])->id;
    $setup = stripe()->setupIntents->create(['customer' => customer()])->id;

    expect(stripe()->setupIntents->confirm($setup, ['confirmation_token' => $token])->status)->toBe('succeeded')
        ->and(stripe()->confirmationTokens->retrieve($token)->setup_intent)->toBe($setup)
        ->and(thrownBy(fn () => stripe()->setupIntents->create(['confirm' => true, 'confirmation_token' => $token]))->getHttpStatus())->toBe(400);
})->skip(! Version::has('ConfirmationToken'), 'Confirmation tokens are newer than this version.');

// Stripe test mode, checked on 2026-12-30.
it('refuses to save a card with a confirmation token that was made for something else', function (array $given) {
    $token = stripe()->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'] + $given)->id;
    $error = thrownBy(fn () => stripe()->setupIntents->create(['customer' => customer(), 'confirm' => true, 'confirmation_token' => $token]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getError()->param)->toBe('setup_future_usage')
        ->and(stripe()->confirmationTokens->retrieve($token)->setup_intent)->toBeNull();
})->with([[[]], [['setup_future_usage' => 'on_session']]])->skip(! Version::has('ConfirmationToken'), 'Confirmation tokens are newer than this version.');
