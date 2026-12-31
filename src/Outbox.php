<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Decides which events go to which webhook endpoint or event destination. The server delivers them.
 *
 * It follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/webhooks
 * @link https://docs.stripe.com/connect/webhooks
 */
final class Outbox
{
    /** How many events were looked at. */
    private int $seen = 0;

    /** How many of those that only /v2 has were looked at. */
    private int $seenThin = 0;

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly ThinEvents $thinEvents) {}

    /** How many events there were. */
    public function count(): int
    {
        return count(array_filter($this->events->sent, fn (WebhookEvent $event): bool => ! $event->isOnlyElsewhere()));
    }

    /**
     * What has to be delivered since the last time.
     *
     * @param  array<string, string>  $forwards  Addresses that get every event, with the secret to sign with.
     * @return list<array{event: WebhookEvent, url: string, secret: string, endpoint: string|null}>
     */
    public function take(array $forwards): array
    {
        $endpoints = array_filter($this->library->everywhere('webhook_endpoint'), self::isEnabled(...));
        $destinations = array_filter($this->library->everywhere('v2.core.event_destination'), fn (Record $destination): bool => self::isEnabled($destination) && $destination->text('type') === 'webhook_endpoint');
        $takesThin = fn (Record $destination): bool => $destination->text('event_payload') === 'thin';
        $new = array_slice($this->events->sent, $this->seen);
        $thin = array_filter($destinations, $takesThin) === [] ? [] : $this->thinEvents->since($this->seen, $this->seenThin);
        [$this->seen, $this->seenThin] = [count($this->events->sent), $this->thinEvents->count()];

        $due = [];
        foreach ($new as $event) {
            foreach ($event->isOnlyElsewhere() ? [] : $forwards as $url => $secret) {
                $due[] = ['event' => $event, 'url' => $url, 'secret' => $secret, 'endpoint' => null];
            }
            foreach ($endpoints as $endpoint) {
                $from = $endpoint->map('delivery')['from'] ?? [($endpoint->map('delivery')['connect'] ?? false) === true ? '@accounts' : '@self'];
                if (self::wants($endpoint, $event, $endpoint->text('api_version')) && ! self::isLater($event, $endpoint->text('api_version')) && self::isFrom(is_array($from) ? $from : [], $endpoint, $event)) {
                    $due[] = self::to($endpoint, $event->in($endpoint->text('api_version')), $endpoint->text('url'), $endpoint->map('delivery')['secret'] ?? null);
                }
            }
        }
        foreach ($destinations as $destination) {
            foreach ($takesThin($destination) ? $thin : $new as $event) {
                if (self::isFor($destination, $event)) {
                    $endpoint = $destination->map('webhook_endpoint');
                    $due[] = self::to($destination, $takesThin($destination) ? $event : $event->in($destination->text('snapshot_api_version')), $endpoint['url'] ?? null, $endpoint['signing_secret'] ?? null);
                }
            }
        }

        return $due;
    }

    private static function isFor(Record $destination, WebhookEvent $event): bool
    {
        $version = $destination->text('snapshot_api_version');

        return $event->type === 'v2.core.event_destination.ping'
            ? self::isAbout($destination, $event)
            : self::wants($destination, $event, $version) && ! self::isLater($event, $version) && self::isFrom($destination->map('events_from'), $destination, $event);
    }

    /**
     * What a destination gets of the events between two moments. Each is how many events there were by then, and how many that only /v2 has.
     *
     * @param  array{int, int}  $start
     * @param  array{int, int}  $end
     * @return list<WebhookEvent>
     */
    public function between(Record $destination, array $start, array $end): array
    {
        $isThin = $destination->text('event_payload') === 'thin';
        $events = $isThin ? $this->thinEvents->since(...$start) : array_slice($this->events->sent, $start[0]);
        $events = array_slice($events, 0, count($events) - ($isThin ? count($this->thinEvents->since(...$end)) : count($this->events->sent) - $end[0]));
        $version = $destination->text('snapshot_api_version');

        return array_map(fn (WebhookEvent $event): WebhookEvent => $isThin ? $event : $event->in($version), array_values(array_filter($events, fn (WebhookEvent $event): bool => self::isFor($destination, $event))));
    }

    /** @return list<ApiVersion> In which versions events are delivered. An older one goes back from the first of these. */
    public function versions(): array
    {
        $versions = [];
        foreach ($this->names() as $name) {
            $version = ApiVersion::tryFrom($name) ?? (OlderVersions::has($name) ? ApiVersion::August2023 : null);
            if ($version !== null) {
                $versions[$version->value] = $version;
            }
        }

        return array_values($versions);
    }

    /** @return list<string> Those from before the ones that stripe-php asks for. */
    public function olderVersions(): array
    {
        return array_values(array_filter($this->names(), OlderVersions::has(...)));
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = [];
        foreach ([...$this->library->everywhere('webhook_endpoint'), ...$this->library->everywhere('v2.core.event_destination')] as $endpoint) {
            if (self::isEnabled($endpoint)) {
                $names[] = $endpoint->text('api_version') ?? $endpoint->text('snapshot_api_version') ?? '';
            }
        }

        return array_values(array_unique($names));
    }

    /** Whether an endpoint with this API version gets no such event: https://docs.stripe.com/changelog/acacia/2024-10-28/refund-webhook-update */
    private static function isLater(WebhookEvent $event, ?string $version): bool
    {
        return str_starts_with($event->type, 'refund.') && ($version === null ? $event->isOnlyElsewhere() : $version < ApiVersion::October2024->value);
    }

    /** "If your destination has been disabled or deleted when we attempt a retry, we prevent future retries of that event." */
    public function stillTakes(string $endpoint): bool
    {
        $found = $this->library->onAnyAccount('webhook_endpoint', $endpoint) ?? $this->library->onAnyAccount('v2.core.event_destination', $endpoint);

        return $found !== null && self::isEnabled($found);
    }

    private static function isEnabled(Record $endpoint): bool
    {
        return $endpoint->text('status') === 'enabled';
    }

    private static function wants(Record $endpoint, WebhookEvent $event, ?string $version): bool
    {
        return self::hasOne($endpoint->map('enabled_events'), '*', $event->type) || in_array(OlderVersions::typeOf($event->type, $version), $endpoint->map('enabled_events'), true);
    }

    private static function isAbout(Record $destination, WebhookEvent $event): bool
    {
        $related = $event->decoded()->related_object ?? null;

        return is_object($related) && ($related->id ?? null) === $destination->id;
    }

    /**
     * An endpoint of a platform hears of its own account or of the connected ones. An endpoint of a connected account only hears of that account.
     *
     * @param  array<array-key, mixed>  $scopes  Before 2026-03-25.dahlia they were called self and other_accounts.
     */
    private static function isFrom(array $scopes, Record $endpoint, WebhookEvent $event): bool
    {
        if ($event->account === $endpoint->account) {
            return self::hasOne($scopes, '@self', 'self');
        }

        return $endpoint->account === null && self::hasOne($scopes, '@accounts', 'other_accounts');
    }

    /** @param  array<array-key, mixed>  $list */
    private static function hasOne(array $list, string $one, string $other): bool
    {
        return in_array($one, $list, true) || in_array($other, $list, true);
    }

    /** @return array{event: WebhookEvent, url: string, secret: string, endpoint: string} */
    private static function to(Record $endpoint, WebhookEvent $event, mixed $url, mixed $secret): array
    {
        return ['event' => $event, 'url' => is_string($url) ? $url : '', 'secret' => is_string($secret) ? $secret : '', 'endpoint' => $endpoint->id];
    }
}
