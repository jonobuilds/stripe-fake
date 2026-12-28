<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** The body and the Stripe-Signature header of a webhook request, ready to send to your application. */
final readonly class SignedWebhook
{
    /** @internal */
    public function __construct(
        /** Send it exactly as it is. Any change breaks the signature. */
        public string $payload,
        public string $signature,
    ) {}
}
