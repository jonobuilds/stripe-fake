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
    private ?string $currency = null;

    /** @var array<string, float|null> By currency. Null for one that your account keeps. */
    private array $rates = [];

    private float $conversionFee = 0;

    private float $percentage = 0;

    private int $fixed = 0;

    private int $dispute = 0;

    private int $failure = 0;

    /** @param  array<string, float|int|null>  $rates */
    public function settle(string $currency, array $rates, float $conversionFee): void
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
        $this->currency = $currency;
        $this->rates = array_map(fn (float|int|null $rate): ?float => $rate === null ? null : (float) $rate, $rates);
        $this->conversionFee = $conversionFee;
    }

    public function charge(float $percentage, int $fixed, int $dispute, int $failure): void
    {
        self::ensurePercentage($percentage);
        if (min($fixed, $dispute, $failure) < 0) {
            throw new StripeFakeException('A fee cannot be less than 0.');
        }
        [$this->percentage, $this->fixed, $this->dispute, $this->failure] = [$percentage, $fixed, $dispute, $failure];
    }

    /** The currency of your account, which Stripe uses where nothing names another. */
    public function currency(): string
    {
        return $this->currency ?? 'usd';
    }

    /** What an amount in this currency is multiplied with, or null when the account keeps it as it is. */
    public function rate(string $currency): ?float
    {
        if ($this->currency === null || $currency === $this->currency) {
            return null;
        }

        return array_key_exists($currency, $this->rates)
            ? $this->rates[$currency]
            : throw new StripeFakeException("settlesIn('".$this->currency."') has no exchange rate for {$currency}. Add one, or null when your account keeps {$currency}.");
    }

    /** @return list<string> Your own currency, and those that it has a rate for. */
    public function currencies(): array
    {
        $rates = array_keys(array_filter($this->rates, fn (?float $rate): bool => $rate !== null));

        return $this->currency === null || $rates === [] ? [] : array_values(array_unique([$this->currency, ...$rates]));
    }

    public function knows(string $currency): bool
    {
        return in_array($currency, $this->currencies(), true);
    }

    /** Whether the test named a currency with settlesIn(). */
    public function isOn(): bool
    {
        return $this->currency !== null;
    }

    /**
     * The rate between two currencies, through the one of your account. Null when nothing is converted.
     *
     * @link https://docs.stripe.com/connect/currencies/fx-quotes-api
     */
    public function between(string $from, string $to): ?float
    {
        if ($this->currency === null || $from === $to) {
            return null;
        }
        $worth = fn (string $currency): float => $currency === $this->currency ? 1.0 : $this->rate($currency)
            ?? throw new StripeFakeException("settlesIn('".$this->currency."') says that your account keeps {$currency}, so there is no exchange rate between {$from} and {$to}. Add one.");

        return $worth($from) / $worth($to);
    }

    public function exchange(int $amount, string $from, string $to): int
    {
        return (int) round($amount * ($this->between($from, $to) ?? 1));
    }

    public function convert(int $amount, string $currency): int
    {
        $rate = $this->rate($currency);

        return $rate === null ? $amount : (int) round($amount * $rate);
    }

    /**
     * What Stripe keeps of a payment.
     *
     * @param  int  $amount  In the currency of the account.
     * @return list<array{int, string}> Each fee, and what Stripe calls it.
     */
    public function ofPayment(int $amount, bool $isConverted): array
    {
        return $this->fees([
            [(int) round($amount * $this->percentage / 100) + $this->fixed, 'Stripe processing fees'],
            [$isConverted ? (int) round($amount * $this->conversionFee / 100) : 0, 'Stripe currency conversion fee'],
        ]);
    }

    /** @return list<array{int, string}> For the money that was held but never taken. */
    public function ofRelease(int $amount): array
    {
        return $this->fees([[-(int) round($amount * $this->percentage / 100), 'Stripe processing fee refund']]);
    }

    /** @return list<array{int, string}> */
    public function ofDispute(): array
    {
        return $this->fees([[$this->dispute, 'Dispute fee']]);
    }

    /** @return list<array{int, string}> For a bank debit whose money did not come. */
    public function ofFailure(): array
    {
        return $this->fees([[$this->failure, 'Payment failure fees']]);
    }

    /**
     * @param  list<array{int, string}>  $fees
     * @return list<array{int, string}>
     */
    private function fees(array $fees): array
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
