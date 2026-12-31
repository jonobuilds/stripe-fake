<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Customer;
use Stripe\Exception\ApiConnectionException;
use Stripe\Stripe;

beforeEach(function () {
    $this->settings = [Stripe::$apiKey, Stripe::$clientId, Stripe::$accountId, Stripe::$apiVersion, Stripe::$maxNetworkRetries];
});

afterEach(function () {
    StripeFake::finish();
    [Stripe::$apiKey, Stripe::$clientId, Stripe::$accountId, Stripe::$apiVersion, Stripe::$maxNetworkRetries] = $this->settings;
});

/** An application with a mistake: it pays again after a lost connection, without an idempotency key. */
function payWithoutKey(): void
{
    try {
        stripe()->paymentIntents->create(confirmed());
    } catch (ApiConnectionException) {
        stripe()->paymentIntents->create(confirmed());
    }
}

it('finds a double charge after a test in which the application turned on retries', function () {
    StripeFake::install();
    Stripe::setMaxNetworkRetries(3);
    StripeFake::finish();

    $fake = StripeFake::install();
    $fake->nextConfirmation()->succeedsButLosesResponse();
    payWithoutKey();

    expect($fake->timesCaptured())->toBe(2);
});

it('finds a double charge after a webhook that turned on retries', function (string $how, bool $fails) {
    $fake = StripeFake::install();
    $fake->webhooksArrive($how);
    customer();
    try {
        $fake->deliverWebhooks(function () use ($fails): void {
            expect(Stripe::getMaxNetworkRetries())->toBe(0);
            Stripe::setMaxNetworkRetries(3); // As the webhook controller of Laravel Cashier does.
            $fails && throw new RuntimeException('The application fails.');
        });
    } catch (RuntimeException) {
    }

    $fake->nextConfirmation()->succeedsButLosesResponse();
    payWithoutKey();

    expect($fake->timesCaptured())->toBe(2);
})->with([
    'in order' => ['in_order', false],
    'repeated' => ['repeated', false],
    'interrupted' => ['interrupted', false],
    'refused' => ['in_order', true],
]);

it('keeps the retries that the application turned on before the fake', function () {
    Stripe::setMaxNetworkRetries(2);

    foreach ([1, 2] as $test) {
        $fake = StripeFake::install();
        customer();
        $fake->deliverWebhooks(fn () => Stripe::setMaxNetworkRetries(3));
        $fake->nextConfirmation()->succeedsButLosesResponse();
        payWithoutKey();

        expect($fake->timesCaptured())->toBe(1);
        StripeFake::finish();
        expect(Stripe::getMaxNetworkRetries())->toBe(2);
    }
});

it('puts the other settings back that change what Stripe gets', function () {
    $before = [Stripe::$apiKey, Stripe::$clientId, Stripe::$accountId, Stripe::$apiVersion] = ['sk_test_start', 'ca_start', null, Stripe::$apiVersion];
    StripeFake::install();
    Stripe::setApiKey('sk_live_'.'51HqLyjWDarjtT1zdp7dc');
    Stripe::setClientId('ca_test');
    Stripe::setAccountId('acct_1Other');
    Stripe::setApiVersion('2025-03-31.basil');
    StripeFake::finish();

    expect([Stripe::$apiKey, Stripe::$clientId, Stripe::$accountId, Stripe::$apiVersion])->toBe($before);

    $fake = StripeFake::install();
    Customer::create([]);
    expect($fake->requests()[0]->header('Stripe-Account'))->toBeNull()
        ->and($fake->requests()[0]->header('Stripe-Version'))->toBe($before[3]);
});
