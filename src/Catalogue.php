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

    /** @return list<InvoiceLine> What a subscription costs for its current period. */
    public function invoiceLines(Subscription $subscription): array
    {
        return array_map(
            fn (SubscriptionItem $item): InvoiceLine => new InvoiceLine($subscription, $item, $this->product($item->price->product, $item->price->account)->name ?? ''),
            $subscription->items,
        );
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
    public function newPrice(Parameters $params, string $product, ?string $account): Price
    {
        $currency = strtolower($params->required('currency')); // Stripe test mode accepts capitals here, checked on 2026-12-28.
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw $params->unsupported("the currency '{$currency}' (Stripe documents three-letter codes)");
        }

        return new Price(
            product: $product,
            currency: $currency,
            amount: $this->amount($params),
            recurring: $params->has('recurring') ? $this->recurring($params->nested('recurring', ['interval', 'interval_count', 'usage_type'])) : null,
            taxBehaviour: $params->oneOf('tax_behavior', ['exclusive', 'inclusive', 'unspecified']) ?? 'unspecified',
            account: $account,
        );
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
        $params->oneOf('usage_type', ['licensed']);

        return ['interval' => $interval, 'interval_count' => $count];
    }

    /** Products can have an ID of your own, so two accounts can use the same one. */
    private function slot(string $id, ?string $account): string
    {
        return $account.' '.$id;
    }
}
