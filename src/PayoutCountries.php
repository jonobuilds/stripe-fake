<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Where payouts from a financial account can go, and what happens to a payout to one of Stripe's test accounts there.
 *
 * It follows the documentation, because the comparison may not send a bank account number to Stripe.
 *
 * @internal
 *
 * @link https://docs.stripe.com/global-payouts/testing
 */
final class PayoutCountries
{
    /** @var array<string, array{currency: string, networks: list<string>, digits: int, least: int, most: int|null, with: array<string, string>, accounts: array<string>}>|null */
    private static ?array $all = null;

    /** The debit cards that take payouts, and what happens: https://docs.stripe.com/global-payouts/testing#test-debit-cards */
    private const CARDS = [
        '4000056655665572' => 'failed', '4000058400000279' => 'failed', '4000058400000006' => 'returned', '4000058260000211' => 'failed', '4000058260000229' => 'failed',
    ];

    /** @return array{currency: string, networks: list<string>, digits: int, least: int, most: int|null, with: array<string, string>, accounts: array<string>}|null */
    public static function find(string $country): ?array
    {
        /** @var array<string, array{currency: string, networks: list<string>, digits: int, least: int, most: int|null, with: array<string, string>, accounts: array<string>}> $read */
        $read = self::$all ?? require __DIR__.'/payout-countries.php';
        self::$all = $read;

        return $read[$country] ?? null;
    }

    /** What happens to a payout to this account or card, such as "returned". A number that Stripe does not name succeeds. */
    public static function outcome(Record $method): string
    {
        $number = (string) $method->text('number');

        return $method->text('type') === 'card' ? self::CARDS[$number] ?? 'succeeds' : self::find((string) $method->text('country'))['accounts'][$number] ?? 'succeeds';
    }
}
