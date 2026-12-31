<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Stripe Tax. The fake knows no tax rates, so a test says which one applies with $stripe->chargesTax().
 *
 * Automatic tax was compared with Stripe test mode on 2026-12-29, and the rest on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/custom
 *
 * @phpstan-import-type Part from Jurisdictions
 *
 * @phpstan-type Said array{percentage: float, type: string, country: string|null, state: string|null, city: string|null, code: string|null, parts: list<array{level: string, name: string, percentage: float}>|null}
 * @phpstan-type Treated array{reason: string, percentage: float, usual: float, type: string, state: string|null, city: string|null, parts: list<Part>|null}
 */
final class Tax implements Endpoints
{
    private const CALCULATIONS = '/v1/tax/calculations';

    private const TRANSACTIONS = '/v1/tax/transactions';

    private const REGISTRATIONS = '/v1/tax/registrations';

    private const SETTINGS = '/v1/tax/settings';

    private const LOCATIONS = '/v1/tax/locations';

    private const DAYS_VALID = 90;

    private const WITHOUT_SALES_TAX = ['DE', 'MT', 'NH', 'OR'];

    private const SHIPPING_CODE = 'txcd_92010001';

    private const NOT_TAXABLE = 'txcd_00000000';

    /** The code of Stripe for what is sold electronically, when neither the product nor the settings have one. */
    public const DEFAULT_CODE = 'txcd_10000000';

    /** How a tax rate that Stripe makes calls the tax. Checked in Stripe test mode on 2026-12-29 for vat only. */
    private const NAMES = ['gst' => 'GST', 'hst' => 'HST', 'jct' => 'JCT', 'pst' => 'PST', 'qst' => 'QST', 'sales_tax' => 'Sales Tax', 'vat' => 'VAT'];

    /** How Stripe names some countries. The others are shown by their code. */
    private const COUNTRIES = ['DE' => 'Germany', 'GB' => 'United Kingdom'];

    /** What Stripe calls the states of the United States. */
    private const STATES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
        'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa',
        'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
        'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
    ];

    /** Where a country alone does not say which tax applies, and what else does. See https://docs.stripe.com/tax/customer-locations */
    private const MORE_THAN_COUNTRY = ['US' => ['postal_code'], 'CA' => ['postal_code', 'state'], 'IN' => ['postal_code', 'state']];

    /** What Stripe calculates a tax for, even when it comes to nothing. See https://docs.stripe.com/api/tax/calculations/object */
    public const TAXED = ['reduced_rated', 'standard_rated', 'zero_rated'];

    /** @var array<string, Said> What the test said, once for each place and tax code. */
    private array $rates = [];

    /** @var array<string, array{country: string, state: string|null}|null> Where IP addresses are, as the test said. */
    private array $addresses = [];

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Vault $vault, private readonly Catalogue $catalogue) {}

    /** The code of a state or a territory of the United States, given that code or the name of a state. */
    public static function stateCode(string $state): ?string
    {
        $code = strtoupper($state);
        $isKnown = isset(self::STATES[$code]) || in_array($code, ['AA', 'AE', 'AP', 'AS', 'FM', 'GU', 'MH', 'MP', 'PR', 'PW', 'VI'], true);

        return $isKnown ? $code : (array_flip(array_map(strtolower(...), self::STATES))[strtolower($state)] ?? null);
    }

    /** @param  list<array{level: string, name: string, percentage: float}>|null  $parts  Who gets it. Null when the test gave one percentage for all of them. */
    public function charge(float $percentage, string $type, ?string $country = null, ?string $state = null, ?string $city = null, ?string $code = null, ?array $parts = null): void
    {
        if ($percentage < 0 || $percentage > 100) {
            throw new StripeFakeException("A tax of {$percentage}% is not possible. Give a percentage from 0 to 100, such as 20.");
        }
        if ($country !== null && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new StripeFakeException("The country '{$country}' is unknown. Use a two-letter code, such as GB.");
        }
        if ($country === null && ($state !== null || $city !== null)) {
            throw new StripeFakeException('A state or a city needs its country, such as US.');
        }
        if ($city !== null && $state === null && isset(self::MORE_THAN_COUNTRY[$country])) {
            throw new StripeFakeException("A city in {$country} needs its state too.");
        }
        if ($state !== null && preg_match('/^[A-Z0-9]{1,3}$/', $state) !== 1) {
            throw new StripeFakeException("The state '{$state}' is unknown. Use its code without the country, such as WA.");
        }
        if ($code !== null && ! str_starts_with($code, 'txcd_')) {
            throw new StripeFakeException("'{$code}' is not a tax code of Stripe, such as txcd_35010000.");
        }
        $this->rates[implode('|', [$country, $state, mb_strtolower((string) $city), $code])] = ['percentage' => $percentage, 'type' => $type, 'country' => $country, 'state' => $state, 'city' => $city, 'code' => $code, 'parts' => $parts];
    }

    /**
     * The taxes of a place in the United States, one by one.
     *
     * @param  array<array-key, float|int>  $county
     * @param  array<array-key, float|int>  $city
     * @param  array<array-key, float|int>  $districts
     */
    public function chargeSales(string $state, float $percentage, array $county, array $city, array $districts, ?string $in, ?string $code): void
    {
        $name = self::STATES[$state] ?? throw new StripeFakeException("'{$state}' is not a state of the United States. Use its code, such as NY.");
        $parts = [['level' => 'state', 'name' => $name, 'percentage' => $percentage]];
        foreach (['county' => $county, 'city' => $city, 'district' => $districts] as $level => $places) {
            foreach ($places as $place => $own) {
                if (! is_string($place) || $place === '') {
                    throw new StripeFakeException("Give the tax of each {$level} with its name, such as ['Nassau' => 4.25].");
                }
                $parts[] = ['level' => $level, 'name' => $place, 'percentage' => (float) $own];
            }
        }
        foreach ($parts as $part) {
            if ($part['percentage'] < 0) {
                throw new StripeFakeException("A tax of {$part['percentage']}% for {$part['name']} is not possible. Give a percentage from 0 to 100, such as 4.25.");
            }
        }
        $this->charge(round(array_sum(array_column($parts, 'percentage')), 8), 'sales_tax', 'US', $state, $in, $code, $parts);
    }

    public static function nameOf(string $type): string
    {
        return self::NAMES[$type] ?? strtoupper(str_replace('_', ' ', $type));
    }

    public static function countryName(string $country): string
    {
        return self::COUNTRIES[$country] ?? $country;
    }

    public function findIpAddress(string $address, ?string $country, ?string $state): void
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new StripeFakeException("'{$address}' is not an IP address.");
        }
        if ($country === null ? $state !== null : preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new StripeFakeException('Give a two-letter country, such as GB, and a state only together with it.');
        }
        $this->addresses[$address] = $country === null ? null : ['country' => $country, 'state' => $state];
    }

    /**
     * Automatic tax for something that is new, before Stripe knows where the customer is.
     *
     * @param  string|null  $liable  The connected account that owes the tax. Your own account when null.
     */
    public function automatic(?string $liable = null): AutomaticTax
    {
        $this->ensureKnown();

        return new AutomaticTax($this, liable: $liable);
    }

    /**
     * What the test said for a place and a tax code. The tax code counts first, and then the closest place.
     *
     * @param  array{country: string|null, state: string|null, city: string|null}  $place
     * @return Said|null
     */
    private function rate(array $place, ?string $code): ?array
    {
        $found = null;
        $most = -1;
        foreach ($this->rates as $rate) {
            $fits = ($rate['country'] === null || $rate['country'] === $place['country']) && ($rate['state'] === null || $rate['state'] === $place['state'])
                && ($rate['city'] === null || mb_strtolower($rate['city']) === mb_strtolower((string) $place['city'])) && ($rate['code'] === null || $rate['code'] === $code);
            $closeness = ($rate['code'] === null ? 0 : 8) + ($rate['city'] === null ? 0 : 4) + ($rate['state'] === null ? 0 : 2) + ($rate['country'] === null ? 0 : 1);
            if ($fits && $closeness > $most) {
                [$found, $most] = [$rate, $closeness];
            }
        }

        return $found;
    }

    /**
     * How something is taxed in a place, and why.
     *
     * Which reason comes first was checked in Stripe test mode on 2026-12-29, and that of a tax code without tax in Great Britain on 2026-12-30.
     *
     * @link https://docs.stripe.com/tax/zero-tax
     *
     * It is one tax, unless the test named the taxes of a state, a county, a city and districts, and only some of them are due.
     *
     * @param  array{country: string|null, state: string|null, city: string|null, ...}  $place
     * @param  string|null  $sender  The state from which it is sent, when that is not the one of your head office.
     * @return non-empty-list<Treated>
     */
    private function treat(array $place, ?string $code, string $exempt, ?string $account, ?string $sender = null): array
    {
        $rate = $code === self::NOT_TAXABLE ? $this->rate($place, null) : $this->rate($place, $code);
        $reason = match (true) {
            $exempt === 'reverse' => 'reverse_charge',
            ! $this->isCollecting($place) => 'not_collecting',
            $exempt === 'exempt' => 'customer_exempt',
            $code === self::NOT_TAXABLE => 'not_collecting',
            $rate === null => throw new StripeFakeException('The fake does not know the tax on '.($code ?? 'something without a tax code').' in '.implode(', ', array_filter([$place['country'], $place['state'], $place['city']])).', where you collect tax. Say so with $stripe->chargesTax(), without a taxCode or a city to cover everything else there.'),
            $rate['code'] === null => 'standard_rated',
            $rate['percentage'] === 0.0 => $rate['type'] === 'sales_tax' ? 'product_exempt' : 'zero_rated',
            $rate['percentage'] < ($this->rate($place, null)['percentage'] ?? 0.0) => 'reduced_rated',
            default => 'standard_rated',
        };

        $percentage = $code === self::NOT_TAXABLE ? 0.0 : $rate['percentage'] ?? 0.0;
        $whole = [
            'reason' => $reason,
            'percentage' => $percentage,
            'usual' => $place['country'] === 'US' && $place['state'] !== null && $percentage === 0.0 ? $this->rate($place, null)['percentage'] ?? $percentage : $percentage,
            'type' => $rate['type'] ?? ($place['country'] === 'US' ? 'sales_tax' : 'vat'),
            'state' => $rate['state'] ?? null,
            'city' => $rate['city'] ?? null,
            'parts' => null,
        ];
        $parts = $rate === null ? null : $this->parts($rate, $this->rate($place, null), in_array($reason, ['customer_exempt', 'not_collecting', 'reverse_charge'], true) ? $reason : null, $account, $sender);

        return $parts === null ? [$whole] : self::grouped($parts, $whole);
    }

    /**
     * Who gets a tax, and why each of them does or does not. Stripe says that a place without a tax of its own has none (not_subject_to_tax).
     *
     * Checked in Stripe test mode on 2026-12-30, but not reduced_rated.
     *
     * @param  Said  $rate  For this product.
     * @param  Said|null  $usual  For any other product.
     * @param  string|null  $reason  Why nobody gets a tax.
     * @return list<Part>|null Null when the test did not say.
     */
    private function parts(array $rate, ?array $usual, ?string $reason, ?string $account, ?string $sender): ?array
    {
        $parts = [];
        foreach ($usual['parts'] ?? [] as $part) {
            $parts["{$part['level']} {$part['name']}"] = $part + ['usual' => $part['percentage']];
        }
        if ($rate['parts'] === null) { // A tax code that is exempt from all of them. Any other percentage could be of anybody.
            if ($rate['percentage'] !== 0.0) {
                return null;
            }
            $parts = array_map(fn (array $part): array => ['percentage' => 0.0] + $part, $parts);
        }
        foreach ($rate['parts'] ?? [] as $part) {
            $key = "{$part['level']} {$part['name']}";
            $parts[$key] = $part + ($parts[$key] ?? []) + ['usual' => $part['percentage']];
        }
        $office = $this->settings($account)->map('head_office')['address'] ?? null;
        $office = is_array($office) && is_string($office['state'] ?? null) ? $office['state'] : null;
        $found = [];
        foreach (Jurisdictions::LEVELS as $level) { // A tax code can name a place that comes in between.
            foreach ($parts as $part) {
                if ($part['level'] === $level) {
                    $found[] = [...$part, 'sourcing' => Jurisdictions::sourcing($level, (string) $rate['state'], $office, $sender), 'reason' => match (true) {
                        $part['usual'] === 0.0 && $part['percentage'] === 0.0 => 'not_subject_to_tax',
                        $reason !== null => $reason,
                        $part['percentage'] === 0.0 => 'product_exempt',
                        $part['percentage'] < $part['usual'] => 'reduced_rated',
                        default => 'standard_rated',
                    }];
                }
            }
        }

        return $found === [] ? null : $found;
    }

    /**
     * Stripe adds up the taxes that have the same reason. Places without a tax do not count, unless there is nothing else.
     *
     * @param  list<Part>  $parts
     * @param  Treated  $whole
     * @return non-empty-list<Treated>
     */
    private static function grouped(array $parts, array $whole): array
    {
        $groups = [];
        foreach ($parts as $part) {
            if ($part['reason'] !== 'not_subject_to_tax') {
                $groups[$part['reason']][] = $part;
            }
        }
        if ($groups === []) {
            return [['reason' => 'not_subject_to_tax', 'percentage' => 0.0, 'usual' => 0.0, 'parts' => $parts] + $whole];
        }
        $rest = array_values(array_filter($parts, fn (array $part): bool => $part['reason'] === 'not_subject_to_tax'));
        $taxes = [];
        foreach ($groups as $reason => $group) {
            $isTaxed = in_array($reason, self::TAXED, true);
            $sum = round(array_sum(array_column($group, $isTaxed ? 'percentage' : 'usual')), 8);
            $taxes[] = ['reason' => $reason, 'percentage' => $isTaxed ? $sum : 0.0, 'usual' => $sum, 'parts' => $taxes === [] ? [...$group, ...$rest] : $group] + $whole;
        }

        return $taxes;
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
     * @return array{country: string, state: string|null, city: string|null, source: string}|null
     */
    public function locate(Customer $customer, ?string $card = null): ?array
    {
        $found = $this->place($customer->shipping['address'] ?? null, 'shipping_destination')
            ?? $this->place($customer->address, 'billing_address')
            ?? $this->place($this->vault->card($card ?? $customer->defaultPaymentMethod)?->place(), 'payment_method');

        return $found ?? ($customer->ipAddress === null ? null : $this->placeOf($customer->ipAddress, "give the customer {$customer->id} an address"));
    }

    /**
     * Stripe looks an IP address up, and finds nothing for one of a private network. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/tax/customer-locations#ip-address-accuracy
     *
     * @return array{country: string, state: string|null, city: null, source: string}|null
     */
    private function placeOf(string $ipAddress, string $otherwise): ?array
    {
        if (array_key_exists($ipAddress, $this->addresses)) {
            $place = $this->addresses[$ipAddress];

            return $place === null ? null : $place + ['city' => null, 'source' => 'ip_address'];
        }
        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        throw new StripeFakeException("stripe-fake does not know where the IP address {$ipAddress} is. Say so with \$stripe->locatesIpAddress('{$ipAddress}', 'GB'), or {$otherwise}.");
    }

    public function hasCountry(Customer $customer, ?string $card = null): bool
    {
        $addresses = [$customer->shipping['address'] ?? null, $customer->address, $this->vault->card($card ?? $customer->defaultPaymentMethod)?->place()];

        return array_filter($addresses, fn (mixed $address): bool => is_array($address) && is_string($address['country'] ?? null)) !== [];
    }

    /** @return array{country: string, state: string|null, city: string|null, source: string}|null Null when the address does not say enough. */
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

        [$state, $city] = array_map(fn (string $name): ?string => is_string($address[$name] ?? null) && $address[$name] !== '' ? $address[$name] : null, ['state', 'city']);

        return ['country' => $country, 'state' => $state, 'city' => $city, 'source' => $source];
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
                $this->isCollecting($place) => 'supported',
                default => 'not_collecting',
            },
            'ip_address' => $customer->ipAddress,
            'location' => $place === null ? null : array_diff_key($place, ['city' => 1]),
            'provider' => 'stripe',
        ];
    }

    /**
     * Whether you collect tax in a place. Where only states were named, the address has to say which one it is in.
     *
     * @param  array{country: string|null, state: string|null, ...}  $place
     */
    private function isCollecting(array $place): bool
    {
        $here = array_filter($this->rates, fn (array $rate): bool => $rate['country'] === null || $rate['country'] === $place['country']);
        $states = array_filter(array_column($here, 'state'));
        if ($states !== [] && ($place['state'] === null || preg_match('/^[A-Z0-9]{1,3}$/', $place['state']) !== 1)) {
            throw new StripeFakeException("The tax in {$place['country']} depends on the state here, and the address of the customer does not have the code of one. Stripe knows it by the postal code, and the fake does not. Add the state, such as {$states[array_key_first($states)]}.");
        }

        return array_filter($here, fn (array $rate): bool => $rate['state'] === null || $rate['state'] === $place['state']) !== [];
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
     * The tax rate that Stripe makes for a place. It is not active, no list has it, and Stripe uses it again.
     *
     * Checked in Stripe test mode on 2026-12-29. For a country in which you do not collect tax, Stripe knows the percentage and the fake does not.
     * In the United States, the taxes of a state, its counties and its cities are one rate with the name of the state. It shows the usual
     * percentage also when nothing is due. Checked in Stripe test mode on 2026-12-30, in California, New York and Texas.
     *
     * @link https://docs.stripe.com/tax/calculating#tax-breakdowns
     *
     * @param  array{country: string, state: string|null, city: string|null, ...}  $place
     * @return non-empty-list<array{rate: Record, reason: string}>
     */
    public function on(array $place, bool $isInclusive, ?string $code, string $exempt, ?string $account): array
    {
        return array_map(function (array $tax) use ($place, $isInclusive, $account): array {
            $values = self::rateOf($tax, $place, $isInclusive);
            foreach ($this->library->records('tax_rate', $account) as $rate) {
                if ($rate->values === $values) {
                    return ['rate' => $rate, 'reason' => $tax['reason']];
                }
            }

            return ['rate' => $this->library->add(new Record('tax_rate', Id::make('txr'), $account, $values)), 'reason' => $tax['reason']];
        }, $this->treat($place, $code, $exempt, $account));
    }

    /**
     * @param  Treated  $tax
     * @param  array{country: string|null, state: string|null, city: string|null, ...}  $place
     * @return array<string, mixed>
     */
    private static function rateOf(array $tax, array $place, bool $isInclusive): array
    {
        $isAmerican = $place['country'] === 'US' && $place['state'] !== null;
        $state = $isAmerican ? $place['state'] : $tax['state'];

        return [
            'active' => false,
            'country' => $place['country'],
            'display_name' => self::nameOf($tax['type']),
            'effective_percentage' => in_array($tax['reason'], self::TAXED, true) ? $tax['percentage'] : 0.0,
            'inclusive' => $isInclusive,
            'jurisdiction' => $isAmerican ? self::STATES[$state] ?? $state : $tax['city'] ?? $state ?? self::countryName((string) $place['country']),
            'jurisdiction_level' => $isAmerican || $tax['city'] !== null ? 'multiple' : ($state !== null ? 'state' : 'country'),
            'metadata' => [],
            'percentage' => $tax['usual'],
            'rate_type' => 'percentage',
            'state' => $state,
            'tax_type' => $tax['type'],
            '_isByStripe' => true,
            ...($tax['parts'] === null ? [] : ['_parts' => $tax['parts']]),
        ];
    }

    /**
     * What a shipping rate says about the shipping. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/tax/calculations/create#calculate_tax-shipping_cost-shipping_rate
     *
     * @param  array<array-key, mixed>  $shipping
     * @param  array<string, mixed>  $given
     * @return array{amount: int, shipping_rate: string, tax_behavior: string, tax_code: string}
     */
    private function shippingOf(array $shipping, array $given, ?string $account): array
    {
        foreach (['amount', 'tax_behavior', 'tax_code'] as $name) {
            if (isset($shipping[$name])) {
                $names = [$name, 'shipping_rate'];
                sort($names);

                throw StripeError::refusedValue("The shipping_cost takes {$names[0]} or {$names[1]}, not both.", "shipping_cost[{$names[0]}]");
            }
        }
        $id = is_string($shipping['shipping_rate']) ? $shipping['shipping_rate'] : '';
        $rate = $this->library->record('shipping_rate', $id, $account) ?? throw StripeError::noSuch(400, 'shipping rate', $id, 'shipping_cost[shipping_rate]');
        $behaviour = $rate->text('tax_behavior') ?? 'unspecified';
        if ($behaviour === 'unspecified') {
            throw StripeError::refusedValue('The shipping rate has no tax_behavior. Set it to exclusive or inclusive.', 'shipping_cost[shipping_rate]');
        }
        $currency = strtolower(is_string($given['currency'] ?? null) ? $given['currency'] : '');
        $amount = ShippingRates::amount($rate, $currency);
        if ($amount === null) {
            throw StripeError::refusedValue("The shipping rate has no amount in {$currency}.", 'shipping_cost[shipping_rate]');
        }

        return ['amount' => $amount, 'shipping_rate' => $id, 'tax_behavior' => $behaviour, 'tax_code' => $rate->text('tax_code') ?? self::SHIPPING_CODE];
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
            ...$this->registrations(),
            ...(new Resource($this->library, $this->events, 'tax.location', self::LOCATIONS, 'taxloc', 'id', create: fn (array $given): array => $given, filters: ['type' => 'type']))->routes(),
        ];
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    private function registrations(): array
    {
        $routes = (new Resource(
            $this->library, $this->events, 'tax.registration', self::REGISTRATIONS, 'taxreg', 'id',
            create: function (array $given, RecordedRequest $request): array {
                self::ensurePlace($given);
                $made = self::dated(['expires_at' => null, ...$given]);
                foreach (['active_from' => $made['active_from'], 'expires_at' => $made['expires_at']] as $name => $time) {
                    if (is_int($time) && $time < Clock::now()) {
                        throw StripeError::rule("{$name} has to be in the future, and {$time} is not.", $name);
                    }
                }
                self::ensureOrder($made);
                foreach ($this->library->records('tax.registration', $request->account()) as $other) {
                    if (self::dated($other->values)['status'] !== 'expired' && $other->text('country') === $made['country'] && $other->map('country_options') === $made['country_options']) {
                        throw StripeError::rule('There is a registration for the same place already. End it first.');
                    }
                }

                return $made;
            },
            update: function (array $given, Record $registration): array {
                if ($given !== [] && self::dated($registration->values)['status'] === 'expired') {
                    throw StripeError::rule('This registration has ended, so it cannot change.');
                }
                $changed = self::dated(Input::merge($registration->values, $given));
                self::ensureOrder($changed);

                return $changed;
            },
            filters: ['status' => ''],
            isListed: fn (array $registration, array $given): bool => in_array($given['status'] ?? 'all', ['all', $registration['status']], true),
        ))->routes();

        // An unknown one has an error of its own.
        return array_map(fn (Closure $route): Closure => function (RecordedRequest $request, ApiVersion $version, string $id = '', string $second = '') use ($route): Response {
            if ($id !== '' && $this->library->record('tax.registration', $id, $request->account()) === null) {
                throw StripeError::gone('This tax registration cannot be found.');
            }

            return $route($request, $version, $id, $second);
        }, $routes);
    }

    /**
     * A test takes no time, so that one can end in the second in which it began. Stripe refuses that.
     *
     * @param  array<string, mixed>  $registration
     */
    private static function ensureOrder(array $registration): void
    {
        if ($registration['expires_at'] !== null && $registration['expires_at'] < $registration['active_from']) {
            throw StripeError::rule('A registration has to begin before it ends.', 'expires_at');
        }
    }

    /** @param  array<string, mixed>  $given */
    private static function ensurePlace(array $given): void
    {
        $country = is_string($given['country'] ?? null) ? $given['country'] : '';
        $options = is_array($given['country_options'] ?? null) ? $given['country_options'] : [];
        foreach (array_keys($options) as $name) {
            if (strtoupper((string) $name) !== $country) {
                throw StripeError::rule("country_options[{$name}] does not fit the country {$country}.", "country_options[{$name}]");
            }
        }
        $state = is_array($options['us'] ?? null) ? $options['us']['state'] ?? null : null;
        if (is_string($state) && ! isset(self::STATES[$state]) && $state !== 'PR') {
            throw StripeError::rule("{$state} is not a state of the United States.", 'country_options[us][state]');
        }
        if (is_string($state) && ($options['us']['type'] ?? null) === 'state_sales_tax' && in_array($state, self::WITHOUT_SALES_TAX, true)) {
            throw StripeError::rule("{$state} has no sales tax.", 'country_options[us][state]');
        }
    }

    /** @link https://docs.stripe.com/api/tax/calculations/create */
    private function calculate(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::CALCULATIONS);
        $this->ensureKnown();
        $details = $this->customer($given, $request);
        $address = is_array($details['address'] ?? null) ? $details['address'] : [];
        [$country, $state, $city] = array_map(fn (string $name): ?string => is_string($address[$name] ?? null) && $address[$name] !== '' ? $address[$name] : null, ['country', 'state', 'city']);
        $place = ['country' => $country, 'state' => $state, 'city' => $city];
        if ($address === [] && is_string($details['ip_address'])) {
            $place = $this->ofAddress($details['ip_address']);
        }
        self::ensureNear($given['tax_date'] ?? null);
        $exempt = match ($details['taxability_override']) {
            'customer_exempt' => 'exempt',
            'reverse_charge' => 'reverse',
            default => 'none',
        };
        $sender = is_array($given['ship_from_details'] ?? null) && is_array($given['ship_from_details']['address'] ?? null) ? $given['ship_from_details']['address']['state'] ?? null : null;
        $sender = is_string($sender) ? $sender : null;
        $items = is_array($given['line_items'] ?? null) ? array_values($given['line_items']) : [];
        self::ensureLines($items);
        $shipping = is_array($given['shipping_cost'] ?? null) ? $given['shipping_cost'] : null;
        if (isset($shipping['shipping_rate'])) {
            $shipping = $this->shippingOf($shipping, $given, $request->account());
        }
        $wanted = [];
        foreach ($items as $position => $item) {
            $item = is_array($item) ? $item : [];
            $wanted["line {$position}"] = [$item, $this->codeOf($item, $request)];
        }
        if ($shipping !== null) {
            $wanted['shipping'] = [$shipping, is_string($shipping['tax_code'] ?? null) ? $shipping['tax_code'] : self::SHIPPING_CODE];
        }
        $rates = $treated = $toTax = [];
        foreach ($wanted as $name => [$item, $code]) {
            $treated[$name] = $this->treat($place, $code, $exempt, $request->account(), $sender);
            $toTax[$name] = ['amount' => self::whole($item['amount'] ?? 0), 'taxes' => array_map(function (array $tax) use ($place, $item, &$rates): array {
                $rate = new Record('tax_rate', 'txr_'.count($rates), null, self::rateOf($tax, $place, ($item['tax_behavior'] ?? 'exclusive') === 'inclusive')); // Nobody can ask for it.

                return ['rate' => $rates[serialize($rate->values)] ??= $rate, 'reason' => $tax['reason']];
            }, $treated[$name])];
        }
        $lines = $breakdown = $taxed = $parts = [];
        $sums = ['amount' => 0, 'exclusive' => 0, 'inclusive' => 0];
        foreach (Sums::rounded($toTax) as $name => $taxes) {
            $amount = $toTax[$name]['amount'];
            $isInclusive = $taxes[0]['rate']->is('inclusive');
            $tax = array_sum(array_column($taxes, 'amount'));
            $taxable = $isInclusive ? $amount - $tax : $amount; // Checked in Stripe test mode on 2026-12-29.
            foreach ($taxes as $number => $one) {
                $isTaxed = in_array($one['reason'], self::TAXED, true);
                $of = $treated[$name][$number];
                $rate = $isTaxed ? $of['percentage'] : 0.0;
                $key = "{$one['reason']} {$rate} {$isInclusive}";
                $breakdown[$key] ??= [
                    'amount' => 0,
                    'inclusive' => $isInclusive,
                    'tax_rate_details' => ['country' => $address['country'] ?? $place['country'], 'flat_amount' => null, 'percentage_decimal' => self::decimal($rate), 'rate_type' => 'percentage', 'state' => $address['state'] ?? $place['state'], 'tax_type' => $of['type']],
                    'taxability_reason' => $one['reason'],
                    'taxable_amount' => 0,
                ];
                $breakdown[$key]['amount'] += $one['amount'];
                $breakdown[$key]['taxable_amount'] += $isTaxed ? $taxable : 0;
            }
            $sums['amount'] += $amount + ($isInclusive ? 0 : $tax);
            $sums[$isInclusive ? 'inclusive' : 'exclusive'] += $tax;
            // Of several taxes, the first one that is due says how it is taxed.
            $due = array_values(array_filter($treated[$name], fn (array $of): bool => in_array($of['reason'], self::TAXED, true)))[0] ?? $treated[$name][0];
            $all = array_merge(...array_map(fn (array $of): array => $of['parts'] ?? [], $treated[$name]));
            $taxed[$name] = [
                'amount' => $amount, 'amount_tax' => $tax, 'tax_behavior' => $isInclusive ? 'inclusive' : 'exclusive', 'tax_code' => $wanted[$name][1],
                '_parts' => $all, '_rate' => in_array($due['reason'], self::TAXED, true) ? $due['percentage'] : 0.0, '_reason' => $due['reason'], '_type' => $due['type'], '_state' => $due['state'], '_city' => $due['city'],
            ];
            $parts[$name] = $all === [] ? null : Jurisdictions::show($all, $tax, $taxable, (string) $state);
        }
        foreach ($items as $position => $item) {
            $item = is_array($item) ? $item : [];
            $lines[] = $this->library->add(new Record('tax.calculation_line_item', Id::make('tax_li'), $request->account(), [
                ...$taxed["line {$position}"],
                'metadata' => $item['metadata'] ?? [],
                'product' => $item['product'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'reference' => $item['reference'] ?? '',
                'tax_breakdown' => $parts["line {$position}"],
            ]));
        }
        if (isset($taxed['shipping'], $shipping['shipping_rate'])) {
            $taxed['shipping']['shipping_rate'] = $shipping['shipping_rate'];
        }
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
            'shipping_cost' => $taxed['shipping'] ?? null,
            'shipping_cost.tax_breakdown' => $parts['shipping'] ?? null,
            'tax_amount_exclusive' => $sums['exclusive'],
            'tax_amount_inclusive' => $sums['inclusive'],
            'tax_breakdown' => array_values($breakdown),
            'tax_date' => $given['tax_date'] ?? Clock::now(),
        ]);

        return new Response(200, $this->library->add($calculation)->toArray($version));
    }

    /** @return array{country: string|null, state: string|null, city: string|null} */
    private function ofAddress(string $ipAddress): array
    {
        $found = $this->placeOf($ipAddress, 'send an address') ?? throw StripeError::rule("The provided IP address '{$ipAddress}' is private, loopback, or link-local. It's not possible to determine a location from these IP addresses. Update your integration to use your customer's public IP address.", 'customer_details[ip_address]');

        return ['country' => $found['country'], 'state' => $found['state'], 'city' => null];
    }

    /** How far ahead Stripe Tax counts, in hours. Stripe also refuses a day before you switched it on, which the fake does not know. Checked in Stripe test mode on 2026-12-31. */
    private const HOURS_AHEAD = 744;

    private static function ensureNear(mixed $day): void
    {
        $latest = Clock::now() + self::HOURS_AHEAD * 3600;
        if (is_int($day) && $day > $latest) {
            throw StripeError::rule("`tax_date` must be before {$latest} (".self::HOURS_AHEAD.' hours from now).', 'tax_date');
        }
    }

    /** @param  list<mixed>  $lines */
    private static function ensureLines(array $lines): void
    {
        $seen = [];
        foreach ($lines as $position => $line) {
            $line = is_array($line) ? $line : [];
            $reference = $line['reference'] ?? null;
            if (is_int($line['amount'] ?? null) && $line['amount'] < 0) {
                throw StripeError::rule('The amount of a line cannot be less than nothing.', "line_items[{$position}][amount]");
            }
            if (! is_string($reference)) {
                throw StripeError::rule('Every line needs a reference.', "line_items[{$position}][reference]");
            }
            if (in_array($reference, $seen, true)) {
                throw StripeError::rule("Two lines have the reference {$reference}.", "line_items[{$position}][reference]");
            }
            if (is_string($line['tax_code'] ?? null)) {
                TaxCodes::ensure($line['tax_code'], "line_items[{$position}][tax_code]");
            }
            $seen[] = $reference;
        }
    }

    /** @link https://docs.stripe.com/api/tax/transactions/create_from_calculation */
    private function record(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::TRANSACTIONS.'/create_from_calculation');
        $id = is_string($given['calculation'] ?? null) ? $given['calculation'] : '';
        $calculation = $this->library->record('tax.calculation', $id, $request->account()) ?? throw StripeError::noSuch(400, 'tax calculation', $id, 'calculation');
        if ($calculation->number('expires_at') <= Clock::now()) {
            throw StripeError::rule("The tax calculation {$id} has expired.", 'calculation');
        }
        foreach ($this->library->records('tax.transaction', $request->account()) as $transaction) {
            if ($transaction->text('_calculation') === $id) {
                throw StripeError::rule("The tax transaction {$transaction->id} was made from {$id} already.", 'calculation');
            }
        }
        $this->ensureNew($given['reference'] ?? null, $request);
        $date = $calculation->number('tax_date');
        if (is_int($given['posted_at'] ?? null) && ($given['posted_at'] < $date || $given['posted_at'] > Clock::now())) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::rule("The field `posted_at` must be between {$date} (the calculation `tax_date`) and now.", 'posted_at');
        }
        $lines = array_map(fn (Record $line): Record => new Record('tax.transaction_line_item', Id::make('tax_li'), $request->account(), ['reversal' => null, 'type' => 'transaction'] + $line->values), $this->linesOf($calculation));

        return $this->add($lines, [
            '_calculation' => $id,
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
        $all = array_column($this->linesOf($original), null, 'id');
        $isFull = ($given['mode'] ?? null) === 'full';
        $this->ensureReversible($original, $given, $isFull);
        if (is_int($given['flat_amount'] ?? null)) {
            $given = $this->spread(-$given['flat_amount'], $original) + $given;
        }
        $lines = [];
        foreach ($isFull ? array_map(fn (Record $line): array => ['original_line_item' => $line->id, 'amount' => -$line->number('amount'), 'amount_tax' => -$line->number('amount_tax'), 'reference' => $line->text('reference')], array_values($all)) : (is_array($given['line_items'] ?? null) ? $given['line_items'] : []) as $item) {
            $item = is_array($item) ? $item : [];
            $of = is_string($item['original_line_item'] ?? null) ? $item['original_line_item'] : '';
            $line = $all[$of] ?? throw StripeError::rule("The transaction {$id} has no line item {$of}.", 'line_items['.count($lines).'][original_line_item]');
            foreach ($isFull ? [] : $this->left($line) as $name => $left) {
                if (-self::whole($item[$name] ?? 0) > $left) {
                    throw StripeError::rule("Only {$left} of the {$name} of {$of} is left.", 'line_items['.count($lines)."][{$name}]");
                }
            }
            $lines[] = new Record('tax.transaction_line_item', Id::make('tax_li'), $request->account(), Library::named(array_diff_key($item, ['original_line_item' => 1]) + ['metadata' => [], 'reversal' => ['original_line_item' => $line->id], 'type' => 'reversal'] + $line->values));
        }
        $shipping = $original->map('shipping_cost');
        $wanted = is_array($given['shipping_cost'] ?? null) ? $given['shipping_cost'] : null;
        $wanted = $isFull && $shipping !== [] ? ['amount' => -self::whole($shipping['amount'] ?? 0), 'amount_tax' => -self::whole($shipping['amount_tax'] ?? 0)] : $wanted;

        return $this->add($lines, [
            '_calculation' => null,
            '_isFull' => $isFull,
            'metadata' => $given['metadata'] ?? [],
            'posted_at' => Clock::now(),
            'reference' => $given['reference'] ?? '',
            'reversal' => ['original_transaction' => $original->id],
            'shipping_cost' => $wanted === null ? null : $wanted + $shipping,
            'tax_date' => Clock::now(),
            'type' => 'reversal',
        ] + $original->values, $request, $version);
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>  $given
     */
    private function ensureReversible(Record $original, array $given, bool $isFull): void
    {
        $parts = array_values(array_filter(['line_items', 'shipping_cost'], fn (string $name): bool => isset($given[$name])));
        $flat = $given['flat_amount'] ?? null;
        if ($isFull) {
            foreach ([...($flat === null ? [] : ['flat_amount']), ...$parts] as $name) {
                throw StripeError::rule("{$name} is only for the mode partial.", $name);
            }
            if (array_filter($this->reversalsOf($original), fn (Record $reversal): bool => $this->reversalsOf($reversal) === []) !== []) {
                throw StripeError::rule("The transaction {$original->id} was reversed already, or in part. Reverse those reversals first.", 'original_transaction');
            }

            return;
        }
        if (is_int($flat) && $flat > -1) {
            throw StripeError::outOfRange('flat_amount', PHP_INT_MIN, -1);
        }
        if ($flat !== null && $parts !== []) {
            throw StripeError::rule('flat_amount cannot be used together with line_items or shipping_cost.', 'flat_amount');
        }
        if ($flat === null && $parts === []) {
            throw StripeError::rule('A partial reversal needs a flat_amount, line_items or a shipping_cost.', 'line_items');
        }
        if ($original->text('type') === 'reversal') {
            throw StripeError::rule('A reversal can only be reversed with the mode full.', 'original_transaction');
        }
        if (array_filter($this->reversalsOf($original), fn (Record $reversal): bool => $reversal->is('_isFull') && $this->reversalsOf($reversal) === []) !== []) {
            throw StripeError::rule("The transaction {$original->id} was fully reversed already.", 'original_transaction');
        }
        $seen = [];
        foreach (is_array($given['line_items'] ?? null) ? array_values($given['line_items']) : [] as $position => $line) {
            $of = is_array($line) && is_string($line['original_line_item'] ?? null) ? $line['original_line_item'] : '';
            if (isset($seen[$of])) { // Checked in Stripe test mode on 2026-12-31.
                throw StripeError::rule("Each line item must have a unique `original_line_item`. The original_line_item '{$of}' was already used by line_items[{$seen[$of]}].", "line_items[{$position}][original_line_item]");
            }
            $seen[$of] = $position;
            foreach (['amount', 'amount_tax'] as $name) {
                if (is_array($line) && self::whole($line[$name] ?? 0) > 0) {
                    throw StripeError::outOfRange("line_items[{$position}][{$name}]", PHP_INT_MIN, 0);
                }
            }
        }
        if (is_array($given['shipping_cost'] ?? null)) {
            if ($original->map('shipping_cost') === []) {
                throw StripeError::rule("The transaction {$original->id} has no shipping cost.", 'shipping_cost');
            }
            foreach ($this->shippingLeft($original) as $name => $left) {
                if (-self::whole($given['shipping_cost'][$name] ?? 0) > $left) {
                    throw StripeError::rule("Only {$left} of the {$name} of the shipping cost is left.", "shipping_cost[{$name}]");
                }
            }
        }
    }

    /**
     * An amount with its tax, taken from what is left of every line and of the shipping cost.
     *
     * How it is divided and rounded was read from three such reversals in Stripe test mode on 2026-12-30.
     *
     * @return array{line_items: list<array<string, mixed>>, shipping_cost?: array{amount: int, amount_tax: int, _reference: string}}
     */
    private function spread(int $amount, Record $original): array
    {
        $lines = $this->linesOf($original);
        $left = array_map($this->left(...), $lines);
        $isInclusive = array_map(fn (Record $line): bool => $line->text('tax_behavior') === 'inclusive', $lines);
        $shipping = $original->map('shipping_cost');
        if ($shipping !== []) {
            $left[] = $this->shippingLeft($original);
            $isInclusive[] = ($shipping['tax_behavior'] ?? null) === 'inclusive';
        }
        $whole = array_map(fn (array $of, bool $has): int => $of['amount'] + ($has ? 0 : $of['amount_tax']), $left, $isInclusive);
        $rest = array_sum($whole);
        if ($amount > $rest) {
            throw StripeError::rule("Only {$rest} of the transaction {$original->id} is left.", 'flat_amount');
        }
        $parts = [];
        foreach ($whole as $position => $of) {
            $part = $rest === 0 ? 0 : Rounding::nearest($amount * $of / $rest);
            $tax = $of === 0 ? 0 : Rounding::nearest($part * $left[$position]['amount_tax'] / $of);
            $parts[] = ['amount' => -($part - ($isInclusive[$position] ? 0 : $tax)), 'amount_tax' => -$tax];
            $amount -= $part;
            $rest -= $of;
        }
        $ofShipping = $shipping === [] ? null : array_pop($parts);

        return ['line_items' => array_map(fn (array $part, Record $line): array => $part + ['original_line_item' => $line->id, 'reference' => 'refund_'.$line->text('reference')], $parts, $lines)] + ($ofShipping === null ? [] : ['shipping_cost' => $ofShipping + ['_reference' => 'refund_shipping']]);
    }

    /** What nobody took back of a whole transaction. */
    public function rest(Record $transaction): int
    {
        $shipping = $transaction->map('shipping_cost');
        $parts = $shipping === [] ? [] : [$this->shippingLeft($transaction) + ['isInclusive' => ($shipping['tax_behavior'] ?? null) === 'inclusive']];
        foreach ($this->linesOf($transaction) as $line) {
            $parts[] = $this->left($line) + ['isInclusive' => $line->text('tax_behavior') === 'inclusive'];
        }

        return array_sum(array_map(fn (array $part): int => $part['amount'] + ($part['isInclusive'] ? 0 : $part['amount_tax']), $parts));
    }

    /** @return list<Record> */
    private function reversalsOf(Record $transaction): array
    {
        return array_values(array_filter($this->library->records('tax.transaction', $transaction->account), fn (Record $other): bool => ($other->map('reversal')['original_transaction'] ?? null) === $transaction->id));
    }

    /** @return array{amount: int, amount_tax: int} What nobody took back of a line. */
    private function left(Record $line): array
    {
        $left = ['amount' => $line->number('amount'), 'amount_tax' => $line->number('amount_tax')];
        foreach ($this->library->records('tax.transaction', $line->account) as $transaction) {
            foreach ($this->linesOf($transaction) as $other) {
                if (($other->map('reversal')['original_line_item'] ?? null) === $line->id) {
                    ['amount' => $amount, 'amount_tax' => $tax] = $this->left($other);
                    $left = ['amount' => $left['amount'] + $amount, 'amount_tax' => $left['amount_tax'] + $tax];
                }
            }
        }

        return $left;
    }

    /** @return array{amount: int, amount_tax: int} */
    private function shippingLeft(Record $transaction): array
    {
        $shipping = $transaction->map('shipping_cost');
        $left = ['amount' => self::whole($shipping['amount'] ?? 0), 'amount_tax' => self::whole($shipping['amount_tax'] ?? 0)];
        foreach ($this->reversalsOf($transaction) as $reversal) {
            ['amount' => $amount, 'amount_tax' => $tax] = $this->shippingLeft($reversal);
            $left = ['amount' => $left['amount'] + $amount, 'amount_tax' => $left['amount_tax'] + $tax];
        }

        return $left;
    }

    /**
     * @param  list<Record>  $lines
     * @param  array<string, mixed>  $values
     */
    private function add(array $lines, array $values, RecordedRequest $request, ApiVersion $version): Response
    {
        $id = Id::make('tax');
        $transaction = new Record('tax.transaction', $id, $request->account(), ['line_items' => new Contents(fn (): array => array_reverse($lines), self::TRANSACTIONS."/{$id}/line_items", hasTotal: false), 'lines' => $lines] + $values + ['metadata' => []]);

        return new Response(200, $this->library->add($transaction)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/tax/settings/update */
    private function change(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::SETTINGS);
        $settings = $this->settings($request->account());
        $code = is_array($given['defaults'] ?? null) ? $given['defaults']['tax_code'] ?? null : null;
        if (is_string($code)) {
            TaxCodes::ensure($code, 'defaults[tax_code]');
        }
        $office = is_array($given['head_office'] ?? null) && is_array($given['head_office']['address'] ?? null) ? $given['head_office']['address'] : [];
        if (($office['country'] ?? null) === 'US' && ! isset($office['state'])) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::rule('An address in the US needs more than its country.', 'head_office[address][state]', 'invalid_tax_location');
        }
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
            if ($details !== null) {
                throw StripeError::rule('Give a customer or customer_details, not both.', 'customer');
            }
            $customer = $this->vault->customer($given['customer'], $request->account());
            if ($customer === null || $customer->isDeleted) {
                throw StripeError::noSuchCustomer($given['customer'], 400, 'customer');
            }
            $shipping = is_array($customer->shipping['address'] ?? null) ? $customer->shipping['address'] : null;
            $address = $shipping ?? $customer->address ?? throw StripeError::rule('The customer has no address, so the tax is not known.', 'customer');
            $details = [
                'address' => $address,
                'address_source' => $shipping === null ? 'billing' : 'shipping',
                'taxability_override' => ['exempt' => 'customer_exempt', 'reverse' => 'reverse_charge'][$customer->taxExempt] ?? 'none',
            ];
        }

        if ($details === null || $details === []) {
            throw StripeError::rule('A calculation needs a customer or customer_details.', 'customer_details');
        }
        $address = is_array($details['address'] ?? null) ? $details['address'] : [];
        if ($address !== [] && ! isset($details['address_source'])) {
            throw StripeError::rule('An address needs an address_source.', 'customer_details[address_source]');
        }
        if (is_string($address['country'] ?? null) && ! PlaceRules::isCountry($address['country'])) {
            throw StripeError::rule("{$address['country']} is not a country. Use a two-letter code, such as GB.", 'customer_details[address][country]');
        }
        if (($address['country'] ?? null) === 'US' && ($address['postal_code'] ?? '') === '') {
            throw StripeError::rule('An address in the US needs a postal_code.', 'customer_details[address][postal_code]');
        }

        return Library::named($details + ['address' => null, 'address_source' => null, 'ip_address' => null, 'tax_ids' => [], 'taxability_override' => 'none']);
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
        $found = $this->library->record($kind, $id, $request->account());

        // "Retrieves a Tax Calculation object, if the calculation hasn't expired." https://docs.stripe.com/api/tax/calculations/retrieve
        return $found !== null && ($kind !== 'tax.calculation' || $found->number('expires_at') > Clock::now()) ? $found : throw StripeError::noSuch(404, str_replace('.', ' ', $kind), $id, str_replace('tax.', '', $kind));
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

    public static function decimal(float $rate): string
    {
        $text = rtrim(number_format($rate, 4, '.', ''), '0');

        return str_ends_with($text, '.') ? "{$text}0" : $text;
    }

    private static function whole(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
