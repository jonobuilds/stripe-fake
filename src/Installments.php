<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The plans with which a customer can pay a card payment in parts. The plans in Japan were checked in Stripe test mode on 2026-12-30, where they are
 * on by default. Those in Mexico follow the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/installments
 */
final class Installments
{
    /** How many months, by the country of the account and the brand of the card. An empty name is for every other brand. */
    private const MONTHS = [
        'JP' => ['jcb' => [2, 3, 5, 6, 10, 12, 15, 18, 20, 24], '' => [2, 3, 5, 6, 10, 12, 15, 18, 20, 24, 30, 36, 42, 48, 54, 60]],
        'MX' => ['' => [3, 6, 9, 12, 18, 24]],
    ];

    private const CURRENCIES = ['JP' => 'jpy', 'MX' => 'mxn'];

    /** Whether an account in this country has them without asking. */
    public static function areOn(string $country): bool
    {
        return $country === 'JP';
    }

    /** @return list<array{count: int|null, interval: string|null, type: string}> What the card can be paid with in parts. */
    public static function plans(string $country, string $currency, PaymentMethod $card): array
    {
        if ($card->type() !== PaymentTypes::CARD || (self::CURRENCIES[$country] ?? null) !== $currency) {
            return [];
        }
        [$brand, , $funding, $of] = TestCards::details($card->testCard);
        if ($of !== $country || $funding !== 'credit') {
            return [];
        }
        $plans = array_map(fn (int $months): array => ['count' => $months, 'interval' => 'month', 'type' => 'fixed_count'], self::MONTHS[$country][$brand] ?? self::MONTHS[$country]['']);

        return $country === 'JP' ? [...$plans, ['count' => null, 'interval' => null, 'type' => 'bonus'], ['count' => null, 'interval' => null, 'type' => 'revolving']] : $plans;
    }

    /**
     * The plan that a request names, as Stripe shows it. Null when the card does not have it.
     *
     * @param  list<array{count: int|null, interval: string|null, type: string}>  $plans
     * @param  array<array-key, mixed>  $given
     * @return array{count: int|null, interval: string|null, type: string}|null
     */
    public static function chosen(array $plans, array $given): ?array
    {
        foreach ($plans as $plan) {
            if ($plan['type'] === ($given['type'] ?? null) && $plan['count'] === ($given['count'] ?? null)) {
                return $plan;
            }
        }

        return null;
    }
}
