<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;

// What Laravel Cashier 16 sends, without Cashier itself.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// Stripe takes and shows this quantity, although its specification does not have it. Checked in Stripe test mode on 2026-12-29.
it('changes the quantity of a subscription itself', function () {
    $subscription = subscribe();
    expect($subscription->quantity)->toBe(1);

    $changed = stripe()->subscriptions->update($subscription->id, ['quantity' => 3, 'proration_behavior' => 'create_prorations', 'payment_behavior' => 'default_incomplete', 'expand' => ['latest_invoice']]);

    expect([$changed->quantity, $changed->items->data[0]->quantity, count(stripe()->invoiceItems->all(['customer' => $subscription->customer, 'pending' => true])->data)])->toBe([3, 3, 2]);
});

it('shows no quantity for a subscription with several items, and takes none', function () {
    $subscription = subscribe(extra: ['items' => [['price' => monthly()], ['price' => monthly(500), 'quantity' => 2]]]);

    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, ['quantity' => 3]));

    expect($subscription->quantity)->toBeNull()
        ->and($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getError()->param ?? null)->toBeNull();
});

it('refuses a quantity that is none, or that comes with items', function (array $params, ?string $code, ?string $param) {
    $subscription = subscribe();
    $items = isset($params['items']) ? ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]] : [];

    $error = thrownBy(fn () => stripe()->subscriptions->update($subscription->id, $items + $params));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getStripeCode(), $error->getError()->param ?? null])->toBe([$code, $param])
        ->and(again($subscription)->quantity)->toBe(1);
})->with([
    'negative' => [['quantity' => -1], null, 'quantity'],
    'a word' => [['quantity' => 'many'], 'parameter_invalid_integer', 'quantity'],
    'with items' => [['quantity' => 2, 'items' => []], null, null],
]);
