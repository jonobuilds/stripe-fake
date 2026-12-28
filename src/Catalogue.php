<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The products and prices that exist.
 *
 * @internal
 */
final class Catalogue
{
    /** What a price takes, both on its own and as default_price_data. */
    public const PRICE_DATA = ['currency', 'recurring', 'tax_behavior', 'unit_amount', 'unit_amount_decimal'];

    /** @link https://docs.stripe.com/api/prices/create "Maximum of three years interval allowed" */
    private const LONGEST_INTERVAL = ['day' => 1095, 'week' => 156, 'month' => 36, 'year' => 3];

    public function __construct(private readonly Library $library, private readonly Usage $usage) {}

    /** @var array<string, Product> */
    private array $products = [];

    /** @var array<string, Price> */
    private array $prices = [];

    /** @var array<string, true> */
    private array $deletedProducts = [];

    public function add(Product|Price $object): void
    {
        if ($object instanceof Product) {
            $this->products[$this->slot($object->id, $object->account)] = $object;
        } else {
            $this->prices[$object->id] = $object;
        }
    }

    /** Each account sees only its own products. */
    public function product(string $id, ?string $account): ?Product
    {
        return $this->products[$this->slot($id, $account)] ?? null;
    }

    /**
     * @param  array{start: int, end: int}|null  $period  The current one when null.
     * @return list<InvoiceLine> What a subscription costs for a period.
     */
    public function invoiceLines(Subscription $subscription, ?array $period = null): array
    {
        return array_values(array_filter(array_map(
            fn (SubscriptionItem $item): ?InvoiceLine => $item->isMetered()
                ? $this->usage->line($subscription, $item, $this->nameOf($item->price))
                : InvoiceLine::ofPeriod($subscription, $item, $this->nameOf($item->price), $period),
            $subscription->items,
        )));
    }

    /** @return list<InvoiceLine> What was used in the current period, which ends now. */
    public function lastUsage(Subscription $subscription): array
    {
        return array_map(
            fn (SubscriptionItem $item): InvoiceLine => $this->usage->lastLine($subscription, $item, $this->nameOf($item->price)),
            array_values(array_filter($subscription->items, fn (SubscriptionItem $item): bool => $item->isMetered())),
        );
    }

    /** What the product of a price is called. */
    public function nameOf(Price $price): string
    {
        return $this->product($price->product, $price->account)->name ?? '';
    }

    public function price(string $id, ?string $account): ?Price
    {
        $price = $this->prices[$id] ?? null;

        return $price?->account === $account ? $price : null;
    }

    /** @return array<string, Product> By ID, oldest first. */
    public function products(?string $account): array
    {
        $products = [];
        foreach ($this->products as $product) {
            if ($product->account === $account) {
                $products[$product->id] = $product;
            }
        }

        return $products;
    }

    /** @return array<string, Price> By ID, oldest first. */
    public function prices(?string $account): array
    {
        return array_filter($this->prices, fn (Price $price): bool => $price->account === $account);
    }

    public function deletePrice(Price $price): void
    {
        unset($this->prices[$price->id]);
    }

    public function delete(Product $product): void
    {
        $slot = $this->slot($product->id, $product->account);
        unset($this->products[$slot]);
        $this->deletedProducts[$slot] = true;
    }

    public function wasDeleted(string $id, ?string $account): bool
    {
        return isset($this->deletedProducts[$this->slot($id, $account)]);
    }

    /** @link https://docs.stripe.com/api/prices/create */
    public function newPrice(Parameters $params, string $product, ?string $account, ?string $id = null): Price
    {
        $currency = strtolower($params->required('currency')); // Stripe test mode accepts capitals here, checked on 2026-12-28.
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw $params->unsupported("the currency '{$currency}' (Stripe documents three-letter codes)");
        }

        $recurring = $params->has('recurring') ? $params->nested('recurring', ['interval', 'interval_count', 'usage_type', 'meter', 'aggregate_usage']) : null;
        $isMetered = $recurring?->oneOf('usage_type', ['licensed', 'metered']) === 'metered';
        $meter = $isMetered ? $this->meter($recurring, $account) : null;
        $aggregate = $recurring?->oneOf('aggregate_usage', ['last_during_period', 'last_ever', 'max', 'sum']);
        if (! $isMetered && ($aggregate !== null || $recurring?->has('meter') === true)) {
            throw StripeError::catalogueRule('Only a price with the usage_type metered takes aggregate_usage or meter.');
        }

        $price = new Price(
            product: $product,
            currency: $currency,
            amount: $this->amount($params),
            recurring: $recurring === null ? null : $this->recurring($recurring),
            taxBehaviour: $params->oneOf('tax_behavior', ['exclusive', 'inclusive', 'unspecified']) ?? 'unspecified',
            account: $account,
            id: $id,
            usageType: $isMetered ? 'metered' : 'licensed',
            meter: $meter?->id,
            aggregateUsage: $aggregate,
        );
        $formula = $meter?->map('default_aggregation')['formula'] ?? $aggregate;
        $price->counts = is_string($formula) ? $formula : 'sum';

        return $price;
    }

    /** From 2025-03-31.basil on, Stripe bills usage only by what a meter counts. Checked in Stripe test mode on 2026-12-28. */
    private function meter(Parameters $recurring, ?string $account): ?Record
    {
        $id = $recurring->string('meter');
        if ($id === null) {
            return $this->usage->hasRecords() ? null : throw StripeError::catalogueRule('A price with the usage_type metered needs a meter.');
        }

        return $this->library->record('billing.meter', $id, $account) ?? throw StripeError::noSuch(400, 'meter', $id, $recurring->name('meter'));
    }

    /**
     * The price that Stripe makes from price_data, for a product that exists.
     *
     * @link https://docs.stripe.com/products-prices/manage-prices#create-price-inline
     */
    public function priceFromData(Parameters $params, ?string $account): Price
    {
        $product = $params->required('product');
        if ($this->product($product, $account) === null) {
            throw StripeError::noSuchProduct($product, $params->name('product'));
        }
        $price = $this->newPrice($params, $product, $account);
        $price->isActive = false; // Checked in Stripe test mode on 2026-12-28.
        $this->add($price);

        return $price;
    }

    /** The codes and params come from Stripe test mode, checked on 2026-12-28. */
    private function amount(Parameters $params): string
    {
        $whole = $params->string('unit_amount');
        $decimal = $params->string('unit_amount_decimal');
        if ($whole !== null && $decimal !== null) {
            throw StripeError::refusedValue('A price takes unit_amount or unit_amount_decimal, not both.', $params->name('unit_amount'));
        }
        if ($whole !== null) {
            return match (true) {
                preg_match('/^[0-9]{1,18}$/', $whole) === 1 => (string) (int) $whole,
                preg_match('/^-[0-9]+$/', $whole) === 1 => throw StripeError::refusedValue('unit_amount cannot be negative.', $params->name('unit_amount')),
                default => throw StripeError::notAnInteger($params->name('unit_amount')),
            };
        }
        if ($decimal === null) {
            throw StripeError::refusedValue('A price needs a unit_amount or a unit_amount_decimal.');
        }
        if (preg_match('/^([0-9]{1,18})(?:\.([0-9]{1,12}))?$/', $decimal, $match) !== 1) {
            throw StripeError::refusedValue('unit_amount_decimal takes a positive number with at most 12 decimal places.', $params->name('unit_amount_decimal'));
        }
        $fraction = rtrim($match[2] ?? '', '0');

        return (int) $match[1].($fraction === '' ? '' : ".{$fraction}");
    }

    /**
     * @link https://docs.stripe.com/api/prices/create#create_price-recurring
     *
     * @return array{interval: string, interval_count: int}
     */
    private function recurring(Parameters $params): array
    {
        $interval = $params->required('interval');
        $longest = self::LONGEST_INTERVAL[$interval]
            ?? throw StripeError::refusedValue('The interval of a price is day, week, month or year.', $params->name('interval'));
        $count = $params->amount('interval_count', $params->string('interval_count') ?? '1');
        if ($count > $longest) {
            throw StripeError::refusedValue("A price with the interval {$interval} can have an interval_count of at most {$longest}.", $params->name('interval_count'));
        }

        return ['interval' => $interval, 'interval_count' => $count];
    }

    /** Products can have an ID of your own, so two accounts can use the same one. */
    private function slot(string $id, ?string $account): string
    {
        return $account.' '.$id;
    }
}
