<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Service\V2\Core\EventDestinationService;
use Stripe\Service\V2\V2ServiceFactory;

beforeEach(function () {
    if (! class_exists(V2ServiceFactory::class)) {
        $this->markTestSkipped('This stripe-php has no v2 services.');
    }
    $this->fake = StripeFake::install();
});

/** @return array<array-key, mixed> */
function belowV2(string $method, string $path, ?array $params = null, array $options = []): array
{
    return json_decode(stripe()->rawRequest($method, $path, $params, $options)->body, true);
}

/** Older releases require an object_id in their documentation, but Stripe does not. */
function thinEvents(string $query = ''): array
{
    return belowV2('get', "/v2/core/events{$query}");
}

// https://docs.stripe.com/api/v2/core/events/object Checked in Stripe test mode on 2026-12-29.
describe('events below v2', function () {
    it('has one for each event of v1', function () {
        $customer = stripe()->customers->create(['name' => 'Sam'], ['idempotency_key' => 'once'])->id;
        $snapshot = $this->fake->lastEvent('customer.created')->decoded();
        [$event] = thinEvents()['data'];

        expect($event['object'])->toBe('v2.core.event')
            ->and($event['id'])->toStartWith('evt_test_')
            ->and($event['type'])->toBe('v1.customer.created')
            ->and($event['related_object'])->toBe(['id' => $customer, 'type' => 'customer', 'url' => "/v1/customers/{$customer}"])
            ->and($event['reason'])->toBe(['request' => ['id' => $snapshot->request->id, 'idempotency_key' => 'once'], 'type' => 'request'])
            ->and($event['created'])->toBe(gmdate('Y-m-d\TH:i:s.000\Z', $snapshot->created))
            ->and($event['data'])->toBeNull()
            ->and($event['context'])->toBeNull()
            ->and(array_key_exists('changes', $event))->toBe(! Version::isBefore('2025-12-15.clover'))
            ->and($event['snapshot_event'] ?? null)->toBe(Version::isBefore('2026-09-30.endive') ? null : $snapshot->id)
            ->and(belowV2('get', "/v2/core/events/{$event['id']}"))->toBe($event)
            ->and(stripe()->v2->core->events->retrieve($event['id'])->id)->toBe($event['id']);
    });

    it('says what changed', function () {
        $customer = stripe()->customers->create(['metadata' => ['a' => '1', 'b' => '2'], 'address' => ['line1' => '1 High St', 'city' => 'Leeds']])->id;
        stripe()->customers->update($customer, ['name' => 'Sam', 'metadata' => ['a' => '9', 'b' => '', 'c' => '3']]);

        expect(thinEvents()['data'][0]['changes'])->toEqualCanonicalizing([
            'before' => ['metadata' => ['a' => '1', 'b' => '2', 'c' => null], 'name' => null],
            'after' => ['metadata' => ['a' => '9', 'b' => null, 'c' => '3'], 'name' => 'Sam'],
        ]);
    })->skip(fn (): bool => Version::isBefore('2026-02-25.clover'), 'Stripe shows no changes of /v1 before that version.');

    it('names the object where Stripe does', function (Closure $do, string $type, Closure $url) {
        $id = $do($this->fake);
        $event = firstThinEvent(fn (array $event): bool => $event['type'] === $type);

        expect($event['related_object']['url'])->toBe($url($id));
    })->with([
        'subscription' => [function () {
            subscribe();

            return stripe()->subscriptions->all()->data[0]->id;
        }, 'v1.customer.subscription.created', fn (string $id): string => "/v1/subscriptions/{$id}"],
        'dispute' => [function (StripeFake $fake) {
            return $fake->disputePayment(paid()) !== null ? stripe()->disputes->all()->data[0]->id : '';
        }, 'v1.charge.dispute.created', fn (string $id): string => "/v1/disputes/{$id}"],
        'tax ID' => [fn () => stripe()->customers->createTaxId(customer(), ['type' => 'eu_vat', 'value' => 'DE123456789'])->id, 'v1.customer.tax_id.created', fn (string $id): string => "/v1/tax_ids/{$id}"],
    ]);

    it('filters', function () {
        $first = customer();
        $second = customer();
        $types = '?types[0]=v1.customer.deleted';
        stripe()->customers->delete($first);
        $ids = fn (string $query): array => array_map(fn (array $event): string => $event['type'].' '.$event['related_object']['id'], thinEvents($query)['data']);

        expect($ids("?object_id={$first}"))->toBe(["v1.customer.deleted {$first}", "v1.customer.created {$first}"]);
        if (! Version::isBefore('2025-10-29.clover')) {
            expect($ids($types))->toBe(["v1.customer.deleted {$first}"])
                ->and($ids('?types[0]=v1.nope'))->toBe([])
                ->and($ids('?created[gt]='.gmdate('Y-m-d\TH:i:s\Z', time() + 60)))->toBe([])
                ->and($ids('?created[lte]='.gmdate('Y-m-d\TH:i:s\Z', time() + 60).'&limit=1'))->toBe(["v1.customer.deleted {$first}"]);
        }
        expect($second)->not->toBe($first);
    });

    it('goes through pages in both directions', function () {
        $made = array_map(fn (): string => customer(), range(1, 5));
        $ids = fn (array $page): array => array_map(fn (array $event): string => $event['related_object']['id'], $page['data']);
        $first = thinEvents('?limit=2');
        customer();
        $second = belowV2('get', $first['next_page_url']);
        $third = belowV2('get', $second['next_page_url']);

        expect($ids($first))->toBe([$made[4], $made[3]])
            ->and($first['previous_page_url'])->toBeNull()
            ->and($ids($second))->toBe([$made[2], $made[1]])
            ->and($ids($third))->toBe([$made[0]])
            ->and($third['next_page_url'])->toBeNull()
            ->and($ids(belowV2('get', $third['previous_page_url'])))->toBe([$made[2], $made[1]]);
    });

    it('lets stripe-php go through all of them', function () {
        array_map(fn (): string => customer(), range(1, 13));
        $all = iterator_to_array(stripe()->v2->core->events->all(['object_id' => customer(), 'limit' => 1])->autoPagingIterator(), false);

        expect($all)->toHaveCount(1)
            ->and(thinEvents()['data'])->toHaveCount(10);
    });

    it('refuses what Stripe refuses', function (Closure $query, string $message) {
        customer();
        customer();

        expect(refusedBelowV2(fn () => thinEvents($query())))->toBe(['invalid_fields', "Some fields in the request were invalid: {$message}"]);
    })->with([
        'no limit' => [fn (): string => '?limit=0', "'limit: Value must be greater than 0'"],
        'a word as limit' => [fn (): string => '?limit=x', "'limit: Expected an Integer value got: x.'"],
        'an unknown page' => [fn (): string => '?page=junk', "'page: Invalid value for page token parameter.'"],
        'another filter' => [fn (): string => substr((string) strstr(thinEvents('?limit=1')['next_page_url'], '?'), 0).'&object_id=cus_x', "'page: Invalid query parameter filter provided.'"],
        'a parameter of v1' => [fn (): string => '?starting_after=evt_1', "'starting_after: Unknown field.'"],
    ]);

    it('knows no event of another kind', function () {
        customer();
        $id = $this->fake->lastEvent('customer.created')->decoded()->id;
        $error = thrownBy(fn () => stripe()->v2->core->events->retrieve($id));

        expect($error->getHttpStatus())->toBe(404)
            ->and($error->getJsonBody()['error'])->toBe(['code' => 'not_found', 'message' => "No such event: '{$id}'"]);
    });

    // https://docs.stripe.com/events/how-events-work#thin-events
    it('hands a thin event to the application', function () {
        $customer = customer();
        $signed = $this->fake->lastEvent('v1.customer.created')->signedWith('whsec_test');
        $body = json_decode($signed->payload, true);

        expect(array_keys($body))->toEqualCanonicalizing(['id', 'object', 'type', 'livemode', 'created', 'context', 'reason', 'related_object'])
            ->and($body['related_object']['id'])->toBe($customer)
            ->and(fn () => $this->fake->lastEvent('v1.customer.deleted'))->toThrow(StripeFakeException::class, 'no v1.customer.deleted event');
        StripeFake::finish();
    });
});

/** @param  callable(array<string, mixed>): bool  $isIt */
function firstThinEvent(callable $isIt): array
{
    return array_values(array_filter(thinEvents('?limit=100')['data'], $isIt))[0];
}

// https://docs.stripe.com/api/v2/core/event-destinations/object
describe('event destinations', function () {
    beforeEach(function () {
        if (! class_exists(EventDestinationService::class)) {
            $this->markTestSkipped('This stripe-php has no event destinations.');
        }
        $this->make = fn (array $more = [], array $options = []) => stripe()->v2->core->eventDestinations->create($more + [
            'name' => 'Orders', 'type' => 'webhook_endpoint', 'event_payload' => 'thin', 'enabled_events' => ['v1.customer.created'],
            'webhook_endpoint' => ['url' => 'https://example.com/webhooks'],
        ], $options);
    });

    it('shows the address and the secret only when they are asked for', function () {
        $made = ($this->make)(['include' => ['webhook_endpoint.signing_secret', 'webhook_endpoint.url'], 'metadata' => ['a' => '1']]);
        $read = stripe()->v2->core->eventDestinations->retrieve($made->id);

        expect($made->id)->toStartWith('ed_test_')
            ->and($made->object)->toBe('v2.core.event_destination')
            ->and($made->status)->toBe('enabled')
            ->and($made->description)->toBe('')
            ->and($made->metadata->toArray())->toBe(['a' => '1'])
            ->and($made->snapshot_api_version)->toBeNull()
            ->and($made->webhook_endpoint->url)->toBe('https://example.com/webhooks')
            ->and($made->webhook_endpoint->signing_secret)->toStartWith('whsec_')
            ->and($read->webhook_endpoint->url)->toBeNull()
            ->and($read->webhook_endpoint->signing_secret)->toBeNull()
            ->and(stripe()->v2->core->eventDestinations->retrieve($made->id, ['include' => ['webhook_endpoint.url']])->webhook_endpoint->url)->toBe('https://example.com/webhooks');
    });

    it('changes, lists and deletes them', function () {
        $id = ($this->make)(['metadata' => ['a' => '1', 'b' => '2']])->id;
        $other = ($this->make)()->id;
        $destinations = stripe()->v2->core->eventDestinations;
        $changed = $destinations->update($id, ['name' => 'Bills', 'metadata' => ['a' => '3']]);

        expect($changed->name)->toBe('Bills')
            ->and($changed->metadata->toArray())->toEqual(['a' => '3', 'b' => '2'])
            ->and($destinations->disable($id)->status)->toBe('disabled')
            ->and($destinations->retrieve($id)->status_details->disabled->reason)->toBe('user')
            ->and($destinations->enable($id)->status)->toBe('enabled')
            ->and($destinations->retrieve($id)->status_details)->toBeNull()
            ->and(array_column(iterator_to_array($destinations->all()->autoPagingIterator()), 'id'))->toBe([$other, $id])
            ->and($destinations->delete($id)->id)->toBe($id)
            ->and(thrownBy(fn () => $destinations->retrieve($id))->getJsonBody()['error']['message'])->toBe("No such event_destination: '{$id}'");
    });

    // https://docs.stripe.com/api/v2/core/events/event-types?query=v2.core.event_destination.ping
    it('sends an event when it is pinged', function () {
        customer();
        $id = ($this->make)()->id;
        $event = stripe()->v2->core->eventDestinations->ping($id);
        customer();

        expect($event->type)->toBe('v2.core.event_destination.ping')
            ->and($event->related_object->url)->toBe("/v2/core/event_destinations/{$id}")
            ->and(array_column(thinEvents()['data'], 'type'))->toBe(['v1.customer.created', 'v2.core.event_destination.ping', 'v1.customer.created'])
            ->and($this->fake->lastEvent('v2.core.event_destination.ping')->payload)->toContain($id);
    });

    // https://docs.stripe.com/api-v2-overview#idempotency Checked with accounts in Stripe test mode on 2026-12-29.
    it('makes one for one idempotency key, and shows it as it is now', function () {
        $options = ['idempotency_key' => 'once'];
        $id = ($this->make)([], $options)->id;
        stripe()->v2->core->eventDestinations->update($id, ['name' => 'Bills']);
        $again = ($this->make)([], $options);
        $error = thrownBy(fn () => ($this->make)(['name' => 'Other'], $options));

        expect($again->id)->toBe($id)
            ->and($again->name)->toBe('Bills')
            ->and($error->getHttpStatus())->toBe(409)
            ->and($error->getJsonBody()['error']['code'])->toBe('idempotency_error')
            ->and(stripe()->v2->core->eventDestinations->all()->data)->toHaveCount(1);
    });

    it('names what the fake does not support', function (array $more, string $message) {
        expect(fn () => ($this->make)($more))->toThrow(StripeFakeException::class, $message);
        StripeFake::finish();
    })->with([
        'Amazon' => [['type' => 'amazon_eventbridge'], 'the type amazon_eventbridge'],
        'no address' => [['webhook_endpoint' => ['url' => 'nowhere']], 'not a full address'],
        'a version for thin events' => [['snapshot_api_version' => '2026-12-16.endive'], 'snapshot_api_version for thin events'],
    ]);
});
