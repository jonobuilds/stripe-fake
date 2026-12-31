<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What happens at Amazon EventBridge or Azure Event Grid to an event destination of yours, and what it gets there.
 *
 * @link https://docs.stripe.com/event-destinations/eventbridge
 * @link https://docs.stripe.com/event-destinations/eventgrid
 */
final readonly class EventDestinationTimes
{
    /** @internal */
    public function __construct(private EventDestinations $destinations, private Outbox $outbox, public string $id) {}

    /** You associate the event source with an event bus at Amazon, or activate the topic at Azure. From now on it gets events. */
    public function connects(): void
    {
        $this->destinations->connect($this->destinations->named($this->id));
    }

    /** The event source or topic is deleted, and Stripe disables the destination. This also happens when nobody connects it within 7 days. */
    public function disconnects(): void
    {
        $this->destinations->disconnect($this->destinations->named($this->id));
    }

    /**
     * The events that arrived, the oldest first, each as Amazon or Azure hands it to your code. Stripe's own event is in detail at Amazon, and in data at Azure.
     *
     * @return list<array<string, mixed>>
     */
    public function received(): array
    {
        return $this->destinations->received($this->destinations->named($this->id), $this->outbox);
    }
}
