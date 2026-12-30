<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;

// What the account of a test may do: capture more than a hold, send numbers, and which payment methods it has.

const OWNER = ['name' => 'Sam', 'email' => 'sam@example.com', 'address' => ['line1' => '1 Shop Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB']];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The ID of a payment of 100.00 GBP that asks to be captured for more. */
function heldForMore(string $card = 'pm_card_visa'): string
{
    return stripe()->paymentIntents->create(confirmed($card, ['capture_method' => 'manual', 'payment_method_options' => ['card' => ['request_overcapture' => 'if_available']]]))->id;
}

/** @param  array<string, mixed>  $details */
function byNumber(string $type, array $details): array
{
    return ['type' => $type, $type => $details, 'billing_details' => OWNER];
}

/** @param  array<string, mixed>  $extra */
function cardOf(string $number, array $extra = []): array
{
    return ['type' => 'card', 'card' => $extra + ['number' => $number, 'exp_month' => 4, 'exp_year' => (int) date('Y') + 2, 'cvc' => '123']];
}

// https://docs.stripe.com/payments/overcapture
it('captures more than a card holds', function () {
    $this->fake->allowsOvercapture(15);
    $id = heldForMore();
    $overcapture = stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card->overcapture;
    expect($overcapture->toArray())->toBe(['maximum_amount_capturable' => 11500, 'status' => 'available'])
        ->and(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 11501]))->toThrow(InvalidRequestException::class);

    $payment = stripe()->paymentIntents->capture($id, ['amount_to_capture' => 11500]);
    expect([$payment->status, $payment->amount, $payment->amount_received])->toBe(['succeeded', 11500, 11500])
        ->and($this->fake->captured('gbp'))->toBe(11500)
        ->and(stripe()->refunds->create(['payment_intent' => $id])->amount)->toBe(11500);
});

it('takes no more than the hold from a card that may not', function (string $card) {
    $this->fake->allowsOvercapture(15);
    $id = heldForMore($card);

    expect(stripe()->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card->overcapture->status)->toBe('unavailable')
        ->and(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 10001]))->toThrow(InvalidRequestException::class);
})->with(['pm_card_jcb', 'pm_card_credit_disableEnterpriseCardFeatures']);

it('asks how much more it may be', function () {
    expect(fn () => heldForMore())->toThrow(UnsupportedRequest::class, 'allowsOvercapture()');
    StripeFake::finish();
});

it('shows a British account that is named by its number', function () {
    $account = stripe()->paymentMethods->create(byNumber('bacs_debit', ['account_number' => '00012345', 'sort_code' => '10-88-00']));

    expect($account->bacs_debit->toArray())->toMatchArray(['last4' => '2345', 'sort_code' => '108800']);
});

// https://docs.stripe.com/testing#non-card-payments
it('takes the number of a test bank account', function (string $type, array $details, string $currency, array $shown) {
    $method = stripe()->paymentMethods->create(byNumber($type, $details));
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => $currency, 'confirm' => true, 'payment_method_data' => byNumber($type, $details), 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + methodTypes($type));

    expect($method->{$type}->toArray())->toMatchArray($shown)
        ->and($method->billing_details->name)->toBe('Sam')
        ->and($payment->status)->toBe('processing');
})->with([
    'SEPA' => ['sepa_debit', ['iban' => 'DE89 3704 0044 0532 0130 00'], 'eur', ['country' => 'DE', 'last4' => '3000']],
    'Australia' => ['au_becs_debit', ['account_number' => '000123456', 'bsb_number' => '000000'], 'aud', ['last4' => '3456']],
]);

it('fails like the test account with that number', function () {
    stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'eur', 'confirm' => true, 'payment_method_data' => byNumber('sepa_debit', ['iban' => 'DE62370400440532013001']), 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + methodTypes('sepa_debit'));
    $this->fake->timePasses('7 days');

    expect(stripe()->paymentIntents->all()->data[0]->status)->toBe('requires_payment_method');
});

it('waits for microdeposits to an account in the United States that is named by number', function () {
    $setup = stripe()->setupIntents->create(['customer' => customer(), 'confirm' => true, 'payment_method_data' => byNumber('us_bank_account', ['account_holder_type' => 'company', 'account_number' => '000123456789', 'routing_number' => '110000000']), 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]] + methodTypes('us_bank_account'));

    expect([$setup->status, $setup->next_action->type])->toBe(['requires_action', 'verify_with_microdeposits'])
        ->and(stripe()->setupIntents->verifyMicrodeposits($setup->id, ['amounts' => [32, 45]])->status)->toBe('succeeded')
        ->and(stripe()->paymentMethods->retrieve($setup->payment_method)->us_bank_account->account_holder_type)->toBe('company');
});

it('stops at the number of a real bank account, without repeating it', function (string $type, array $details, string $named) {
    $error = thrownBy(fn () => stripe()->paymentMethods->create(byNumber($type, $details)));

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named)->not->toContain('0532013999');
    StripeFake::finish();
})->with([
    'another IBAN' => ['sepa_debit', ['iban' => 'DE89370400440532013999'], 'docs.stripe.com/testing'],
    'another sort code' => ['bacs_debit', ['account_number' => '00012345', 'sort_code' => '200000'], 'docs.stripe.com/testing'],
    'another bank in Canada' => ['acss_debit', ['account_number' => '000123456789', 'institution_number' => '001', 'transit_number' => '11000'], 'docs.stripe.com/testing'],
]);

/** A payment by the number of a test account in Canada. */
function canadianDebit(string $number): PaymentIntent
{
    return stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'cad', 'confirm' => true, 'payment_method_data' => byNumber('acss_debit', ['account_number' => $number, 'institution_number' => '000', 'transit_number' => '11000']), 'payment_method_options' => ['acss_debit' => ['mandate_options' => ['payment_schedule' => 'sporadic', 'transaction_type' => 'personal']]], 'mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Safari']]]] + methodTypes('acss_debit'));
}

// https://docs.stripe.com/payments/acss-debit/accept-a-payment?payment-ui=direct-api#test-account-numbers
it('takes the number of a test account in Canada once it is verified', function (string $number, bool $pays) {
    $payment = canadianDebit($number);
    expect([$payment->status, $payment->next_action->verify_with_microdeposits->microdeposit_type])->toBe(['requires_action', 'amounts'])
        ->and(stripe()->paymentIntents->verifyMicrodeposits($payment->id, ['amounts' => [32, 45]])->status)->toBe('processing');
    $this->fake->timePasses('7 days');

    expect(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe($pays ? 'succeeded' : 'requires_payment_method');
})->with([['000123456789', true], ['900123456789', true], ['000222222227', false], ['900222222227', false]]);

it('keeps to the limits of a test account in Canada', function (string $number, string $code) {
    $payment = canadianDebit($number);
    stripe()->paymentIntents->verifyMicrodeposits($payment->id, ['amounts' => [32, 45]]);
    $after = stripe()->paymentIntents->retrieve($payment->id);

    expect([$after->status, $after->last_payment_error->code])->toBe(['requires_payment_method', $code]);
})->with([['000777777771', 'charge_exceeds_source_limit'], ['000888888881', 'charge_exceeds_transaction_limit']]);

it('lets a customer in Canada try three times', function () {
    $payment = canadianDebit('000123456789');
    $try = fn () => thrownBy(fn () => stripe()->paymentIntents->verifyMicrodeposits($payment->id, ['amounts' => [1, 2]]))->getStripeCode();

    expect([$try(), $try(), $try()])->toBe(['payment_method_microdeposit_verification_amounts_mismatch', 'payment_method_microdeposit_verification_amounts_mismatch', 'payment_method_microdeposit_verification_attempts_exceeded'])
        ->and(refusal(fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'cad', 'payment_method' => 'pm_acssDebit_exceedsWeeklyLimit'] + methodTypes('acss_debit'))))->toBe([400, 'resource_missing', 'payment_method']);
});

// https://docs.stripe.com/testing#cards
it('takes the numbers of test cards once the account may send them', function () {
    expect(fn () => stripe()->paymentMethods->create(cardOf('4242424242424242')))->toThrow(UnsupportedRequest::class, 'acceptsCardNumbers()');
    StripeFake::finish();
    StripeFake::install()->acceptsCardNumbers();
    $card = stripe()->paymentMethods->create(cardOf('3782 822463 10005'))->card;

    expect([$card->brand, $card->last4, $card->exp_month])->toBe(['amex', '0005', 4])
        ->and(stripe()->paymentIntents->create(['payment_method_data' => cardOf('4242424242424242')] + array_diff_key(confirmed(), ['payment_method' => 1]))->status)->toBe('succeeded')
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(['payment_method_data' => cardOf('4000000000009995')] + array_diff_key(confirmed(), ['payment_method' => 1])))->getDeclineCode())->toBe('insufficient_funds')
        ->and(fn () => stripe()->paymentMethods->create(cardOf('4111111111111111')))->toThrow(UnsupportedRequest::class, 'common ones');
    StripeFake::finish();
});

// Checked in Stripe test mode on 2026-12-30.
it('knows the test cards of other countries', function (string $name, string $number, array $expected) {
    $this->fake->acceptsCardNumbers();
    $facts = fn (object $card) => [$card->brand, $card->last4, $card->funding, $card->country];

    expect($facts(stripe()->paymentMethods->retrieve($name)->card))->toBe($expected)
        ->and($facts(stripe()->paymentMethods->create(cardOf($number))->card))->toBe($expected)
        ->and(stripe()->paymentIntents->create(confirmed($name))->status)->toBe('succeeded');
})->with([
    ['pm_card_us', '4242424242424242', ['visa', '4242', 'credit', 'US']],
    ['pm_card_br', '4000000760000002', ['visa', '0002', 'credit', 'BR']],
    ['pm_card_gb_mastercard', '5555558265554449', ['mastercard', '4449', 'credit', 'GB']],
    ['pm_card_th_debit', '4000057640000008', ['visa', '0008', 'debit', 'TH']],
    ['pm_card_bypassPendingInternational', '4000003720000278', ['visa', '0278', 'credit', 'IE']],
]);

it('says what is wrong with the number of a card', function (string $number, array $extra, string $code) {
    $this->fake->acceptsCardNumbers();

    expect(thrownBy(fn () => stripe()->paymentMethods->create(cardOf($number, $extra)))->getStripeCode())->toBe($code);
})->with([
    ['4242424242424241', [], 'incorrect_number'],
    ['4242424242424242', ['cvc' => '99'], 'invalid_cvc'],
    ['4242424242424242', ['exp_month' => 13], 'invalid_expiry_month'],
    ['4242424242424242', ['exp_year' => 1970], 'invalid_expiry_year'],
]);

// Checked in Stripe test mode on 2026-12-30 with types that the account does not have.
it('refuses payment methods that are switched off', function (Closure $call, array $error) {
    $this->fake->switchesOff('klarna', 'cashapp');

    expect(refusal($call))->toBe($error);
})->with([
    'a payment that names it' => [fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd'] + methodTypes('klarna')), Version::isBefore('2026-09-30.endive') ? [400, 'payment_intent_invalid_parameter', 'payment_method_types'] : [400, null, null]],
    'a setup that names it' => [fn () => stripe()->setupIntents->create(methodTypes('cashapp')), Version::isBefore('2026-09-30.endive') ? [400, 'setup_intent_invalid_parameter', 'payment_method_types'] : [400, null, null]],
    'a payment by it' => [fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => 'cashapp'], 'automatic_payment_methods' => ['enabled' => true]]), [400, null, null]],
    'a subscription' => [fn () => stripe()->subscriptions->create(['customer' => customer(), 'items' => [['price' => monthly(currency: 'usd')]], 'payment_settings' => ['payment_method_types' => ['cashapp']]]), [400, null, 'payment_settings[payment_method_types]']],
    'a page' => [fn () => session(methodTypes('klarna')), [400, null, null]],
]);

it('leaves out what is switched off when other types are allowed', function () {
    $this->fake->switchesOff('klarna');
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'allowed_payment_method_types' => ['card', 'klarna']]);

    expect([$payment->allowed_payment_method_types, $payment->payment_method_types])->toBe([['card', 'klarna'], ['card']]);
})->skip(fn () => Version::isBefore('2026-09-30.endive'));

it('does not show what is switched off on a page', function () {
    $this->fake->switchesOff('klarna');
    $session = session();

    expect(fn () => $this->fake->checkout($session->id)->completes('klarna'))->toThrow(StripeFakeException::class, 'switched it off');
    $this->fake->checkout($session->id)->completes();
    expect(stripe()->checkout->sessions->retrieve($session->id)->status)->toBe('complete');
});

it('only switches off what it knows', function (string $type) {
    expect(fn () => $this->fake->switchesOff($type))->toThrow(StripeFakeException::class, $type);
})->with(['card', 'giropay', 'klarma']);
