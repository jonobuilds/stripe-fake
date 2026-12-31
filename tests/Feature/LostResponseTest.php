<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;
use Stripe\Stripe;
use Stripe\StripeClient;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(fn () => Stripe::setMaxNetworkRetries(0));

// https://docs.stripe.com/error-low-level#network-errors The client cannot tell whether the request succeeded.
it('takes the money but loses the response to a capture', function () {
    $this->fake->nextCapture()->succeedsButLosesResponse();
    $id = authorised();

    $error = thrownBy(fn () => stripe()->paymentIntents->capture($id));

    expect($error)->toBeInstanceOf(ApiConnectionException::class)
        ->and($error->getHttpStatus())->toBeNull()
        ->and($this->fake->captured('gbp'))->toBe(10000)
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe('succeeded')
        ->and(StripeFake::finish())->toBe([]);
});

it('confirms the payment but loses the response', function (array $extra, string $status, int $captured) {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();
    $id = stripe()->paymentIntents->create($extra + ['amount' => 10000, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa'])->id;

    $error = thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['return_url' => 'https://shop.test/done']));

    expect($error)->toBeInstanceOf(ApiConnectionException::class)
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe($status)
        ->and($this->fake->captured('gbp'))->toBe($captured);
})->with([
    'automatic capture' => [[], 'succeeded', 10000],
    'manual capture' => [['capture_method' => 'manual'], 'requires_capture', 0],
]);

it('loses the response to a payment confirmed while being created', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed())))->toBeInstanceOf(ApiConnectionException::class)
        ->and($this->fake->captured('gbp'))->toBe(10000);
});

it('gets the saved answer when stripe-php tries again', function (bool $perClient) {
    if ($perClient && ! version_compare(Stripe::VERSION, '22.1.0', '>=')) {
        $this->markTestSkipped('This stripe-php adds no idempotency key for the setting of one client.');
    }
    $perClient || Stripe::setMaxNetworkRetries(3);
    $client = $perClient ? new StripeClient(['api_key' => 'sk_test_x', 'max_network_retries' => 3]) : stripe();
    $this->fake->nextConfirmation()->succeedsButLosesResponse();

    $payment = $client->paymentIntents->create(confirmed());
    [$request, $again] = $this->fake->requests();

    expect($payment->status)->toBe('succeeded')
        ->and($payment->getLastResponse()->headers['Idempotent-Replayed'])->toBe('true')
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and($again->params)->toBe($request->params)
        ->and($request->configuredRetries)->toBe(3)
        ->and($request->idempotencyKey)->toBeNull()
        ->and($request->wouldHaveAutomaticIdempotencyKey)->toBeTrue()
        ->and(json_decode($this->fake->lastEvent('payment_intent.succeeded')->payload)->request->idempotency_key)->toMatch('/^[0-9a-f-]{36}$/');
})->with(['set for all clients' => false, 'set on one client' => true]);

it('does not try again without the setting', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed()))->getMessage())->not->toContain('retried')
        ->and($this->fake->requests())->toHaveCount(1)
        ->and($this->fake->requests()[0]->wouldHaveAutomaticIdempotencyKey)->toBeFalse();
});

it('reports the timeout where stripe-php can hold it', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();
    $error = thrownBy(fn () => stripe()->paymentIntents->create(confirmed()));

    if (! method_exists($error, 'setTimeout')) {
        $this->markTestSkipped('This stripe-php does not record timeouts.');
    }
    expect($error->isTimeout())->toBeTrue()->and($error->getRetryCount())->toBe(0);
});

it('reports a lost response that was never used', function () {
    $this->fake->nextCapture()->succeedsButLosesResponse();

    expect(StripeFake::finish())->toHaveCount(1)->{0}->toContain('nextCapture()->succeedsButLosesResponse()');
});

it('loses the answer to each attempt when the test says how many', function () {
    Stripe::setMaxNetworkRetries(2);
    $this->fake->nextConfirmation()->succeedsButLosesResponse(times: 3);
    $pay = fn () => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'k']);

    expect(thrownBy($pay))->toBeInstanceOf(ApiConnectionException::class)
        ->and($pay()->status)->toBe('succeeded')
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and(StripeFake::finish())->toBe([]);
});
