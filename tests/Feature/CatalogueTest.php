<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\InvalidRequestException;
use Stripe\Price;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function product(array $extra = []): string
{
    return stripe()->products->create($extra + ['name' => 'Mug'])->id;
}

function price(array $extra = []): Price
{
    return stripe()->prices->create($extra + ['currency' => 'gbp', 'unit_amount' => 1500] + (isset($extra['product_data']) || isset($extra['product']) ? [] : ['product' => product()]));
}

/** @return list<int|null> The amounts of the prices that a list returns, in its order. */
function amounts(array $params): array
{
    return array_map(fn (Price $price): ?int => $price->unit_amount, stripe()->prices->all($params)->data);
}

// https://docs.stripe.com/api/products/create
it('creates, updates and finds a product', function () {
    $id = product(['description' => 'Blue', 'metadata' => ['a' => 'b', 'c' => 'd'], 'images' => ['https://shop.test/mug.png'], 'url' => 'https://shop.test', 'unit_label' => 'mug', 'shippable' => true, 'statement_descriptor' => 'SHOP MUG']);
    expect(stripe()->products->retrieve($id)->toArray())->toMatchArray([
        'name' => 'Mug', 'active' => true, 'description' => 'Blue', 'images' => ['https://shop.test/mug.png'], 'url' => 'https://shop.test',
        'unit_label' => 'mug', 'shippable' => true, 'statement_descriptor' => 'SHOP MUG', 'default_price' => null, 'metadata' => ['a' => 'b', 'c' => 'd'],
    ]);

    stripe()->products->update($id, ['name' => 'Cup', 'description' => '', 'active' => false, 'images' => '', 'unit_label' => '', 'metadata' => ['a' => '', 'e' => 'f']]);

    expect(stripe()->products->retrieve($id)->toArray())->toMatchArray([
        'name' => 'Cup', 'active' => false, 'description' => null, 'images' => [], 'unit_label' => null, 'metadata' => ['c' => 'd', 'e' => 'f'],
    ]);
});

it('takes an ID of your own', function () {
    expect(product(['id' => 'mug-blue']))->toBe('mug-blue')
        ->and(thrownBy(fn () => product(['id' => 'mug-blue']))->getStripeCode())->toBe('resource_already_exists');
});

// https://docs.stripe.com/api/prices/create
it('creates one-time and recurring prices', function () {
    $product = product();
    $once = price(['product' => $product, 'nickname' => 'Standard', 'metadata' => ['a' => 'b'], 'currency' => 'GBP']);
    $monthly = price(['product' => $product, 'unit_amount' => 900, 'recurring' => ['interval' => 'month'], 'tax_behavior' => 'inclusive']);

    expect($once->toArray())->toMatchArray([
        'type' => 'one_time', 'recurring' => null, 'unit_amount' => 1500, 'unit_amount_decimal' => '1500', 'currency' => 'gbp', 'active' => true,
        'billing_scheme' => 'per_unit', 'nickname' => 'Standard', 'product' => $product, 'tax_behavior' => 'unspecified', 'metadata' => ['a' => 'b'],
    ])
        ->and($monthly->type)->toBe('recurring')
        ->and($monthly->recurring->toArray())->toMatchArray(['interval' => 'month', 'interval_count' => 1, 'usage_type' => 'licensed'])
        ->and($monthly->tax_behavior)->toBe('inclusive')
        ->and(stripe()->prices->retrieve($monthly->id)->toArray())->toBe($monthly->toArray())
        ->and(stripe()->products->retrieve($product)->default_price)->toBeNull();
});

it('takes amounts with fractions of the smallest unit', function (string $given, ?int $amount, string $decimal) {
    $price = stripe()->prices->create(['product' => product(), 'currency' => 'gbp', 'unit_amount_decimal' => $given]);

    expect($price->unit_amount)->toBe($amount)->and($price->unit_amount_decimal)->toBe($decimal);
})->with([['10.5', null, '10.5'], ['10.50', null, '10.5'], ['10.00', 10, '10'], ['100', 100, '100'], ['0', 0, '0']]);

it('allows a price of nothing', function () {
    expect(price(['unit_amount' => 0])->unit_amount)->toBe(0);
});

// Checked in Stripe test mode on 2026-12-28.
it('makes a product and its price in one request, either way round', function () {
    $price = price(['product_data' => ['name' => 'Plan', 'metadata' => ['x' => 'y']]]);
    $product = stripe()->products->retrieve($price->product);
    expect($product->name)->toBe('Plan')->and($product->default_price)->toBe($price->id)->and($product->metadata->toArray())->toBe(['x' => 'y']);

    $product = stripe()->products->create(['name' => 'Plan', 'default_price_data' => ['currency' => 'gbp', 'unit_amount' => 900, 'recurring' => ['interval' => 'year']]]);
    $price = stripe()->prices->retrieve($product->default_price);
    expect($price->unit_amount)->toBe(900)->and($price->product)->toBe($product->id)->and($price->recurring->interval)->toBe('year');
});

// https://docs.stripe.com/api/prices/update The amount of a price never changes.
it('updates what may change about a price', function () {
    $id = price(['nickname' => 'Old', 'lookup_key' => 'old', 'metadata' => ['a' => 'b']])->id;

    expect(stripe()->prices->update($id, ['nickname' => 'Gold', 'active' => false, 'lookup_key' => 'gold', 'tax_behavior' => 'exclusive', 'metadata' => ['c' => 'd']])->toArray())
        ->toMatchArray(['nickname' => 'Gold', 'active' => false, 'lookup_key' => 'gold', 'tax_behavior' => 'exclusive', 'metadata' => ['a' => 'b', 'c' => 'd']])
        ->and(stripe()->prices->update($id, ['nickname' => '', 'lookup_key' => ''])->toArray())->toMatchArray(['nickname' => null, 'lookup_key' => null])
        ->and(thrownBy(fn () => stripe()->prices->update($id, ['unit_amount' => 5]))->getStripeCode())->toBe('parameter_unknown')
        ->and(stripe()->prices->retrieve($id)->unit_amount)->toBe(1500);
});

// https://docs.stripe.com/products-prices/manage-prices#lookup-keys
it('finds a price by its lookup key, which only one price can have', function () {
    $old = price(['lookup_key' => 'standard'])->id;
    price();
    expect(array_column(stripe()->prices->all(['lookup_keys' => ['standard', 'other']])->toArray()['data'], 'id'))->toBe([$old])
        ->and(thrownBy(fn () => price(['lookup_key' => 'standard']))->getError()->param)->toBe('lookup_key');

    $new = price(['lookup_key' => 'standard', 'transfer_lookup_key' => true])->id;

    expect(array_column(stripe()->prices->all(['lookup_keys' => ['standard']])->toArray()['data'], 'id'))->toBe([$new])
        ->and(stripe()->prices->retrieve($old)->lookup_key)->toBeNull()
        ->and(stripe()->prices->update($new, ['lookup_key' => 'standard'])->lookup_key)->toBe('standard')
        ->and(stripe()->prices->update($old, ['lookup_key' => 'standard', 'transfer_lookup_key' => true])->lookup_key)->toBe('standard')
        ->and(stripe()->prices->retrieve($new)->lookup_key)->toBeNull();
});

it('chooses and removes the default price of a product', function () {
    $product = product();
    $price = price(['product' => $product])->id;

    expect(stripe()->products->update($product, ['default_price' => $price])->default_price)->toBe($price)
        ->and(thrownBy(fn () => stripe()->prices->update($price, ['active' => false])))->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->prices->retrieve($price)->active)->toBeTrue()
        ->and(stripe()->products->update($product, ['default_price' => ''])->default_price)->toBeNull()
        ->and(stripe()->prices->update($price, ['active' => false])->active)->toBeFalse()
        ->and(thrownBy(fn () => stripe()->products->update($product, ['name' => 'Changed', 'default_price' => $price])))->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->products->retrieve($product)->name)->toBe('Mug');
});

// https://docs.stripe.com/api/products/delete "Deleting a product is only possible if it has no prices associated with it."
it('deletes a product only when it has no prices', function () {
    $product = product();
    expect(stripe()->products->delete($product)->toArray())->toBe(['id' => $product, 'object' => 'product', 'deleted' => true]);

    foreach ([
        fn () => stripe()->products->retrieve($product),
        fn () => stripe()->products->update($product, ['name' => 'x']),
        fn () => stripe()->products->delete($product),
        fn () => price(['product' => $product]),
    ] as $call) {
        expect(thrownBy($call)->getStripeCode())->toBe('resource_missing');
    }

    $priced = price(['active' => false])->product;
    expect(thrownBy(fn () => stripe()->products->delete($priced))->getHttpStatus())->toBe(400)
        ->and(stripe()->products->retrieve($priced)->id)->toBe($priced);
});

// The codes and params come from Stripe test mode, checked on 2026-12-28.
it('refuses what Stripe refuses', function (Closure $call, int $status, ?string $code, ?string $param) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->param])->toBe([$status, $code, $param]);
})->with([
    'product without a name' => [fn () => stripe()->products->create(), 400, 'parameter_missing', 'name'],
    'product with an empty name' => [fn () => stripe()->products->create(['name' => '']), 400, 'parameter_invalid_empty', 'name'],
    'product with an empty description' => [fn () => product(['description' => '']), 400, 'parameter_invalid_empty', 'description'],
    'product renamed to nothing' => [fn () => stripe()->products->update(product(), ['name' => '']), 400, 'parameter_invalid_empty', 'name'],
    'unknown product' => [fn () => stripe()->products->retrieve('prod_nope'), 404, 'resource_missing', 'id'],
    'long statement descriptor' => [fn () => product(['statement_descriptor' => str_repeat('A', 23)]), 400, null, 'statement_descriptor'],
    'statement descriptor with <' => [fn () => product(['statement_descriptor' => 'A <B>']), 400, null, 'statement_descriptor'],
    'long unit label' => [fn () => product(['unit_label' => str_repeat('a', 13)]), 400, null, 'unit_label'],
    'nine images' => [fn () => product(['images' => array_fill(0, 9, 'https://shop.test/a.png')]), 400, null, 'images'],
    'default_price when creating' => [fn () => product(['default_price' => 'price_1']), 400, 'parameter_unknown', 'default_price'],
    'unknown default price' => [fn () => stripe()->products->update(product(), ['default_price' => 'price_nope']), 400, 'resource_missing', 'default_price'],
    'default price of another product' => [fn () => stripe()->products->update(product(), ['default_price' => price()->id]), 400, null, null],
    'default price without a currency' => [fn () => product(['default_price_data' => ['unit_amount' => 1]]), 400, 'parameter_missing', 'default_price_data[currency]'],
    'default price without an amount' => [fn () => product(['default_price_data' => ['currency' => 'gbp']]), 400, null, null],
    'unknown price' => [fn () => stripe()->prices->retrieve('price_nope'), 404, 'resource_missing', 'price'],
    'price without a currency' => [fn () => stripe()->prices->create(['product' => product(), 'unit_amount' => 1]), 400, 'parameter_missing', 'currency'],
    'price without an amount' => [fn () => stripe()->prices->create(['product' => product(), 'currency' => 'gbp']), 400, null, null],
    'price without a product' => [fn () => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1]), 400, null, null],
    'price with two products' => [fn () => price(['product' => product(), 'product_data' => ['name' => 'x']]), 400, null, 'product'],
    'price of an unknown product' => [fn () => price(['product' => 'prod_nope']), 400, 'resource_missing', 'product'],
    'price of a product without a name' => [fn () => price(['product_data' => ['active' => 'true']]), 400, 'parameter_missing', 'product_data[name]'],
    'archived price of a new product' => [fn () => price(['active' => false, 'product_data' => ['name' => 'x']]), 400, null, null],
    'price with two amounts' => [fn () => price(['unit_amount_decimal' => '1500']), 400, null, 'unit_amount'],
    'negative price' => [fn () => price(['unit_amount' => -5]), 400, null, 'unit_amount'],
    'price with decimals' => [fn () => price(['unit_amount' => 10.5]), 400, 'parameter_invalid_integer', 'unit_amount'],
    'negative decimal price' => [fn () => stripe()->prices->create(['product' => product(), 'currency' => 'gbp', 'unit_amount_decimal' => '-1']), 400, null, 'unit_amount_decimal'],
    'decimal price in words' => [fn () => stripe()->prices->create(['product' => product(), 'currency' => 'gbp', 'unit_amount_decimal' => 'ten']), 400, null, 'unit_amount_decimal'],
    'decimal price with 13 places' => [fn () => stripe()->prices->create(['product' => product(), 'currency' => 'gbp', 'unit_amount_decimal' => '0.1234567890123']), 400, null, 'unit_amount_decimal'],
    'recurring without an interval' => [fn () => price(['recurring' => ['interval_count' => 2]]), 400, 'parameter_missing', 'recurring[interval]'],
    'unknown interval' => [fn () => price(['recurring' => ['interval' => 'fortnight']]), 400, null, 'recurring[interval]'],
    'interval count of zero' => [fn () => price(['recurring' => ['interval' => 'month', 'interval_count' => 0]]), 400, 'parameter_invalid_integer', 'recurring[interval_count]'],
    'every four years' => [fn () => price(['recurring' => ['interval' => 'year', 'interval_count' => 4]]), 400, null, 'recurring[interval_count]'],
    'every 37 months' => [fn () => price(['recurring' => ['interval' => 'month', 'interval_count' => 37]]), 400, null, 'recurring[interval_count]'],
    'every 157 weeks' => [fn () => price(['recurring' => ['interval' => 'week', 'interval_count' => 157]]), 400, null, 'recurring[interval_count]'],
    'every 1096 days' => [fn () => price(['recurring' => ['interval' => 'day', 'interval_count' => 1096]]), 400, null, 'recurring[interval_count]'],
    'tax behaviour changed twice' => [fn () => stripe()->prices->update(price(['tax_behavior' => 'inclusive'])->id, ['tax_behavior' => 'exclusive']), 400, null, null],
    'prices of an unknown product' => [fn () => stripe()->prices->all(['product' => 'prod_nope']), 400, 'resource_missing', 'product'],
    'list after an unknown price' => [fn () => stripe()->prices->all(['starting_after' => 'price_nope']), 400, 'resource_missing', 'starting_after'],
    'list from both ends' => [fn () => stripe()->prices->all(['starting_after' => 'price_1', 'ending_before' => 'price_2']), 400, null, null],
    'list with a limit in words' => [fn () => stripe()->prices->all(['limit' => 'ten']), 400, 'parameter_invalid_integer', 'limit'],
    'list with an unknown parameter' => [fn () => stripe()->prices->all(['prodct' => 'x']), 400, 'parameter_unknown', 'prodct'],
    'list with eleven lookup keys' => [fn () => stripe()->prices->all(['lookup_keys' => range(1, 11)]), 400, null, 'lookup_keys'],
    'products by ID, after another' => [fn () => stripe()->products->all(['ids' => ['prod_1'], 'starting_after' => 'prod_1']), 400, null, 'ids'],
]);

it('stops the test instead of ignoring what it does not model', function (Closure $call, string $named) {
    expect(thrownBy($call))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(thrownBy($call)->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'tiers' => [fn () => price(['tiers' => [['up_to' => 'inf', 'unit_amount' => 1]]]), 'the tiers parameter'],
    'tax code' => [fn () => product(['tax_code' => 'txcd_1']), 'the tax_code parameter'],
    'metered use' => [fn () => price(['recurring' => ['interval' => 'month', 'usage_type' => 'metered']]), 'recurring[usage_type]=metered'],
    'unknown part of recurring' => [fn () => price(['recurring' => ['interval' => 'month', 'meter' => 'mtr_1']]), 'recurring[meter]'],
    'part of a new product' => [fn () => price(['product_data' => ['name' => 'x', 'tax_code' => 'txcd_1']]), 'product_data[tax_code]'],
    'list by date' => [fn () => stripe()->prices->all(['created' => ['gte' => 1]]), 'the created parameter'],
    'search' => [fn () => stripe()->products->search(['query' => 'x']), '/v1/products/search'],
]);

// https://docs.stripe.com/api/prices/list "sorted by creation date, with the most recently created prices appearing first"
it('lists prices, newest first, and filters them', function () {
    $product = product();
    [$first, , $last] = array_map(fn (int $amount) => price(
        ['product' => $product, 'unit_amount' => $amount, 'active' => $amount !== 2] + ($amount === 3 ? ['recurring' => ['interval' => 'month']] : []),
    )->id, [1, 2, 3]);
    price(['unit_amount' => 4]);
    $of = ['product' => $product];

    expect(amounts([]))->toBe([4, 3, 2, 1])
        ->and(amounts($of))->toBe([3, 2, 1])
        ->and(amounts($of + ['active' => true]))->toBe([3, 1])
        ->and(amounts($of + ['active' => false]))->toBe([2])
        ->and(amounts($of + ['type' => 'recurring']))->toBe([3])
        ->and(amounts($of + ['type' => 'one_time']))->toBe([2, 1])
        ->and(amounts($of + ['recurring' => ['interval' => 'month']]))->toBe([3])
        ->and(amounts($of + ['recurring' => ['interval' => 'year']]))->toBe([])
        ->and(amounts($of + ['currency' => 'usd']))->toBe([])
        ->and(amounts($of + ['limit' => 2]))->toBe([3, 2])
        ->and(amounts($of + ['limit' => 0]))->toBe([3])
        ->and(amounts($of + ['starting_after' => $last]))->toBe([2, 1])
        ->and(amounts($of + ['ending_before' => $first, 'limit' => 1]))->toBe([2])
        ->and(stripe()->prices->all($of + ['limit' => 2])->has_more)->toBeTrue()
        ->and(stripe()->prices->all($of + ['limit' => 3])->has_more)->toBeFalse()
        ->and(stripe()->prices->all($of + ['ending_before' => $first, 'limit' => 1])->has_more)->toBeTrue()
        ->and(stripe()->prices->all($of)->url)->toBe('/v1/prices');
});

// https://docs.stripe.com/api/pagination/auto
it('gives ten at a time, and stripe-php can fetch the rest', function () {
    $product = product();
    foreach (range(1, 23) as $amount) {
        price(['product' => $product, 'unit_amount' => $amount]);
    }
    $page = stripe()->prices->all(['product' => $product]);

    expect($page->data)->toHaveCount(10)
        ->and($page->has_more)->toBeTrue()
        ->and(array_map(fn (Price $price) => $price->unit_amount, iterator_to_array($page->autoPagingIterator(), false)))->toBe(range(23, 1))
        ->and(stripe()->prices->all(['limit' => 100])->data)->toHaveCount(23)
        ->and(stripe()->prices->all(['limit' => 1000])->data)->toHaveCount(23);
});

it('lists products, by ID or by whether they are active', function () {
    [$mug, $cup, $gone] = [product(), product(['name' => 'Cup', 'active' => false]), product()];
    stripe()->products->delete($gone);
    $ids = fn (array $params) => array_column(stripe()->products->all($params)->toArray()['data'], 'id');

    expect($ids([]))->toBe([$cup, $mug])
        ->and($ids(['active' => true]))->toBe([$mug])
        ->and($ids(['ids' => [$mug, $gone, 'prod_nope']]))->toBe([$mug])
        ->and($ids(['ids' => [$mug, $cup], 'active' => false]))->toBe([$cup]);
});

// Checked in Stripe test mode on 2026-12-28.
it('sends the events of products and prices', function () {
    $product = stripe()->products->create(['name' => 'Mug', 'default_price_data' => ['currency' => 'gbp', 'unit_amount' => 1]]);
    stripe()->products->update($product->id, ['name' => 'Cup']);
    stripe()->products->update($product->id, ['name' => 'Cup']);
    stripe()->prices->update($product->default_price, ['nickname' => 'n']);
    price(['product' => $product->id, 'lookup_key' => 'k']);
    price(['product_data' => ['name' => 'x'], 'lookup_key' => 'k', 'transfer_lookup_key' => true]);
    stripe()->products->delete(product());

    expect(array_map(fn ($event) => $event->type, $this->fake->events()))->toBe([
        'price.created', 'product.created', 'product.updated', 'price.updated', 'price.created',
        'product.created', 'price.updated', 'price.created', 'product.created', 'product.deleted',
    ]);

    $data = fn (string $type) => json_decode($this->fake->lastEvent($type)->payload, true)['data'];
    expect($data('product.updated')['previous_attributes']['name'])->toBe('Mug')
        ->and($data('price.updated')['previous_attributes'])->toBe(['lookup_key' => 'k'])
        ->and($data('product.deleted')['object']['active'])->toBeFalse();
});

it('clears the description of a product with an empty value', function () {
    $id = stripe()->products->create(['name' => 'Mug', 'description' => 'Blue'])->id;

    expect(stripe()->products->update($id, ['description' => ''])->description)->toBeNull();
});

it('keeps the products and prices of each account apart', function () {
    $account = ['stripe_account' => 'acct_1'];
    $theirs = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'lookup_key' => 'k', 'product_data' => ['name' => 'Theirs']], $account);

    expect(stripe()->products->all()->data)->toBe([])
        ->and(stripe()->prices->all()->data)->toBe([])
        ->and(price(['lookup_key' => 'k'])->lookup_key)->toBe('k')
        ->and(stripe()->products->all([], $account)->data)->toHaveCount(1)
        ->and(stripe()->prices->all([], $account)->data)->toHaveCount(1)
        ->and(thrownBy(fn () => stripe()->prices->retrieve($theirs->id))->getHttpStatus())->toBe(404)
        ->and(thrownBy(fn () => stripe()->products->retrieve($theirs->product))->getHttpStatus())->toBe(404);
});
