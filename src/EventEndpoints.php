<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The events that Stripe has sent, and the addresses that it sends them to. Only the local server delivers them, from the
 * Outbox. In PHP a test takes an event with lastEvent() and hands it to your application.
 *
 * Events were checked in Stripe test mode on 2026-12-28, and webhook endpoints on 2026-12-30. Stripe refuses an address on
 * your own computer, which the local server needs.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/events
 * @link https://docs.stripe.com/api/webhook_endpoints
 */
final readonly class EventEndpoints implements Endpoints
{
    private const ONLY_ONCE = 'issuing_authorization.request';

    public function __construct(private Library $library, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/events' => $this->list(...),
            'GET /v1/events/{id}' => $this->retrieve(...),
            ...(new Resource(
                $this->library, $this->events, 'webhook_endpoint', '/v1/webhook_endpoints', 'we', 'webhook_endpoint',
                create: $this->endpoint(...),
                update: fn (array $given, Record $endpoint, RecordedRequest $request): array => Input::merge(
                    ['status' => isset($given['disabled']) ? ($given['disabled'] === true ? 'disabled' : 'enabled') : $endpoint->text('status')] + $endpoint->values,
                    array_diff_key($this->withTypes($given, $request, $endpoint->id), ['disabled' => 1]),
                ),
                handled: ['connect', 'disabled'],
                called: 'webhook endpoint',
                shownOnce: 'secret',
            ))->routes(),
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function endpoint(array $given, RecordedRequest $request): array
    {
        $given = $this->withTypes($given, $request);
        $url = is_string($given['url'] ?? null) ? $given['url'] : '';
        if (filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#', $url) !== 1) {
            throw StripeError::rule('The url of a webhook endpoint has to be a full address, such as https://example.com/webhooks.', 'url', 'url_invalid');
        }

        $version = is_string($given['api_version'] ?? null) ? $given['api_version'] : null;
        if ($version !== null && ApiVersion::tryFrom($version) === null && ! OlderVersions::has($version)) {
            throw Exceptions\UnsupportedRequest::detail('POST', '/v1/webhook_endpoints', "the api_version {$version}, which is not one from ".OlderVersions::oldest().' to '.ApiVersion::newest()->value.',');
        }

        $secret = Id::make('whsec');

        // Stripe shows the secret once and never says whether an endpoint is for connected accounts. "delivery" is for the Outbox, and no answer has it.
        return [
            ...array_diff_key($given, ['connect' => 1]),
            'secret' => $secret,
            'status' => 'enabled',
            'delivery' => ['secret' => $secret, 'connect' => ($given['connect'] ?? null) === true],
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  string|null  $id  Of the endpoint that is being changed.
     * @return array<string, mixed>
     */
    private function withTypes(array $given, RecordedRequest $request, ?string $id = null): array
    {
        $types = is_array($given['enabled_events'] ?? null) ? $given['enabled_events'] : [];
        if (count($types) > 1 && in_array('*', $types, true)) {
            throw StripeError::rule("enabled_events takes no other types next to '*'.");
        }
        foreach (in_array(self::ONLY_ONCE, $types, true) ? $this->library->records('webhook_endpoint', $request->account()) : [] as $other) {
            if ($other->id !== $id && $other->text('status') === 'enabled' && in_array(self::ONLY_ONCE, $other->map('enabled_events'), true)) {
                throw StripeError::rule('Only one webhook endpoint can have '.self::ONLY_ONCE.', because Stripe waits for its answer.');
            }
        }

        return $given;
    }

    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'GET /v1/events');
        $types = is_array($given['types'] ?? null) ? $given['types'] : null;
        if ($types !== null && isset($given['type'])) {
            throw StripeError::rule('A list of events takes type or types, not both.');
        }
        foreach ($types ?? [] as $type) {
            if (is_string($type) && str_contains($type, '*')) {
                throw StripeError::rule("types takes the full names of events, not {$type}.");
            }
        }
        $isNoneWaiting = $this->library->records('webhook_endpoint', $request->account()) === []; // Then nothing is left to deliver. Checked in Stripe test mode on 2026-12-31.
        if (isset($given['delivery_success']) && ! $isNoneWaiting) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the delivery_success parameter, because the fake does not keep there how a delivery ended');
        }
        $all = [];
        foreach (array_reverse($this->events->sent) as $event) {
            if ($event->account === $request->account() && ! $event->isOnlyElsewhere()) {
                $shown = $event->decoded();
                $all[is_string($shown->id ?? null) ? $shown->id : ''] = $shown;
            }
        }
        $type = is_string($given['type'] ?? null) ? $given['type'] : null;

        return Page::inOrder(
            $all,
            fn (object $event): bool => ($given['delivery_success'] ?? true) === true && ($types === null || in_array($event->type ?? null, $types, true))
                && ($type === null || fnmatch($type, is_string($event->type ?? null) ? $event->type : ''))
                && Lists::isWithin($given['created'] ?? null, $event->created ?? null),
            fn (object $event): array => Library::named((array) $event),
            Parameters::ofPage($request),
            $request->path,
            fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'event', $id, $name),
        );
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET /v1/events/{id}');
        foreach ($this->events->sent as $event) {
            $shown = $event->decoded();
            if (($shown->id ?? null) === $id && $event->account === $request->account()) {
                return new Response(200, Library::named((array) $shown));
            }
        }

        throw StripeError::noSuch(404, 'event', $id, 'id');
    }
}
