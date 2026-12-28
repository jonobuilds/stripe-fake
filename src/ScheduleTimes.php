<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What happens to a subscription schedule as time passes.
 *
 * Compared with a test clock in Stripe test mode on 2026-12-28.
 *
 * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
 */
final readonly class ScheduleTimes
{
    /** @internal */
    public function __construct(private SubscriptionSchedules $schedules, private string $id) {}

    /** The start_date of the first phase has come. The subscription begins, and Stripe charges the card. */
    public function starts(): void
    {
        $this->schedules->start($this->id);
    }

    /**
     * The current phase is over, with every renewal in it. The next phase begins, or the schedule does what its
     * end_behavior says: it lets the subscription go, or cancels it.
     */
    public function phaseEnds(): void
    {
        $this->schedules->endPhase($this->id);
    }
}
