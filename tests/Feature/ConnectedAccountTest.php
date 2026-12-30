<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Stripe;
use Stripe\StripeClient;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/connect/authentication
it('keeps the payments of each account apart', function () {
    $payment = stripe()->paymentIntents->create(confirmed(), ['stripe_account' => 'acct_1']);
    $id = $payment->id;

    foreach ([[], ['stripe_account' => 'acct_2']] as $options) {
        foreach ([
            fn () => stripe()->paymentIntents->retrieve($id, [], $options),
            fn () => stripe()->paymentIntents->update($id, ['description' => 'x'], $options),
            fn () => stripe()->refunds->create(['payment_intent' => $id], $options),
            fn () => stripe()->refunds->create(['charge' => $payment->latest_charge], $options),
        ] as $call) {
            expect(thrownBy($call)->getStripeCode())->toBe('resource_missing');
        }
    }

    expect(stripe()->paymentIntents->retrieve($id, [], ['stripe_account' => 'acct_1'])->status)->toBe('succeeded');
});

it('keeps the refunds of each account apart', function () {
    $account = ['stripe_account' => 'acct_1'];
    $id = stripe()->paymentIntents->create(confirmed(), $account)->id;
    $refund = stripe()->refunds->create(['payment_intent' => $id, 'amount' => 2500], $account);

    expect(thrownBy(fn () => stripe()->refunds->retrieve($refund->id))->getStripeCode())->toBe('resource_missing')
        ->and(thrownBy(fn () => stripe()->refunds->update($refund->id, ['metadata' => ['a' => 'b']]))->getStripeCode())->toBe('resource_missing')
        ->and($this->fake->refunded('gbp'))->toBe(0)
        ->and($this->fake->refunded('gbp', 'acct_1'))->toBe(2500)
        ->and($this->fake->timesRefunded('acct_1'))->toBe(1)
        ->and($this->fake->refunds()[0]->account)->toBe('acct_1');
});

it('counts money for the account that took it', function () {
    stripe()->paymentIntents->create(confirmed(extra: ['amount' => 100]));
    (new StripeClient(['api_key' => 'sk_test_x', 'stripe_account' => 'acct_1']))->paymentIntents->create(confirmed(extra: ['amount' => 200]));

    expect($this->fake->captured('gbp'))->toBe(100)
        ->and($this->fake->captured('gbp', 'acct_1'))->toBe(200)
        ->and($this->fake->timesCaptured())->toBe(1)
        ->and($this->fake->timesCaptured('acct_1'))->toBe(1)
        ->and($this->fake->captured('gbp', 'acct_2'))->toBe(0)
        ->and(array_column($this->fake->captures(), 'account'))->toBe([null, 'acct_1']);
});

it('reuses the account for calls on the returned object', function () {
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['capture_method' => 'manual']), ['stripe_account' => 'acct_1']);

    expect($payment->capture()->status)->toBe('succeeded')->and($this->fake->captured('gbp', 'acct_1'))->toBe(10000);
});

// https://docs.stripe.com/error-low-level "a single operation within your account"
it('keeps idempotency keys apart too', function () {
    $pay = fn (array $options) => stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'k'] + $options)->id;
    $own = $pay([]);
    $connected = $pay(['stripe_account' => 'acct_1']);

    expect($connected)->not->toBe($own)
        ->and($pay(['stripe_account' => 'acct_1']))->toBe($connected)
        ->and($pay([]))->toBe($own);
});

it('finds a connected account payment for the browser and for late results', function () {
    $account = ['stripe_account' => 'acct_1'];
    $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'], $account)->id;
    $this->fake->browser($id)->staysProcessing();
    $this->fake->lastPayment()->settles();

    expect($this->fake->captured('gbp', 'acct_1'))->toBe(100);
});

it('stops the test for what it does not model', function (array $config, string $names) {
    $client = new StripeClient(['api_key' => 'sk_test_x'] + $config);

    expect(thrownBy(fn () => $client->paymentIntents->create(confirmed())))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(StripeFake::finish())->toHaveCount(1)->{0}->toContain($names);
})->with(fn () => [
    'not an account ID' => [['stripe_account' => 'shop'], 'Stripe-Account'],
]);

/** A request with headers that older releases of stripe-php have no option for. */
function withHeaders(array $headers, string $key = 'sk_test_x'): array
{
    [$body, $status] = installedClient()->request('post', 'https://api.stripe.com/v1/customers', ["Authorization: Bearer {$key}", 'Stripe-Version: '.Stripe::getApiVersion(), ...$headers], [], false);

    return [$status, json_decode($body, true)];
}

// Checked in Stripe test mode on 2026-12-30: your own account can be named too, also twice.
it('takes the account from Stripe-Context', function () {
    $own = stripe()->accounts->retrieve()->id;
    $count = fn (?string $account): int => count(stripe()->customers->all([], $account === null ? [] : ['stripe_account' => $account])->data);

    withHeaders(["Stripe-Context: {$own}"]);
    withHeaders(["Stripe-Context: {$own}/{$own}"]);
    withHeaders(['Stripe-Context: acct_1']);
    withHeaders(['Stripe-Context: acct_1/acct_2', 'Stripe-Account: acct_3']);

    expect(array_map($count, [null, 'acct_1', 'acct_2', 'acct_3']))->toBe([2, 1, 1, 0])
        ->and($this->fake->requests()[4]->account())->toBe('acct_1/acct_2');
});

// https://docs.stripe.com/get-started/account/orgs/setup
it('needs to know the account of an organization', function () {
    withHeaders(['Stripe-Context: acct_shop'], 'sk_org_test_x');
    withHeaders(['Stripe-Context: acct_shop/acct_1'], 'sk_org_test_x');

    expect(stripe()->customers->all()->data)->toHaveCount(1)
        ->and(stripe()->customers->all([], ['stripe_account' => 'acct_1'])->data)->toHaveCount(1)
        ->and(thrownBy(fn () => withHeaders([], 'sk_org_test_x'))->getMessage())->toContain('Stripe-Context')
        ->and(thrownBy(fn () => withHeaders(['Stripe-Context: acct_other'], 'sk_org_test_x'))->getMessage())->toContain('acct_other')
        ->and(StripeFake::finish())->toHaveCount(2);
});

it('keeps the accounts of two secret keys apart, with one time', function () {
    $second = $this->fake->accountWithKey('sk_test_second');
    stripe()->customers->create(['name' => 'First']);
    stripe('sk_test_second')->customers->create(['name' => 'Second']);
    $trial = fn (string $key) => stripe($key)->customers->all()->data;

    expect($trial('sk_test_second')[0]->name)->toBe('Second')
        ->and($trial('sk_test_other')[0]->name)->toBe('First')
        ->and($second->requests())->toHaveCount(2)
        ->and($second->lastEvent('customer.created')->decoded()->data->object->name)->toBe('Second')
        ->and($this->fake->accountWithKey('sk_test_second'))->toBe($second);

    $session = stripe('sk_test_second')->checkout->sessions->create(['mode' => 'setup', 'currency' => 'gbp', 'success_url' => 'https://example.com']);
    $this->fake->timePasses('25 hours');
    expect(stripe('sk_test_second')->checkout->sessions->retrieve($session->id)->status)->toBe('expired');

    thrownBy(fn () => stripe('sk_test_second')->request('get', '/v1/nothing', [], []));
    expect(StripeFake::finish())->toHaveCount(1);
});
