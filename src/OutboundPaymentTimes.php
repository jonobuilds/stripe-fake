<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What becomes of a payout from a financial account after your request. Stripe sends the events of /v2 for each step.
 *
 * @link https://docs.stripe.com/global-payouts/manage-payouts#view-payout-status
 */
final readonly class OutboundPaymentTimes
{
    /** @internal */
    public function __construct(private OutboundPayments $payments, public string $id) {}

    /** Stripe holds the payout back to look at it. It stays processing. */
    public function isReviewed(): void
    {
        $this->payments->review($this->payments->named($this->id));
    }

    /** The money leaves the financial account. */
    public function posts(): void
    {
        $this->payments->post($this->payments->named($this->id));
    }

    /** The payout does not leave, and the money is available again. */
    public function fails(string $reason = 'payout_method_declined'): void
    {
        $this->payments->fail($this->payments->named($this->id), $reason);
    }

    /** The bank sends the money of a posted payout back, usually after a few days. */
    public function isReturned(string $reason = 'payout_method_does_not_exist'): void
    {
        $this->payments->return($this->payments->named($this->id), $reason);
    }
}
