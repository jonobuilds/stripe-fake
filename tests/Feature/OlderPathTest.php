<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

function older(string $method, string $path, array $params = []): object
{
    return stripe()->request($method, $path, $params, []);
}

// Checked in Stripe test mode on 2026-12-31.
it('refunds a charge below its own path', function () {
    $charge = stripe()->paymentIntents->retrieve(paid())->latest_charge;

    $refund = older('post', "/v1/charges/{$charge}/refunds", ['amount' => 300]);
    older('post', "/v1/charges/{$charge}/refunds/{$refund->id}", ['metadata' => ['order' => '7']]);

    expect($refund->object)->toBe('refund')
        ->and(older('get', "/v1/charges/{$charge}/refunds/{$refund->id}")->metadata->toArray())->toBe(['order' => '7'])
        ->and(older('post', "/v1/charges/{$charge}/refund")->object)->toBe('charge')
        ->and(stripe()->charges->retrieve($charge)->refunded)->toBeTrue();
});

it('keeps the subscriptions of a customer below the customer', function () {
    $customer = member();
    $subscription = older('post', "/v1/customers/{$customer}/subscriptions", ['items' => [['price' => monthly()]]]);
    $path = "/v1/customers/{$customer}/subscriptions/{$subscription->id}";
    $coupon = stripe()->coupons->create(['percent_off' => 10, 'duration' => 'forever'])->id;
    older('post', $path, ['metadata' => ['plan' => 'a']] + (Version::isBefore('2023-10-16') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]]));

    expect(older('get', $path)->metadata->toArray())->toBe(['plan' => 'a'])
        ->and(older('get', "/v1/customers/{$customer}/subscriptions")->data)->toHaveCount(1)
        ->and(older('get', "{$path}/discount")->object)->toBe('discount');
    older('delete', "{$path}/discount");
    expect(refusal(fn () => older('get', '/v1/customers/'.customer()."/subscriptions/{$subscription->id}"))[0])->toBe(404)
        ->and(older('delete', $path)->status)->toBe('canceled');
});

it('answers paths that have another name now', function () {
    paid();
    $account = $this->fake->connectAccount(country: 'US')->id;

    expect(older('get', '/v1/balance/history')->data[0]->object)->toBe('balance_transaction')
        ->and(older('get', "/v1/accounts/{$account}/bank_accounts")->object)->toBe('list');
});

it('says that sources are gone', function (array $params, ?string $param) {
    expect(refusal(fn () => older('post', '/v1/sources', $params)))->toMatchArray([0 => 400, 2 => $param]);
})->with([
    'no type' => [[], 'type'],
    'a card without its token' => [['type' => 'card'], 'card'],
    'a type that has ended' => [['type' => 'ideal', 'amount' => 100, 'currency' => 'eur'], null],
    'no such type' => [['type' => 'shells'], 'type'],
]);

it('says that a path does not exist any more', function (string $method, string $path) {
    expect(refusal(fn () => older($method, $path))[0])->toBe(404);
})->with([
    ['get', '/v1/accounts/acct_1/people'],
    ['get', '/v1/linked_accounts'],
    ['post', '/v1/sources/src_1/verify'],
]);
