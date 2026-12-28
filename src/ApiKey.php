<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use SensitiveParameter;

/**
 * Reads the kind of an API key without letting the key itself travel any further.
 *
 * @internal
 *
 * @link https://docs.stripe.com/keys Prefixes, including sk_org_live_ for organisations.
 */
final readonly class ApiKey
{
    private function __construct(public bool $isLive, public string $redacted) {}

    public static function from(#[SensitiveParameter] string $key): self
    {
        preg_match('/^((?:[a-z]+_)*(?:live|test)_)?(.*)$/s', $key, $parts);
        $prefix = $parts[1] ?? '';
        $secret = $parts[2] ?? '';

        return new self(
            isLive: str_ends_with($prefix, 'live_'),
            redacted: $prefix.'****'.(strlen($secret) >= 12 ? substr($secret, -4) : ''),
        );
    }
}
