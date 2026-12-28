<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** Money that was taken, whether by a capture request or by automatic capture. */
final readonly class Capture
{
    /**
     * @param  int  $amount  In the currency's smallest unit.
     * @param  string|null  $account  The connected account, or null for your own.
     */
    public function __construct(
        public string $paymentIntent,
        public int $amount,
        public string $currency,
        public ?string $account = null,
    ) {}
}
