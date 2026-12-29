<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

/*
 * The shared payment tokens that AI agents give to a shop: https://docs.stripe.com/agentic-commerce/concepts/shared-payment-tokens
 * SharedPaymentStories compares them with Stripe. These tests are about what an application and its tests do with them.
 */

const DEACTIVATED = 'shared_payment.granted_token.deactivated';

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/**
 * @param  array<string, mixed>  $limits
 * @param  array<string, string>  $options
 */
function sharedToken(array $limits = [], string $card = 'pm_card_visa', array $options = []): string
{
    return stripe()->request('post', '/v1/test_helpers/shared_payment/granted_tokens', [
        'payment_method' => $card,
        'usage_limits' => $limits + ['currency' => 'gbp', 'max_amount' => 5000, 'expires_at' => time() + HOUR],
    ], $options)->id;
}

/** @param  array<string, string>  $options */
function lookUpShared(string $token, array $options = []): StripeObject
{
    return stripe()->request('get', "/v1/shared_payment/granted_tokens/{$token}", [], $options);
}

/** @param  array<string, mixed>  $extra */
function payShared(string $token, array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create($extra + ['amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'payment_method_data' => ['shared_payment_granted_token' => $token]]);
}

it('takes the money once', function () {
    $token = sharedToken();
    $payment = payShared($token, ['amount' => 3000]);
    $again = thrownBy(fn () => payShared($token, ['amount' => 1000]));

    expect($payment->status)->toBe('succeeded')
        ->and($payment->shared_payment_granted_token)->toBe($token)
        ->and($again)->toBeInstanceOf(InvalidRequestException::class)
        ->and($again->getHttpStatus())->toBe(400)
        ->and(lookUpShared($token)->deactivated_reason)->toBe('consumed')
        ->and(lookUpShared($token)->usage_details->amount_captured->value)->toBe(3000)
        ->and($this->fake)->toHaveCaptured(3000, 'gbp')
        ->and($this->fake)->toHaveCapturedOnce();
});

it('sends the event after those of the payment, in the same request', function () {
    payShared($token = sharedToken());

    expect(eventTypes())->toBe(['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded', DEACTIVATED]);
    $event = json_decode($this->fake->lastEvent(DEACTIVATED)->payload, true);
    expect($event['data']['object']['id'])->toBe($token)
        ->and($event['request']['id'])->toBe(json_decode($this->fake->lastEvent('payment_intent.succeeded')->payload, true)['request']['id']);
});

it('refuses more than the token allows, and takes nothing', function (array $extra) {
    $token = sharedToken();

    expect(thrownBy(fn () => payShared($token, $extra)))->toBeInstanceOf(InvalidRequestException::class)
        ->and(lookUpShared($token)->deactivated_at)->toBeNull()
        ->and($this->fake)->toHaveCapturedTimes(0)
        ->and(eventTypes())->toBe([]);
})->with([
    'amount' => [['amount' => 5001]],
    'currency' => [['currency' => 'usd']],
    'return_url' => [['return_url' => 'https://shop.test']],
    'off_session' => [['off_session' => true]],
    'setup_future_usage' => [['setup_future_usage' => 'on_session']],
]);

it('expires when the test says so', function () {
    $token = sharedToken();
    $event = json_decode($this->fake->sharedPaymentToken($token)->expires()->payload, true);

    expect($event['data']['object']['deactivated_reason'])->toBe('expired')
        ->and($event['request']['id'])->toBeNull()
        ->and(thrownBy(fn () => payShared($token)))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy(fn () => $this->fake->sharedPaymentToken($token)->expires()))->toBeInstanceOf(StripeFakeException::class)
        ->and(thrownBy(fn () => $this->fake->sharedPaymentToken('spt_nope')->expires()))->toBeInstanceOf(StripeFakeException::class);
});

it('can be used again after a decline', function () {
    $token = sharedToken();
    $this->fake->nextConfirmation()->declines('insufficient_funds');

    expect(thrownBy(fn () => payShared($token)))->toBeInstanceOf(CardException::class)
        ->and(payShared($token)->status)->toBe('succeeded');
});

it('goes through once the customer of the agent has authenticated', function () {
    $token = sharedToken();
    $this->fake->nextConfirmation()->requiresAction();
    $payment = payShared($token);

    expect($payment->next_action->type)->toBe('shared_payment_token_action')
        ->and(thrownBy(fn () => payShared($token)))->toBeInstanceOf(InvalidRequestException::class);

    $this->fake->browser($payment->id)->completesAuthentication();

    expect(lookUpShared($token)->deactivated_reason)->toBe('consumed')
        ->and(contentOf(DEACTIVATED)->id)->toBe($token);
});

it('frees the token when the customer fails to authenticate', function () {
    $token = sharedToken(card: 'pm_card_authenticationRequired');
    $payment = payShared($token);
    $this->fake->browser($payment->id)->failsAuthentication();

    expect(lookUpShared($token)->deactivated_at)->toBeNull()
        ->and(stripe()->paymentIntents->retrieve($payment->id)->shared_payment_granted_token)->toBeNull()
        ->and(thrownBy(fn () => $this->fake->browser($payment->id)->pays()))->toBeInstanceOf(StripeFakeException::class);
});

it('charges a recurring token every month', function () {
    $token = sharedToken(['recurring_interval' => 'month'], options: ['stripe_version' => '2026-09-30.preview']);
    payShared($token, ['off_session' => true]);
    payShared($token, ['off_session' => true]);

    expect($this->fake)->toHaveCapturedTimes(2)
        ->and(lookUpShared($token, ['stripe_version' => '2026-09-30.preview'])->usage_limits->recurring->interval)->toBe('month')
        ->and(isset(lookUpShared($token)->usage_limits->recurring))->toBeFalse()
        ->and(eventTypes())->not->toContain(DEACTIVATED);
});

it('takes a preview version for these tokens only', function (Closure $request) {
    expect(thrownBy($request))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(thrownBy($request)->getMessage())->toContain('shared payment tokens only');
    StripeFake::finish();
})->with([
    'another endpoint' => [fn () => stripe()->customers->create([], ['stripe_version' => '2026-09-30.preview'])],
    'a day without a version' => [fn () => sharedToken(options: ['stripe_version' => '2026-09-29.preview'])],
]);

it('keeps the tokens of connected accounts apart', function () {
    $account = $this->fake->connectAccount('acct_123');
    $token = sharedToken();
    $error = thrownBy(fn () => lookUpShared($token, ['stripe_account' => 'acct_123']));

    expect($account)->not->toBeNull()
        ->and($error->getHttpStatus())->toBe(404);
});
