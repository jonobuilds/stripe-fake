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
            ...(new Resource(
                $this->library, $this->events, 'test_helpers.test_clock', self::PATH, 'clock', 'test_clock',
                create: fn (array $given): array => [...$given, 'deletes_after' => Clock::now() + self::DAYS_KEPT * 86400, 'status' => 'ready', 'status_details' => (object) []],
                announced: ['created'],
                without: ['delete'],
                called: 'test clock',
            ))->routes(),
            'POST '.self::PATH.'/{id}/advance' => $this->advance(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
        ];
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
        $this->events->afterwards(function () use ($clock, $customers, $until): void {
            foreach ($customers as $customer) {
                $this->time->pass($customer, $until);
            }
            $clock->values = ['frozen_time' => $until, 'status' => 'ready', 'status_details' => (object) []] + $clock->values;
            $this->events->record('test_helpers.test_clock.ready', $clock);
        });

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
