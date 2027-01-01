<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\CardException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function plain(array $extra = []): array
{
    return $extra + ['amount' => 2000, 'currency' => 'usd'];
}

// Everything here was checked in Stripe test mode on 2027-01-01.
it('links to what the documentation says about an error', function () {
    $of = fn (callable $call): ?string => thrownBy($call)->getJsonBody()['error']['doc_url'] ?? null;

    expect($of(fn () => stripe()->customers->retrieve('cus_unknown')))->toBe('https://stripe.com/docs/error-codes/resource-missing')
        ->and($of(fn () => stripe()->paymentIntents->create(confirmed('pm_card_visa_chargeDeclined'))))->toBe('https://stripe.com/docs/error-codes/card-declined')
        ->and($of(fn () => stripe()->paymentIntents->create(plain(['payment_method_options' => ['blik' => ['code' => '123456']]]))))->toBeNull(); // It has no code.
});

it('links to it in the last error of a payment too', function () {
    $payment = stripe()->paymentIntents->create(plain(methodTypes('card')));
    expect(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa_chargeDeclined']))->toThrow(CardException::class)
        ->and(stripe()->paymentIntents->retrieve($payment->id)->last_payment_error->doc_url)->toBe('https://stripe.com/docs/error-codes/card-declined');
});

it('refuses a value that is too small, too large or in no form that Stripe knows', function (string $name, string $value, ?string $code, string $message) {
    $options = [];
    parse_str($name.'='.rawurlencode($value), $options);

    expect(refusal(fn () => stripe()->paymentIntents->create(plain($options))))->toBe([400, $code, $name])
        ->and(thrownBy(fn () => stripe()->paymentIntents->create(plain($options)))->getMessage())->toContain($message);
})->with([
    ['payment_method_options[boleto][expires_after_days]', '61', 'parameter_invalid_integer', "less than or equal to 60 (it currently is '61')"],
    ['payment_method_options[boleto][expires_after_days]', '-1', null, 'Invalid non-negative integer'],
    ['payment_method_options[oxxo][expires_after_days]', '8', 'parameter_invalid_integer', 'less than or equal to 7'],
    ['payment_method_options[oxxo][expires_after_days]', '0', 'parameter_invalid_integer', 'greater than or equal to 1'],
    ['payment_method_options[konbini][expires_after_days]', '61', 'parameter_invalid_integer', 'less than or equal to 60'],
    ['payment_method_options[card][statement_descriptor_suffix_kana]', 'text', 'invalid_characters', 'only katakana'],
]);

it('refuses options that do not fit the payment', function (array $extra, array $refusal) {
    expect(refusal(fn () => stripe()->paymentIntents->create(plain($extra))))->toBe($refusal);
})->with([
    'a mandate in Canada that says too little' => [['currency' => 'cad', 'payment_method_options' => ['acss_debit' => ['mandate_options' => ['payment_schedule' => 'sporadic']]]], [400, null, 'payment_method_options[acss_debit][mandate_options][transaction_type]']],
    'no page to come back to, and no Stripe.js' => [fn () => ['confirm' => true, 'payment_method' => 'pm_card_visa', 'use_stripe_sdk' => false] + methodTypes('card'), [400, 'parameter_missing', null]],
    'consent from the future' => [fn () => ['confirm' => true, 'payment_method' => 'pm_card_visa', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline', 'accepted_at' => 4000000000]]] + methodTypes('card'), [400, null, 'mandate_data[customer_acceptance][accepted_at]']],
]);

it('takes what says nothing', function (array $extra) {
    expect(stripe()->paymentIntents->create(plain($extra))->status)->toBe('requires_payment_method');
})->with([[['error_on_requires_action' => false]], [['off_session' => false]]]);

it('checks what another provider of 3D Secure found out', function (string $version, string $proof, string $transaction, ?string $wrong) {
    $pay = fn () => stripe()->paymentIntents->create(confirmed('pm_card_visa', ['payment_method_options' => ['card' => ['three_d_secure' => ['version' => $version, 'cryptogram' => $proof, 'transaction_id' => $transaction]]]]));

    $wrong === null ? expect($pay()->status)->toBe('succeeded') : expect(refusal($pay))->toBe([400, null, "payment_method_options[card][three_d_secure][{$wrong}]"]);
})->with([
    ['2.2.0', 'AAABBBCCCDDDEEEFFFAAABBBCCC=', '99c0085f-da72-4500-ba6c-ed712f2ef08a', null],
    ['2.2.0', 'AAABBBCCCDDDEEEFFFAAABBBCCC=', '99C0085F-DA72-4500-BA6C-ED712F2EF08A', 'transaction_id'],
    ['2.2.0', 'abc', '99c0085f-da72-4500-ba6c-ed712f2ef08a', 'cryptogram'],
    ['1.0.2', 'AAABBBCCCDDDEEEFFFAAABBBCCC=', 'AAABBBCCCDDDEEEFFFAAABBBCCC=', null],
    ['1.0.2', 'AAABBBCCCDDDEEEFFFAAABBBCCC=', 'abc', 'transaction_id'],
]);

it('keeps the types of a payment that your Dashboard decides', function () {
    onlySince('2026-09-30.endive');
    $payment = stripe()->paymentIntents->create(plain())->id;

    expect(thrownBy(fn () => stripe()->paymentIntents->update($payment, ['allowed_payment_method_types' => ['card']]))->getMessage())->toContain('Dynamic Payment Methods');
});

it('knows what a mandate for PayTo can say', function (array $options, ?string $wrong) {
    onlySince('2025-10-29.clover');
    $make = fn () => stripe()->paymentIntents->create(plain(['currency' => 'aud', 'payment_method_options' => ['payto' => $options]]));

    $wrong === null ? expect($make()->status)->toBe('requires_payment_method') : expect(thrownBy($make)->getMessage())->toContain($wrong);
})->with([
    'a purpose of one payment' => [['mandate_options' => ['purpose' => 'retail']], null],
    'an amount for one payment' => [['mandate_options' => ['amount' => 2000]], 'invalid for one time PayTo'],
    'a day that is none' => [['mandate_options' => ['end_date' => 'soon']], 'YYYY-MM-DD'],
    'enough for later payments' => [['setup_future_usage' => 'off_session', 'mandate_options' => ['amount_type' => 'maximum', 'amount' => 5000]], null],
    'too little for this payment' => [['setup_future_usage' => 'off_session', 'mandate_options' => ['amount' => 100]], 'has invalid value'],
    'a fixed amount that is another' => [['setup_future_usage' => 'off_session', 'mandate_options' => ['amount_type' => 'fixed', 'amount' => 5000]], 'has invalid value'],
    'a fixed amount that is missing' => [['setup_future_usage' => 'off_session', 'mandate_options' => ['amount_type' => 'fixed']], 'mandate_options][amount]'],
]);

it('knows what a mandate for Pix can say', function (array $mandate, ?string $wrong) {
    onlySince('2026-12-16.endive');
    $make = fn () => stripe()->paymentIntents->create(plain(['payment_method_options' => ['pix' => ['mandate_options' => $mandate]]]));

    $wrong === null ? expect($make()->status)->toBe('requires_payment_method') : expect(refusal($make))->toBe([400, null, "payment_method_options[pix][mandate_options][{$wrong}]"]);
})->with([[['currency' => 'brl', 'start_date' => '2030-01-31'], null], [['currency' => 'usd'], 'currency'], [['start_date' => 'soon'], 'start_date']]);

// Checked in Stripe test mode on 2026-12-31 and 2027-01-01.
it('knows the form of a tax ID', function (string $type, string $right, string $wrong) {
    $customer = customer();
    $add = fn (string $value) => stripe()->customers->createTaxId($customer, ['type' => $type, 'value' => $value]);

    expect($add($right)->value)->toBe($right)->and(refusal(fn () => $add($wrong)))->toBe([400, 'tax_id_invalid', 'value']);
})->with([['ar_cuit', '12345678901', '123'], ['ec_ruc', '1234567890123', 'X'], ['pe_ruc', '12345678901', '1234567890A'], ['eu_vat', 'DE123456789', 'DE12']]);
