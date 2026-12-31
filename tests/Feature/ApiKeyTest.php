<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

beforeEach(fn () => StripeFake::install());

// https://docs.stripe.com/error-codes#secret-key-required Checked in Stripe test mode on 2026-12-31.
it('refuses a key that is not secret', function (string $key, int $status, ?string $code, string $message) {
    $error = thrownBy(fn () => (new StripeClient($key))->customers->all());

    expect($error)->toBeInstanceOf(ApiErrorException::class)
        ->and($error->getHttpStatus())->toBe($status)
        ->and($error->getStripeCode())->toBe($code)
        ->and($error->getError()->message)->toStartWith($message);
})->with([
    ['pk_test_shop', 403, 'secret_key_required', 'This API call cannot be made with a publishable API key.'],
    ['test', 401, null, 'Invalid API Key provided: test'],
    ['sk_test_', 401, null, 'Invalid API Key provided: sk_test_'],
    ['whsec_abcdefghijklmnop', 401, null, 'Invalid API Key provided: ******************mnop'],
]);

it('takes a publishable key for what a page does with it', function () {
    $page = new StripeClient('pk_test_shop');
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp']);

    expect($page->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->object)->toBe('payment_method')
        ->and($page->paymentIntents->retrieve($payment->id, ['client_secret' => $payment->client_secret])->id)->toBe($payment->id)
        ->and(thrownBy(fn () => $page->paymentIntents->retrieve($payment->id))->getError()->param)->toBe('client_secret')
        ->and(thrownBy(fn () => $page->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp']))->getStripeCode())->toBe('secret_key_required');
});

it('takes a restricted key', function () {
    expect((new StripeClient('rk_test_123'))->customers->all()->data)->toBe([]);
});
