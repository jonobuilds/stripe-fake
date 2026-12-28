<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Stripe\Collection;
use Stripe\Price;
use Stripe\Product;
use Stripe\StripeClient;

/** Products and prices, and the lists of them. Everything made here is named so that it is easy to recognise. */
final class CatalogueScenarios
{
    private const NAME = 'stripe-fake contract test';

    private const AMOUNT = ['currency' => 'gbp', 'unit_amount' => 500];

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    public static function all(): array
    {
        $scenarios = [
            'product' => fn (StripeClient $stripe) => self::newProduct($stripe),
            'product with everything' => fn (StripeClient $stripe) => self::newProduct($stripe, [
                'active' => false, 'description' => 'Blue', 'images' => ['https://example.com/a.png'], 'metadata' => ['a' => 'b'],
                'shippable' => true, 'statement_descriptor' => 'MUG SHOP', 'unit_label' => 'mug', 'url' => 'https://example.com',
            ]),
            'product with a default price' => fn (StripeClient $stripe) => self::newProduct($stripe, ['default_price_data' => self::AMOUNT + ['recurring' => ['interval' => 'month']]]),
            'product with an id of its own' => function (StripeClient $stripe) {
                $id = 'stripe-fake-'.bin2hex(random_bytes(8));
                $product = $stripe->products->create(['id' => $id, 'name' => self::NAME]);

                return ['has the id' => $product->id === $id, 'again' => self::newProduct($stripe, ['id' => $id])];
            },
            'clear a product' => function (StripeClient $stripe) {
                $id = $stripe->products->create(['name' => self::NAME, 'description' => 'x', 'images' => ['https://example.com/a.png'], 'unit_label' => 'mug', 'url' => 'https://example.com', 'metadata' => ['a' => 'b', 'c' => 'd']])->id;

                return self::changedProduct($stripe, $id, ['description' => '', 'images' => '', 'unit_label' => '', 'url' => '', 'metadata' => ['a' => '']]);
            },
            'rename a product' => fn (StripeClient $stripe) => self::changedProduct($stripe, self::product($stripe), ['name' => self::NAME.' 2', 'active' => false]),
            'empty the name of a product' => fn (StripeClient $stripe) => self::changedProduct($stripe, self::product($stripe), ['name' => '']),
            'default price of a product' => function (StripeClient $stripe) {
                $product = self::product($stripe);
                $price = self::price($stripe, $product);

                return [
                    'before' => $stripe->products->retrieve($product)->default_price !== null,
                    'set' => self::changedProduct($stripe, $product, ['default_price' => $price]),
                    'archived' => self::changedPrice($stripe, $price, ['active' => false]),
                    'removed' => self::changedProduct($stripe, $product, ['default_price' => '']),
                ];
            },
            'unknown default price' => fn (StripeClient $stripe) => self::changedProduct($stripe, self::product($stripe), ['default_price' => 'price_doesNotExist']),
            'default price of another product' => fn (StripeClient $stripe) => self::changedProduct($stripe, self::product($stripe), ['default_price' => self::price($stripe, self::product($stripe))]),
            'archived default price' => function (StripeClient $stripe) {
                $product = self::product($stripe);

                return self::changedProduct($stripe, $product, ['default_price' => self::price($stripe, $product, ['active' => false])]);
            },
            'delete a product' => function (StripeClient $stripe) {
                $id = self::product($stripe);

                return [
                    'deleted' => $stripe->products->delete($id)->isDeleted(),
                    'looked up' => self::see(fn () => $stripe->products->retrieve($id)),
                    'deleted again' => self::see(fn () => $stripe->products->delete($id)),
                    'priced' => self::newPrice($stripe, $id),
                ];
            },
            'delete a product with an archived price' => function (StripeClient $stripe) {
                $id = self::product($stripe);
                self::price($stripe, $id, ['active' => false]);

                return self::see(fn () => $stripe->products->delete($id));
            },
            'unknown product' => fn (StripeClient $stripe) => self::see(fn () => $stripe->products->retrieve('prod_doesNotExist')),
            'product without a name' => fn (StripeClient $stripe) => self::see(fn () => $stripe->products->create(['description' => 'x'])),

            'price of an unknown product' => fn (StripeClient $stripe) => self::newPrice($stripe, 'prod_doesNotExist'),
            'price without a product' => fn (StripeClient $stripe) => self::see(fn () => $stripe->prices->create(self::AMOUNT)),
            'price with a product twice' => fn (StripeClient $stripe) => self::newPrice($stripe, self::product($stripe), ['product_data' => ['name' => 'x']]),
            'price with a new product' => function (StripeClient $stripe) {
                $price = $stripe->prices->create(self::AMOUNT + ['product_data' => ['name' => self::NAME, 'metadata' => ['a' => 'b']], 'metadata' => ['c' => 'd']]);

                return ['price' => Scenarios::shape($price, 'price'), 'product' => Scenarios::shape($stripe->products->retrieve((string) $price->product), 'product')];
            },
            'archived price with a new product' => fn (StripeClient $stripe) => self::see(fn () => $stripe->prices->create(self::AMOUNT + ['active' => false, 'product_data' => ['name' => self::NAME]])),
            'price with a new product without a name' => fn (StripeClient $stripe) => self::see(fn () => $stripe->prices->create(self::AMOUNT + ['product_data' => ['metadata' => ['a' => 'b']]])),
            'price without a currency' => fn (StripeClient $stripe) => self::see(fn () => $stripe->prices->create(['product' => self::product($stripe), 'unit_amount' => 1])),
            'price without an amount' => fn (StripeClient $stripe) => self::see(fn () => $stripe->prices->create(['product' => self::product($stripe), 'currency' => 'gbp'])),
            'change a price' => function (StripeClient $stripe) {
                $id = self::price($stripe, self::product($stripe), ['nickname' => 'Monthly', 'metadata' => ['a' => 'b']]);

                return [
                    'changed' => self::changedPrice($stripe, $id, ['active' => false, 'nickname' => '', 'metadata' => ['c' => 'd'], 'tax_behavior' => 'inclusive']),
                    'tax again' => self::changedPrice($stripe, $id, ['tax_behavior' => 'inclusive']),
                    'other tax' => self::changedPrice($stripe, $id, ['tax_behavior' => 'exclusive']),
                    'amount' => self::changedPrice($stripe, $id, ['unit_amount' => 1]),
                ];
            },
            'unknown price' => fn (StripeClient $stripe) => self::see(fn () => $stripe->prices->retrieve('price_doesNotExist')),
            'lookup keys' => function (StripeClient $stripe) {
                $product = self::product($stripe);
                $key = 'stripe-fake-'.bin2hex(random_bytes(8));
                $first = self::price($stripe, $product, ['lookup_key' => $key, 'active' => false]);
                $taken = self::see(fn () => $stripe->prices->create(self::AMOUNT + ['product' => $product, 'lookup_key' => $key]));
                $second = self::price($stripe, $product, ['lookup_key' => $key, 'transfer_lookup_key' => true]);

                return [
                    'taken' => $taken,
                    'moved' => [$stripe->prices->retrieve($first)->lookup_key, $stripe->prices->retrieve($second)->lookup_key === $key],
                    'found' => array_column($stripe->prices->all(['lookup_keys' => [$key]])->toArray()['data'], 'id') === [$second],
                    'removed' => $stripe->prices->update($second, ['lookup_key' => ''])->lookup_key,
                ];
            },

            'list prices' => function (StripeClient $stripe) {
                $product = self::product($stripe);
                $ids = [
                    self::price($stripe, $product),
                    self::price($stripe, $product, ['currency' => 'usd', 'active' => false]),
                    self::price($stripe, $product, ['recurring' => ['interval' => 'month']]),
                    self::price($stripe, $product, ['recurring' => ['interval' => 'year']]),
                ];
                $list = fn (array $params) => self::see(fn () => $stripe->prices->all($params + ['product' => $product]), $ids);

                return [
                    'all' => $list([]),
                    'first two' => $list(['limit' => 2]),
                    'after' => $list(['limit' => 2, 'starting_after' => $ids[2]]),
                    'before' => $list(['limit' => 1, 'ending_before' => $ids[0]]),
                    'limit 0' => $list(['limit' => 0]),
                    'limit as text' => $list(['limit' => 'x']),
                    'both cursors' => $list(['starting_after' => $ids[2], 'ending_before' => $ids[0]]),
                    'unknown cursor' => $list(['starting_after' => 'price_doesNotExist']),
                    'active' => $list(['active' => true]),
                    'archived' => $list(['active' => false]),
                    'currency' => $list(['currency' => 'usd']),
                    'one time' => $list(['type' => 'one_time']),
                    'yearly' => $list(['recurring' => ['interval' => 'year']]),
                    'unknown product' => self::see(fn () => $stripe->prices->all(['product' => 'prod_doesNotExist'])),
                    'unknown parameter' => $list(['colour' => 'red']),
                    'too many lookup keys' => $list(['lookup_keys' => array_map(fn (int $i): string => "stripe-fake-{$i}", range(1, 11))]),
                ];
            },
            'list products' => function (StripeClient $stripe) {
                $ids = [self::product($stripe), self::product($stripe, ['active' => false]), self::product($stripe), self::product($stripe)];
                $stripe->products->delete($ids[3]);
                // Stripe lists products by ID in no particular order, so only what is in the list is compared.
                $list = function (array $params) use ($stripe, $ids): array {
                    $seen = self::see(fn () => $stripe->products->all($params + ['ids' => $ids]), $ids);
                    if (isset($params['limit'])) {
                        $seen['data'] = count($seen['data']);
                    } elseif (isset($seen['data'])) {
                        sort($seen['data']);
                    }

                    return $seen;
                };

                return [
                    'by id' => $list([]),
                    'one' => $list(['limit' => 1]),
                    'active' => $list(['active' => true]),
                    'archived' => $list(['active' => false]),
                    'by id after another' => $list(['starting_after' => $ids[0]]),
                    'after a deleted one' => self::see(fn () => $stripe->products->all(['starting_after' => $ids[3]])),
                ];
            },
        ];

        foreach ([
            'an empty name' => ['name' => ''],
            'an empty description' => ['description' => ''],
            'a long descriptor' => ['statement_descriptor' => 'ABCDEFGHIJKLMNOPQRSTUVW'],
            'a descriptor with <' => ['statement_descriptor' => 'MUG < SHOP'],
            'a long unit label' => ['unit_label' => 'thirteenchars'],
            'nine images' => ['images' => array_fill(0, 9, 'https://example.com/a.png')],
            'a default price' => ['default_price' => 'price_x'],
            'an unknown parameter' => ['colour' => 'red'],
            'a default price without a currency' => ['default_price_data' => ['unit_amount' => 1]],
            'a default price without an amount' => ['default_price_data' => ['currency' => 'gbp']],
        ] as $what => $params) {
            $scenarios["product with {$what}"] = fn (StripeClient $stripe) => self::newProduct($stripe, $params);
        }

        foreach ([
            'one-time' => [],
            'monthly' => ['recurring' => ['interval' => 'month']],
            'every two weeks' => ['recurring' => ['interval' => 'week', 'interval_count' => 2, 'usage_type' => 'licensed']],
            'free' => ['unit_amount' => 0],
            'with a currency in capitals' => ['currency' => 'GBP'],
            'with an unknown interval' => ['recurring' => ['interval' => 'decade']],
            'without an interval' => ['recurring' => ['interval_count' => 1]],
            'with interval_count 0' => ['recurring' => ['interval' => 'month', 'interval_count' => 0]],
            'every four years' => ['recurring' => ['interval' => 'year', 'interval_count' => 4]],
            'every 37 months' => ['recurring' => ['interval' => 'month', 'interval_count' => 37]],
            'with a negative amount' => ['unit_amount' => -1],
            'with a decimal amount' => ['unit_amount' => '10.5'],
            'with two amounts' => ['unit_amount_decimal' => '1'],
            'with an empty nickname' => ['nickname' => ''],
            'with tax' => ['tax_behavior' => 'exclusive'],
            'with an unknown parameter' => ['colour' => 'red'],
        ] as $what => $params) {
            $scenarios["price {$what}"] = fn (StripeClient $stripe) => self::newPrice($stripe, self::product($stripe), $params);
        }
        foreach (['10.5', '10.00', '0.000000000001', '1.1234567890123', '-1', 'x'] as $decimal) {
            $scenarios["price with unit_amount_decimal {$decimal}"] = fn (StripeClient $stripe) => self::see(
                fn () => $stripe->prices->create(['product' => self::product($stripe), 'currency' => 'gbp', 'unit_amount_decimal' => $decimal]),
            );
        }

        return $scenarios;
    }

    /** @return array<string, callable(StripeClient): list<string>> */
    public static function events(): array
    {
        return [
            'create, change and delete a product' => function (StripeClient $stripe) {
                $id = self::product($stripe, ['metadata' => ['a' => 'b']]);
                $stripe->products->update($id, ['description' => 'x', 'metadata' => ['c' => 'd']]);
                $stripe->products->update($id, ['description' => 'x']);
                $stripe->products->delete($id);

                return [$id];
            },
            'create a product with a default price' => function (StripeClient $stripe) {
                $product = $stripe->products->create(['name' => self::NAME, 'default_price_data' => self::AMOUNT]);

                return [$product->id, (string) $product->default_price];
            },
            'create a price with a new product' => function (StripeClient $stripe) {
                $price = $stripe->prices->create(self::AMOUNT + ['product_data' => ['name' => self::NAME]]);

                return [$price->id, (string) $price->product];
            },
            'move a lookup key' => function (StripeClient $stripe) {
                $product = self::product($stripe);
                $key = 'stripe-fake-'.bin2hex(random_bytes(8));
                $first = self::price($stripe, $product, ['lookup_key' => $key]);
                $second = self::price($stripe, $product, ['lookup_key' => $key, 'transfer_lookup_key' => true]);
                $stripe->prices->update($second, ['active' => false]);

                return [$first, $second];
            },
        ];
    }

    /**
     * What a call gives, without what differs each time. A list becomes the positions of its items in $ids.
     *
     * @param  callable(): (Product|Price|Collection)  $call
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private static function see(callable $call, array $ids = []): array
    {
        return Scenarios::observe(function () use ($call, $ids): array {
            $result = $call();

            return $result instanceof Collection
                ? ['data' => array_map(fn (array $item): int|false => array_search($item['id'], $ids, true), $result->toArray()['data']), 'has_more' => $result->has_more, 'url' => $result->url]
                : Scenarios::shape($result, $result->object);
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function newProduct(StripeClient $stripe, array $extra = []): array
    {
        return self::see(fn () => $stripe->products->create($extra + ['name' => self::NAME]));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function newPrice(StripeClient $stripe, string $product, array $extra = []): array
    {
        return self::see(fn () => $stripe->prices->create($extra + ['product' => $product] + self::AMOUNT));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function changedProduct(StripeClient $stripe, string $id, array $params): array
    {
        return self::see(fn () => $stripe->products->update($id, $params));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function changedPrice(StripeClient $stripe, string $id, array $params): array
    {
        return self::see(fn () => $stripe->prices->update($id, $params));
    }

    /** @param  array<string, mixed>  $extra */
    private static function product(StripeClient $stripe, array $extra = []): string
    {
        return $stripe->products->create($extra + ['name' => self::NAME])->id;
    }

    /** @param  array<string, mixed>  $extra */
    private static function price(StripeClient $stripe, string $product, array $extra = []): string
    {
        return $stripe->prices->create($extra + ['product' => $product] + self::AMOUNT)->id;
    }
}
