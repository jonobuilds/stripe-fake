<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Exceptions;

final class UnsupportedRequest extends StripeFakeException
{
    public static function endpoint(string $method, string $path): self
    {
        return new self(
            "stripe-fake does not support {$method} {$path}, and will not guess what Stripe would answer.\n"
            ."If your test needs it, register a response first:\n\n"
            ."    \$stripe->respondTo('{$method}', '{$path}', ['id' => '...', 'object' => '...']);"
        );
    }

    public static function streaming(string $method, string $path): self
    {
        return new self("stripe-fake does not support streaming, which {$method} {$path} uses.");
    }

    public static function detail(string $method, string $path, string $what): self
    {
        return new self("stripe-fake does not support {$what} on {$method} {$path} yet, and will not ignore it.");
    }

    public static function undocumentedReplay(string $method, string $path, string $key): self
    {
        return new self(
            "stripe-fake cannot tell what Stripe would answer to {$method} {$path} with the idempotency key '{$key}'. "
            .'The first request with that key failed, and Stripe does not document whether that error is saved and repeated. '
            .'Use a new key for the new attempt.'
        );
    }

    public static function apiVersion(string $version, string $supported): self
    {
        return new self("stripe-fake does not support Stripe API version {$version}. It supports {$supported}."
            .(str_ends_with($version, '.preview') ? ' A .preview version of the same day as one of them works for shared payment tokens only: to create, look up and revoke one, and to pay with one.' : ''));
    }
}
