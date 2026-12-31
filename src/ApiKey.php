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

    /**
     * Refuses what is not the secret key of a test mode, as Stripe does. A page may use the publishable key for a few things.
     * Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/error-codes#secret-key-required
     *
     * @param  array<array-key, mixed>  $params
     */
    public static function ensureSecret(#[SensitiveParameter] string $key, string $method, string $path, array $params): void
    {
        if (preg_match('/^(sk|rk)_(org_)?test_\S/', $key) === 1) {
            return;
        }
        if (preg_match('/^pk_test_\S/', $key) !== 1) {
            throw StripeError::invalidKey(self::masked($key));
        }
        if ($method === 'POST' && preg_match('#^/v1/(confirmation_tokens|payment_methods|radar/session|sources|tokens)$#', $path) === 1) {
            return;
        }
        if (preg_match($method === 'GET' ? '#^/v1/(payment_intents|setup_intents|sources)/\w+$#' : '#^/v1/(payment_intents|setup_intents)/\w+/(confirm|verify_microdeposits)$#', $path) !== 1) {
            throw StripeError::secretKeyRequired();
        }
        if (($params['client_secret'] ?? '') === '') {
            throw StripeError::missingParameter('client_secret');
        }
    }

    /** As Stripe writes a key in its errors: the kind and the last four characters. */
    private static function masked(#[SensitiveParameter] string $key): string
    {
        $kind = preg_match('/^(?:[a-z]+_)*test_/', $key, $match) === 1 ? $match[0] : '';
        $rest = strlen($key) - strlen($kind);

        return $rest < 8 ? $key : $kind.str_repeat('*', $rest - 4).substr($key, -4);
    }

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
