<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** Makes the next request of any kind fail before Stripe does anything. */
final readonly class NextRequest
{
    /** @internal */
    public function __construct(private OutcomeQueue $queue) {}

    /**
     * The connection fails before the request reaches Stripe. stripe-php throws an ApiConnectionException, the same
     * one as when only the response is lost, so your code cannot tell the two apart.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     */
    public function losesConnectionBeforeSending(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::LosesConnection, plannedBy: 'nextRequest()->losesConnectionBeforeSending()'));
    }

    /**
     * Stripe refuses the request because there were too many. stripe-php throws a RateLimitException.
     *
     * @link https://docs.stripe.com/rate-limits
     */
    public function isRateLimited(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::IsRateLimited, plannedBy: 'nextRequest()->isRateLimited()'));
    }
}
