<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

// https://docs.stripe.com/connect/direct-charges-multiple-accounts All of it was checked in Stripe test mode on 2026-12-30.

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->seller = ['stripe_account' => $this->fake->connectAccount('acct_seller')->id];
    $this->customer = stripe()->customers->create(['email' => 'jenny@example.com'])->id;
});

function savedOn(string $customer, string $card = 'pm_card_visa'): string
{
    return stripe()->paymentMethods->attach($card, ['customer' => $customer])->id;
}

it('shares a saved card with a connected account', function (string $method, string $type) {
    $saved = savedOn($this->customer, $method);
    stripe()->paymentMethods->update($saved, ['metadata' => ['a' => 'b'], 'billing_details' => ['name' => 'Jenny Rosen']]);
    $before = count($this->fake->events());

    $shared = stripe()->paymentMethods->create(['customer' => $this->customer, 'payment_method' => $saved, 'metadata' => ['c' => 'd']], $this->seller);

    expect($shared->id)->not->toBe($saved)
        ->and([$shared->customer, $shared->type, $shared->metadata->toArray(), $shared->billing_details->name])->toBe([null, $type, ['c' => 'd'], 'Jenny Rosen'])
        ->and($shared->{$type}->fingerprint)->toBe(stripe()->paymentMethods->retrieve($saved)->{$type}->fingerprint)
        ->and(count($this->fake->events()))->toBe($before)
        ->and(thrownBy(fn () => stripe()->paymentMethods->retrieve($shared->id))->getStripeCode())->toBe('resource_missing');
})->with([['pm_card_visa', 'card'], ['pm_usBankAccount_success', 'us_bank_account']]);

it('charges the shared card once without a customer', function () {
    $saved = savedOn($this->customer);
    $share = fn (): string => stripe()->paymentMethods->create(['customer' => $this->customer, 'payment_method' => $saved], $this->seller)->id;
    $shared = $share();

    expect(stripe()->paymentIntents->create(confirmed($shared), $this->seller)->status)->toBe('succeeded')
        ->and(fn () => stripe()->paymentIntents->create(confirmed($shared), $this->seller))->toThrow('was used before')
        ->and(stripe()->paymentIntents->create(confirmed($share()), $this->seller)->status)->toBe('succeeded')
        ->and($this->fake->captured('gbp', 'acct_seller'))->toBe(20000);
});

it('charges the shared card again once a customer of the account has it', function () {
    $shared = stripe()->paymentMethods->create(['customer' => $this->customer, 'payment_method' => savedOn($this->customer)], $this->seller)->id;
    $customer = stripe()->customers->create([], $this->seller)->id;
    stripe()->paymentMethods->attach($shared, ['customer' => $customer], $this->seller);

    foreach ([1, 2] as $time) {
        expect(stripe()->paymentIntents->create(confirmed($shared, ['customer' => $customer, 'off_session' => true]), $this->seller)->status)->toBe('succeeded');
    }
});

it('keeps the setup that the customer did for your platform', function () {
    $setup = stripe()->setupIntents->create(['customer' => $this->customer, 'payment_method' => 'pm_card_authenticationRequiredOnSetup', 'usage' => 'off_session', 'confirm' => true, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]);
    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $shared = stripe()->paymentMethods->create(['customer' => $this->customer, 'payment_method' => $setup->payment_method], $this->seller)->id;

    expect(stripe()->paymentIntents->create(confirmed($shared, ['off_session' => true]), $this->seller)->status)->toBe('succeeded');
});

it('shares a card without a customer once', function () {
    $card = stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;
    $shared = stripe()->paymentMethods->create(['payment_method' => $card], $this->seller)->id;
    $customer = stripe()->customers->create([], $this->seller)->id;

    expect(fn () => stripe()->paymentMethods->create(['payment_method' => $card], $this->seller))->toThrow('was used before')
        ->and(fn () => stripe()->paymentMethods->attach($card, ['customer' => $this->customer]))->toThrow('was used before')
        ->and(fn () => stripe()->paymentMethods->attach($shared, ['customer' => $customer], $this->seller))->toThrow('was used before')
        ->and(stripe()->paymentIntents->create(confirmed($shared), $this->seller)->status)->toBe('succeeded');
});

it('refuses what Stripe refuses', function (Closure $params, ?string $code, ?string $param, bool $isOnPlatform = false) {
    $error = thrownBy(fn () => stripe()->paymentMethods->create($params($this->customer), $isOnPlatform ? [] : $this->seller));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()?->param])->toBe([400, $code, $param]);
})->with([
    'without the customer of a saved card' => [fn (string $customer): array => ['payment_method' => savedOn($customer)], null, null],
    'on your platform' => [fn (string $customer): array => ['customer' => $customer, 'payment_method' => savedOn($customer)], null, 'payment_method', true],
    'with another customer' => [fn (string $customer): array => ['customer' => stripe()->customers->create()->id, 'payment_method' => savedOn($customer)], null, null],
    'with an unknown customer' => [fn (string $customer): array => ['customer' => 'cus_nope', 'payment_method' => savedOn($customer)], 'resource_missing', 'customer'],
    'an unknown card' => [fn (string $customer): array => ['customer' => $customer, 'payment_method' => 'pm_nope'], 'resource_missing', 'payment_method'],
    'a test card by its name' => [fn (string $customer): array => ['customer' => $customer, 'payment_method' => 'pm_card_visa'], 'resource_missing', 'payment_method'],
    'with billing details' => [fn (string $customer): array => ['customer' => $customer, 'payment_method' => savedOn($customer), 'billing_details' => ['name' => 'x']], 'parameter_unknown', 'billing_details'],
    'with a type' => [fn (string $customer): array => ['customer' => $customer, 'payment_method' => savedOn($customer), 'type' => 'card'], 'parameter_unknown', 'type'],
    'a detached card' => [function (string $customer): array {
        $card = savedOn($customer);
        stripe()->paymentMethods->detach($card);

        return ['payment_method' => $card];
    }, null, null],
    'only a customer' => [fn (string $customer): array => ['customer' => $customer], null, null],
]);
