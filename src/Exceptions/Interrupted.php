<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Exceptions;

use Error;

/**
 * Your application stops in the middle of a webhook, because the test asked for that.
 *
 * It is an Error, so that code which catches every Exception does not carry on as if nothing had happened.
 */
final class Interrupted extends Error
{
    public static function here(): self
    {
        return new self('stripe-fake stopped your application in the middle of a webhook, because webhooks arrive as \'interrupted\'. It sends the webhook again.');
    }
}
