<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Meters, and the events with which an application reports what a customer used. Stripe counts them some time later, and
 * the fake at once.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based/meters/configure
 */
final class Meters implements Endpoints
{
    private const PATH = '/v1/billing/meters';

    private const EVENTS = '/v1/billing/meter_events';

    private const ADJUSTMENTS = '/v1/billing/meter_event_adjustments';

    public const DAYS_BACK = 35;

    public const MINUTES_AHEAD = 5;

    /** @var array<string, array{meter: string, customer: string, value: float, at: int, received: int, account: string|null}> By identifier. */
    private array $reported = [];

    /** @var array<string, true> Identifiers of events that were taken back, which Stripe goes on knowing. */
    private array $takenBack = [];

    /** @link https://docs.stripe.com/billing/subscriptions/usage-based/recording-usage-api#cancel-usage-events */
    private const TIME_TO_TAKE_BACK = 24 * 60 * 60;

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Billing $billing, private readonly Usage $usage, private readonly Delays $delays, private readonly UsageAlerts $alerts) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...(new Resource(
                $this->library, $this->events, 'billing.meter', self::PATH, 'mtr_test', 'meter',
                create: $this->create(...),
                update: fn (array $given, Record $meter): array => ['updated' => Clock::now()] + Input::merge($meter->values, $given),
                filters: ['status' => 'status'],
                announced: ['created', 'updated'],
                called: 'meter',
            ))->routes(),
            'POST '.self::PATH.'/{id}/deactivate' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->turn($request, $version, $id, 'deactivate', 'inactive'),
            'POST '.self::PATH.'/{id}/reactivate' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->turn($request, $version, $id, 'reactivate', 'active'),
            'GET '.self::PATH.'/{id}/event_summaries' => $this->summaries(...),
            'POST '.self::EVENTS => $this->report(...),
            'POST '.self::ADJUSTMENTS => $this->adjust(...),
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function create(array $given, RecordedRequest $request): array
    {
        if ($this->named($given['event_name'] ?? null, $request->account()) !== null) {
            throw StripeError::rule('Another active meter has this event_name already.');
        }

        return [
            'customer_mapping' => ['event_payload_key' => 'stripe_customer_id', 'type' => 'by_id'],
            'value_settings' => ['event_payload_key' => 'value'],
            ...$given,
            'status' => 'active',
            'status_transitions' => ['deactivated_at' => null],
            'updated' => Clock::now(),
        ];
    }

    private function turn(RecordedRequest $request, ApiVersion $version, string $id, string $what, string $status): Response
    {
        Input::read($request, $version, 'POST '.self::PATH."/{id}/{$what}");
        $meter = $this->find($id, $request);
        if ($meter->text('status') === $status) {
            throw StripeError::rule("The meter {$id} is {$status} already.");
        }
        $meter->values = ['status' => $status, 'status_transitions' => ['deactivated_at' => $status === 'active' ? null : Clock::now()], 'updated' => Clock::now()] + $meter->values;
        $this->events->record("billing.meter.{$what}d", $meter);

        return new Response(200, $meter->toArray($version));
    }

    /** @link https://docs.stripe.com/api/billing/meter-event/create */
    private function report(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::EVENTS);
        $name = is_string($given['event_name'] ?? null) ? $given['event_name'] : '';
        $meter = $this->named($name, $request->account()) ?? throw StripeError::rule("There is no active meter for the event_name {$name}.");
        $payload = is_array($given['payload'] ?? null) ? $given['payload'] : [];
        $customerKey = $meter->map('customer_mapping')['event_payload_key'] ?? null;
        $customerKey = is_string($customerKey) ? $customerKey : 'stripe_customer_id';
        $customer = $payload[$customerKey] ?? throw StripeError::rule("The payload needs {$customerKey}, the ID of the customer.", "payload[{$customerKey}]");
        $valueKey = $meter->map('value_settings')['event_payload_key'] ?? null;
        $valueKey = is_string($valueKey) ? $valueKey : 'value';
        $isCounted = ($meter->map('default_aggregation')['formula'] ?? null) === 'count';
        $value = $payload[$valueKey] ?? ($isCounted ? '1' : throw StripeError::rule("The payload needs {$valueKey}, how much was used."));
        if (! is_numeric($value)) {
            throw StripeError::rule("{$valueKey} in the payload has to be a number.");
        }
        $customer = is_string($customer) ? $customer : '';
        $known = $this->library->find('customer', $customer, $request->account());
        $now = $known instanceof Customer ? $known->now() : Clock::now();
        $time = is_int($given['timestamp'] ?? null) ? $given['timestamp'] : $now;
        if ($time < $now - self::DAYS_BACK * 86400) {
            throw StripeError::rule('The timestamp of a meter event cannot be more than '.self::DAYS_BACK.' days ago.');
        }
        if ($time > $now + self::MINUTES_AHEAD * 60) {
            throw StripeError::rule('The timestamp of a meter event cannot be in the future.');
        }
        $identifier = is_string($given['identifier'] ?? null) ? $given['identifier'] : bin2hex(random_bytes(16));
        // Checked in Stripe test mode on 2026-12-29, for an event that was taken back.
        if ($this->isReported($request->account(), $identifier) || $this->isTakenBack($request->account(), $identifier)) {
            throw StripeError::rule("An event already exists with identifier {$identifier}.");
        }
        $this->count($meter, $request->account(), $customer, (float) $value, $time, $now, $identifier);

        return new Response(200, Specification::complete('billing.meter_event', [
            'object' => 'billing.meter_event', 'created' => Clock::now(), 'event_name' => $name, 'identifier' => $identifier, 'payload' => $payload, 'timestamp' => $time,
        ], $version));
    }

    /** @param  int  $now  What time it is for the customer. */
    public function count(Record $meter, ?string $account, string $customer, float $value, int $time, int $now, string $identifier): void
    {
        $identifier = self::within($account, $identifier);
        $this->reported[$identifier] = ['meter' => $meter->id, 'customer' => $customer, 'value' => $value, 'at' => $time, 'received' => Clock::now(), 'account' => $account];
        foreach ($this->billing->running($customer) as $subscription) {
            foreach ($subscription->items as $item) {
                if ($item->price->meter === $meter->id) {
                    // A subscription that has renewed in this test is ahead of the clock, and what is used now is used in its current period.
                    $this->usage->add($item, $value, $subscription->now() - ($now - $time), $identifier);
                }
            }
        }
        $all = array_column(array_filter($this->reported, fn (array $one): bool => $one['meter'] === $meter->id && $one['customer'] === $customer && $one['account'] === $account), 'value');
        $this->alerts->check($meter, $customer, Rounding::nearest(match ($meter->map('default_aggregation')['formula'] ?? null) {
            'count' => count($all),
            'last' => $value,
            default => array_sum($all),
        }));
    }

    public function isReported(?string $account, string $identifier): bool
    {
        return isset($this->reported[self::within($account, $identifier)]);
    }

    public function canTakeBack(?string $account, string $identifier): bool
    {
        return ($this->reported[self::within($account, $identifier)]['received'] ?? 0) > Clock::now() - self::TIME_TO_TAKE_BACK;
    }

    public function isTakenBack(?string $account, string $identifier): bool
    {
        return isset($this->takenBack[self::within($account, $identifier)]);
    }

    public function takeBack(?string $account, string $identifier): void
    {
        $identifier = self::within($account, $identifier);
        $this->takenBack[$identifier] = true;
        unset($this->reported[$identifier]);
        $this->usage->forget($identifier);
    }

    /**
     * "You can only cancel events within 24 hours of Stripe receiving them."
     *
     * @link https://docs.stripe.com/api/billing/meter-event-adjustment/create
     */
    private function adjust(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::ADJUSTMENTS);
        $cancel = is_array($given['cancel'] ?? null) ? $given['cancel'] : [];
        $identifier = is_string($cancel['identifier'] ?? null) ? $cancel['identifier'] : throw StripeError::missingParameter('cancel[identifier]');
        if (! $this->canTakeBack($request->account(), $identifier)) {
            throw StripeError::rule("There is no meter event with the identifier {$identifier}.");
        }
        $this->takeBack($request->account(), $identifier);

        return new Response(200, Specification::complete('billing.meter_event_adjustment', [...$given, 'object' => 'billing.meter_event_adjustment', 'status' => 'complete'], $version));
    }

    /** @link https://docs.stripe.com/api/billing/meter-event-summary/list */
    private function summaries(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'GET '.self::PATH.'/{id}/event_summaries');
        $meter = $this->find($id, $request);
        $start = is_int($given['start_time'] ?? null) ? $given['start_time'] : 0;
        $end = is_int($given['end_time'] ?? null) ? $given['end_time'] : 0;
        // The documentation asks for whole minutes, but Stripe takes others too. Checked in Stripe test mode with three API versions on 2026-12-29.
        if ($end <= $start) {
            throw StripeError::rule('end_time has to be later than start_time.', 'end_time');
        }
        $window = match ($given['value_grouping_window'] ?? null) {
            'day' => 86400,
            'hour' => 3600,
            default => $end - $start,
        };
        $groups = [];
        foreach ($this->reported as $event) {
            // "aggregated usage in meter event summaries [...] might not immediately reflect recently received meter events"
            if ($event['received'] <= $this->delays->until() && $event['meter'] === $id && $event['customer'] === ($given['customer'] ?? null) && $event['at'] >= $start && $event['at'] < $end) {
                $groups[$start + intdiv($event['at'] - $start, $window) * $window][] = $event['value'];
            }
        }
        krsort($groups);
        $all = [];
        foreach ($groups as $from => $values) {
            $summary = new Record('billing.meter_event_summary', Id::make('mtrusg_test'), $request->account(), [
                'aggregated_value' => self::sum($meter, $values),
                'end_time' => min($end, $from + $window),
                'meter' => $id,
                'start_time' => $from,
            ]);
            $all[$summary->id] = $summary;
        }

        return Page::inOrder($all, fn (): bool => true, fn (Record $summary): array => $summary->toArray($version), Parameters::ofPage($request), $request->path, fn (string $unknown, string $name): StripeError => StripeError::noSuch(400, 'summary', $unknown, $name));
    }

    /**
     * What each customer used in each hour, as Sigma has it. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array<string, Record>
     */
    public function hours(?string $account): array
    {
        $groups = [];
        foreach ($this->reported as $event) {
            if ($event['account'] === $account && $event['received'] <= $this->delays->until()) {
                $groups["{$event['meter']} {$event['customer']} ".intdiv($event['at'], 3600)][] = $event['value'];
            }
        }
        $all = [];
        foreach ($groups as $group => $values) {
            [$meter, $customer, $hour] = explode(' ', $group);
            $id = 'uas_test_'.substr(hash('sha256', $group), 0, 24);
            $all[$id] = new Record('billing.meter_hour', $id, $account, [
                'aggregated_value' => self::sum($this->library->record('billing.meter', $meter, $account), $values), 'customer_id' => $customer, 'end_time' => ((int) $hour + 1) * 3600, 'livemode' => false, 'meter' => $meter, 'start_time' => (int) $hour * 3600,
            ]);
        }

        return $all;
    }

    /** @param  non-empty-list<float>  $values */
    private static function sum(?Record $meter, array $values): float|int
    {
        return match ($meter?->map('default_aggregation')['formula'] ?? 'sum') {
            'count' => count($values),
            'last' => $values[count($values) - 1],
            default => array_sum($values),
        };
    }

    /** Every account has its own identifiers. */
    private static function within(?string $account, string $identifier): string
    {
        return "{$account}/{$identifier}";
    }

    /** The active one that events with this name go to. */
    public function named(mixed $event, ?string $account): ?Record
    {
        foreach ($this->library->records('billing.meter', $account) as $meter) {
            if ($meter->text('event_name') === $event && $meter->text('status') === 'active') {
                return $meter;
            }
        }

        return null;
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('billing.meter', $id, $request->account()) ?? throw StripeError::noSuch(404, 'meter', $id, 'meter');
    }
}
