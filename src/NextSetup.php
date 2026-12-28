<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** Chooses how the next confirmation of a SetupIntent ends, whichever test card is used. */
final readonly class NextSetup
{
    /** @internal */
    public function __construct(private OutcomeQueue $queue) {}

    /**
     * Stripe answers 402, and stripe-php throws a CardException.
     *
     * @link https://docs.stripe.com/declines/codes
     */
    public function declines(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $this->queue->add(new PlannedOutcome(Outcome::Declines, $declineCode, "nextSetup()->declines('{$declineCode}')"));
    }

    /**
     * Stripe answers 200 with the status requires_action, so nothing is thrown and the card is not saved yet.
     *
     * @link https://docs.stripe.com/api/setup_intents/confirm
     */
    public function requiresAction(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::RequiresAction, plannedBy: 'nextSetup()->requiresAction()'));
    }

    /**
     * Stripe saves the card, but the connection times out before the application hears of it.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     */
    public function succeedsButLosesResponse(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::SucceedsButLosesResponse, plannedBy: 'nextSetup()->succeedsButLosesResponse()'));
    }
}
