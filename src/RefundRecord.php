<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** A refund that the application made, with the status it has now. */
final readonly class RefundRecord
{
    /**
     * @param  int  $amount  In the currency's smallest unit.
     * @param  string|null  $paymentIntent  Null for money that a customer had left with you, which paid for nothing.
     * @param  string  $status  succeeded, pending or failed.
     * @param  string|null  $account  The connected account, or null for your own.
     */
    public function __construct(
        public string $id,
        public ?string $paymentIntent,
        public int $amount,
        public string $currency,
        public string $status,
        public ?string $account = null,
    ) {}
}
