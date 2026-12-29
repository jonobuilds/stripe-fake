<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use JonoBuilds\StripeFake\WebhookEvent;
use RuntimeException;
use Stripe\Event;
use Stripe\StripeClient;

/**
 * Lets time pass for one customer. In Stripe test mode that is a test clock, and in the fake it is subscription().
 *
 * https://docs.stripe.com/billing/testing/test-clocks
 */
final class Clock
{
    private const HOUR = 3600;

    /** Stripe sends these by itself some days before, which the fake only does with a test clock of its own. */
    private const EARLY = ['customer.subscription.trial_will_end', 'invoice.upcoming'];

    private const NAMED_OTHERWISE = ['automatically_finalizes_at', 'charge', 'current_period_end', 'current_period_start', 'items', 'payment_intent', 'status_details'];

    public readonly string $customer;

    private readonly ?string $id;

    private readonly int $start;

    /** @param  StripeFake|null  $fake  Null for Stripe itself. */
    public function __construct(private readonly StripeClient $stripe, private readonly ?StripeFake $fake, ?string $card)
    {
        $this->start = time();
        $this->id = $fake === null ? $stripe->testHelpers->testClocks->create(['frozen_time' => $this->start, 'name' => 'stripe-fake contract test'])->id : null;
        $this->customer = $stripe->customers->create(['description' => 'stripe-fake contract test', 'email' => 'sam@example.com', 'name' => 'Sam'] + ($this->id === null ? [] : ['test_clock' => $this->id]))->id;
        if ($card !== null) {
            $this->chooseCard($card);
        }
    }

    public function chooseCard(string $card): void
    {
        $this->stripe->customers->update($this->customer, ['invoice_settings' => ['default_payment_method' => $this->stripe->paymentMethods->attach($card, ['customer' => $this->customer])->id]]);
    }

    /** The period or trial is over, and so is the hour after which Stripe collects the money. */
    public function periodEnds(string $subscription, Closure $inTheFake): void
    {
        $now = $this->stripe->subscriptions->retrieve($subscription);
        $this->go((int) ($now->items->data[0]->current_period_end ?? $now->current_period_end) + 2 * self::HOUR, $subscription, $inTheFake);
    }

    public function nextAttempt(string $subscription, Closure $inTheFake): void
    {
        $invoice = $this->stripe->invoices->retrieve((string) $this->stripe->subscriptions->retrieve($subscription)->latest_invoice);
        $this->go((int) $invoice->next_payment_attempt + 60, $subscription, $inTheFake);
    }

    public function daysPass(int $days, string $subscription, Closure $inTheFake): void
    {
        $this->go(($this->id === null ? $this->start : $this->stripe->testHelpers->testClocks->retrieve($this->id)->frozen_time) + $days * 24 * self::HOUR, $subscription, $inTheFake);
    }

    /**
     * Every event about the customer, their subscriptions, invoices and payments, whatever the order.
     *
     * @return list<array{string, string|null, list<int|string>}>
     */
    public function events(): array
    {
        if ($this->fake !== null) {
            return $this->about(array_map(fn (WebhookEvent $event): Event => Event::constructFrom((array) json_decode($event->payload, true)), $this->fake->events()));
        }
        // Events can take a moment, so read them until two readings agree.
        $found = null;
        for ($reading = 0; $reading < 10; $reading++) {
            sleep(2);
            $before = $found;
            $found = $this->about($this->stripe->events->all(['created' => ['gte' => $this->start - 5], 'limit' => 100])->autoPagingIterator());
            if ($found === $before) {
                break;
            }
        }

        return $found ?? [];
    }

    /** Deleting a clock deletes its customer and their subscriptions. */
    public function delete(): void
    {
        if ($this->id !== null) {
            $this->stripe->testHelpers->testClocks->delete($this->id);
        }
    }

    /** @param  Closure(SubscriptionTimes): mixed  $inTheFake */
    private function go(int $time, string $subscription, Closure $inTheFake): void
    {
        if ($this->fake !== null) {
            $inTheFake($this->fake->subscription($subscription));

            return;
        }
        $this->stripe->testHelpers->testClocks->advance((string) $this->id, ['frozen_time' => $time]);
        for ($try = 0; $try < 300; $try++) {
            sleep(1);
            if ($this->stripe->testHelpers->testClocks->retrieve((string) $this->id)->status === 'ready') {
                return;
            }
        }

        throw new RuntimeException('The test clock took too long.');
    }

    /**
     * @param  iterable<Event>  $events
     * @return list<array{string, string|null, list<int|string>}>
     */
    private function about(iterable $events): array
    {
        $found = [];
        foreach ($events as $event) {
            $object = $event->data->object;
            if (($object->customer ?? $object->id) !== $this->customer || str_starts_with($event->type, 'charge.') || in_array($event->type, self::EARLY, true)) {
                continue;
            }
            $seen = Scenarios::event($event);
            if (Version::isBefore('2026-12-16.endive')) {
                // Stripe writes its events in the version of the account, which names these in another way.
                $seen[2] = array_values(array_diff($seen[2], self::NAMED_OTHERWISE));
            }
            // Stripe is sometimes so quick that the invoice is paid already when it says that it is finalised.
            $found[] = $event->type === 'invoice.finalized' ? [$event->type, null, $seen[2]] : $seen;
        }
        sort($found);

        return $found;
    }
}
