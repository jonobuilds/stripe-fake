<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\Interrupted;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Server\Delivery;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\SignedWebhook;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\WebhookEvent;

/*
 * "Stripe doesn't guarantee the delivery of events in the order that they're generated."
 * "Webhook endpoints might occasionally receive the same event more than once."
 * https://docs.stripe.com/webhooks
 */

/** Makes three products, and returns the names in the order in which their events arrive. */
function namesInOrder(StripeFake $fake): array
{
    foreach (['one', 'two', 'three'] as $name) {
        stripe()->products->create(['name' => $name]);
    }
    $names = [];
    $fake->deliverWebhooks(function (SignedWebhook $webhook, WebhookEvent $event) use (&$names): void {
        $names[] = $event->decoded()->data->object->name;
    });

    return $names;
}

it('delivers webhooks as often and in the order that the test asks for', function (string $how, array $expected) {
    $fake = StripeFake::install();
    $fake->webhooksArrive($how);

    expect(namesInOrder($fake))->toBe($expected)->and($fake->deliverWebhooks(fn () => null))->toBe([]);
})->with([
    ['in_order', ['one', 'two', 'three']],
    ['repeated', ['one', 'one', 'two', 'two', 'three', 'three']],
    ['repeated_later', ['one', 'two', 'three', 'one', 'two', 'three']],
    ['reversed', ['three', 'two', 'one']],
    ['interrupted', ['one', 'one', 'two', 'two', 'three', 'three']],
]);

it('shuffles webhooks the same way each time, and another way with another seed', function () {
    $orders = [];
    foreach ([...range(1, 12), 1] as $seed) {
        $fake = StripeFake::install();
        $fake->webhooksArrive('shuffled', $seed);
        $orders[] = implode(' ', namesInOrder($fake));
        StripeFake::finish();
    }

    expect(end($orders))->toBe($orders[0])->and(count(array_unique($orders)))->toBeGreaterThan(2);
});

it('sends a refused webhook again after the others, as long as that helps', function () {
    $fake = StripeFake::install();
    $fake->webhooksArrive('reversed');
    $customer = stripe()->customers->create();
    stripe()->customers->update($customer->id, ['name' => 'Ada']);
    $known = false;
    $sent = [];
    $fake->deliverWebhooks(function (SignedWebhook $webhook, WebhookEvent $event) use (&$known, &$sent): void {
        $sent[] = $event->type;
        $known = $known || $event->type === 'customer.created';
        $known || throw new RuntimeException('404');
    });

    expect($sent)->toBe(['customer.updated', 'customer.created', 'customer.updated']);

    $attempts = 0;
    stripe()->customers->create();
    $refuse = function () use (&$attempts): void {
        $attempts++;
        throw new RuntimeException('500');
    };
    expect(fn () => $fake->deliverWebhooks($refuse))->toThrow(RuntimeException::class, '500')
        ->and($attempts)->toBe(2)
        ->and($fake->deliverWebhooks(fn () => null))->toHaveCount(1);
});

it('also changes how webhooks arrive that the application causes meanwhile', function () {
    $fake = StripeFake::install();
    $fake->webhooksArrive('repeated');
    stripe()->customers->create();
    $sent = [];
    $fake->deliverWebhooks(function (SignedWebhook $webhook, WebhookEvent $event) use (&$sent): void {
        $sent[] = $event->type;
        if ($event->type === 'customer.created') {
            stripe()->products->create(['name' => 'Gift']);
        }
    });

    expect($sent)->toBe(['customer.created', 'customer.created', 'product.created', 'product.created', 'product.created', 'product.created']);
});

it('stops the application at every point of a webhook, one after the other', function (bool $catches) {
    $fake = StripeFake::install();
    stripe()->customers->create();
    $fake->webhooksArrive('interrupted');
    $steps = [];
    $fake->deliverWebhooks(function () use ($fake, &$steps, $catches): void {
        $steps[] = 'start';
        try {
            stripe()->balance->retrieve();
            $steps[] = 'balance';
            $fake->mayBeInterrupted();
            $steps[] = 'saved';
        } catch (Interrupted $stopped) {
            $catches || throw $stopped;
            stripe()->balance->retrieve(); // An application that has stopped can do nothing more.
            $steps[] = 'never';
        }
    });
    $fake->mayBeInterrupted(); // Does nothing outside a webhook.

    expect($steps)->toBe(['start', 'start', 'balance', 'start', 'balance', 'saved', 'start', 'balance', 'saved']);
})->with(['an application that stops' => false, 'one that catches everything' => true]);

it('finds money that an interrupted application gives twice', function (array $options, int $given) {
    $fake = StripeFake::install();
    $customer = stripe()->customers->create();
    $fake->webhooksArrive('interrupted');
    $fake->deliverWebhooks(function (SignedWebhook $webhook, WebhookEvent $event) use ($customer, $options): void {
        stripe()->customers->createBalanceTransaction($customer->id, ['amount' => -500, 'currency' => 'gbp'], $options);
    }, types: ['customer.created']);

    expect(stripe()->customers->retrieve($customer->id)->balance)->toBe(-$given);
})->with(['without an idempotency key' => [[], 1500], 'with one' => [['idempotency_key' => 'welcome'], 500]]);

it('refuses other ways to arrive', function () {
    $fake = StripeFake::install();

    expect(fn () => $fake->webhooksArrive('backwards'))->toThrow(StripeFakeException::class, 'in_order, repeated, repeated_later, reversed, shuffled, interrupted, at_once');

    $fake->webhooksArrive('at_once');
    expect(fn () => $fake->deliverWebhooks(fn () => null))->toThrow(StripeFakeException::class, 'local server');
});

it('says so when an application never gets to the end of a webhook', function () {
    $fake = StripeFake::install();
    stripe()->customers->create();
    $fake->webhooksArrive('interrupted');

    expect(fn () => $fake->deliverWebhooks(function () use ($fake): void {
        while (true) {
            $fake->mayBeInterrupted();
        }
    }))->toThrow(StripeFakeException::class, 'did not get to the end of customer.created');
});

/** A server whose webhooks arrive like this. */
function arrivingServer(string $how, string ...$hooks): Server
{
    $server = new Server(array_fill_keys(array_map(fn (string $hook): string => "http://localhost/{$hook}", $hooks ?: ['hook']), 'whsec_test'));
    arrivalAsk($server, 'POST', '/_fake', (string) json_encode([['webhooksArrive', $how]]));

    return $server;
}

function arrivalAsk(Server $server, string $method, string $path, string $body = ''): mixed
{
    return $server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_one'], $body));
}

/** @return list<string> The names of the products that the webhooks are about, with those that go out together on one line. */
function sentUntilOver(Server $server, ?callable $application = null): array
{
    $sent = [];
    $answer = arrivalAsk($server, 'GET', '/_fake/webhooks');
    for ($rounds = 0; $rounds < 50; $rounds++) {
        $due = $server->due();
        if ($due === [] && ($answer->answer)() !== null) {
            return $sent;
        }
        if ($due === []) {
            continue; // The question has set the next ones free.
        }
        $sent[] = implode(' + ', array_map(fn (Delivery $delivery): string => $delivery->event->decoded()->data->object->name, $due));
        array_walk($due, fn (Delivery $delivery) => $delivery->start());
        expect($server->due())->toBe([]);
        array_walk($due, fn (Delivery $delivery) => $delivery->end($application === null ? 200 : $application($delivery)));
    }
    throw new RuntimeException('The webhooks never end.');
}

it('changes how webhooks arrive from the server', function (string $how, array $expected) {
    $server = arrivingServer($how);
    foreach (['one', 'two', 'three'] as $name) {
        arrivalAsk($server, 'POST', '/v1/products', "name={$name}");
    }

    expect(sentUntilOver($server))->toBe($expected);
})->with([
    ['in_order', ['one', 'two', 'three']],
    ['repeated', ['one', 'one', 'two', 'two', 'three', 'three']],
    ['repeated_later', ['one', 'two', 'three', 'one', 'two', 'three']],
    ['reversed', ['three', 'two', 'one']],
    ['at_once', ['one + one', 'two + two', 'three + three']],
    ['interrupted', ['one', 'one', 'two', 'two', 'three', 'three']],
]);

it('sends a refused webhook again from the server, as long as that helps', function () {
    $server = arrivingServer('reversed');
    foreach (['one', 'two'] as $name) {
        arrivalAsk($server, 'POST', '/v1/products', "name={$name}");
    }
    $known = [];
    $sent = sentUntilOver($server, function (Delivery $delivery) use (&$known): int {
        $known[] = $delivery->event->decoded()->data->object->name;

        return in_array('one', $known, true) ? 200 : 500;
    });
    expect($sent)->toBe(['two', 'one', 'two']);

    arrivalAsk($server, 'POST', '/v1/products', 'name=three');
    expect(sentUntilOver($server, fn (): int => 500))->toBe(['three', 'three']);
});

it('breaks the connection of an application that is interrupted, for one endpoint at a time', function () {
    $server = arrivingServer('interrupted', 'one', 'two');
    arrivalAsk($server, 'POST', '/v1/products', 'name=Mug');
    expect($server->due())->toBe([]) // Otherwise a request of the test itself could break.
        ->and(arrivalAsk($server, 'GET', '/v1/balance')->status)->toBe(200);
    $worked = [];
    $sent = sentUntilOver($server, function (Delivery $delivery) use ($server, &$worked): int {
        $worked[] = basename($delivery->url).implode('', array_map(fn (): string => arrivalAsk($server, 'GET', '/v1/balance') === null ? '-' : '+', range(1, 2)));

        return 200; // Even an application that did not notice gets the webhook again.
    });

    expect($worked)->toBe(['one--', 'one+-', 'one++', 'one++', 'two--', 'two+-', 'two++', 'two++'])
        ->and($sent)->toHaveCount(8)
        ->and(arrivalAsk($server, 'GET', '/v1/balance')->status)->toBe(200);
});

it('forgets the webhooks that it keeps when the test ends', function () {
    $server = arrivingServer('shuffled');
    arrivalAsk($server, 'POST', '/v1/products', 'name=Mug');
    expect($server->due())->toBe([]);
    arrivalAsk($server, 'DELETE', '/_fake');

    expect(sentUntilOver($server))->toBe([]);
});
