<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Rounding
{
    /**
     * The nearest whole number, and a half goes away from zero. PHP's own round() takes 555.4999999999999 for 555.5 before
     * PHP 8.4, which made some taxes a penny more than in Stripe test mode, checked on 2026-12-28.
     *
     * @link https://www.php.net/manual/en/function.round.php#refsect1-function.round-changelog
     */
    public static function nearest(int|float $number): int
    {
        $whole = (int) $number;

        return abs($number - $whole) >= 0.5 ? $whole + ($number < 0 ? -1 : 1) : $whole;
    }
}
