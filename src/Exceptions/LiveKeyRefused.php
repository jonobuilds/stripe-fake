<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Exceptions;

final class LiveKeyRefused extends StripeFakeException
{
    public static function key(string $redactedKey): self
    {
        return new self(
            "stripe-fake refuses to run with a live Stripe key ({$redactedKey}). "
            .'Nothing was sent to Stripe. Use a test key in your test environment.'
        );
    }
}
