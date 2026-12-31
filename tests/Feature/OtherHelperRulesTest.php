<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\WebhookEvent;
use PHPUnit\Framework\ExpectationFailedException;
use Stripe\StripeClient;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return list<string> The accounts of the events that a call delivered. */
function deliveredTo(StripeFake $fake, ?bool $connect, array $types = ['*']): array
{
    return array_map(fn (WebhookEvent $event): string => ($event->account === null ? 'own ' : 'connected ').$event->type, $fake->deliverWebhooks(fn () => null, types: $types, connect: $connect));
}

// https://docs.stripe.com/api/events/object#event_object-data-previous_attributes
it('has the whole list of items in an event when one of them changed', function () {
    $prices = [monthly(1000), monthly(300)];
    $customer = customer();
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => savedCard($customer), 'items' => array_map(fn ($price) => ['price' => $price], $prices)]);
    stripe()->subscriptionItems->update($subscription->items->data[1]->id, ['quantity' => 4]);
    $before = $this->fake->lastEvent('customer.subscription.updated')->decoded()->data->previous_attributes->items->data;

    expect($before)->toHaveCount(2)
        ->and($before[0]->id)->toBe($subscription->items->data[0]->id)
        ->and($before[1])->id->toBe($subscription->items->data[1]->id)->quantity->toBe(1)
        ->and($before[1]->price->id)->toBe($subscription->items->data[1]->price->id);
});

// https://docs.stripe.com/connect/webhooks
it('delivers events of connected accounts only to an endpoint for them', function () {
    $on = ['stripe_account' => 'acct_seller'];
    stripe()->products->create(['name' => 'Mine']);
    stripe()->products->create(['name' => 'Theirs'], $on);

    expect(deliveredTo($this->fake, false))->toBe(['own product.created'])
        ->and(deliveredTo($this->fake, false))->toBe([])
        ->and(deliveredTo($this->fake, true))->toBe(['connected product.created'])
        ->and(deliveredTo($this->fake, true))->toBe([]);

    stripe()->products->create(['name' => 'Theirs'], $on);
    stripe()->products->create(['name' => 'Mine']);
    expect(deliveredTo($this->fake, null))->toBe(['connected product.created', 'own product.created'])
        ->and(deliveredTo($this->fake, true))->toBe([])
        ->and(deliveredTo($this->fake, false))->toBe([]);
});

it('begins again with a refused event of the same endpoint', function () {
    stripe()->products->create(['name' => 'Mine']);
    stripe()->products->create(['name' => 'Theirs'], ['stripe_account' => 'acct_seller']);
    expect(fn () => $this->fake->deliverWebhooks(fn () => throw new RuntimeException('Down')))->toThrow(RuntimeException::class, 'Down')
        ->and(deliveredTo($this->fake, true))->toBe(['connected product.created'])
        ->and(deliveredTo($this->fake, false))->toBe(['own product.created']);
});

it('refuses what can never match', function (Closure $do, string $message) {
    expect(fn () => $do($this->fake))->toThrow(StripeFakeException::class, $message);
})->with([
    'an event type of a delivery' => [fn ($fake) => $fake->deliverWebhooks(fn () => null, types: ['invoice.payed']), 'no webhook invoice.payed'],
    'an event type of an upgrade' => [fn ($fake) => $fake->webhookUpgrade('2025-03-31.basil', ['invoice.payed']), 'no webhook invoice.payed'],
    'a method' => [fn ($fake) => $fake->respondTo('GETS', '/v1/coupons', []), "'GETS' would never match"],
    'a path without a version' => [fn ($fake) => $fake->respondTo('GET', '/coupons', []), "'/coupons' would never match"],
    'a path that ends with a slash' => [fn ($fake) => $fake->respondTo('GET', '/v1/coupons/', []), 'would never match'],
    'an account' => [fn ($fake) => $fake->timesCaptured('seller'), "'seller' is not the ID of an account"],
    'a currency' => [fn ($fake) => $fake->captured('gpb'), "no currency 'gpb'"],
    'no stories' => [fn ($fake) => $fake->checkAccess(fn () => '', fn () => true, stories: []), 'would check nothing'],
]);

it('reports an answer with a mistyped path', function () {
    $this->fake->respondTo('GET', '/v1/coupon', ['object' => 'list', 'data' => []]);
    $this->fake->respondTo('GET', '/v1/capital/financing_offers', ['object' => 'list', 'data' => []]);
    stripe()->coupons->all();

    expect(StripeFake::finish())->toBe(['respondTo() has an answer for GET /v1/coupon, which was never used. Your application asked for GET /v1/coupons.']);
});

it('counts the requests with every key as sent', function () {
    $this->fake->accountWithKey('sk_test_second');
    expect($this->fake)->toHaveSentNothing();
    (new StripeClient('sk_test_second'))->products->all();

    expect(fn () => expect($this->fake)->toHaveSentNothing())->toThrow(ExpectationFailedException::class, 'GET /v1/products');
});

it('sends webhooks of a second account in the same way', function () {
    $this->fake->webhooksArrive('repeated');
    $second = $this->fake->accountWithKey('sk_test_second');
    $create = fn () => (new StripeClient('sk_test_second'))->products->create(['name' => 'Tea']);
    $create();
    expect(deliveredTo($second, false))->toHaveCount(2);

    $this->fake->webhooksArrive('in_order');
    $create();
    expect(deliveredTo($second, false))->toHaveCount(1);
});

it('does not say that nothing is lost when there was nothing to compare', function () {
    expect(json_encode($this->fake->webhookUpgrade('2025-03-31.basil')))->toContain('"events":0')
        ->and(fn () => json_encode($this->fake->webhookUpgrade('2025-03-31.basil'), JSON_THROW_ON_ERROR))->toThrow(StripeFakeException::class, 'no webhook to compare');
});
