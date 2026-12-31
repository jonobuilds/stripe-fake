<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JsonException;

/**
 * Products and prices as Stripe showed them, with the meters that the prices need, in the file that `stripe-fake copy-catalogue` writes.
 *
 * They are in the fake as if they had been there before the test: with their own IDs and dates, and without events.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/prices/object
 */
final readonly class CopiedCatalogue
{
    public const FILE = 'stripe-catalogue.json';

    /** What one can have, in the order in which they need each other. */
    private const KINDS = ['meters', 'products', 'prices'];

    public function __construct(private Catalogue $catalogue, private Library $library) {}

    /** @return array<array-key, mixed> */
    public static function read(string $file): array
    {
        $json = is_file($file) ? @file_get_contents($file) : false;
        if ($json === false) {
            throw new StripeFakeException("There is no catalogue to read at {$file}. Make one with: stripe-fake copy-catalogue ".self::FILE);
        }
        try {
            $read = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $wrong) {
            throw new StripeFakeException("The catalogue in {$file} is not JSON: {$wrong->getMessage()}.");
        }

        return is_array($read) ? $read : [];
    }

    /**
     * Everything is read before anything is added, so that a mistake leaves the fake as it was.
     *
     * @param  array<array-key, mixed>  $given
     */
    public function add(array $given): void
    {
        foreach (array_keys($given) as $name) {
            if (! in_array($name, self::KINDS, true)) {
                throw new StripeFakeException("A catalogue has products, prices and meters, and no '{$name}'.");
            }
        }
        if (! isset($given['products'])) {
            throw new StripeFakeException('A catalogue needs products. Make one with: stripe-fake copy-catalogue '.self::FILE);
        }
        $meters = array_map($this->meter(...), self::each($given, 'meters'));
        $products = array_map($this->product(...), self::each($given, 'products'));
        $prices = array_map(fn (array $price): Price => $this->price($price, $meters), self::each($given, 'prices'));

        foreach ($prices as $id => $price) {
            if (! isset($products[$price->product]) && $this->catalogue->product($price->product, null) === null) {
                throw new StripeFakeException("The catalogue has the price {$id}, but not its product {$price->product}.");
            }
        }
        foreach ($products as $id => $product) {
            $default = $product->defaultPrice;
            if ($default !== null && ($prices[$default]->product ?? null) !== $id) {
                throw new StripeFakeException("The catalogue has the product {$id}, but not its default_price {$default}. Add that price, or make default_price null.");
            }
        }

        array_map($this->library->add(...), $meters);
        array_map($this->catalogue->add(...), $products);
        array_map($this->catalogue->add(...), $prices);
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, array<string, mixed>> By ID.
     */
    private static function each(array $given, string $kind): array
    {
        $all = $given[$kind] ?? [];
        $byId = [];
        foreach (is_array($all) ? $all : [$all] as $one) {
            $id = is_array($one) ? $one['id'] ?? null : null;
            if (! is_array($one) || ! is_string($id) || $id === '') {
                throw new StripeFakeException("The {$kind} of a catalogue are a list of objects as Stripe shows them, each with its id.");
            }
            if (isset($byId[$id])) {
                throw new StripeFakeException("The catalogue has {$id} twice.");
            }
            $byId[$id] = Library::named($one);
        }

        return $byId;
    }

    /** @param  array<string, mixed>  $given */
    private function meter(array $given): Record
    {
        $id = self::text($given, 'id') ?? '';
        if ($this->library->onAnyAccount('billing.meter', $id) !== null) {
            throw self::isThere($id);
        }
        self::text($given, 'event_name') ?? throw self::wrong($id, 'needs an event_name');

        return new Record('billing.meter', $id, null, array_diff_key($given, ['id' => 1, 'object' => 1, 'created' => 1, 'livemode' => 1]) + [
            'customer_mapping' => ['event_payload_key' => 'stripe_customer_id', 'type' => 'by_id'],
            'value_settings' => ['event_payload_key' => 'value'],
            'default_aggregation' => ['formula' => 'sum'],
            'status' => 'active',
            'status_transitions' => ['deactivated_at' => null],
            'updated' => self::number($given, 'created') ?? Clock::now(),
        ], self::number($given, 'created'));
    }

    /** @param  array<string, mixed>  $given */
    private function product(array $given): Product
    {
        $id = self::text($given, 'id') ?? '';
        if ($this->catalogue->product($id, null) !== null) {
            throw self::isThere($id);
        }
        $product = new Product($id, self::text($given, 'name') ?? throw self::wrong($id, 'needs a name'), null, self::number($given, 'created'));
        $product->updated = self::number($given, 'updated') ?? $product->created;
        $product->isActive = ($given['active'] ?? true) === true;
        $product->description = self::text($given, 'description');
        $product->images = array_values(array_filter(self::map($given, 'images'), is_string(...)));
        $product->url = self::text($given, 'url');
        $product->unitLabel = self::text($given, 'unit_label');
        $product->statementDescriptor = self::text($given, 'statement_descriptor');
        $product->isShippable = is_bool($given['shippable'] ?? null) ? $given['shippable'] : null;
        $product->metadata = self::map($given, 'metadata');
        $product->defaultPrice = self::text($given, 'default_price');
        $tax = self::map($given, 'tax_details');
        $product->taxCode = self::text($given, 'tax_code') ?? self::text($tax, 'tax_code');
        $product->performanceLocation = self::text($tax, 'performance_location');
        foreach (self::map($given, 'marketing_features') as $feature) {
            $name = is_array($feature) ? self::text($feature, 'name') : null;
            if ($name !== null) {
                $product->marketingFeatures[] = ['name' => $name];
            }
        }
        $size = self::map($given, 'package_dimensions');
        if ($size !== []) {
            $read = fn (string $name): float => is_numeric($size[$name] ?? null) ? (float) $size[$name] : throw self::wrong($id, "needs package_dimensions with the {$name}");
            $product->packageDimensions = ['height' => $read('height'), 'length' => $read('length'), 'weight' => $read('weight'), 'width' => $read('width')];
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  array<string, Record>  $meters
     */
    private function price(array $given, array $meters): Price
    {
        $id = self::text($given, 'id') ?? '';
        if ($this->catalogue->price($id, null) !== null) {
            throw self::isThere($id);
        }
        $currency = self::text($given, 'currency') ?? '';
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw self::wrong($id, 'needs a currency, such as gbp');
        }
        $recurring = self::map($given, 'recurring');
        $interval = self::text($recurring, 'interval');
        if ($recurring !== [] && ! in_array($interval, ['day', 'week', 'month', 'year'], true)) {
            throw self::wrong($id, 'needs a recurring interval of day, week, month or year');
        }
        $isMetered = self::text($recurring, 'usage_type') === 'metered';
        $meterId = $isMetered ? self::text($recurring, 'meter') : null;
        $meter = $meterId === null ? null : $meters[$meterId] ?? $this->library->record('billing.meter', $meterId, null)
            ?? throw new StripeFakeException("The catalogue has the price {$id}, but not its meter {$meterId}.");
        $aggregate = self::text($recurring, 'aggregate_usage');

        [$amount, $tiers, $custom] = $this->amounts($id, $given);
        $mode = self::text($given, 'tiers_mode');
        if (($tiers !== []) !== in_array($mode, ['graduated', 'volume'], true)) {
            throw self::wrong($id, 'needs tiers together with the tiers_mode graduated or volume. Stripe leaves tiers out unless a request expands them');
        }
        $transform = self::map($given, 'transform_quantity');
        $divide = self::number($transform, 'divide_by');
        if ($transform !== [] && ($divide === null || $divide < 1)) {
            throw self::wrong($id, 'needs a transform_quantity with a divide_by');
        }

        $price = new Price(
            product: self::text($given, 'product') ?? throw self::wrong($id, 'needs the ID of its product'),
            currency: $currency,
            amount: $amount,
            recurring: $interval === null ? null : ['interval' => $interval, 'interval_count' => max(1, self::number($recurring, 'interval_count') ?? 1)],
            taxBehaviour: self::text($given, 'tax_behavior') ?? 'unspecified',
            account: null,
            id: $id,
            usageType: $isMetered ? 'metered' : 'licensed',
            meter: $meterId,
            aggregateUsage: $aggregate,
            tiersMode: $mode === 'graduated' || $mode === 'volume' ? $mode : null,
            tiers: $tiers,
            transform: $divide === null ? null : ['divide_by' => $divide, 'round' => self::text($transform, 'round') ?? 'up'],
            custom: $custom,
            created: self::number($given, 'created'),
        );
        $price->isActive = ($given['active'] ?? true) === true;
        $price->nickname = self::text($given, 'nickname');
        $price->lookupKey = self::text($given, 'lookup_key');
        $price->metadata = self::map($given, 'metadata');
        $price->trialDays = self::number($recurring, 'trial_period_days');
        $price->counts = self::text($meter?->map('default_aggregation') ?? [], 'formula') ?? $aggregate ?? 'sum';
        foreach (self::map($given, 'currency_options') as $other => $option) {
            if ($other !== $currency && is_array($option)) {
                [$amount, $optionTiers, $custom] = $this->amounts("{$id} in {$other}", $option);
                if (($optionTiers !== []) !== ($tiers !== [])) {
                    throw self::wrong("{$id} in {$other}", 'needs its tiers. Stripe leaves them out unless a request expands them');
                }
                $price->setOption((string) $other, $amount, self::text($option, 'tax_behavior') ?? 'unspecified', $optionTiers, $custom);
            }
        }

        return $price;
    }

    /**
     * What it costs in one currency.
     *
     * @param  array<array-key, mixed>  $given
     * @return array{string|null, list<Tier>, array{maximum: int|null, minimum: int|null, preset: int|null}|null}
     */
    private function amounts(string $id, array $given): array
    {
        $tiers = [];
        $before = 0;
        $last = array_key_last(self::map($given, 'tiers'));
        foreach (self::map($given, 'tiers') as $number => $tier) {
            $tier = is_array($tier) ? $tier : [];
            $upTo = self::number($tier, 'up_to');
            if (($upTo === null) !== ($number === $last) || ($upTo !== null && $upTo <= $before)) {
                throw self::wrong($id, 'needs tiers that each end after the one before, and a last one with an up_to of null');
            }
            $before = $upTo ?? $before;
            $flat = self::amount($id, $tier, 'flat_amount');
            $tiers[] = new Tier($upTo, self::amount($id, $tier, 'unit_amount'), $flat === null ? null : (int) $flat);
        }
        $amount = self::amount($id, $given, 'unit_amount');
        $custom = self::map($given, 'custom_unit_amount');
        if (($amount !== null ? 1 : 0) + ($tiers !== [] ? 1 : 0) + ($custom !== [] ? 1 : 0) !== 1) {
            throw self::wrong($id, 'needs one of unit_amount, tiers and custom_unit_amount. Stripe leaves tiers out unless a request expands them');
        }

        return [$amount, $tiers, $custom === [] ? null : ['maximum' => self::number($custom, 'maximum'), 'minimum' => self::number($custom, 'minimum'), 'preset' => self::number($custom, 'preset')]];
    }

    /**
     * Stripe shows an amount twice: with decimals, and as a whole number when it is one. A file that somebody wrote can have only one of them.
     *
     * @param  array<array-key, mixed>  $given
     */
    private static function amount(string $id, array $given, string $name): ?string
    {
        $whole = $given[$name] ?? null;
        $decimal = $given["{$name}_decimal"] ?? null;
        if ($whole !== null && ! is_int($whole)) {
            throw self::wrong($id, "has a {$name} that is no whole number");
        }
        if ($decimal === null) {
            return $whole === null ? null : (string) $whole;
        }
        $decimal = is_scalar($decimal) ? (string) $decimal : '';
        if (preg_match('/^([0-9]{1,18})(?:\.([0-9]{1,12}))?$/', $decimal, $match) !== 1) {
            throw self::wrong($id, "has a {$name}_decimal that is no number");
        }
        $fraction = rtrim($match[2] ?? '', '0');
        $amount = (int) $match[1].($fraction === '' ? '' : ".{$fraction}");
        if ($whole !== null && $amount !== (string) $whole) {
            throw self::wrong($id, "has a {$name} of {$whole} and a {$name}_decimal of {$decimal}. Change both, or remove one");
        }

        return $amount;
    }

    /** @param  array<array-key, mixed>  $given */
    private static function text(array $given, string $name): ?string
    {
        return is_string($given[$name] ?? null) ? $given[$name] : null;
    }

    /** @param  array<array-key, mixed>  $given */
    private static function number(array $given, string $name): ?int
    {
        return is_int($given[$name] ?? null) ? $given[$name] : null;
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function map(array $given, string $name): array
    {
        return is_array($given[$name] ?? null) ? $given[$name] : [];
    }

    private static function wrong(string $id, string $why): StripeFakeException
    {
        return new StripeFakeException("In the catalogue, {$id} {$why}.");
    }

    private static function isThere(string $id): StripeFakeException
    {
        return new StripeFakeException("The fake has {$id} already, so the catalogue cannot add it.");
    }
}
