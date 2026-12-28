<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Random, so that parallel test processes sharing a database do not produce the same ID.
 *
 * @internal
 */
final class Id
{
    public static function make(string $prefix): string
    {
        return $prefix.'_'.bin2hex(random_bytes(12));
    }
}
