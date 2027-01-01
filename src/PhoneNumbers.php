<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Phone numbers, which Stripe keeps with the code of their country. Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 */
final readonly class PhoneNumbers
{
    /** The number with its country, such as +14155552671. A number without one is read as one of the United States, or kept as it is for another country. */
    public static function read(string $number, string $param, string $country = 'US'): string
    {
        $digits = (string) preg_replace('/\D/', '', $number);
        $isNational = ! str_starts_with(trim($number), '+');
        $isAmerican = $isNational ? in_array($country, ['US', 'CA'], true) : str_starts_with($digits, '1');
        $isValid = match (true) {
            preg_match('/^[+\d\s().\/-]+$/', $number) !== 1, $isNational && $country === 'JP' => false,
            $isAmerican => preg_match('/^1?[2-9]\d{2}[2-9]\d{6}$/', $digits) === 1,
            default => strlen($digits) >= 8 && strlen($digits) <= 15,
        };
        if (! $isValid) {
            throw StripeError::rule("\"{$number}\" is an invalid phone number. Enter a complete phone number.", $param);
        }

        return match (true) {
            $isAmerican => '+1'.substr($digits, -10),
            $isNational => $number,
            default => "+{$digits}",
        };
    }
}
