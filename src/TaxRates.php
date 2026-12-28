<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Reads the tax rates that a request names.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/taxes/tax-rates
 */
final readonly class TaxRates
{
    public function __construct(private Library $library) {}

    /**
     * @param  list<Record>  $current  What stays when the request does not name any.
     * @return list<Record>
     */
    public function read(Parameters $params, string $name, ?string $account, array $current = []): array
    {
        if (! $params->has($name)) {
            return $current;
        }

        return $this->named($params->isEmpty($name) ? [] : $params->strings($name), $account, $params->name($name), $current);
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @param  list<Record>  $current
     * @return list<Record>
     */
    public function named(array $ids, ?string $account, string $param, array $current = []): array
    {
        $rates = [];
        foreach ($ids as $place => $id) {
            $id = is_string($id) ? $id : '';
            $rate = $this->library->record('tax_rate', $id, $account) ?? throw StripeError::noSuch(400, 'tax rate', $id, "{$param}[{$place}]");
            // Checked in Stripe test mode on 2026-12-28.
            $rates[] = $rate->is('active') || in_array($rate, $current, true) ? $rate : throw StripeError::rule("The tax rate {$id} is not active.");
        }

        return $rates;
    }

    /**
     * @param  list<Record>  $rates
     * @return list<array<string, mixed>>
     */
    public static function show(array $rates, ApiVersion $version): array
    {
        return array_map(fn (Record $rate): array => $rate->toArray($version), $rates);
    }
}
