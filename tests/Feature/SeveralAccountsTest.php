<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

function pendingOf(StripeClient $client): array
{
    return array_map(fn (object $one): array => [$one->currency, $one->amount], $client->balance->retrieve()->pending);
}

it('keeps the settings of each account apart', function () {
    $first = StripeFake::install();
    $second = $first->accountWithKey('sk_test_second');
    $second->settlesIn('eur', ['gbp' => 1.2]);
    $second->chargesFees(10);
    $second->switchesOff('klarna');
    $client = new StripeClient('sk_test_second');

    stripe()->paymentIntents->create(confirmed());
    $client->paymentIntents->create(confirmed());

    expect(pendingOf(stripe()))->toBe([['gbp', 10000]])
        ->and(pendingOf($client))->toBe([['eur', 10800]])
        ->and(stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'] + methodTypes('klarna'))->status)->toBe('requires_payment_method')
        ->and(fn () => $client->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp'] + methodTypes('klarna')))->toThrow(InvalidRequestException::class);
});

it('uses the settings of an account for what happens later and in the browser', function () {
    $first = StripeFake::install();
    $second = $first->accountWithKey('sk_test_second');
    $second->settlesIn('eur', ['gbp' => 1.2]);
    $client = new StripeClient('sk_test_second');
    $second->nextConfirmation()->requiresAction();
    $payment = $client->paymentIntents->create(confirmed());
    $browser = $second->browser($payment->id);
    $first->nextConfirmation()->requiresAction();
    $other = stripe()->paymentIntents->create(confirmed());

    $first->browser($other->id)->completesAuthentication();
    $browser->completesAuthentication();

    expect(pendingOf(stripe()))->toBe([['gbp', 10000]])->and(pendingOf($client))->toBe([['eur', 12000]]);
});

it('takes no other text for the key of another account', function (string $key) {
    expect(fn () => StripeFake::install()->accountWithKey($key))->toThrow(StripeFakeException::class);
})->with(['pk_test_second', 'second', 'sk_test_']);
