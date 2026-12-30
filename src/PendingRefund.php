<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a reader gives back as soon as the customer holds the card that paid against it.
 *
 * @internal
 *
 * @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA#refund-an-interac-payment
 */
final readonly class PendingRefund
{
    /** @param  array<array-key, mixed>  $metadata */
    public function __construct(
        public PaymentIntent $payment,
        public int $amount,
        public array $metadata,
        public bool $isReversing,
        public bool $isRefundingFee,
    ) {}
}
