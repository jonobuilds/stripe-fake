<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Test clocks, which move the time of their customers. Subscriptions then renew, fail, end and so on by themselves.
 *
 * Stripe takes some seconds for that. Here the clock says that it is advancing once, and is ready when you look again.
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/testing/test-clocks
 */
final readonly class TestClocks implements Endpoints
{
    private const PATH = '/v1/test_helpers/test_clocks';

    private const DAYS_KEPT = 30;

    /** "You can only advance a test clock up to two intervals" of the shortest subscription. */
    private const MOST_INTERVALS = 2;

    public function __construct(private Library $library, private Events $events, private Vault $vault, private Billing $billing, private TimePassing $time) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH, 'test_helpers.test_clock', []),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->find($id, $request)->toArray($version));
            },
            'POST '.self::PATH => $this->create(...),
            'POST '.self::PATH.'/{id}/advance' => $this->advance(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
        ];
    }

    /** @link https://docs.stripe.com/api/test_clocks/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $params = Parameters::ofPage($request);
        $id = $this->vault->customerFrom($params, $request->account());
        $customer = $id === null ? null : $this->vault->customer($id, $request->account());
        if ($customer?->clock !== null) {
            throw StripeError::rule('This customer has a test clock already.', 'customer');
        }
        unset($given['customer']);
        $clock = $this->library->add(new Record('test_helpers.test_clock', Id::make('clock'), $request->account(), [
            ...$given, 'deletes_after' => Clock::now() + self::DAYS_KEPT * 86400, 'status' => 'ready', 'status_details' => (object) [],
        ]));
        $until = $clock->number('frozen_time');
        if ($customer === null || $until <= $customer->now()) {
            $this->join($customer, $clock);

            return new Response(200, $clock->toArray($version));
        }

        // It starts at the time of the customer, and goes on to the time that was asked for. Checked in Stripe test mode on 2026-12-31.
        $clock->values = ['frozen_time' => $customer->now(), 'status' => 'advancing', 'status_details' => ['advancing' => ['target_frozen_time' => $until]]] + $clock->values;
        $this->join($customer, $clock);
        $response = new Response(200, $clock->toArray($version));
        $this->events->afterwards(fn () => $this->arrive($clock, [$customer], $until));

        return $response;
    }

    private function join(?Customer $customer, Record $clock): void
    {
        $this->events->record('test_helpers.test_clock.created', $clock);
        if ($customer !== null) {
            $before = clone $customer;
            $customer->clock = $clock;
            $this->events->changed('customer.updated', $before, $customer);
        }
    }

    /** @param  list<Customer>  $customers */
    private function arrive(Record $clock, array $customers, int $until): void
    {
        foreach ($customers as $customer) {
            $this->time->pass($customer, $until);
        }
        $clock->values = ['frozen_time' => $until, 'status' => 'ready', 'status_details' => (object) []] + $clock->values;
        $this->events->record('test_helpers.test_clock.ready', $clock);
    }

    private function advance(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/advance');
        $clock = $this->find($id, $request);
        $until = is_int($given['frozen_time'] ?? null) ? $given['frozen_time'] : 0;
        if ($until <= $clock->number('frozen_time')) {
            throw StripeError::rule('A test clock only goes forward.', 'frozen_time');
        }
        $customers = $this->customers($clock);
        foreach ($customers as $customer) {
            foreach ($this->billing->running($customer->id) as $subscription) {
                $price = Subscription::shortestOf($subscription->items)->price;
                if ($until > $price->periodEnd($clock->number('frozen_time'), self::MOST_INTERVALS)) {
                    throw StripeError::rule('A test clock can go forward by at most two intervals of its shortest subscription at a time.', 'frozen_time');
                }
            }
        }
        $clock->values = ['status' => 'advancing', 'status_details' => ['advancing' => ['target_frozen_time' => $until]]] + $clock->values;
        $this->events->record('test_helpers.test_clock.advancing', $clock);
        $response = new Response(200, $clock->toArray($version));
        $this->events->afterwards(fn () => $this->arrive($clock, $customers, $until));

        return $response;
    }

    /** Its customers go with it. */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $clock = $this->find($id, $request);
        $this->events->record('test_helpers.test_clock.deleted', $clock);
        foreach ($this->customers($clock) as $customer) {
            $this->events->record('customer.deleted', $customer);
            $this->vault->delete($customer);
            $this->billing->customerDeleted($customer);
        }
        $this->library->forget($clock);
        $gone = clone $clock;
        $gone->isDeleted = true;

        return new Response(200, $gone->toArray($version));
    }

    /** @return list<Customer> */
    private function customers(Record $clock): array
    {
        return array_values(array_filter($this->vault->customers($clock->account), fn (Customer $customer): bool => $customer->clock === $clock && ! $customer->isDeleted));
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('test_helpers.test_clock', $id, $request->account()) ?? throw StripeError::noSuch(404, 'test clock', $id, 'test_clock');
    }

    /** The clock that a new customer gets. */
    public static function named(?string $id, Library $library, Parameters $params, ?string $account): ?Record
    {
        if ($id === null) {
            return null;
        }
        if ($id === '') {
            throw UnsupportedRequest::detail('POST', '/v1/customers', 'an empty test_clock');
        }

        return $library->record('test_helpers.test_clock', $id, $account) ?? throw StripeError::noSuch(400, 'test clock', $id, $params->name('test_clock'));
    }
}
