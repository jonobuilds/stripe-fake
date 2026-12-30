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

    public static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-a'.substr($hex, 17, 3).'-'.substr($hex, 20);
    }
}
