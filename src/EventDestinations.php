<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Where Stripe sends events. Only the local server delivers them, from the Outbox. In PHP a test takes an event with lastEvent(), or what Amazon
 * EventBridge and Azure Event Grid get with eventDestination().
 *
 * Checked in Stripe test mode on 2026-12-30, where a webhook endpoint of /v1 is an event destination too. What Stripe answers about a working event
 * source at Amazon or topic at Azure follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/event-destinations/object
 */
final readonly class EventDestinations implements Deadlines, Endpoints
{
    private const PATH = '/v2/core/event_destinations';

    private const KIND = 'v2.core.event_destination';

    /** For webhook endpoints with snapshots, which are the same objects below /v1. */
    private const ENDPOINT = 'webhook_endpoint';

    private const AMAZON = 'amazon_eventbridge';

    private const AZURE = 'azure_event_grid';

    /** "If you don't associate it within this time frame, Amazon automatically deletes the pending event source", and Azure its topic. */
    private const WAITS = 7 * 24 * 60 * 60;

    public function __construct(private Library $library, private ThinEvents $events, private Events $snapshots) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => $this->list(...),
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
            'POST '.self::PATH.'/{id}/disable' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->turn($request, $version, $id, 'disable'),
            'POST '.self::PATH.'/{id}/enable' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->turn($request, $version, $id, 'enable'),
            'POST '.self::PATH.'/{id}/ping' => $this->ping(...),
        ];
    }

    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'GET '.self::PATH);
        $all = array_map(fn (Record $one): array => $this->shown($one, $given, $version), $this->all($request->account()));

        return TokenPage::of($all, $request, $given);
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->shown($this->find($id, $request), $given, $version));
    }

    /** @return array<string, Record> The newest first, by ID. */
    private function all(?string $account): array
    {
        $all = [...$this->library->records(self::KIND, $account), ...$this->library->records(self::ENDPOINT, $account)];
        uasort($all, fn (Record $one, Record $other): int => [$other->created, $other->madeAt] <=> [$one->created, $one->madeAt]);

        return $all;
    }

    /** @link https://docs.stripe.com/api/v2/core/event-destinations/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        $type = is_string($given['type'] ?? null) ? $given['type'] : '';
        $isThin = $given['event_payload'] === 'thin';
        $this->ensurePlace($given, $type);
        $from = $given['events_from'] ?? null;
        if ($from === []) {
            throw StripeError::belowV2(400, null, 'Parameter events_from, if provided, cannot be an empty list.', ['param' => 'events_from']);
        }
        foreach (is_array($from) ? $from : [] as $one) {
            if (is_string($one) && ! in_array($one, ['self', 'other_accounts', '@self', '@accounts', '@organization_members', '@organization_members/@accounts'], true)) {
                throw StripeError::invalidFields(['events_from' => "Invalid events_from value: Unknown events_from value: {$one}"]);
            }
        }
        $snapshots = is_string($given['snapshot_api_version'] ?? null) ? $given['snapshot_api_version'] : null;
        if ($isThin && $snapshots !== null) {
            throw StripeError::belowV2(400, null, "When event_payload is 'thin', you cannot provide a snapshot_api_version.", ['param' => 'snapshot_api_version']);
        }
        if ($snapshots !== null && ApiVersion::tryFrom($snapshots) === null && ! OlderVersions::has($snapshots)) {
            throw StripeError::belowV2(400, null, "Invalid snapshot API version {$snapshots}. All API versions are available at https://docs.stripe.com/upgrades.");
        }
        $this->ensureEvents($given, $isThin);
        $given['enabled_events'] = array_values(array_unique(Tree::words($given, 'enabled_events')));
        $given['events_from'] = $from ?? [$version->isBefore(ApiVersion::March2026) ? 'self' : '@self'];
        $given['metadata'] = array_filter(Tree::map($given, 'metadata'), fn (mixed $value): bool => $value !== null);
        $given['description'] ??= '';
        $destination = $type === 'webhook_endpoint' && ! $isThin ? $this->endpoint($given, $request->account()) : $this->destination($given, $type, $request->account());

        return new Response(200, $this->shown($destination, $given, $version));
    }

    /** @param  array<string, mixed>  $given */
    private function endpoint(array $given, ?string $account): Record
    {
        $secret = Id::make('whsec');

        return $this->library->add(new Record(self::ENDPOINT, Id::make('we'), $account, [
            'api_version' => $given['snapshot_api_version'] ?? null, 'description' => $given['description'] === '' ? null : $given['description'], 'enabled_events' => $given['enabled_events'],
            'metadata' => $given['metadata'], 'status' => $given['status'] ?? 'enabled', 'url' => Tree::get($given, 'webhook_endpoint.url'),
            // No answer has "delivery". Below /v1 there is no name.
            'delivery' => ['secret' => $secret, 'connect' => ! in_array('@self', Tree::words($given, 'events_from'), true) && ! in_array('self', Tree::words($given, 'events_from'), true), 'from' => $given['events_from'], 'name' => $given['name'], 'updated' => Clock::now()],
        ]));
    }

    /** @param  array<string, mixed>  $given */
    private function destination(array $given, string $type, ?string $account): Record
    {
        $id = Id::make('ed_test');
        $now = JsonInput::moment(Clock::now());
        $name = str_replace('_test', '', $id);
        $amazon = Tree::map($given, self::AMAZON);
        $region = is_string($amazon['aws_region'] ?? null) ? $amazon['aws_region'] : '';
        $destination = new Record(self::KIND, $id, $account, [
            ...array_diff_key($given, ['include' => 1]),
            'created' => $now,
            'snapshot_api_version' => $given['snapshot_api_version'] ?? null,
            'status' => $given['status'] ?? 'enabled',
            'status_details' => ($given['status'] ?? null) === 'disabled' ? ['disabled' => ['reason' => 'user']] : null,
            'updated' => $now,
            self::AMAZON => $type === self::AMAZON ? [
                'aws_account_id' => $amazon['aws_account_id'] ?? null, 'aws_event_source_arn' => "arn:aws:events:{$region}::event-source/aws.partner/stripe.com/{$name}", 'aws_event_source_status' => 'pending',
            ] : null,
            self::AZURE => $type === self::AZURE ? Tree::map($given, self::AZURE) + ['azure_partner_topic_name' => $name, 'azure_partner_topic_status' => 'never_activated'] : null,
            'webhook_endpoint' => $type === 'webhook_endpoint' ? ['signing_secret' => Id::make('whsec'), 'url' => Tree::get($given, 'webhook_endpoint.url')] : null,
            'delivery' => ['region' => $region, 'times' => []],
        ]);

        return $this->library->add($destination);
    }

    /** @link https://docs.stripe.com/api/v2/core/event-destinations/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}');
        $destination = $this->find($id, $request);
        $isEndpoint = $destination->kind === self::ENDPOINT;
        $url = Tree::get($given, 'webhook_endpoint.url');
        if ($url !== null) {
            $this->ensureAddress($url);
        }
        $this->ensureEvents($given, ! $isEndpoint && $destination->text('event_payload') === 'thin');
        $new = array_diff_key($given, ['include' => 1, 'webhook_endpoint' => 1, 'name' => 1]);
        if (isset($new['metadata']) && is_array($new['metadata'])) {
            // https://docs.stripe.com/api-v2-overview "Remove a key-value pair by setting the value to null."
            $new['metadata'] = array_filter($new['metadata'] + $destination->map('metadata'), fn (mixed $value): bool => $value !== null);
        }
        // Null takes a value away: https://docs.stripe.com/api-v2-overview
        $new += array_intersect_key(['description' => $isEndpoint ? null : '', 'metadata' => []], array_filter($request->params, fn (mixed $value): bool => $value === null));
        if ($isEndpoint) {
            $new += ($url === null ? [] : ['url' => $url]) + ['delivery' => (isset($given['name']) ? ['name' => $given['name']] : []) + ['updated' => Clock::now()] + $destination->map('delivery')];
        } else {
            $new += (isset($given['name']) ? ['name' => $given['name']] : []) + ['updated' => JsonInput::moment(Clock::now())] + ($url === null ? [] : ['webhook_endpoint' => ['url' => $url] + $destination->map('webhook_endpoint')]);
        }
        $destination->values = $new + $destination->values;
        if (! $isEndpoint) {
            $this->keepTimes($destination);
        }

        return new Response(200, $this->shown($destination, $given, $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/event-destinations/delete */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $this->library->forget($this->find($id, $request));

        return new Response(200, ['id' => $id, 'object' => self::KIND, 'deleted' => true]);
    }

    private function turn(RecordedRequest $request, ApiVersion $version, string $id, string $what): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH."/{id}/{$what}");
        $destination = $this->find($id, $request);
        if ($what === 'enable' && $this->sourceOf($destination) === 'deleted') {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'an event destination whose event source or topic is gone. Create a new one, as Stripe asks');
        }
        $this->become($destination, "{$what}d", 'user');

        return new Response(200, $this->shown($destination, [], $version));
    }

    private function become(Record $destination, string $status, string $reason): void
    {
        if ($destination->kind === self::ENDPOINT) {
            $destination->values = ['status' => $status, 'delivery' => ['updated' => Clock::now()] + $destination->map('delivery')] + $destination->values;

            return;
        }
        $destination->values = [
            'status' => $status, 'status_details' => $status === 'disabled' ? ['disabled' => ['reason' => $reason]] : null, 'updated' => JsonInput::moment(Clock::now()),
        ] + $destination->values;
        $this->keepTimes($destination);
    }

    /** @link https://docs.stripe.com/api/v2/core/events/event-types?query=v2.core.event_destination.ping */
    private function ping(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/ping');
        $destination = $this->find($id, $request);
        if ($destination->kind === self::ENDPOINT || $destination->text('event_payload') !== 'thin') {
            throw StripeError::belowV2(400, null, "The ping event is only usable when event_payload is set to 'thin'.");
        }

        return new Response(200, $this->events->versioned($this->events->record(
            self::KIND.'.ping', ['id' => $destination->id, 'type' => 'event_destination', 'url' => self::PATH."/{$destination->id}"], $request->account(), hasData: false,
        ), $version));
    }

    /** @param  array<string, mixed>  $given */
    private function ensurePlace(array $given, string $type): void
    {
        $places = array_filter(['webhook_endpoint', self::AMAZON, self::AZURE], fn (string $name): bool => isset($given[$name]));
        if (count($places) > 1) {
            throw StripeError::invalidFields([reset($places) => 'Field shares exclusivity with other fields that were already supplied. Those fields include: webhook_endpoint, amazon_eventbridge, reverse_api, azure_event_grid.']);
        }
        if (! isset($given[$type])) {
            throw StripeError::belowV2(400, null, "The {$type} property is required when creating an event destination with the {$type} type.", ['event_destination_type' => $type, 'field' => $type]);
        }
        $place = Tree::map($given, $type);
        [$account, $region] = [$place['aws_account_id'] ?? '', $place['aws_region'] ?? ''];
        if ($type === self::AMAZON && is_string($account) && preg_match('/^\d{12}$/D', $account) !== 1) {
            throw StripeError::belowV2(400, null, "Invalid AWS account ID: {$account}.");
        }
        if ($type === self::AMAZON && is_string($region) && preg_match('/^[a-z]{2}(-gov)?-[a-z]+-\d$/D', $region) !== 1) {
            throw StripeError::belowV2(400, null, "The AWS region {$region} is invalid or not supported.");
        }
        $subscription = $place['azure_subscription_id'] ?? '';
        if ($type === self::AZURE && is_string($subscription) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $subscription) !== 1) {
            throw StripeError::belowV2(400, null, "Invalid Azure subscription ID: {$subscription}.");
        }
        if ($type === 'webhook_endpoint') {
            $this->ensureAddress($place['url'] ?? null);
        }
    }

    /** Stripe also refuses an address on your own computer, which the local server needs. */
    private function ensureAddress(mixed $url): void
    {
        $url = is_string($url) ? $url : '';
        if (preg_match('#^https?://#', $url) !== 1) {
            throw StripeError::belowV2(400, null, "Invalid URL scheme: {$url}. URLs must begin with 'https://'.");
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw StripeError::belowV2(400, null, "Invalid URL: {$url}.");
        }
    }

    /** @param  array<string, mixed>  $given */
    private function ensureEvents(array $given, bool $isThin): void
    {
        if (! isset($given['enabled_events'])) {
            return;
        }
        $types = Tree::words($given, 'enabled_events');
        if ($types === []) {
            throw StripeError::invalidFields(['enabled_events' => 'Field must not be empty']);
        }
        /** @var array{snapshot: list<string>, thin: list<string>} $all */
        $all = require __DIR__.'/event-types.php';
        $unknown = array_values(array_diff($types, $all['snapshot'], $all['thin']));
        if ($unknown !== []) {
            // Stripe does not name them for snapshots.
            $named = $isThin ? $unknown : [];
            throw StripeError::belowV2(400, null, 'You passed invalid Event type(s) in the `enabled_events` parameter: `'.implode('`, `', $named).'`. You need to remove these values for this request to work.', ['event_type' => $named]);
        }
        $others = array_values(array_diff($types, $all[$isThin ? 'thin' : 'snapshot']));
        if ($others !== []) {
            // Stripe says it this way around for both.
            throw StripeError::belowV2(400, null, "Enabled events list contains 'thin' event types when event_payload is 'snapshot'.", ['event_type' => $others, 'other_payload' => 'thin', 'selected_payload' => 'snapshot']);
        }
    }

    /**
     * The address and the secret are only there when "include" asks for them.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function shown(Record $destination, array $given, ApiVersion $version): array
    {
        $include = is_array($given['include'] ?? null) ? $given['include'] : [];
        if ($destination->kind === self::ENDPOINT) {
            $kept = $destination->map('delivery');
            $isOff = $destination->text('status') === 'disabled';
            $updated = $kept['updated'] ?? null;
            $endpoint = ['signing_secret' => $kept['secret'] ?? null, 'url' => $destination->text('url')];
            $destination = new Record(self::KIND, $destination->id, $destination->account, [
                'created' => JsonInput::moment($destination->created), 'description' => $destination->text('description') ?? '', 'enabled_events' => $destination->map('enabled_events'), 'event_payload' => 'snapshot',
                'events_from' => $kept['from'] ?? [($kept['connect'] ?? false) === true ? '@accounts' : '@self'], 'metadata' => $destination->map('metadata'), 'name' => $kept['name'] ?? '',
                'snapshot_api_version' => $destination->text('api_version'), 'status' => $destination->text('status'), 'status_details' => $isOff ? ['disabled' => ['reason' => 'user']] : null,
                'type' => 'webhook_endpoint', 'updated' => JsonInput::moment(is_int($updated) ? $updated : $destination->created),
            ]);
        } else {
            $endpoint = $destination->map('webhook_endpoint');
        }

        return ['webhook_endpoint' => $endpoint === [] ? null : [
            'signing_secret' => in_array('webhook_endpoint.signing_secret', $include, true) ? $endpoint['signing_secret'] ?? null : null,
            'url' => in_array('webhook_endpoint.url', $include, true) ? $endpoint['url'] ?? null : null,
        ]] + $destination->toArray($version);
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record(self::KIND, $id, $request->account()) ?? $this->library->record(self::ENDPOINT, $id, $request->account()) ?? throw StripeError::notFound('event_destination', $id);
    }

    /** The one at Amazon or Azure that a test names. */
    public function named(string $id): Record
    {
        $found = $this->library->onAnyAccount(self::KIND, $id) ?? $this->library->onAnyAccount(self::ENDPOINT, $id) ?? throw new StripeFakeException("There is no event destination {$id}.");
        if ($this->sourceOf($found) === null) {
            throw new StripeFakeException("The event destination {$id} is a webhook endpoint. This is for those at Amazon EventBridge and Azure Event Grid. Take the event with lastEvent() and hand it to your application.");
        }

        return $found;
    }

    /** What Amazon or Azure says about the event source or topic, or null for a webhook endpoint. */
    private function sourceOf(Record $destination): ?string
    {
        $status = $destination->map(self::AMAZON)['aws_event_source_status'] ?? $destination->map(self::AZURE)['azure_partner_topic_status'] ?? null;

        return is_string($status) ? $status : null;
    }

    private function turnSource(Record $destination, bool $isThere): void
    {
        $isAmazon = $destination->map(self::AMAZON) !== [];
        $new = $isAmazon ? ['aws_event_source_status' => $isThere ? 'active' : 'deleted'] : ['azure_partner_topic_status' => $isThere ? 'activated' : 'deleted'];
        $place = $isAmazon ? self::AMAZON : self::AZURE;
        $destination->values = [$place => $new + $destination->map($place)] + $destination->values;
        $isThere ? $this->keepTimes($destination) : $this->become($destination, 'disabled', $isAmazon ? 'no_aws_event_source_exists' : 'no_azure_partner_topic_exists');
    }

    /** Somebody associates the event source with an event bus, or activates the topic. */
    public function connect(Record $destination): void
    {
        if (! in_array($this->sourceOf($destination), ['pending', 'never_activated'], true)) {
            throw new StripeFakeException("The event destination {$destination->id} is {$this->sourceOf($destination)}, and only a new one can be connected.");
        }
        $this->turnSource($destination, true);
    }

    /** Somebody deletes the event source or the topic. */
    public function disconnect(Record $destination): void
    {
        if ($this->sourceOf($destination) === 'deleted') {
            throw new StripeFakeException("The event destination {$destination->id} has lost its event source or topic already.");
        }
        $this->turnSource($destination, false);
    }

    /** @return list<array{int, Closure(): mixed}> */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->library->everywhere(self::KIND) as $destination) {
            if (in_array($this->sourceOf($destination), ['pending', 'never_activated'], true)) {
                $all[] = [$destination->created + self::WAITS, fn () => $this->turnSource($destination, false)];
            }
        }

        return $all;
    }

    /** Notes which events a cloud gets: those from when it is connected and enabled until it no longer is. */
    private function keepTimes(Record $destination): void
    {
        $kept = $destination->map('delivery');
        $times = is_array($kept['times'] ?? null) ? array_values($kept['times']) : [];
        $isOpen = $destination->text('status') === 'enabled' && in_array($this->sourceOf($destination), ['active', 'activated'], true);
        $now = [count($this->snapshots->sent), $this->events->count()];
        $wanted = is_array($kept['wanted'] ?? null) ? array_values($kept['wanted']) : [];
        $wants = array_intersect_key($destination->values, ['enabled_events' => 1, 'events_from' => 1]);
        if (count($times) % 2 === ($isOpen ? 0 : 1)) {
            $times[] = $now;
        } elseif ($isOpen && end($wanted) !== $wants) {
            array_push($times, $now, $now); // What it asked for before stays as it was.
        }
        if ($isOpen) {
            $wanted[intdiv(count($times) - 1, 2)] = $wants;
        }
        $destination->values = ['delivery' => ['times' => $times, 'wanted' => $wanted] + $kept] + $destination->values;
    }

    /**
     * What a cloud has got, in its own envelope.
     *
     * @return list<array<string, mixed>>
     */
    public function received(Record $destination, Outbox $outbox): array
    {
        $kept = $destination->map('delivery');
        /** @var list<array{int, int}> $times */
        $times = is_array($kept['times'] ?? null) ? $kept['times'] : [];
        $events = [];
        /** @var list<array<string, mixed>> $wanted */
        $wanted = is_array($kept['wanted'] ?? null) ? $kept['wanted'] : [];
        foreach (array_chunk($times, 2) as $place => $time) {
            $then = clone $destination;
            $then->values = $wanted[$place] + $then->values;
            array_push($events, ...$outbox->between($then, $time[0], $time[1] ?? [count($this->snapshots->sent), $this->events->count()]));
        }

        return array_map(fn (WebhookEvent $event): array => $this->wrapped($destination, $event), $events);
    }

    /** @return array<string, mixed> */
    private function wrapped(Record $destination, WebhookEvent $event): array
    {
        $shown = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
        $created = is_array($shown) ? $shown['created'] ?? null : null;
        $moment = gmdate('Y-m-d\TH:i:s\Z', is_int($created) ? $created : (int) strtotime(is_string($created) ? $created : 'now'));
        // The same for the same event, as it is one delivery.
        $number = implode('-', sscanf(md5("{$destination->id} {$event->payload}"), '%8s%4s%4s%4s%12s') ?? []);
        $amazon = $destination->map(self::AMAZON);
        if ($amazon === []) {
            return [
                'specversion' => '1.0', 'type' => $event->type, 'source' => "/providers/stripe/{$destination->id}", 'id' => $number, 'time' => $moment, 'subject' => null,
                'dataContentType' => 'application/cloudevents+json', 'data' => $shown,
            ];
        }
        $source = is_string($amazon['aws_event_source_arn'] ?? null) ? $amazon['aws_event_source_arn'] : '';

        return [
            'version' => '0', 'id' => $number, 'detail-type' => $event->type, 'source' => substr($source, (int) strpos($source, 'aws.partner/')), 'account' => $amazon['aws_account_id'] ?? null,
            'time' => $moment, 'region' => $destination->map('delivery')['region'] ?? null, 'resources' => [$source], 'detail' => $shown,
        ];
    }
}
