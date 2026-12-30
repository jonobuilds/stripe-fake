<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Stripe Tax. The fake knows no tax rates, so a test says which one applies with $stripe->chargesTax().
 *
 * Automatic tax was compared with Stripe test mode on 2026-12-29. The rest is built from Stripe's documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/custom
 */
final class Tax implements Endpoints
{
    private const CALCULATIONS = '/v1/tax/calculations';

    private const TRANSACTIONS = '/v1/tax/transactions';

    private const REGISTRATIONS = '/v1/tax/registrations';

    private const SETTINGS = '/v1/tax/settings';

    private const LOCATIONS = '/v1/tax/locations';

    private const DAYS_VALID = 90;

    private const SHIPPING_CODE = 'txcd_92010001';

    private const NOT_TAXABLE = 'txcd_00000000';

    /** The code of Stripe for what is sold electronically, when neither the product nor the settings have one. */
    public const DEFAULT_CODE = 'txcd_10000000';

    /** How a tax rate that Stripe makes calls the tax. Checked in Stripe test mode on 2026-12-29 for vat only. */
    private const NAMES = ['gst' => 'GST', 'hst' => 'HST', 'jct' => 'JCT', 'pst' => 'PST', 'qst' => 'QST', 'sales_tax' => 'Sales Tax', 'vat' => 'VAT'];

    /** How Stripe names some countries. The others are shown by their code. */
    private const COUNTRIES = ['DE' => 'Germany', 'GB' => 'United Kingdom'];

    /** Where a country alone does not say which tax applies, and what else does. See https://docs.stripe.com/tax/customer-locations */
    private const MORE_THAN_COUNTRY = ['US' => ['postal_code'], 'CA' => ['postal_code', 'state'], 'IN' => ['postal_code', 'state']];

    /** @var array<string, array{float, string}> The percentage and the type of the tax, by country. That of every other country has an empty key. */
    private array $rates = [];

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Vault $vault, private readonly Catalogue $catalogue) {}

    public function charge(float $percentage, string $type, ?string $country = null): void
    {
        if ($percentage < 0 || $percentage > 100) {
            throw new StripeFakeException("A tax of {$percentage}% is not possible. Give a percentage from 0 to 100, such as 20.");
        }
        if ($country !== null && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new StripeFakeException("The country '{$country}' is unknown. Use a two-letter code, such as GB.");
        }
        $this->rates[$country ?? ''] = [$percentage, $type];
    }

    public static function nameOf(string $type): string
    {
        return self::NAMES[$type] ?? strtoupper(str_replace('_', ' ', $type));
    }

    public static function countryName(string $country): string
    {
        return self::COUNTRIES[$country] ?? $country;
    }

    /** Automatic tax for something that is new, before Stripe knows where the customer is. */
    public function automatic(): AutomaticTax
    {
        $this->ensureKnown();

        return new AutomaticTax($this);
    }

    private function ensureKnown(): void
    {
        if ($this->rates === []) {
            throw new StripeFakeException('The fake does not know what Stripe Tax would charge. Say so first, for example with $stripe->chargesTax(20).');
        }
    }

    /**
     * Where Stripe Tax thinks that a customer is: where things are sent, else the billing address, else the card.
     *
     * An address without enough in it does not count. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/tax/customer-locations#address-hierarchy-invoicing
     *
     * @return array{country: string, state: string|null, source: string}|null
     */
    public function locate(Customer $customer, ?string $card = null): ?array
    {
        $found = $this->place($customer->shipping['address'] ?? null, 'shipping_destination')
            ?? $this->place($customer->address, 'billing_address')
            ?? $this->place($this->vault->card($card ?? $customer->defaultPaymentMethod)?->place(), 'payment_method');
        if ($found === null && $customer->ipAddress !== null) {
            throw new StripeFakeException("stripe-fake does not know where the IP address {$customer->ipAddress} is. Give the customer {$customer->id} an address.");
        }

        return $found;
    }

    public function hasCountry(Customer $customer, ?string $card = null): bool
    {
        $addresses = [$customer->shipping['address'] ?? null, $customer->address, $this->vault->card($card ?? $customer->defaultPaymentMethod)?->place()];

        return array_filter($addresses, fn (mixed $address): bool => is_array($address) && is_string($address['country'] ?? null)) !== [];
    }

    /** @return array{country: string, state: string|null, source: string}|null Null when the address does not say enough. */
    public function place(mixed $address, string $source): ?array
    {
        $country = is_array($address) ? $address['country'] ?? null : null;
        if (! is_array($address) || ! is_string($country) || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return null;
        }
        $more = self::MORE_THAN_COUNTRY[$country] ?? [];
        if ($more !== [] && array_filter(array_intersect_key($address, array_flip($more))) === []) {
            return null;
        }
        if ($country === 'US' && preg_match('/^[0-9]{5}(-?[0-9]{4})?$/', is_string($address['postal_code'] ?? null) ? $address['postal_code'] : '') !== 1) {
            return null;
        }

        return ['country' => $country, 'state' => is_string($address['state'] ?? null) ? $address['state'] : null, 'source' => $source];
    }

    /**
     * What a customer shows when a request expands their tax.
     *
     * @link https://docs.stripe.com/api/customers/object#customer_object-tax
     *
     * @return array<string, mixed>
     */
    public function of(Customer $customer): array
    {
        $place = $this->locate($customer);

        return [
            'automatic_tax' => match (true) {
                $place === null => 'unrecognized_location',
                $this->isCollecting($place['country']) => 'supported',
                default => 'not_collecting',
            },
            'ip_address' => $customer->ipAddress,
            'location' => $place,
            'provider' => 'stripe',
        ];
    }

    private function isCollecting(?string $country): bool
    {
        return isset($this->rates['']) || isset($this->rates[$country ?? '']);
    }

    /**
     * Whether the tax is part of a price or comes on top. Null when nobody has said so.
     *
     * @link https://docs.stripe.com/tax/products-prices-tax-codes-tax-behavior#setting-a-default-tax-behavior-(recommended)
     */
    public function behaviour(string $own, string $currency, ?string $account): ?string
    {
        $behaviour = $own === 'unspecified' ? $this->settings($account)->map('defaults')['tax_behavior'] ?? null : $own;

        return match ($behaviour) {
            'inferred_by_currency' => in_array($currency, ['cad', 'usd'], true) ? 'exclusive' : 'inclusive',
            'exclusive', 'inclusive' => $behaviour,
            default => null,
        };
    }

    public function codeOfProduct(string $product, ?string $account): ?string
    {
        return $this->catalogue->product($product, $account)?->taxCode;
    }

    /**
     * Why a tax is what it is. Which reason comes first was checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/tax/zero-tax
     */
    public function reason(?string $country, ?string $code, string $exempt): string
    {
        return match (true) {
            $exempt === 'reverse' => 'reverse_charge',
            ! $this->isCollecting($country) => 'not_collecting',
            $exempt === 'exempt' => 'customer_exempt',
            $code === self::NOT_TAXABLE => 'not_collecting',
            default => 'standard_rated',
        };
    }

    /**
     * The tax rate that Stripe makes for a country. It is not active, no list has it, and Stripe uses it again.
     *
     * Checked in Stripe test mode on 2026-12-29. For a country in which you do not collect tax, Stripe knows the percentage and the fake does not.
     *
     * @param  array{country: string, state: string|null, source: string}  $place
     */
    public function rateOf(array $place, bool $isInclusive, string $reason, ?string $code, ?string $account): Record
    {
        [$percentage, $type] = $this->rates[$place['country']] ?? $this->rates[''] ?? [0.0, 'vat'];
        $percentage = $code === self::NOT_TAXABLE ? 0.0 : $percentage;
        $values = [
            'active' => false,
            'country' => $place['country'],
            'display_name' => self::nameOf($type),
            'effective_percentage' => $reason === 'standard_rated' ? $percentage : 0.0,
            'inclusive' => $isInclusive,
            'jurisdiction' => self::countryName($place['country']),
            'jurisdiction_level' => 'country',
            'metadata' => [],
            'percentage' => $percentage,
            'rate_type' => 'percentage',
            'tax_type' => $type,
            '_isByStripe' => true,
        ];
        foreach ($this->library->records('tax_rate', $account) as $rate) {
            if ($rate->values === $values) {
                return $rate;
            }
        }

        return $this->library->add(new Record('tax_rate', Id::make('txr'), $account, $values));
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::CALCULATIONS => $this->calculate(...),
            'GET '.self::CALCULATIONS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, 'GET '.self::CALCULATIONS.'/{id}', 'tax.calculation', $id),
            'GET '.self::CALCULATIONS.'/{id}/line_items' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->lines($request, $version, 'GET '.self::CALCULATIONS.'/{id}/line_items', 'tax.calculation', $id),
            'POST '.self::TRANSACTIONS.'/create_from_calculation' => $this->record(...),
            'POST '.self::TRANSACTIONS.'/create_reversal' => $this->reverse(...),
            'GET '.self::TRANSACTIONS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, 'GET '.self::TRANSACTIONS.'/{id}', 'tax.transaction', $id),
            'GET '.self::TRANSACTIONS.'/{id}/line_items' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->lines($request, $version, 'GET '.self::TRANSACTIONS.'/{id}/line_items', 'tax.transaction', $id),
            'GET '.self::SETTINGS => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::SETTINGS);

                return new Response(200, $this->settings($request->account())->toArray($version));
            },
            'POST '.self::SETTINGS => $this->change(...),
            ...(new Resource(
                $this->library, $this->events, 'tax.registration', self::REGISTRATIONS, 'taxreg', 'id',
                create: fn (array $given): array => self::dated(['expires_at' => null, ...$given]),
                update: fn (array $given, Record $registration): array => self::dated(Input::merge($registration->values, $given)),
                filters: ['status' => ''],
                isListed: fn (array $registration, array $given): bool => in_array($given['status'] ?? 'all', ['all', $registration['status']], true),
            ))->routes(),
            ...(new Resource($this->library, $this->events, 'tax.location', self::LOCATIONS, 'taxloc', 'id', create: fn (array $given): array => $given, filters: ['type' => 'type']))->routes(),
        ];
    }

    /** @link https://docs.stripe.com/api/tax/calculations/create */
    private function calculate(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::CALCULATIONS);
        $this->ensureKnown();
        $details = $this->customer($given, $request);
        $address = is_array($details['address'] ?? null) ? $details['address'] : [];
        $country = is_string($address['country'] ?? null) ? $address['country'] : null;
        [$percentage, $type] = $this->rates[$country ?? ''] ?? $this->rates[''] ?? [0.0, 'vat'];
        $exempt = match ($details['taxability_override']) {
            'customer_exempt' => 'exempt',
            'reverse_charge' => 'reverse',
            default => 'none',
        };
        $lines = [];
        $breakdown = [];
        $sums = ['amount' => 0, 'exclusive' => 0, 'inclusive' => 0];
        $add = function (array $item, string $code) use (&$breakdown, &$sums, $percentage, $type, $country, $exempt, $address): array {
            $isInclusive = ($item['tax_behavior'] ?? 'exclusive') === 'inclusive';
            $why = $this->reason($country, $code, $exempt);
            $rate = $why === 'standard_rated' ? $percentage : 0.0;
            $amount = is_int($item['amount'] ?? null) ? $item['amount'] : 0;
            $tax = Rounding::nearest($isInclusive ? $amount - $amount / (1 + $rate / 100) : $amount * $rate / 100);
            $key = "{$why} {$isInclusive}";
            $breakdown[$key] ??= [
                'amount' => 0,
                'inclusive' => $isInclusive,
                'tax_rate_details' => ['country' => $address['country'] ?? null, 'flat_amount' => null, 'percentage_decimal' => self::decimal($rate), 'rate_type' => 'percentage', 'state' => $address['state'] ?? null, 'tax_type' => $type],
                'taxability_reason' => $why,
                'taxable_amount' => 0,
            ];
            $breakdown[$key]['amount'] += $tax;
            $breakdown[$key]['taxable_amount'] += $why !== 'standard_rated' ? 0 : ($isInclusive ? $amount - $tax : $amount); // Checked in Stripe test mode on 2026-12-29.
            $sums['amount'] += $amount + ($isInclusive ? 0 : $tax);
            $sums[$isInclusive ? 'inclusive' : 'exclusive'] += $tax;

            return ['amount' => $amount, 'amount_tax' => $tax, 'tax_behavior' => $isInclusive ? 'inclusive' : 'exclusive', 'tax_code' => $code, '_rate' => $rate, '_reason' => $why, '_type' => $type];
        };
        foreach (is_array($given['line_items'] ?? null) ? $given['line_items'] : [] as $position => $item) {
            $item = is_array($item) ? $item : [];
            $lines[] = new Record('tax.calculation_line_item', Id::make('tax_li'), $request->account(), [
                ...$add($item, $this->codeOf($item, $request)),
                'metadata' => $item['metadata'] ?? null,
                'product' => $item['product'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'reference' => $item['reference'] ?? 'L'.((int) $position + 1),
                'tax_breakdown' => null,
            ]);
        }
        $shipping = is_array($given['shipping_cost'] ?? null) ? $given['shipping_cost'] : null;
        if ($shipping !== null && ! isset($shipping['amount'])) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'shipping_cost[shipping_rate] (give the amount)');
        }
        $shipping = $shipping === null ? null : $add($shipping, is_string($shipping['tax_code'] ?? null) ? $shipping['tax_code'] : self::SHIPPING_CODE);
        $id = Id::make('taxcalc');
        $calculation = new Record('tax.calculation', $id, $request->account(), [
            'amount_total' => $sums['amount'],
            'currency' => $given['currency'] ?? '',
            'customer' => $given['customer'] ?? null,
            'customer_details' => $details,
            'expires_at' => Clock::now() + self::DAYS_VALID * 86400,
            'line_items' => new Contents(fn (): array => array_reverse($lines), self::CALCULATIONS."/{$id}/line_items"),
            'lines' => $lines,
            'ship_from_details' => $given['ship_from_details'] ?? null,
            'shipping_cost' => $shipping,
            'tax_amount_exclusive' => $sums['exclusive'],
            'tax_amount_inclusive' => $sums['inclusive'],
            'tax_breakdown' => array_values($breakdown),
            'tax_date' => $given['tax_date'] ?? Clock::now(),
        ]);

        return new Response(200, $this->library->add($calculation)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/tax/transactions/create_from_calculation */
    private function record(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::TRANSACTIONS.'/create_from_calculation');
        $id = is_string($given['calculation'] ?? null) ? $given['calculation'] : '';
        $calculation = $this->library->record('tax.calculation', $id, $request->account()) ?? throw StripeError::noSuch(400, 'tax calculation', $id, 'calculation');
        $this->ensureNew($given['reference'] ?? null, $request);
        $lines = array_map(fn (Record $line): Record => new Record('tax.transaction_line_item', Id::make('tax_li'), $request->account(), ['reversal' => null, 'type' => 'transaction'] + $line->values), $this->linesOf($calculation));

        return $this->add($lines, [
            'posted_at' => $given['posted_at'] ?? Clock::now(),
            'reversal' => null,
            'type' => 'transaction',
        ] + $given + $calculation->values, $request, $version);
    }

    /** @link https://docs.stripe.com/api/tax/transactions/create_reversal */
    private function reverse(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::TRANSACTIONS.'/create_reversal');
        $id = is_string($given['original_transaction'] ?? null) ? $given['original_transaction'] : '';
        $original = $this->library->record('tax.transaction', $id, $request->account()) ?? throw StripeError::noSuch(400, 'tax transaction', $id, 'original_transaction');
        $this->ensureNew($given['reference'] ?? null, $request);
        if (isset($given['flat_amount'])) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the flat_amount parameter (reverse line_items instead)');
        }
        $all = array_column($this->linesOf($original), null, 'id');
        $isFull = ($given['mode'] ?? null) === 'full';
        $lines = [];
        foreach ($isFull ? array_map(fn (Record $line): array => ['original_line_item' => $line->id, 'amount' => -$line->number('amount'), 'amount_tax' => -$line->number('amount_tax'), 'reference' => $line->text('reference')], array_values($all)) : (is_array($given['line_items'] ?? null) ? $given['line_items'] : []) as $item) {
            $item = is_array($item) ? $item : [];
            $of = is_string($item['original_line_item'] ?? null) ? $item['original_line_item'] : '';
            $line = $all[$of] ?? throw StripeError::noSuch(400, 'line item', $of, 'line_items[0][original_line_item]');
            $lines[] = new Record('tax.transaction_line_item', Id::make('tax_li'), $request->account(), Library::named(array_diff_key($item, ['original_line_item' => 1]) + ['metadata' => null, 'reversal' => ['original_line_item' => $line->id], 'type' => 'reversal'] + $line->values));
        }
        $shipping = $original->map('shipping_cost');
        $wanted = is_array($given['shipping_cost'] ?? null) ? $given['shipping_cost'] : null;
        $wanted = $isFull && $shipping !== [] ? ['amount' => -self::whole($shipping['amount'] ?? 0), 'amount_tax' => -self::whole($shipping['amount_tax'] ?? 0)] : $wanted;

        return $this->add($lines, [
            'metadata' => $given['metadata'] ?? null,
            'reference' => $given['reference'] ?? '',
            'reversal' => ['original_transaction' => $original->id],
            'shipping_cost' => $wanted === null ? null : $wanted + $shipping,
            'tax_date' => Clock::now(),
            'type' => 'reversal',
        ] + $original->values, $request, $version);
    }

    /**
     * @param  list<Record>  $lines
     * @param  array<string, mixed>  $values
     */
    private function add(array $lines, array $values, RecordedRequest $request, ApiVersion $version): Response
    {
        $id = Id::make('tax');
        $transaction = new Record('tax.transaction', $id, $request->account(), ['line_items' => new Contents(fn (): array => array_reverse($lines), self::TRANSACTIONS."/{$id}/line_items", hasTotal: false), 'lines' => $lines] + $values + ['metadata' => null]);

        return new Response(200, $this->library->add($transaction)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/tax/settings/update */
    private function change(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::SETTINGS);
        $settings = $this->settings($request->account());
        $before = clone $settings;
        $settings->values = Input::merge($settings->values, $given);
        $isActive = $settings->values['head_office'] !== null;
        $settings->values['status'] = $isActive ? 'active' : 'pending';
        $settings->values['status_details'] = $isActive ? ['active' => (object) []] : ['pending' => ['missing_fields' => ['head_office']]];
        $this->events->changed('tax.settings.updated', $before, $settings);

        return new Response(200, $settings->toArray($version));
    }

    private function settings(?string $account): Record
    {
        return $this->library->record('tax.settings', 'tax.settings', $account) ?? $this->library->add(new Record('tax.settings', 'tax.settings', $account, [
            'defaults' => ['provider' => 'stripe', 'tax_behavior' => null, 'tax_code' => null],
            'head_office' => null,
            'status' => 'pending',
            'status_details' => ['pending' => ['missing_fields' => ['head_office']]],
        ]));
    }

    /**
     * Who buys, and where. A customer that Stripe knows brings their own address.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function customer(array $given, RecordedRequest $request): array
    {
        $details = is_array($given['customer_details'] ?? null) ? $given['customer_details'] : null;
        if (is_string($given['customer'] ?? null)) {
            $customer = $this->vault->customer($given['customer'], $request->account());
            if ($customer === null || $customer->isDeleted) {
                throw StripeError::noSuchCustomer($given['customer'], 400, 'customer');
            }
            $shipping = is_array($customer->shipping['address'] ?? null) ? $customer->shipping['address'] : null;
            $address = $shipping ?? $customer->address ?? throw StripeError::rule('The customer has no address, so the tax is not known.', 'customer', 'customer_tax_location_invalid');
            $details ??= [
                'address' => $address,
                'address_source' => $shipping === null ? 'billing' : 'shipping',
                'taxability_override' => ['exempt' => 'customer_exempt', 'reverse' => 'reverse_charge'][$customer->taxExempt] ?? 'none',
            ];
        }

        return Library::named([...($details ?? throw StripeError::missingParameter('customer_details'))] + ['address' => null, 'address_source' => null, 'ip_address' => null, 'tax_ids' => [], 'taxability_override' => 'none']);
    }

    /** @param  array<array-key, mixed>  $item */
    private function codeOf(array $item, RecordedRequest $request): string
    {
        $id = is_string($item['product'] ?? null) ? $item['product'] : null;
        $product = $id === null ? null : ($this->catalogue->product($id, $request->account()) ?? throw StripeError::noSuch(400, 'product', $id, 'line_items[0][product]'));
        $default = $this->settings($request->account())->map('defaults')['tax_code'] ?? null;
        $code = $item['tax_code'] ?? $product->taxCode ?? $default;

        return is_string($code) ? $code : self::DEFAULT_CODE;
    }

    private function ensureNew(mixed $reference, RecordedRequest $request): void
    {
        foreach ($this->library->records('tax.transaction', $request->account()) as $transaction) {
            if ($transaction->text('reference') === $reference) {
                throw StripeError::rule("The transaction {$transaction->id} has this reference already.", 'reference');
            }
        }
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind, string $id): Response
    {
        Input::read($request, $version, $endpoint);

        return new Response(200, $this->find($kind, $id, $request)->toArray($version));
    }

    private function lines(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind, string $id): Response
    {
        Input::read($request, $version, $endpoint);

        return Page::inOrder(
            array_column($this->linesOf($this->find($kind, $id, $request)), null, 'id'), fn (): bool => true, fn (Record $line): array => $line->toArray($version),
            Parameters::ofPage($request), $request->path, fn (string $line, string $name): StripeError => StripeError::noSuch(400, 'line item', $line, $name),
        );
    }

    /** @return list<Record> */
    private function linesOf(Record $of): array
    {
        return array_values(array_filter($of->map('lines'), fn (mixed $line): bool => $line instanceof Record));
    }

    private function find(string $kind, string $id, RecordedRequest $request): Record
    {
        return $this->library->record($kind, $id, $request->account()) ?? throw StripeError::noSuch(404, str_replace('.', ' ', $kind), $id, str_replace('tax.', '', $kind));
    }

    /**
     * @param  array<string, mixed>  $registration
     * @return array<string, mixed>
     */
    private static function dated(array $registration): array
    {
        foreach (['active_from', 'expires_at'] as $name) {
            $registration[$name] = match (true) {
                $registration[$name] === 'now' => Clock::now(),
                is_numeric($registration[$name]) => (int) $registration[$name],
                default => null,
            };
        }
        $registration['status'] = match (true) {
            $registration['expires_at'] !== null && $registration['expires_at'] <= Clock::now() => 'expired',
            $registration['active_from'] > Clock::now() => 'scheduled',
            default => 'active',
        };

        return $registration;
    }

    private static function decimal(float $rate): string
    {
        $text = rtrim(number_format($rate, 4, '.', ''), '0');

        return str_ends_with($text, '.') ? "{$text}0" : $text;
    }

    private static function whole(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
