<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** Chooses how the next capture request ends. It does not affect automatic captures. */
final readonly class NextCapture
{
    /** @internal */
    public function __construct(private OutcomeQueue $queue) {}

    /**
     * No money is taken, because the authorisation has expired. The payment becomes canceled, so trying again fails too.
     *
     * @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method
     */
    public function isRejected(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::IsRejected, plannedBy: 'nextCapture()->isRejected()'));
    }

    /**
     * Stripe takes the money, but the connection times out before the application hears of it.
     * stripe-php throws an ApiConnectionException.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     */
    public function succeedsButLosesResponse(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::SucceedsButLosesResponse, plannedBy: 'nextCapture()->succeedsButLosesResponse()'));
    }
}
