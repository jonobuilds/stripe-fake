<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Whether the invoice of a new period stays a draft until an hour has passed. The helpers of a test skip that hour.
 *
 * @internal
 */
final class Waiting
{
    public bool $isOn = false;
}
