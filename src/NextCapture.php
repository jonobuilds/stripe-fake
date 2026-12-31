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
     *
     * @param  int  $times  How many answers get lost. One is not enough when stripe-php tries again by itself, because it then gets the saved answer.
     */
    public function succeedsButLosesResponse(int $times = 1): void
    {
        $this->queue->lose($times, 'nextCapture()->succeedsButLosesResponse()');
    }
}
