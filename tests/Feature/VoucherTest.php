<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Time;
use Stripe\Exception\InvalidRequestException;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    Time::$frozenAt = null;
});

// Checked in Stripe test mode on 2026-12-30 for OXXO. https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options-boleto-expires_after_days
it('has vouchers that are good until the end of a day', function (string $type, string $currency, array $options, string $detail, string $end) {
    Time::$frozenAt = gmmktime(17, 42, 22, 12, 30, 2026);
    $payment = madeBy($type, $currency, $options === [] ? [] : ['payment_method_options' => [$type => $options]]);

    expect(gmdate('Y-m-d H:i:s', $payment->next_action["{$type}_display_details"][$detail]))->toBe($end);
})->with([
    'OXXO' => ['oxxo', 'mxn', [], 'expires_after', '2027-01-05 05:59:59'],
    'OXXO for a day' => ['oxxo', 'mxn', ['expires_after_days' => 1], 'expires_after', '2027-01-01 05:59:59'],
    'Boleto' => ['boleto', 'brl', [], 'expires_at', '2027-01-03 02:59:59'],
    'Boleto for today' => ['boleto', 'brl', ['expires_after_days' => 0], 'expires_at', '2026-12-31 02:59:59'],
    'Konbini' => ['konbini', 'jpy', [], 'expires_at', '2027-01-03 14:59:59'],
    'Konbini until a time' => ['konbini', 'jpy', ['expires_at' => gmmktime(12, 0, 0, 1, 2, 2027)], 'expires_at', '2027-01-02 12:00:00'],
]);

// Checked in Stripe test mode on 2026-12-30.
it('leaves a payment alone while its OXXO voucher can be paid', function () {
    $id = madeBy('oxxo', 'mxn')->id;

    expect(fn () => stripe()->paymentIntents->cancel($id))->toThrow(InvalidRequestException::class, 'OXXO voucher')
        ->and(fn () => stripe()->paymentIntents->update($id, ['amount' => 30000]))->toThrow(InvalidRequestException::class, 'OXXO voucher')
        ->and(stripe()->paymentIntents->update($id, ['description' => 'Mug'])->description)->toBe('Mug');
    $this->fake->browser($id)->failsAuthentication();
    expect(stripe()->paymentIntents->cancel($id)->status)->toBe('canceled');
});

// https://docs.stripe.com/payments/oxxo#refunds and https://docs.stripe.com/payments/boleto
it('gives no money back for some vouchers', function (string $type, string $currency) {
    $id = madeBy($type, $currency)->id;
    $this->fake->browser($id)->completesAuthentication();

    expect(fn () => stripe()->refunds->create(['payment_intent' => $id]))->toThrow(InvalidRequestException::class, "A payment by {$type} cannot be refunded.")
        ->and($this->fake->captured($currency))->toBe(20000);
})->with([['oxxo', 'mxn'], ['boleto', 'brl']]);

// Checked in Stripe test mode on 2026-12-30.
it('captures only the whole amount of some payments', function (string $type, string $currency, string $since) {
    onlySince($since);
    $id = madeBy($type, $currency, ['capture_method' => 'manual'])->id;
    $this->fake->browser($id)->completesAuthentication();

    expect(fn () => stripe()->paymentIntents->capture($id, ['amount_to_capture' => 19999]))->toThrow(InvalidRequestException::class, 'Only the whole amount')
        ->and(stripe()->paymentIntents->capture($id)->amount_received)->toBe(20000);
})->with([['affirm', 'usd', '2023-08-16'], ['kr_card', 'krw', '2025-02-24.acacia'], ['sunbit', 'usd', '2026-06-24.dahlia']]);

// Checked in Stripe test mode on 2026-12-30.
it('takes the options of a Konbini voucher that Stripe takes', function (array $options, ?array $refused) {
    $make = fn () => madeBy('konbini', 'jpy', ['payment_method_options' => ['konbini' => $options]]);

    $refused === null ? expect($make()->status)->toBe('requires_action') : expect(refusal($make))->toBe($refused);
})->with(fn (): array => [
    '60 days' => [['expires_after_days' => 60], null],
    '61 days' => [['expires_after_days' => 61], [400, 'parameter_invalid_integer', 'payment_method_options[konbini][expires_after_days]']],
    'no days' => [['expires_after_days' => 0], [400, 'parameter_invalid_integer', 'payment_method_options[konbini][expires_after_days]']],
    'a time that is too early' => [['expires_at' => time() + 1700], [400, null, 'payment_method_options[konbini][expires_at]']],
    'a time that is too late' => [['expires_at' => time() + 70 * 86400], [400, null, 'payment_method_options[konbini][expires_at]']],
    'both' => [['expires_after_days' => 5, 'expires_at' => time() + 86400], [400, null, null]],
    'a number' => [['confirmation_number' => '0901234567'], null],
    'a short number' => [['confirmation_number' => '123'], [400, null, 'payment_method_options[konbini][confirmation_number]']],
    'only zeroes' => [['confirmation_number' => '0000000000'], [400, 'payment_intent_invalid_parameter', 'payment_method_options[konbini][confirmation_number]']],
    'the number of the documentation' => [['confirmation_number' => '01234567890'], [400, 'payment_intent_konbini_rejected_confirmation_number', null]],
    'a description' => [['product_description' => str_repeat('マ', 22)], null],
    'a long description' => [['product_description' => str_repeat('マ', 23)], [400, null, 'payment_method_options[konbini][product_description]']],
    'a picture' => [['product_description' => '😀'], [400, null, 'payment_method_options[konbini][product_description]']],
]);

// Checked in Stripe test mode on 2026-12-30.
it('says why the customer could not pay', function (string $type, string $currency, string $since, string $code, ?string $decline) {
    onlySince($since);
    $id = madeBy($type, $currency)->id;
    $this->fake->browser($id)->failsAuthentication();
    $error = stripe()->paymentIntents->retrieve($id)->last_payment_error;

    expect([$error->code, $error->decline_code ?? null])->toBe([$code, $decline]);
})->with([
    ['grabpay', 'sgd', '2023-08-16', 'payment_intent_payment_attempt_failed', 'generic_decline'],
    ['paynow', 'sgd', '2023-08-16', 'payment_intent_payment_attempt_expired', null],
    ['mobilepay', 'dkk', '2023-10-16', 'payment_intent_authentication_failure', null],
    ['cashapp', 'usd', '2023-08-16', 'payment_method_provider_decline', 'cashapp_customer_request_declined'],
    ['fpx', 'myr', '2023-08-16', 'payment_method_not_available', 'payment_method_not_available'],
    ['wero', 'eur', '2026-12-16.endive', 'payment_method_provider_decline', 'partner_generic_decline'],
    ['zip', 'usd', '2023-08-16', 'payment_intent_authentication_failure', 'generic_decline'],
]);
