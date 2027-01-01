<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The shipping rate endpoints, and the shipping options of Checkout and payment links.
 *
 * The rules were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/shipping_rates
 */
final readonly class ShippingRates implements Endpoints
{
    private Resource $rates;

    /** How long a delivery takes at most, by unit. */
    private const MOST = ['hour' => 2400, 'day' => 100, 'business_day' => 72, 'week' => 14, 'month' => 3];

    public function __construct(private Library $library, Events $events)
    {
        $this->rates = new Resource(
            $library, $events, 'shipping_rate', '/v1/shipping_rates', 'shr', 'id',
            create: fn (array $given): array => self::values($given),
            update: self::changed(...),
            filters: ['active' => 'active', 'currency' => ''],
            called: 'shipping rate',
            isListed: fn (array $rate, array $given): bool => ! isset($given['currency']) || (is_string($given['currency']) && is_array($rate['fixed_amount'] ?? null) && $rate['fixed_amount']['currency'] === $given['currency']),
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return $this->rates->routes();
    }

    /**
     * What a shipping_options parameter makes. Stripe makes a rate that is not active for shipping_rate_data.
     *
     * @param  string  $currency  That of the prices.
     * @param  bool  $isReused  Whether they are those of a payment link, which can be archived.
     * @return list<Record>
     */
    public function read(mixed $given, ?string $account, string $currency, bool $isReused = false): array
    {
        $rates = [];
        foreach (is_array($given) ? array_values($given) : [] as $place => $option) {
            $option = is_array($option) ? $option : [];
            $id = $option['shipping_rate'] ?? null;
            if (is_string($id)) {
                $rates[] = $this->library->record('shipping_rate', $id, $account) ?? throw StripeError::noSuch(400, 'shipping rate', $id, "shipping_options[{$place}][shipping_rate]");
                if (! $isReused && ! $rates[$place]->is('active')) { // Checked in Stripe test mode on 2026-12-30.
                    throw StripeError::refusedValue("The shipping rate {$id} is archived, as is one that shipping_rate_data made.", "shipping_options[{$place}]");
                }
            } elseif (is_array($option['shipping_rate_data'] ?? null)) {
                $rates[] = $this->library->add(new Record('shipping_rate', Id::make('shr'), $account, ['active' => false] + self::values(Library::named($option['shipping_rate_data']))));
            } else {
                throw StripeError::refusedValue('A shipping option needs a shipping_rate or shipping_rate_data.', "shipping_options[{$place}]");
            }
            // The currency_options of a rate that the request makes itself do not help. Checked in Stripe test mode on 2026-12-29.
            if (is_string($id) ? ! isset(self::options($rates[$place]->values)[$currency]) : self::currency($rates[$place]->map('fixed_amount')) !== $currency) {
                throw StripeError::refusedValue("The shipping rate {$rates[$place]->id} has no amount in {$currency}, the currency of the prices.".(is_string($id) ? '' : ' The currency_options of shipping_rate_data do not count.'), "shipping_options[{$place}]");
            }
        }

        return $rates;
    }

    /**
     * The rate that an invoice names or describes, which has to have an amount in its currency.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create#create_invoice-shipping_cost
     */
    public function ofInvoice(Parameters $given, ?string $account, string $currency): Record
    {
        if ($given->has('shipping_rate') && $given->has('shipping_rate_data')) {
            throw StripeError::refusedValue('shipping_cost takes a shipping_rate or shipping_rate_data, not both.', $given->name('shipping_rate'));
        }
        if ($given->has('shipping_rate_data')) {
            $data = $given->nested('shipping_rate_data', ['delivery_estimate', 'display_name', 'fixed_amount', 'metadata', 'tax_behavior', 'tax_code', 'type']);
            $data->required('display_name');
            $data->required('type');
            $rate = new Record('shipping_rate', Id::make('shr'), $account, ['active' => false] + self::values(self::typed($data->given('delivery_estimate', 'display_name', 'fixed_amount', 'metadata', 'tax_behavior', 'tax_code', 'type'))));

            return self::currency($rate->map('fixed_amount')) === $currency
                ? $this->library->add($rate)
                : throw StripeError::refusedValue("The invoice is in {$currency}, and so has to be its shipping.", $given->name('shipping_rate_data'));
        }
        $id = $given->required('shipping_rate');
        $rate = $this->library->record('shipping_rate', $id, $account) ?? throw StripeError::noSuch(400, 'shipping rate', $id, $given->name('shipping_rate'));
        if (! $rate->is('active')) {
            throw StripeError::refusedValue("The shipping rate {$id} is archived.", $given->name('shipping_rate'));
        }

        return isset(self::options($rate->values)[$currency]) ? $rate : throw StripeError::refusedValue("The shipping rate {$id} has no amount in {$currency}, the currency of the invoice.", $given->name('shipping_rate'));
    }

    /**
     * Whole numbers for the texts that a request sends.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private static function typed(array $given): array
    {
        array_walk_recursive($given, function (mixed &$value, int|string $name): void {
            if (in_array($name, ['amount', 'value'], true)) {
                $value = is_string($value) && preg_match('/^[0-9]{1,18}$/', $value) === 1 ? (int) $value : throw StripeError::notAnInteger("shipping_cost[shipping_rate_data][{$name}]");
            }
        });

        return Library::named($given);
    }

    /** Null when it has none in this currency. */
    public static function amount(Record $rate, string $currency): ?int
    {
        $amount = self::options($rate->values)[$currency]['amount'] ?? null;

        return is_int($amount) ? $amount : null;
    }

    /**
     * @param  array<string, mixed>  $rate
     * @return array<string, array<array-key, mixed>> What it costs, by currency.
     */
    private static function options(array $rate): array
    {
        $options = $rate['fixed_amount.currency_options'] ?? null;

        return array_filter(is_array($options) ? Library::named($options) : [], is_array(...));
    }

    /**
     * An update can add currencies, and change the tax_behavior of those that it has.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function changed(array $given, Record $rate): array
    {
        $fixed = is_array($given['fixed_amount'] ?? null) ? $given['fixed_amount'] : [];
        $new = is_array($fixed['currency_options'] ?? null) ? $fixed['currency_options'] : [];
        $known = self::options($rate->values);
        $own = self::currency($rate->map('fixed_amount'));
        foreach (array_intersect_key($new, $known) as $currency => $option) {
            $option = is_array($option) ? $option : [];
            if ($currency !== $own) {
                if (($option['amount'] ?? $known[$currency]['amount']) !== $known[$currency]['amount']) {
                    throw CurrencyOptions::cannotChange("fixed_amount[currency_options][{$currency}][amount]");
                }
                $known[$currency] = $option + $known[$currency];
                unset($new[$currency]);
            }
        }
        unset($given['fixed_amount']);
        $given['fixed_amount.currency_options'] = CurrencyOptions::added(['currency_options' => $new], $own, $known, 'fixed_amount[currency_options]', 'amount');

        return Input::merge($rate->values, $given);
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function values(array $given): array
    {
        $fixed = is_array($given['fixed_amount'] ?? null) ? $given['fixed_amount'] : throw StripeError::refusedValue('A shipping rate needs a fixed_amount.');
        $currency = self::currency($fixed);
        if (is_int($fixed['amount'] ?? null) && $fixed['amount'] < 0) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::refusedValue('Invalid non-negative integer', 'fixed_amount[amount]');
        }
        self::ensureEstimate(is_array($given['delivery_estimate'] ?? null) ? $given['delivery_estimate'] : []);
        $own = [$currency => ['amount' => $fixed['amount'] ?? 0, 'tax_behavior' => $given['tax_behavior'] ?? 'unspecified']];
        $given['fixed_amount.currency_options'] = CurrencyOptions::added($fixed, $currency, $own, 'fixed_amount[currency_options]', 'amount');
        $given['fixed_amount'] = array_diff_key($fixed, ['currency_options' => 1]);

        return $given + ['active' => true, 'metadata' => [], 'tax_behavior' => 'unspecified', 'type' => 'fixed_amount'];
    }

    /**
     * A delivery takes 100 days at most. Checked in Stripe test mode on 2027-01-01.
     *
     * @link https://docs.stripe.com/api/shipping_rates/create#create_shipping_rate-delivery_estimate
     *
     * @param  array<array-key, mixed>  $estimate
     */
    private static function ensureEstimate(array $estimate): void
    {
        $days = [];
        foreach (['minimum', 'maximum'] as $name) {
            $one = is_array($estimate[$name] ?? null) ? $estimate[$name] : [];
            $value = $one['value'] ?? null;
            $unit = is_string($one['unit'] ?? null) ? $one['unit'] : '';
            if (! is_int($value) || ! isset(self::MOST[$unit])) {
                continue;
            }
            StripeError::ensureWithin($value, [1, 2400], "delivery_estimate[{$name}][value]");
            if ($value > self::MOST[$unit]) {
                throw StripeError::billingRule('The maximum estimated shipping time cannot be greater than 100 days (or equivalent in other units such as 2400 hours, 72 business days, 14 weeks, or 3 months).');
            }
            $days[$name] = [$unit, $value];
        }
        if (isset($days['minimum'], $days['maximum']) && $days['minimum'][0] === $days['maximum'][0] && $days['minimum'][1] > $days['maximum'][1]) {
            throw StripeError::billingRule('`delivery_estimate.minimum` cannot be greater than `delivery_estimate.maximum`.', 'delivery_estimate');
        }
    }

    /** @param  array<array-key, mixed>  $fixed */
    private static function currency(array $fixed): string
    {
        return strtolower(is_string($fixed['currency'] ?? null) ? $fixed['currency'] : '');
    }
}
