<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The exchange rates that a test gives. Stripe's own change all the time, so the fake has none.
 *
 * @internal
 */
final class ExchangeRates
{
    /** How long a rate is locked: https://docs.stripe.com/api/v2/money-management/payout-intents/object */
    private const LOCK = 300;

    /** @var array<string, string> */
    private array $rates = [];

    public function set(string $from, string $to, string $rate): void
    {
        if (preg_match('/^\d{1,9}(\.\d{1,10})?$/D', $rate) !== 1 || (float) $rate <= 0) {
            throw new StripeFakeException("'{$rate}' is not an exchange rate. Write one such as '0.9200'.");
        }
        $this->rates[strtolower("{$from}:{$to}")] = $rate;
    }

    public function find(string $from, string $to): ?string
    {
        return $this->rates["{$from}:{$to}"] ?? null;
    }

    /** @return list<string> Each currency that a rate names. */
    public function currencies(): array
    {
        return $this->rates === [] ? [] : array_values(array_unique(explode(':', implode(':', array_keys($this->rates)))));
    }

    /** What an amount is in the other currency, in its minor units. */
    public static function exchange(int $value, string $rate, int $digitsBefore, int $digitsAfter): int
    {
        return (int) round($value * (float) $rate * 10 ** ($digitsAfter - $digitsBefore));
    }

    /** How much of the other currency makes this amount. */
    public static function reverse(int $value, string $rate, int $digitsBefore, int $digitsAfter): int
    {
        return (int) round($value / (float) $rate * 10 ** ($digitsBefore - $digitsAfter));
    }

    /** @return array<string, mixed> The fx_quote of a payout intent. */
    public static function quote(string $from, string $to, string $rate): array
    {
        return [
            'lock_duration' => 'five_minutes', 'lock_expires_at' => JsonInput::moment(Clock::now() + self::LOCK), 'lock_status' => 'active',
            'rates' => [$from => ['exchange_rate' => $rate]], 'to_currency' => $to,
        ];
    }

    /**
     * The same one as it is now.
     *
     * @param  array<array-key, mixed>  $quote
     * @return array<array-key, mixed>
     */
    public static function now(array $quote): array
    {
        $until = $quote['lock_expires_at'] ?? null;

        return is_string($until) && strtotime($until) <= Clock::now() ? ['lock_status' => 'expired'] + $quote : $quote;
    }
}
