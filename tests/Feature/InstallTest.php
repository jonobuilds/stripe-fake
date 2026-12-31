<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiErrorException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use Stripe\Util\ApiVersion;

final class ApplicationHttpClient implements ClientInterface
{
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        return ['{}', 200, []];
    }
}

afterEach(function () {
    StripeFake::finish();
    ApiRequestor::setHttpClient(null);
    ApiRequestor::setStreamingHttpClient(null);
    Stripe::$apiKey = null;
});

it('answers both StripeClient calls and static calls', function () {
    StripeFake::install();
    Stripe::setApiKey('sk_test_static');

    expect(stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp']))->toBeInstanceOf(PaymentIntent::class)
        ->and(PaymentIntent::create(['amount' => 500, 'currency' => 'gbp']))->toBeInstanceOf(PaymentIntent::class);
});

it('puts back the client that the application had installed', function () {
    $own = new ApplicationHttpClient;
    ApiRequestor::setHttpClient($own);

    StripeFake::install();
    expect(installedClient())->not->toBe($own);

    StripeFake::finish();
    expect(installedClient())->toBe($own);
});

it('goes back to the normal curl client when there was no custom one', function () {
    StripeFake::install();
    StripeFake::finish();

    expect(installedClient() ?? CurlClient::instance())->toBe(CurlClient::instance())
        ->and(installedClient('_streamingHttpClient') ?? CurlClient::instance())->toBe(CurlClient::instance());
});

it('forgets everything between installs', function () {
    StripeFake::install();
    $id = stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp'])->id;
    StripeFake::finish();

    $fake = StripeFake::install();

    expect($fake->requests())->toBe([])
        ->and(thrownBy(fn () => stripe()->paymentIntents->retrieve($id))->getStripeCode())->toBe('resource_missing');
});

it('says so when an earlier test did not clean up, then recovers', function () {
    $own = new ApplicationHttpClient;
    ApiRequestor::setHttpClient($own);
    StripeFake::install();

    expect(fn () => StripeFake::install())->toThrow(StripeFakeException::class, 'CleansUpStripeFake');

    expect(installedClient())->toBe($own);
    StripeFake::install();
});

it('refuses to stream what it does not support with a clear message', function () {
    StripeFake::install();

    $error = thrownBy(fn () => installedClient('_streamingHttpClient')->requestStream('get', 'https://files.stripe.com/v1/unknown', ['Authorization: Bearer sk_test_x'], [], false, fn () => null));

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1);
});

it('refuses a live key, reports it even when the application hides it, and never prints it', function (string $prefix) {
    StripeFake::install();
    $key = $prefix.'51HqLyjWDarjtT1zdp7dcSECRET99';

    $error = thrownBy(fn () => stripe($key)->paymentIntents->create(['amount' => 500, 'currency' => 'gbp']));
    $problems = StripeFake::finish();

    expect($error)->toBeInstanceOf(LiveKeyRefused::class)
        ->and($error)->not->toBeInstanceOf(ApiErrorException::class)
        ->and((string) $error)->toContain($prefix)->not->toContain('HqLyjWDarjtT1zdp7dc')
        ->and($problems)->toHaveCount(1)
        ->and($problems[0])->toContain('live')->not->toContain('HqLyjWDarjtT1zdp7dc');
})->with(['sk_live_', 'rk_live_', 'sk_org_live_']);

it('refuses to install when stripe-php already holds a live key', function () {
    Stripe::setApiKey('sk_live_'.'51HqLyjWDarjtT1zdp7dc');

    expect(fn () => StripeFake::install())->toThrow(LiveKeyRefused::class)
        ->and(installedClient())->toBeNull();
});

it('names an unexpected endpoint and explains how to register a response', function () {
    StripeFake::install();

    $error = thrownBy(fn () => stripe()->request('post', '/v1/capital/financing_offers', ['amount' => 1], []));

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)
        ->and($error)->not->toBeInstanceOf(ApiErrorException::class)
        ->and($error->getMessage())->toContain('POST /v1/capital/financing_offers')->toContain("respondTo('POST', '/v1/capital/financing_offers'");

    expect(StripeFake::finish())->toBe([$error->getMessage()]);
});

it('answers a registered endpoint through stripe-php', function () {
    $fake = StripeFake::install();
    $fake->respondTo('POST', '/v1/coupons', ['id' => 'coupon_1', 'object' => 'coupon', 'name' => 'Mug']);
    $fake->respondTo('GET', '/v1/coupons/coupon_2', ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'Gone.']], status: 404);

    expect(stripe()->coupons->create(['name' => 'Mug'])->name)->toBe('Mug')
        ->and(thrownBy(fn () => stripe()->coupons->retrieve('coupon_2'))->getHttpStatus())->toBe(404)
        ->and(StripeFake::finish())->toBe([]);
});

it('records each request with the key hidden', function () {
    $fake = StripeFake::install();

    stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'metadata' => ['order' => '7']], ['idempotency_key' => 'order-7']);

    $request = $fake->requests()[0];
    expect($fake->requests())->toHaveCount(1)
        ->and($request->method)->toBe('POST')
        ->and($request->path)->toBe('/v1/payment_intents')
        ->and($request->params)->toBe(['amount' => '500', 'currency' => 'gbp', 'metadata' => ['order' => '7']])
        ->and($request->idempotencyKey)->toBe('order-7')
        ->and($request->header('stripe-version'))->toBe(ApiVersion::CURRENT)
        ->and($request->header('Authorization'))->toBe('Bearer sk_test_****p7dc')
        // stripe-php 12 passes an empty line for this one, which curl does not send.
        ->and($request->header('Stripe-Account'))->toBeNull()
        ->and(print_r($fake->requests(), true))->not->toContain('HqLyjWDarjtT1zdp7dc');
});

it('refuses what it does not model yet instead of ignoring it', function (array $params, array $options, string $named) {
    StripeFake::install();

    $error = thrownBy(fn () => stripe()->paymentIntents->create($params + ['amount' => 500, 'currency' => 'gbp'], $options));

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)
        ->and($error->getMessage())->toContain($named)
        ->and(StripeFake::finish())->toHaveCount(1);
})->with([
    'a parameter' => [['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test', 'payment_method_options' => ['card' => ['request_incremental_authorization' => 'if_available']]], [], 'request_incremental_authorization'],
    'a nested parameter' => [['automatic_payment_methods' => ['enabled' => true, 'colour' => 'red']], [], 'automatic_payment_methods[colour]'],
    'another API version' => [[], ['stripe_version' => '2022-11-15'], '2022-11-15'],
]);

it('refuses parameters on a lookup instead of ignoring them', function () {
    StripeFake::install();
    $id = stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp'])->id;

    $error = thrownBy(fn () => stripe()->paymentIntents->retrieve($id, ['colour' => 'red']));

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)
        ->and($error->getMessage())->toContain('colour')
        ->and(StripeFake::finish())->toHaveCount(1);
});

it('refuses to register a path that could never match', function (string $path) {
    expect(fn () => StripeFake::install()->respondTo('GET', $path, []))->toThrow(StripeFakeException::class, $path);
})->with(['v1/coupons', '/v1/coupons?limit=3', 'https://api.stripe.com/v1/coupons']);

it('lets a registered response replace a supported endpoint', function () {
    StripeFake::install()->respondTo('get', '/v1/payment_intents/pi_1', ['id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'processing']);

    expect(stripe()->paymentIntents->retrieve('pi_1')->status)->toBe('processing');
});
