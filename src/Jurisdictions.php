<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The state, county, city and districts that share one sales tax in the United States.
 *
 * Read from calculations in Stripe test mode on 2026-12-30, in California and New York.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/calculating#tax-breakdowns
 *
 * @phpstan-type Part array{level: string, name: string, percentage: float, usual: float, reason: string, sourcing: string}
 */
final class Jurisdictions
{
    public const LEVELS = ['state', 'county', 'city', 'district'];

    /** Where a seller in the same state charges the taxes of the place that it sends from. The others use the place of the customer. */
    private const BY_ORIGIN = ['IL', 'MO', 'MS', 'TX'];

    /**
     * Whose place decides a tax. California does it by the office of the seller, but only for the state and the county.
     *
     * @param  string|null  $office  The state of the head office.
     * @param  string|null  $sender  The state from which it is sent.
     */
    public static function sourcing(string $level, string $state, ?string $office, ?string $sender): string
    {
        $isOrigin = $state === 'CA' ? $office === 'CA' && in_array($level, ['state', 'county'], true) : ($sender ?? $office) === $state && in_array($state, self::BY_ORIGIN, true);

        return $isOrigin ? 'origin' : 'destination';
    }

    /**
     * What each place gets of a tax that is rounded already. When their rounded shares come to more or less than it, those with the most tax
     * give or take one unit each, as between the lines of an invoice.
     *
     * @param  list<Part>  $parts
     * @return list<int>
     */
    public static function share(int $tax, array $parts): array
    {
        $weights = array_map(fn (array $part): float => in_array($part['reason'], Tax::TAXED, true) ? $part['percentage'] : 0.0, $parts);
        $all = array_sum($weights);
        $shares = array_map(fn (float $weight): int => $all === 0.0 ? 0 : Rounding::nearest($tax * $weight / $all), $weights);
        $difference = $tax - array_sum($shares);
        $places = array_keys(array_filter($weights));
        usort($places, fn (int $one, int $other): int => [abs($shares[$other]), $one] <=> [abs($shares[$one]), $other]);
        foreach (array_slice($places, 0, abs($difference)) as $place) {
            $shares[$place] += $difference <=> 0;
        }

        return array_values($shares);
    }

    /**
     * How a calculation shows them: by level, then the most tax first, then by name.
     *
     * @param  list<Part>  $parts
     * @return list<array<string, mixed>>
     */
    public static function show(array $parts, int $tax, int $taxable, string $state): array
    {
        $shown = [];
        foreach (self::share($tax, $parts) as $place => $amount) {
            $part = $parts[$place];
            $isTaxed = in_array($part['reason'], Tax::TAXED, true);
            $shown[] = [
                'amount' => $amount,
                'jurisdiction' => ['country' => 'US', 'display_name' => $part['name'], 'level' => $part['level'], 'state' => $state],
                'sourcing' => $part['sourcing'],
                'tax_rate_details' => $isTaxed ? ['display_name' => Tax::nameOf('sales_tax'), 'percentage_decimal' => Tax::decimal($part['percentage']), 'tax_type' => 'sales_tax'] : null,
                'taxability_reason' => $part['reason'],
                'taxable_amount' => $isTaxed ? $taxable : 0,
            ];
        }
        $rank = array_flip(self::LEVELS);
        usort($shown, fn (array $one, array $other): int => [$rank[$one['jurisdiction']['level']], -$one['amount'], $one['jurisdiction']['display_name']] <=> [$rank[$other['jurisdiction']['level']], -$other['amount'], $other['jurisdiction']['display_name']]);

        return $shown;
    }
}
