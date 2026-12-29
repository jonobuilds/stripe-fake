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

it('makes one attempt and says so, however stripe-php is set to retry', function (bool $perClient) {
    $supportsPerClient = version_compare(Stripe::VERSION, '17.0.0', '>=');
    if ($perClient && ! $supportsPerClient) {
        $this->markTestSkipped('This stripe-php has no max_network_retries setting per client.');
    }
    $perClient || Stripe::setMaxNetworkRetries(3);
    $client = $perClient ? new StripeClient(['api_key' => 'sk_test_x', 'max_network_retries' => 3]) : stripe();
    $this->fake->nextConfirmation()->succeedsButLosesResponse();

    $error = thrownBy(fn () => $client->paymentIntents->create(confirmed()));
    [$request] = $this->fake->requests();

    expect($this->fake->requests())->toHaveCount(1)
        ->and($error->getMessage())->toContain('one attempt')->toContain('up to 3 times')
        ->and($request->configuredRetries)->toBe(3)
        ->and($request->idempotencyKey)->toBeNull()
        ->and($request->wouldHaveAutomaticIdempotencyKey)->toBe(! $perClient || version_compare(Stripe::VERSION, '22.1.0', '>='));
})->with(['set for all clients' => false, 'set on one client' => true]);

it('does not mention retries when there would have been none', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed()))->getMessage())->not->toContain('attempt')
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
