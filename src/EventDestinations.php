<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Where Stripe sends events. Only the local server delivers them, from the Outbox. In PHP a test takes an event with lastEvent().
 *
 * It follows the documentation. The error for an unknown ID was checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/event-destinations/object
 */
final readonly class EventDestinations implements Endpoints
{
    private const PATH = '/v2/core/event_destinations';

    private const KIND = 'v2.core.event_destination';

    public function __construct(private Library $library, private ThinEvents $events) {}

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
        $all = array_map(fn (Record $one): array => $this->shown($one, $given, $version), array_reverse($this->library->records(self::KIND, $request->account())));

        return TokenPage::of($all, $request, $given);
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->shown($this->find($id, $request), $given, $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/event-destinations/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        if ($given['type'] !== 'webhook_endpoint') {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the type '.(is_string($given['type']) ? $given['type'] : ''));
        }
        foreach (['amazon_eventbridge', 'azure_event_grid'] as $name) {
            if (isset($given[$name])) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }
        if (! isset($given['webhook_endpoint'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a webhook endpoint without its url');
        }
        // "For snapshot events only [...]; do not provide this for thin events."
        if (isset($given['snapshot_api_version']) && $given['event_payload'] === 'thin') {
            throw UnsupportedRequest::detail($request->method, $request->path, 'snapshot_api_version for thin events');
        }
        $this->ensureAddress($given, $request);
        $endpoint = is_array($given['webhook_endpoint']) ? $given['webhook_endpoint'] : [];
        $now = JsonInput::moment(Clock::now());
        $destination = new Record(self::KIND, Id::make('ed_test'), $request->account(), [
            ...array_diff_key($given, ['include' => 1]),
            'created' => $now,
            'description' => $given['description'] ?? '',
            'events_from' => $given['events_from'] ?? [$version->isBefore(ApiVersion::March2026) ? 'self' : '@self'],
            'metadata' => array_filter(is_array($given['metadata'] ?? null) ? $given['metadata'] : [], fn (mixed $value): bool => $value !== null),
            'snapshot_api_version' => $given['event_payload'] === 'snapshot' ? $given['snapshot_api_version'] ?? $version->value : null,
            'status' => $given['status'] ?? 'enabled',
            'status_details' => ($given['status'] ?? null) === 'disabled' ? ['disabled' => ['reason' => 'user']] : null,
            'updated' => $now,
            'webhook_endpoint' => ['signing_secret' => Id::make('whsec'), 'url' => $endpoint['url'] ?? null],
        ]);
        $this->library->add($destination);

        return new Response(200, $this->shown($destination, $given, $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/event-destinations/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}');
        $destination = $this->find($id, $request);
        $this->ensureAddress($given, $request);
        $new = array_diff_key($given, ['include' => 1, 'webhook_endpoint' => 1]);
        if (isset($new['metadata']) && is_array($new['metadata'])) {
            // https://docs.stripe.com/api-v2-overview "Remove a key-value pair by setting the value to null."
            $new['metadata'] = array_filter($new['metadata'] + $destination->map('metadata'), fn (mixed $value): bool => $value !== null);
        }
        // Null takes a value away: https://docs.stripe.com/api-v2-overview
        $new += array_intersect_key(['description' => '', 'metadata' => []], array_filter($request->params, fn (mixed $value): bool => $value === null));
        if (is_array($given['webhook_endpoint'] ?? null)) {
            $new['webhook_endpoint'] = $given['webhook_endpoint'] + $destination->map('webhook_endpoint');
        }
        $destination->values = ['updated' => JsonInput::moment(Clock::now())] + $new + $destination->values;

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
        $destination->values = [
            'status' => "{$what}d", 'status_details' => $what === 'disable' ? ['disabled' => ['reason' => 'user']] : null, 'updated' => JsonInput::moment(Clock::now()),
        ] + $destination->values;

        return new Response(200, $this->shown($destination, [], $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/events/event-types?query=v2.core.event_destination.ping */
    private function ping(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/ping');
        $destination = $this->find($id, $request);

        return new Response(200, $this->events->versioned($this->events->record(
            self::KIND.'.ping', ['id' => $destination->id, 'type' => self::KIND, 'url' => self::PATH."/{$destination->id}"], $request->account(),
        ), $version));
    }

    /** @param  array<string, mixed>  $given */
    private function ensureAddress(array $given, RecordedRequest $request): void
    {
        if (($given['enabled_events'] ?? null) === []) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'enabled_events without any event');
        }
        if (is_string($given['snapshot_api_version'] ?? null) && ApiVersion::tryFrom($given['snapshot_api_version']) === null && ! OlderVersions::has($given['snapshot_api_version'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the snapshot_api_version {$given['snapshot_api_version']}");
        }
        $url = is_array($given['webhook_endpoint'] ?? null) ? $given['webhook_endpoint']['url'] ?? null : null;
        if ($url !== null && (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#', $url) !== 1)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a webhook endpoint whose url is not a full address');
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
        $endpoint = $destination->map('webhook_endpoint');

        return ['webhook_endpoint' => [
            'signing_secret' => in_array('webhook_endpoint.signing_secret', $include, true) ? $endpoint['signing_secret'] ?? null : null,
            'url' => in_array('webhook_endpoint.url', $include, true) ? $endpoint['url'] ?? null : null,
        ]] + $destination->toArray($version);
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record(self::KIND, $id, $request->account()) ?? throw StripeError::notFound('event_destination', $id);
    }
}
