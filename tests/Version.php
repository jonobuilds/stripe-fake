<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests;

use Stripe\Util\ApiVersion;

/** What the stripe-php release in use can do. Tests ask for the API version that brought a difference, or for the service itself. */
final class Version
{
    /** @param  string  $version  The first API version that is different, such as "2025-03-31.basil". */
    public static function isBefore(string $version): bool
    {
        return $version > ApiVersion::CURRENT;
    }

    /** Some releases bring new services without a new API version. */
    public static function has(string $service, ?string $method = null): bool
    {
        $class = "Stripe\\Service\\{$service}Service";

        return class_exists($class) && ($method === null || method_exists($class, $method));
    }
}
