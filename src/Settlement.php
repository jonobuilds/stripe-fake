<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What your account at Stripe is paid out in, and what Stripe keeps of each payment. Both are part of your contract with Stripe, so a test has
 * to say them. Without that the fake takes no fees and converts nothing.
 *
 * How Stripe rounds, and what it says about each amount, comes from Stripe test mode, checked on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/currencies/conversions
 */
final class Settlement
{
    private static ?string $currency = null;

    /** @var array<string, float|null> By currency. Null for one that your account keeps. */
    private static array $rates = [];

    private static float $conversionFee = 0;

    private static float $percentage = 0;

    private static int $fixed = 0;

    private static int $dispute = 0;

    private static int $failure = 0;

    public static function reset(): void
    {
        self::$currency = null;
        self::$rates = [];
        self::$conversionFee = self::$percentage = 0;
        self::$fixed = self::$dispute = self::$failure = 0;
    }

    /** @param  array<string, float|int|null>  $rates */
    public static function settle(string $currency, array $rates, float $conversionFee): void
    {
        foreach ([$currency, ...array_keys($rates)] as $name) {
            if (preg_match('/^[a-z]{3}$/', $name) !== 1) {
                throw new StripeFakeException("'{$name}' is not a currency. Stripe writes them as three lowercase letters, such as gbp.");
            }
        }
        foreach ($rates as $name => $rate) {
            if ($rate !== null && $rate <= 0) {
                throw new StripeFakeException("The exchange rate of {$name} has to be more than 0.");
            }
        }
        self::ensurePercentage($conversionFee);
        self::$currency = $currency;
        self::$rates = array_map(fn (float|int|null $rate): ?float => $rate === null ? null : (float) $rate, $rates);
        self::$conversionFee = $conversionFee;
    }

    public static function charge(float $percentage, int $fixed, int $dispute, int $failure): void
    {
        self::ensurePercentage($percentage);
        if (min($fixed, $dispute, $failure) < 0) {
            throw new StripeFakeException('A fee cannot be less than 0.');
        }
        [self::$percentage, self::$fixed, self::$dispute, self::$failure] = [$percentage, $fixed, $dispute, $failure];
    }

    /** The currency of your account, which Stripe uses where nothing names another. */
    public static function currency(): string
    {
        return self::$currency ?? 'usd';
    }

    /** What an amount in this currency is multiplied with, or null when the account keeps it as it is. */
    public static function rate(string $currency): ?float
    {
        if (self::$currency === null || $currency === self::$currency) {
            return null;
        }

        return array_key_exists($currency, self::$rates)
            ? self::$rates[$currency]
            : throw new StripeFakeException("settlesIn('".self::$currency."') has no exchange rate for {$currency}. Add one, or null when your account keeps {$currency}.");
    }

    /** @return list<string> Your own currency, and those that it has a rate for. */
    public static function currencies(): array
    {
        $rates = array_keys(array_filter(self::$rates, fn (?float $rate): bool => $rate !== null));

        return self::$currency === null || $rates === [] ? [] : array_values(array_unique([self::$currency, ...$rates]));
    }

    public static function knows(string $currency): bool
    {
        return in_array($currency, self::currencies(), true);
    }

    /** Whether the test named a currency with settlesIn(). */
    public static function isOn(): bool
    {
        return self::$currency !== null;
    }

    /**
     * The rate between two currencies, through the one of your account. Null when nothing is converted.
     *
     * @link https://docs.stripe.com/connect/currencies/fx-quotes-api
     */
    public static function between(string $from, string $to): ?float
    {
        if (self::$currency === null || $from === $to) {
            return null;
        }
        $worth = fn (string $currency): float => $currency === self::$currency ? 1.0 : self::rate($currency)
            ?? throw new StripeFakeException("settlesIn('".self::$currency."') says that your account keeps {$currency}, so there is no exchange rate between {$from} and {$to}. Add one.");

        return $worth($from) / $worth($to);
    }

    public static function exchange(int $amount, string $from, string $to): int
    {
        return (int) round($amount * (self::between($from, $to) ?? 1));
    }

    public static function convert(int $amount, string $currency): int
    {
        $rate = self::rate($currency);

        return $rate === null ? $amount : (int) round($amount * $rate);
    }

    /**
     * What Stripe keeps of a payment.
     *
     * @param  int  $amount  In the currency of the account.
     * @return list<array{int, string}> Each fee, and what Stripe calls it.
     */
    public static function ofPayment(int $amount, bool $isConverted): array
    {
        return self::fees([
            [(int) round($amount * self::$percentage / 100) + self::$fixed, 'Stripe processing fees'],
            [$isConverted ? (int) round($amount * self::$conversionFee / 100) : 0, 'Stripe currency conversion fee'],
        ]);
    }

    /** @return list<array{int, string}> For the money that was held but never taken. */
    public static function ofRelease(int $amount): array
    {
        return self::fees([[-(int) round($amount * self::$percentage / 100), 'Stripe processing fee refund']]);
    }

    /** @return list<array{int, string}> */
    public static function ofDispute(): array
    {
        return self::fees([[self::$dispute, 'Dispute fee']]);
    }

    /** @return list<array{int, string}> For a bank debit whose money did not come. */
    public static function ofFailure(): array
    {
        return self::fees([[self::$failure, 'Payment failure fees']]);
    }

    /**
     * @param  list<array{int, string}>  $fees
     * @return list<array{int, string}>
     */
    private static function fees(array $fees): array
    {
        return array_values(array_filter($fees, fn (array $fee): bool => $fee[0] !== 0));
    }

    private static function ensurePercentage(float $percentage): void
    {
        if ($percentage < 0 || $percentage > 100) {
            throw new StripeFakeException("{$percentage} is not a percentage. Use a number from 0 to 100, such as 1.5.");
        }
    }
}
