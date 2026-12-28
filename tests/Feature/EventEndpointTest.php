<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/events
it('finds the events that it has sent', function () {
    $customer = customer();
    $payment = paid();
    $events = stripe()->events->all(['type' => 'customer.created']);

    expect($events->data)->toHaveCount(1)
        ->and($events->data[0]->data->object->id)->toBe($customer)
        ->and(stripe()->events->retrieve($events->data[0]->id)->type)->toBe('customer.created')
        ->and(array_column(stripe()->events->all(['types' => ['payment_intent.succeeded', 'customer.created']])->data, 'type'))->toBe(['payment_intent.succeeded', 'customer.created'])
        ->and(stripe()->events->all(['limit' => 1])->has_more)->toBeTrue()
        ->and($payment)->toStartWith('pi_');
});

// Checked in Stripe test mode on 2026-12-28.
it('refuses questions about events that Stripe refuses', function (array $given) {
    expect(thrownBy(fn () => stripe()->events->all($given))->getHttpStatus())->toBe(400);
})->with(['type and types' => [['type' => 'customer.created', 'types' => ['customer.updated']]], 'an unknown page' => [['starting_after' => 'evt_nope']]]);

it('knows no other event', function () {
    expect(thrownBy(fn () => stripe()->events->retrieve('evt_nope'))->getHttpStatus())->toBe(404);
});

// https://docs.stripe.com/api/webhook_endpoints
it('shows the secret of a webhook endpoint once', function () {
    $made = stripe()->webhookEndpoints->create(['url' => 'https://shop.test/stripe', 'enabled_events' => ['charge.failed']]);
    $found = stripe()->webhookEndpoints->retrieve($made->id);

    expect($made->secret)->toStartWith('whsec_')
        ->and($made->status)->toBe('enabled')
        ->and(isset($found->secret))->toBeFalse()
        ->and(stripe()->webhookEndpoints->update($made->id, ['disabled' => true])->status)->toBe('disabled')
        ->and(stripe()->webhookEndpoints->delete($made->id)->deleted)->toBeTrue()
        ->and(stripe()->webhookEndpoints->all()->data)->toBe([]);
});
