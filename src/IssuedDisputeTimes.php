<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What the card network decides about a purchase that your application disputed.
 *
 * @link https://docs.stripe.com/issuing/purchases/disputes#lifecycle
 */
final readonly class IssuedDisputeTimes
{
    /** @link https://docs.stripe.com/api/issuing/disputes/object#issuing_dispute_object-loss_reason */
    private const REASONS = [
        'cardholder_authentication_issuer_liability', 'eci5_token_transaction_with_tavv', 'excess_disputes_in_timeframe', 'has_not_met_the_minimum_dispute_amount_requirements',
        'invalid_duplicate_dispute', 'invalid_incorrect_amount_dispute', 'invalid_no_authorization', 'invalid_use_of_disputes', 'merchandise_delivered_or_shipped',
        'merchandise_or_service_as_described', 'not_cancelled', 'other', 'refund_issued', 'submitted_beyond_allowable_time_limit', 'transaction_3ds_required',
        'transaction_approved_after_prior_fraud_dispute', 'transaction_authorized', 'transaction_electronically_read', 'transaction_qualifies_for_visa_easy_payment_service', 'transaction_unattended',
    ];

    /** @internal */
    public function __construct(private IssuedPurchases $purchases, private Record $dispute) {}

    /** The money comes back. Stripe sends issuing_dispute.funds_reinstated and issuing_dispute.closed. */
    public function isWon(): void
    {
        $this->ensure('submitted');
        $this->purchases->closeDispute($this->dispute, 'won');
    }

    /** The seller keeps the money. Stripe sends issuing_dispute.closed. */
    public function isLost(string $reason = 'transaction_authorized'): void
    {
        $this->ensure('submitted');
        if (! in_array($reason, self::REASONS, true)) {
            throw new StripeFakeException("'{$reason}' is not a loss_reason of Stripe. See https://docs.stripe.com/api/issuing/disputes/object.");
        }
        $this->purchases->closeDispute($this->dispute, 'lost', $reason);
    }

    /** Your application did not submit the dispute within 110 days. Stripe sends issuing_dispute.closed. */
    public function expires(): void
    {
        $this->ensure('unsubmitted');
        $this->purchases->closeDispute($this->dispute, 'expired');
    }

    private function ensure(string $status): void
    {
        if ($this->dispute->text('status') !== $status) {
            throw new StripeFakeException("The dispute {$this->dispute->id} has the status {$this->dispute->text('status')}. This needs {$status}.");
        }
    }
}
