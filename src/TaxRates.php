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
    public function __construct(private Library $library, private Tax $tax) {}

    /**
     * Whether a request switches automatic tax on.
     *
     * @link https://docs.stripe.com/api/invoices/create#create_invoice-automatic_tax
     *
     * @param  AutomaticTax|null  $current  What stays when the request does not say.
     */
    public function automatic(Parameters $params, ?AutomaticTax $current = null): ?AutomaticTax
    {
        if (! $params->has('automatic_tax')) {
            return $current;
        }
        $given = $params->nested('automatic_tax', ['enabled', 'liability']);
        $given->required('enabled');
        if ($given->nested('liability', ['type', 'account'])->oneOf('type', ['self']) !== null && $given->nested('liability', ['type', 'account'])->has('account')) {
            throw $given->unsupported('automatic_tax[liability][account]');
        }

        return $given->boolean('enabled') ? $current ?? $this->tax->automatic() : null;
    }

    public function switchedOn(): AutomaticTax
    {
        return $this->tax->automatic();
    }

    /**
     * The same for what Input has read.
     *
     * @param  array<array-key, mixed>  $given
     */
    public function automaticIn(array $given, RecordedRequest $request): ?AutomaticTax
    {
        $wanted = is_array($given['automatic_tax'] ?? null) ? $given['automatic_tax'] : [];
        if (is_array($wanted['liability'] ?? null) && ($wanted['liability']['type'] ?? 'self') !== 'self') {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'automatic_tax[liability][type]=account');
        }

        return ($wanted['enabled'] ?? false) === true ? $this->tax->automatic() : null;
    }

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
