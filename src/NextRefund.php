<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/** Chooses how the next refund request ends. */
final readonly class NextRefund
{
    /** @link https://docs.stripe.com/error-codes */
    private const REJECTIONS = ['charge_already_refunded', 'charge_disputed', 'refund_disputed_payment'];

    /** @internal */
    public function __construct(private OutcomeQueue $queue) {}

    /**
     * Stripe refuses, as when someone has already refunded the payment in the Dashboard. No money moves, and
     * refunding the same payment again fails in the same way.
     */
    public function isRejected(string $code = 'charge_already_refunded'): void
    {
        if (! in_array($code, self::REJECTIONS, true)) {
            throw new StripeFakeException("stripe-fake cannot reject a refund with '{$code}'. Use one of: ".implode(', ', self::REJECTIONS).'.');
        }

        $this->queue->add(new PlannedOutcome(Outcome::IsRejected, $code, "nextRefund()->isRejected('{$code}')"));
    }

    /**
     * Stripe accepts the refund, but no money has moved yet. Finish it with lastRefund()->succeeds() or lastRefund()->fails().
     *
     * @link https://docs.stripe.com/testing#refunds
     */
    public function staysPending(): void
    {
        $this->queue->add(new PlannedOutcome(Outcome::StaysPending, plannedBy: 'nextRefund()->staysPending()'));
    }

    /**
     * Stripe makes the refund, but the connection times out before the application hears of it.
     * stripe-php throws an ApiConnectionException.
     *
     * @link https://docs.stripe.com/error-low-level#network-errors
     *
     * @param  int  $times  How many answers get lost. One is not enough when stripe-php tries again by itself, because it then gets the saved answer.
     */
    public function succeedsButLosesResponse(int $times = 1): void
    {
        $this->queue->lose($times, 'nextRefund()->succeedsButLosesResponse()');
    }
}
