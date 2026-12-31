<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\RateLimitException;
use Stripe\Stripe;

/*
 * Requests that fail before Stripe does anything.
 *
 * https://docs.stripe.com/error-low-level#network-errors
 * https://docs.stripe.com/rate-limits
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(fn () => Stripe::setMaxNetworkRetries(0));

dataset('failures', [
    'connection lost' => [fn () => test()->fake->nextRequest()->losesConnectionBeforeSending(), ApiConnectionException::class],
    'rate limited' => [fn () => test()->fake->nextRequest()->isRateLimited(), RateLimitException::class],
]);

it('does nothing at Stripe, and the next request works', function (Closure $plan, string $exception) {
    $id = authorised();
    $events = count($this->fake->events());
    $plan();

    expect(thrownBy(fn () => stripe()->paymentIntents->capture($id)))->toBeInstanceOf($exception)
        ->and($this->fake->timesCaptured())->toBe(0)
        ->and($this->fake->events())->toHaveCount($events)
        ->and(stripe()->paymentIntents->retrieve($id)->status)->toBe('requires_capture')
        ->and(stripe()->paymentIntents->capture($id)->status)->toBe('succeeded')
        ->and(StripeFake::finish())->toBe([]);
})->with('failures');

it('fails any kind of request', function (Closure $plan, string $exception, Closure $call) {
    $this->fake->respondTo('GET', '/v1/coupons/coupon_1', ['id' => 'coupon_1', 'object' => 'coupon']);
    $id = customer();
    $plan();

    expect(thrownBy(fn () => $call($id)))->toBeInstanceOf($exception)
        ->and(StripeFake::finish())->toBe([]);
})->with('failures')->with([
    'retrieve' => [fn (string $id) => stripe()->customers->retrieve($id)],
    'delete' => [fn (string $id) => stripe()->customers->delete($id)],
    'create' => [fn (string $id) => stripe()->paymentIntents->create(confirmed())],
    'registered response' => [fn (string $id) => stripe()->coupons->retrieve('coupon_1')],
]);

// "Errors that occur before execution begins, such as [...] rate limiting, don't cache a result."
it('saves nothing under the idempotency key, so the same key can be tried again', function (Closure $plan) {
    $pay = fn () => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']);
    $plan();
    thrownBy($pay);
    $paid = $pay();

    expect($paid->status)->toBe('succeeded')
        ->and($paid->getLastResponse()->headers['Idempotent-Replayed'] ?? null)->toBeNull()
        ->and($this->fake->timesCaptured())->toBe(1);

    $plan();
    thrownBy($pay);

    expect($pay()->id)->toBe($paid->id)->and($this->fake->timesCaptured())->toBe(1);
})->with('failures');

it('keeps the attempt in the list of requests', function (Closure $plan) {
    $plan();
    thrownBy(fn () => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']));

    expect($this->fake->requests())->toHaveCount(1)
        ->and($this->fake->requests()[0]->idempotencyKey)->toBe('order-7');
})->with('failures');

it('leaves an outcome that was planned for the payment itself for the next attempt', function (Closure $plan, string $exception) {
    $this->fake->nextConfirmation()->declines('insufficient_funds');
    $plan();
    $pay = fn () => stripe()->paymentIntents->create(confirmed());

    expect(thrownBy($pay))->toBeInstanceOf($exception)
        ->and(thrownBy($pay)->getDeclineCode())->toBe('insufficient_funds');
})->with('failures');

it('uses planned failures in order, one for each request', function () {
    $this->fake->nextRequest()->isRateLimited();
    $this->fake->nextRequest()->losesConnectionBeforeSending();

    expect(thrownBy(fn () => customer()))->toBeInstanceOf(RateLimitException::class)
        ->and(thrownBy(fn () => customer()))->toBeInstanceOf(ApiConnectionException::class)
        ->and(customer())->toStartWith('cus_');
});

it('answers a rate limited request as Stripe documents', function () {
    $this->fake->nextRequest()->isRateLimited();
    $error = thrownBy(fn () => customer());

    expect($error->getHttpStatus())->toBe(429)
        ->and($error->getStripeCode())->toBe('rate_limit')
        ->and($error->getHttpHeaders()['Stripe-Rate-Limited-Reason'])->toBe('global-rate');
});

it('reports a connection that was never made, not a timeout', function () {
    Stripe::setMaxNetworkRetries(2);
    $this->fake->nextRequest()->losesConnectionBeforeSending(times: 3);
    $error = thrownBy(fn () => customer());

    expect($error->getHttpStatus())->toBeNull()
        ->and($error->getMessage())->toContain('errno '.CURLE_COULDNT_CONNECT)->toContain('before')->toContain('retried 2 times')
        ->and($this->fake->requests())->toHaveCount(3)
        ->and(method_exists($error, 'getRetryCount') ? $error->getRetryCount() : 2)->toBe(2)
        ->and(method_exists($error, 'isTimeout') ? $error->isTimeout() : false)->toBeFalse();
});

it('still reports an endpoint that the fake does not support', function (Closure $plan) {
    $plan();

    expect(thrownBy(fn () => stripe()->request('get', '/v1/capital/financing_offers', [], [])))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(2);
})->with('failures');

it('reports a planned failure that was never used', function () {
    $this->fake->nextRequest()->isRateLimited();
    $this->fake->nextRequest()->losesConnectionBeforeSending();

    expect(StripeFake::finish())->toHaveCount(2)
        ->{0}->toContain('nextRequest()->isRateLimited()')
        ->{1}->toContain('nextRequest()->losesConnectionBeforeSending()');
});

it('gets through when stripe-php has a retry left', function () {
    Stripe::setMaxNetworkRetries(2);
    $this->fake->nextRequest()->losesConnectionBeforeSending(times: 2);

    expect(customer())->toStartWith('cus_')->and($this->fake->requests())->toHaveCount(3);
});

// https://docs.stripe.com/error-low-level#server-errors
it('answers a server error once, and repeats it for the same key', function (int $status, bool $afterTheWork, int $captured) {
    Stripe::setMaxNetworkRetries(2);
    $this->fake->nextRequest()->hasServerError($status, $afterTheWork);
    $pay = fn (string $key) => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => $key]);

    expect(thrownBy(fn () => $pay('one'))->getHttpStatus())->toBe($status)
        ->and($this->fake->requests())->toHaveCount(1) // Stripe asks not to try again.
        ->and($this->fake->timesCaptured())->toBe($captured)
        ->and(thrownBy(fn () => $pay('one'))->getHttpHeaders()['Idempotent-Replayed'])->toBe('true')
        ->and($pay('two')->status)->toBe('succeeded')
        ->and(StripeFake::finish())->toBe([]);
})->with([[500, false, 0], [503, false, 0], [500, true, 1]]);

it('has a server error for a request that only reads, and below /v2', function () {
    $id = customer();
    $this->fake->nextRequest()->hasServerError();
    expect(thrownBy(fn () => stripe()->customers->retrieve($id))->getHttpStatus())->toBe(500)
        ->and(stripe()->customers->retrieve($id)->id)->toBe($id)
        ->and(thrownBy(fn () => $this->fake->nextRequest()->hasServerError(404))->getMessage())->toContain('not 404');
});
