<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * How the Stripe account of a test is set up, as far as the test says so.
 *
 * Many objects of the fake ask for it, so the one in use is kept for the whole process, as with the clock. Each account has its own.
 *
 * @internal
 */
final class AccountSettings
{
    private static ?self $current = null;

    /** @var list<string> The types of payment method that are not switched on. */
    public array $switchedOff = [];

    /** Whether it may send the numbers of cards. */
    public bool $takesCardNumbers = false;

    /** Whether it may still save cards by tokens such as tok_visa. */
    public bool $takesCardTokens = false;

    /** Whether a test lets every amount through, however small. */
    public bool $takesSmallAmounts = false;

    /** How much more than the hold it may capture, as a percentage. */
    public ?float $overcapture = null;

    public function __construct(public readonly Settlement $settlement = new Settlement) {}

    public static function current(): self
    {
        return self::$current ??= new self;
    }

    /** Makes the settings of an account those in use, and gives back the ones that were. */
    public static function use(?self $settings): ?self
    {
        [$before, self::$current] = [self::$current, $settings];

        return $before;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $what
     * @return T
     */
    public function during(Closure $what): mixed
    {
        $before = self::use($this);
        try {
            return $what();
        } finally {
            self::use($before);
        }
    }
}
