<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the bank decides about a dispute.
 *
 * @link https://docs.stripe.com/disputes/how-disputes-work
 */
final readonly class DisputeTimes
{
    /** @internal */
    public function __construct(private Disputes $disputes, public string $id) {}

    /**
     * The bank agrees with you, and the money comes back. Stripe sends charge.dispute.closed and charge.dispute.funds_reinstated.
     * A question of a bank ends without a chargeback.
     */
    public function isWon(): void
    {
        $this->disputes->decide($this->disputes->named($this->id), isWon: true);
    }

    /** The cardholder keeps the money. Stripe sends charge.dispute.closed. A question of a bank becomes a chargeback, which can still be won. */
    public function isLost(): void
    {
        $this->disputes->decide($this->disputes->named($this->id), isWon: false);
    }
}
