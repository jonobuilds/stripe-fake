<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the Stripe account of a test takes, as far as the test says so.
 *
 * @internal
 */
final class AccountMethods
{
    /** @var list<string> The types of payment method that are not switched on. */
    public static array $switchedOff = [];

    /** Whether it may send the numbers of cards. */
    public static bool $takesCardNumbers = false;

    /** Whether it may still save cards by tokens such as tok_visa. */
    public static bool $takesCardTokens = false;

    public static function reset(): void
    {
        self::$switchedOff = [];
        self::$takesCardNumbers = false;
        self::$takesCardTokens = false;
    }
}
