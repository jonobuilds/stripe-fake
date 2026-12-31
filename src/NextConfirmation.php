<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** Chooses how the next confirmation ends, whichever test card is used. */
final readonly class NextConfirmation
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

        $this->queue->add(new PlannedOutcome(Outcome::Declines, $declineCode, "nextConfirmation()->declines('{$declineCode}')"));
    }

    /**
     * Stripe answers 200 with the status requires_action, so nothing is thrown. With off_session=true it
     * answers 402 with authentication_required instead.
     *
     * @link https://docs.stripe.com/payments/3d-secure/authentication-flow
     */
    public function requiresAction(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::RequiresAction, plannedBy: 'nextConfirmation()->requiresAction()'));
    }

    /**
     * Stripe confirms the payment, and takes the money unless capture is manual, but the connection times out
     * before the application hears of it. stripe-php throws an ApiConnectionException.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     *
     * @param  int  $times  How many answers get lost. One is not enough when stripe-php tries again by itself, because it then gets the saved answer.
     */
    public function succeedsButLosesResponse(int $times = 1): void
    {
        $this->queue->lose($times, 'nextConfirmation()->succeedsButLosesResponse()');
    }

    /**
     * Stripe answers 200 with the status processing, as it does for bank debits. Nothing is thrown and no money
     * has arrived. Finish the payment with lastPayment()->settles() or lastPayment()->failsToSettle().
     *
     * @link https://docs.stripe.com/payments/payment-intents/verifying-status
     */
    public function staysProcessing(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::StaysProcessing, plannedBy: 'nextConfirmation()->staysProcessing()'));
    }
}
