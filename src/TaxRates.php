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
    public function __construct(private Library $library, private Tax $tax, private Accounts $accounts) {}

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
        $liability = $given->nested('liability', ['account', 'type']);
        $type = $liability->oneOf('type', ['account', 'self']);
        $liable = $this->liable($type, $liability->notEmpty('account'));
        if (! $given->boolean('enabled')) {
            return null;
        }
        $tax = $current ?? $this->tax->automatic();

        return $type === null ? $tax : $tax->owedBy($liable);
    }

    /**
     * The connected account that owes the tax. Its errors were checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/tax/tax-for-platforms
     *
     * @return string|null Null when it is your own account.
     */
    private function liable(?string $type, ?string $account): ?string
    {
        $param = 'automatic_tax[liability][account]';
        if ($type !== 'account') {
            return $account === null ? null : throw StripeError::refusedValue('Only a liability with type=account names an account.', $param);
        }
        $this->accounts->ensureExists($account ?? throw StripeError::refusedValue('A liability with type=account needs the account.', $param), 'account', $param);

        return $account;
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
        $liability = is_array($wanted['liability'] ?? null) ? $wanted['liability'] : [];
        $liable = $this->liable(...array_map(fn (string $name): ?string => is_string($liability[$name] ?? null) ? $liability[$name] : null, ['type', 'account']));

        return ($wanted['enabled'] ?? false) === true ? $this->tax->automatic($liable) : null;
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
