<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\Dispute;
use Stripe\StripeClient;

final readonly class ChargebackDesk
{
    public function __construct(private StripeClient $stripe) {}

    /** Handles charge.dispute.created: answers with proof of delivery, or gives in when there is none. */
    public function answer(string $disputeId, ?string $trackingNumber): Dispute
    {
        if ($trackingNumber === null) {
            return $this->stripe->disputes->close($disputeId);
        }

        return $this->stripe->disputes->update($disputeId, [
            'evidence' => ['shipping_carrier' => 'Royal Mail', 'shipping_tracking_number' => $trackingNumber],
            'submit' => true,
        ]);
    }

    /** What the disputes of a payment have cost so far. */
    public function lost(string $paymentId): int
    {
        $lost = 0;
        foreach ($this->stripe->disputes->all(['payment_intent' => $paymentId])->data as $dispute) {
            $lost += $dispute->status === 'lost' ? $dispute->amount : 0;
        }

        return $lost;
    }
}
// #endregion code
