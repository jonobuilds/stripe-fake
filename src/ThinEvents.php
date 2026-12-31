<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use stdClass;

/**
 * The events below /v2. Every event of /v1 has one of these too, which names its object instead of showing it.
 *
 * Checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/events/object
 * @link https://docs.stripe.com/api/v2/core/events/event-types
 */
final class ThinEvents implements Endpoints
{
    private const MOST_TYPES = 20;

    /** @var list<array{after: int, account: string|null, shown: array<string, mixed>}> Those that only /v2 has, and how many of /v1 came before each. */
    private array $own = [];

    public function __construct(private readonly Events $events)
    {
        $events->afterThin = function (string $type, array $object, ?string $account): void {
            $this->own[] = ['after' => count($this->events->sent), 'account' => $account, 'shown' => $this->change(Id::make('evt_test'), "v1.{$type}", Clock::now(), self::related($type, $object, $account), $account)];
        };
    }

    /**
     * Stripe shows neither a request nor a change of one of these. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array{id: string|null, type: string, url: string}|null  $related
     * @return array<string, mixed>
     */
    private function change(string $id, string $type, int $created, ?array $related, ?string $account): array
    {
        return ['changes' => null, 'data' => null] + $this->shown($id, $type, $created, [], $related, $account, null);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v2/core/events' => $this->list(...),
            'GET /v2/core/events/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET /v2/core/events/{id}');

                return new Response(200, $this->versioned($this->all($request->account())[$id] ?? throw StripeError::notFound('event', $id), $version));
            },
        ];
    }

    /**
     * Something that happened to an object below /v2.
     *
     * @param  array{id: string, type: string, url: string}  $related
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $changes
     * @param  bool  $isAsked  Whether a request did this, and not Stripe afterwards.
     * @param  bool  $hasData  Whether this event can have data at all.
     * @return array<string, mixed>
     */
    public function record(string $type, array $related, ?string $account, array $data = [], ?array $changes = null, bool $isAsked = true, bool $hasData = true): array
    {
        $shown = $this->shown(Id::make('evt_test'), $type, Clock::now(), $isAsked ? $this->events->request() : [], $related, $account, null);
        $shown = ['changes' => $changes, 'data' => $data === [] ? ($hasData ? new stdClass : null) : $data] + $shown;
        $this->own[] = ['after' => count($this->events->sent), 'account' => $account, 'shown' => $shown];

        return $shown;
    }

    /**
     * What Stripe sends to a destination that takes thin events.
     *
     * @link https://docs.stripe.com/events/how-events-work#thin-events
     */
    public function last(string $type): WebhookEvent
    {
        foreach ($this->inOrder() as ['account' => $account, 'shown' => $shown]) {
            if ($shown['type'] === $type) {
                return self::sent($shown, $account);
            }
        }

        throw new StripeFakeException("Stripe has sent no {$type} event in this test.".(str_starts_with($type, 'v1.') ? ' docs/reference/limits.md names the ones that the fake never sends.' : ''));
    }

    /** How many events there are that only /v2 has. */
    public function count(): int
    {
        return count($this->own);
    }

    /**
     * As a destination receives them, the oldest first.
     *
     * @param  int  $after  How many events of /v1 to leave out.
     * @param  int  $ownAfter  How many of those that only /v2 has to leave out.
     * @return list<WebhookEvent>
     */
    public function since(int $after, int $ownAfter): array
    {
        return array_map(fn (array $event): WebhookEvent => self::sent($event['shown'], $event['account']), array_reverse($this->inOrder($after, $ownAfter)));
    }

    /** @param  array<string, mixed>  $shown */
    private static function sent(array $shown, ?string $account): WebhookEvent
    {
        $sent = array_intersect_key($shown, array_flip(['id', 'object', 'type', 'livemode', 'created', 'context', 'reason', 'related_object']));

        return new WebhookEvent(is_string($shown['type']) ? $shown['type'] : '', json_encode($sent, JSON_THROW_ON_ERROR), $account);
    }

    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'GET /v2/core/events');
        $types = is_array($given['types'] ?? null) ? $given['types'] : [];
        if (count($types) > self::MOST_TYPES) {
            throw StripeError::invalidFields(['types' => 'Field must have at most '.self::MOST_TYPES.' elements']);
        }
        $created = array_map(fn (mixed $moment): int => is_string($moment) ? (int) strtotime($moment) : 0, is_array($given['created'] ?? null) ? $given['created'] : []);
        $object = is_string($given['object_id'] ?? null) ? $given['object_id'] : '';

        $found = array_filter($this->all($request->account()), fn (array $event): bool => ($types === [] || in_array($event['type'], $types, true))
            && ($object === '' || (is_array($event['related_object']) && $event['related_object']['id'] === $object))
            && Lists::isWithin($created, is_string($event['created']) ? (int) strtotime($event['created']) : 0));

        return TokenPage::of(array_map(fn (array $event): array => $this->versioned($event, $version), $found), $request, $given);
    }

    /** @return array<string, array<string, mixed>> The newest first, by ID. */
    private function all(?string $account): array
    {
        $all = [];
        foreach ($this->inOrder() as ['account' => $of, 'shown' => $shown]) {
            if ($of === $account && is_string($shown['id'])) {
                $all[$shown['id']] = $shown;
            }
        }

        return $all;
    }

    /** @return list<array{account: string|null, shown: array<string, mixed>}> The newest first. */
    private function inOrder(int $after = 0, int $ownAfter = 0): array
    {
        $all = [];
        $own = array_slice($this->own, $ownAfter);
        foreach (array_slice($this->events->sent, $after, preserve_keys: true) as $number => $event) {
            while ($own !== [] && $own[0]['after'] <= $number) {
                $all[] = array_shift($own);
            }
            $all = [...$all, ...array_map(fn (array $shown): array => ['account' => $event->account, 'shown' => $shown], $this->of($event))];
        }

        return array_reverse([...$all, ...$own]);
    }

    /** @return non-empty-list<array<string, mixed>> The one of the event itself, and those that say what changed. */
    private function of(WebhookEvent $event): array
    {
        $body = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
        $body = is_array($body) ? $body : [];
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $object = is_array($data['object'] ?? null) ? $data['object'] : [];
        $before = is_array($data['previous_attributes'] ?? null) ? $data['previous_attributes'] : [];
        $id = is_string($body['id'] ?? null) ? $body['id'] : '';

        $created = is_int($body['created'] ?? null) ? $body['created'] : Clock::now();
        $related = self::related($event->type, $object, $event->account);
        $main = [
            'changes' => $before === [] ? null : ['before' => $before, 'after' => self::after($before, $object)],
            'data' => null,
        ] + $this->shown(
            'evt_test_'.substr(hash('sha256', $id), 0, 24), "v1.{$event->type}", $created,
            is_array($body['request'] ?? null) ? $body['request'] : [], $related, $event->account, $id,
        );

        return [$main, ...array_map(
            fn (string $type): array => $this->change('evt_test_'.substr(hash('sha256', "{$id} {$type}"), 0, 24), "v1.{$type}", $created, $related, $event->account),
            ThinChanges::of($event->type, $object, $before),
        )];
    }

    /**
     * What the fields that changed are now.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $object
     * @return array<array-key, mixed>
     */
    private static function after(array $before, array $object): array
    {
        $after = [];
        foreach ($before as $name => $value) {
            $now = $object[$name] ?? null;
            $after[$name] = is_array($value) && ! array_is_list($value) && is_array($now) ? self::after($value, $now) : $now;
        }

        return $after;
    }

    /**
     * The addresses come from the example of each type, except for subscriptions and disputes: test mode names them as /v1/subscriptions and
     * /v1/disputes. Checked on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/v2/core/events/event-types
     *
     * @param  array<array-key, mixed>  $object
     * @return array{id: string|null, type: string, url: string}|null
     */
    private static function related(string $type, array $object, ?string $account): ?array
    {
        $text = fn (string $field): string => is_string($object[$field] ?? null) ? $object[$field] : '';
        $kind = $text('object');
        $id = $text('id');
        if ($type === 'entitlements.active_entitlement_summary.updated') {
            return null;
        }
        [$isNamed, $url] = match ($kind) {
            'balance' => [false, '/v1/balance'],
            'tax.settings' => [false, '/v1/tax/settings'],
            'cash_balance' => [false, "/v1/customers/{$text('customer')}/cash_balance"],
            'discount' => [false, "/v1/customers/{$text('customer')}/discount"],
            'customer_cash_balance_transaction' => [true, "/v1/customers/{$text('customer')}/cash_balance_transactions/{$id}"],
            'bank_account', 'card' => [true, "/v1/accounts/{$account}/external_accounts/{$id}"],
            'capability' => [true, "/v1/account/capabilities/{$id}"],
            'person' => [true, "/v1/account/persons/{$id}"],
            'fee_refund' => [true, "/v1/application_fees/{$text('fee')}/refunds/{$id}"],
            default => [true, '/v1/'.str_replace('.', '/', $kind).'s/'.$id],
        };

        return ['id' => $isNamed ? $id : null, 'type' => $kind, 'url' => $url];
    }

    /**
     * @param  array<array-key, mixed>  $request  The one that caused it, with its ID.
     * @param  array{id: string|null, type: string, url: string}|null  $related
     * @return array<string, mixed>
     */
    private function shown(string $id, string $type, int $created, array $request, ?array $related, ?string $account, ?string $snapshot): array
    {
        return [
            'id' => $id,
            'object' => 'v2.core.event',
            'context' => $account,
            'created' => JsonInput::moment($created),
            'reason' => ($request['id'] ?? null) === null ? null : ['request' => ['id' => $request['id'], 'idempotency_key' => $request['idempotency_key'] ?? ''], 'type' => 'request'],
            'related_object' => $related,
            'snapshot_event' => $snapshot,
            'type' => $type,
            'livemode' => false,
        ];
    }

    /**
     * Checked in Stripe test mode on 2026-12-29 for every API version from 2025-09-30.clover on.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public function versioned(array $event, ApiVersion $version): array
    {
        if ($version->isBefore(ApiVersion::February2026) && $event['snapshot_event'] !== null) {
            $event['changes'] = null;
        }

        return array_diff_key($event, array_filter([
            'changes' => $version->isBefore(ApiVersion::December2025),
            'snapshot_event' => $version->isBefore(ApiVersion::September2026),
        ]));
    }
}
