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
        $customer = customer();
        stripe()->customers->update($customer, ['name' => 'Sam']);
        stripe()->customers->delete($customer);
        $all = iterator_to_array(stripe()->v2->core->events->all(['object_id' => $customer, 'limit' => 1])->autoPagingIterator(), false);

        expect(array_map(fn (object $event): string => $event->type, $all))->toBe(['v1.customer.deleted', 'v1.customer.updated', 'v1.customer.created'])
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
            ->and($error->getJsonBody()['error'])->toMatchArray(['code' => 'not_found', 'message' => "No such event: '{$id}'"])
            ->and($error->getJsonBody()['error']['request_log_url'])->toEndWith('/test/logs/'.$error->getRequestId());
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

// https://docs.stripe.com/api/v2/core/event-destinations/object
describe('event destinations', function () {
    beforeEach(function () {
        if (! class_exists(EventDestinationService::class)) {
            $this->markTestSkipped('This stripe-php has no event destinations.');
        }
        $this->make = fn (array $more = [], array $options = []) => stripe()->v2->core->eventDestinations->create($more + [
            'name' => 'Orders', 'type' => 'webhook_endpoint', 'event_payload' => 'thin', 'enabled_events' => ['v1.customer.created'],
            // Older releases send an empty text for null.
            ...(($more['type'] ?? 'webhook_endpoint') === 'webhook_endpoint' ? ['webhook_endpoint' => ['url' => 'https://example.com/webhooks']] : []),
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

    // Checked in Stripe test mode on 2026-12-30.
    it('refuses what Stripe refuses', function (array $more, string $message) {
        expect(errorBelowV2(fn () => ($this->make)($more))[2])->toBe($message);
    })->with([
        'no place' => [['type' => 'amazon_eventbridge'], 'The amazon_eventbridge property is required when creating an event destination with the amazon_eventbridge type.'],
        'no address' => [['webhook_endpoint' => ['url' => 'nowhere']], "Invalid URL scheme: nowhere. URLs must begin with 'https://'."],
        'a version for thin events' => [['snapshot_api_version' => '2026-12-16.endive'], "When event_payload is 'thin', you cannot provide a snapshot_api_version."],
        'an unknown version' => [['event_payload' => 'snapshot', 'enabled_events' => ['customer.created'], 'snapshot_api_version' => '2020-01-01'], 'Invalid snapshot API version 2020-01-01. All API versions are available at https://docs.stripe.com/upgrades.'],
        'no events' => [['enabled_events' => []], "Some fields in the request were invalid: 'enabled_events: Field must not be empty'"],
        'an unknown event' => [['enabled_events' => ['v1.nope', 'v1.customer.created']], 'You passed invalid Event type(s) in the `enabled_events` parameter: `v1.nope`. You need to remove these values for this request to work.'],
        'every event' => [['event_payload' => 'snapshot', 'enabled_events' => ['*']], 'You passed invalid Event type(s) in the `enabled_events` parameter: ``. You need to remove these values for this request to work.'],
        'the other kind of event' => [['enabled_events' => ['customer.created']], "Enabled events list contains 'thin' event types when event_payload is 'snapshot'."],
        'two places' => [['amazon_eventbridge' => ['aws_account_id' => '12', 'aws_region' => 'us-east-1']], "Some fields in the request were invalid: 'webhook_endpoint: Field shares exclusivity with other fields that were already supplied. Those fields include: webhook_endpoint, amazon_eventbridge, reverse_api, azure_event_grid.'"],
        'a bad account at Amazon' => [['type' => 'amazon_eventbridge', 'amazon_eventbridge' => ['aws_account_id' => '12', 'aws_region' => 'us-east-1']], 'Invalid AWS account ID: 12.'],
        'a bad region at Amazon' => [['type' => 'amazon_eventbridge', 'amazon_eventbridge' => ['aws_account_id' => '000000000000', 'aws_region' => 'mars-1']], 'The AWS region mars-1 is invalid or not supported.'],
        'no source' => [['events_from' => []], 'Parameter events_from, if provided, cannot be an empty list.'],
    ]);

    // Checked in Stripe test mode on 2026-12-30.
    it('is a webhook endpoint of /v1 when it takes snapshots', function () {
        $destinations = stripe()->v2->core->eventDestinations;
        $id = ($this->make)(['event_payload' => 'snapshot', 'enabled_events' => ['customer.created', 'customer.created'], 'description' => 'Mine'])->id;
        $endpoint = stripe()->webhookEndpoints->retrieve($id);
        $other = stripe()->webhookEndpoints->create(['url' => 'https://example.com/v1', 'enabled_events' => ['*']])->id;

        expect($id)->toStartWith('we_')
            ->and($endpoint->url)->toBe('https://example.com/webhooks')
            ->and($endpoint->description)->toBe('Mine')
            ->and($endpoint->enabled_events)->toBe(['customer.created'])
            ->and($endpoint->api_version)->toBeNull()
            ->and($destinations->retrieve($other)->enabled_events)->toBe(['*'])
            ->and($destinations->retrieve($other)->name)->toBe('')
            ->and(array_column($destinations->all()->data, 'id'))->toEqualCanonicalizing([$id, $other])
            ->and($destinations->update($id, ['name' => 'Bills'])->name)->toBe('Bills')
            ->and($destinations->disable($id)->status_details->disabled->reason)->toBe('user')
            ->and(stripe()->webhookEndpoints->retrieve($id)->status)->toBe('disabled')
            ->and(thrownBy(fn () => $destinations->ping($id))->getJsonBody()['error']['message'])->toBe("The ping event is only usable when event_payload is set to 'thin'.");

        stripe()->webhookEndpoints->delete($id);
        expect(thrownBy(fn () => $destinations->retrieve($id))->getHttpStatus())->toBe(404);
    });

    // https://docs.stripe.com/event-destinations/eventbridge
    it('hands events to Amazon EventBridge once the event source is connected', function () {
        $id = ($this->make)(['type' => 'amazon_eventbridge', 'event_payload' => 'snapshot', 'enabled_events' => ['customer.created'], 'amazon_eventbridge' => ['aws_account_id' => '012345678910', 'aws_region' => 'us-east-1']])->id;
        $source = 'aws.partner/stripe.com/'.str_replace('_test', '', $id);
        customer();
        $this->fake->eventDestination($id)->connects();
        $customer = customer();
        stripe()->products->create(['name' => 'Pro']);
        $read = stripe()->v2->core->eventDestinations->retrieve($id);
        stripe()->v2->core->eventDestinations->disable($id);
        customer();
        stripe()->v2->core->eventDestinations->enable($id);
        $last = customer();
        $got = $this->fake->eventDestination($id)->received();

        expect($read->webhook_endpoint)->toBeNull()
            ->and($read->amazon_eventbridge->toArray())->toBe(['aws_account_id' => '012345678910', 'aws_event_source_arn' => "arn:aws:events:us-east-1::event-source/{$source}", 'aws_event_source_status' => 'active'])
            ->and(array_column(array_column(array_column(array_column($got, 'detail'), 'data'), 'object'), 'id'))->toBe([$customer, $last])
            ->and($got[0])->toMatchArray(['version' => '0', 'detail-type' => 'customer.created', 'source' => $source, 'account' => '012345678910', 'region' => 'us-east-1', 'resources' => ["arn:aws:events:us-east-1::event-source/{$source}"]])
            ->and($got[0]['time'])->toBe(gmdate('Y-m-d\TH:i:s\Z', $got[0]['detail']['created']));
    });

    it('keeps what a cloud has got when it asks for other events later', function () {
        $id = ($this->make)(['type' => 'amazon_eventbridge', 'event_payload' => 'snapshot', 'enabled_events' => ['customer.created'], 'amazon_eventbridge' => ['aws_account_id' => '012345678910', 'aws_region' => 'us-east-1']])->id;
        $this->fake->eventDestination($id)->connects();
        customer();
        stripe()->products->create(['name' => 'Pro']);
        stripe()->v2->core->eventDestinations->update($id, ['enabled_events' => ['product.created']]);
        customer();
        stripe()->products->create(['name' => 'Pro']);

        expect(array_column($this->fake->eventDestination($id)->received(), 'detail-type'))->toBe(['customer.created', 'product.created']);
    });

    // https://docs.stripe.com/event-destinations/eventgrid
    it('hands events to Azure Event Grid once the topic is activated', function () {
        onlySince('2026-04-22');
        $id = ($this->make)(['type' => 'azure_event_grid', 'azure_event_grid' => ['azure_subscription_id' => '12345678-90ab-cdef-1234-567890abcdef', 'azure_resource_group_name' => 'shop', 'azure_region' => 'eastus']])->id;
        $made = stripe()->v2->core->eventDestinations->retrieve($id)->azure_event_grid->toArray();
        $this->fake->eventDestination($id)->connects();
        $customer = customer();
        stripe()->v2->core->eventDestinations->ping($id);
        $got = $this->fake->eventDestination($id)->received();

        expect($made)->toMatchArray(['azure_partner_topic_name' => str_replace('_test', '', $id), 'azure_partner_topic_status' => 'never_activated', 'azure_region' => 'eastus'])
            ->and(array_column($got, 'type'))->toBe(['v1.customer.created', 'v2.core.event_destination.ping'])
            ->and($got[0]['data']['related_object']['id'])->toBe($customer)
            ->and($got[0])->toMatchArray(['specversion' => '1.0', 'source' => "/providers/stripe/{$id}", 'subject' => null]);
    });

    it('is disabled when nobody connects it within 7 days, or its event source goes', function () {
        $make = fn (): string => ($this->make)(['type' => 'amazon_eventbridge', 'amazon_eventbridge' => ['aws_account_id' => '012345678910', 'aws_region' => 'us-east-1']])->id;
        [$forgotten, $connected] = [$make(), $make()];
        $this->fake->eventDestination($connected)->connects();
        $this->fake->timePasses('8 days');
        $gone = stripe()->v2->core->eventDestinations->retrieve($forgotten);

        expect($gone->status)->toBe('disabled')
            ->and($gone->status_details->disabled->reason)->toBe('no_aws_event_source_exists')
            ->and($gone->amazon_eventbridge->aws_event_source_status)->toBe('deleted')
            ->and(stripe()->v2->core->eventDestinations->retrieve($connected)->status)->toBe('enabled')
            ->and(fn () => $this->fake->eventDestination($forgotten)->connects())->toThrow(StripeFakeException::class, 'only a new one can be connected')
            ->and(fn () => $this->fake->eventDestination(($this->make)()->id)->connects())->toThrow(StripeFakeException::class, 'is a webhook endpoint');

        $this->fake->eventDestination($connected)->disconnects();
        expect(stripe()->v2->core->eventDestinations->retrieve($connected)->status)->toBe('disabled');
    });
});
