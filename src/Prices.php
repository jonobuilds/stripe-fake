<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The price endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final readonly class Prices implements Endpoints
{
    private const CREATE = 'POST /v1/prices';

    private const UPDATE = 'POST /v1/prices/{price}';

    private const LIST = 'GET /v1/prices';

    /** @link https://docs.stripe.com/api/prices/list#list_prices-lookup_keys "up to 10" */
    private const MOST_LOOKUP_KEYS = 10;

    public function __construct(private Catalogue $catalogue, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/prices' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'POST /v1/prices' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/prices/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/prices/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/prices/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [
            ...Catalogue::PRICE_DATA, 'active', 'billing_scheme', 'lookup_key', 'metadata', 'nickname', 'product', 'product_data', 'tiers', 'tiers_mode', 'transfer_lookup_key', 'transform_quantity',
        ]);
        $new = $this->newProduct($params, $request);
        $product = $new ?? $this->product($params->required('product'), $request->account());

        $price = $this->catalogue->newPrice($params, $product->id, $request->account());
        $price->isActive = $params->has('active') ? $params->boolean('active') : true;
        $price->nickname = $params->string('nickname');
        $price->metadata = Metadata::merge([], $params->map('metadata'));
        if ($new !== null && ! $price->isActive) {
            throw StripeError::catalogueRule('A price that is archived cannot be the default price of its new product.');
        }
        $lookupKey = $params->string('lookup_key');
        $previous = $this->holder($lookupKey, $price, $params);

        if ($new !== null) {
            $this->catalogue->add($new);
            $this->events->record('product.created', $new);
            $new->defaultPrice = $price->id; // No event tells of this. Checked in Stripe test mode on 2026-12-28.
        }
        $this->release($previous);
        $price->lookupKey = $lookupKey === '' ? null : $lookupKey;
        $this->catalogue->add($price);
        $this->events->record('price.created', $price);

        return new Response(200, $price->toArray($version));
    }

    /** @link https://docs.stripe.com/api/prices/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/prices/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, ['active', 'currency_options', 'lookup_key', 'metadata', 'nickname', 'tax_behavior', 'transfer_lookup_key']);
        $price = $this->find($id, $request);

        $active = $params->has('active') ? $params->boolean('active') : $price->isActive;
        if (! $active && $this->catalogue->product($price->product, $price->account)?->defaultPrice === $price->id) {
            throw StripeError::catalogueRule('This price cannot be archived because it is the default price of its product.');
        }
        $taxBehaviour = $params->oneOf('tax_behavior', ['exclusive', 'inclusive', 'unspecified']) ?? $price->taxBehaviour;
        // "Once specified as either inclusive or exclusive, it cannot be changed."
        if ($price->taxBehaviour !== 'unspecified' && $taxBehaviour !== $price->taxBehaviour) {
            throw StripeError::catalogueRule('The tax_behavior of a price cannot change once it is set.');
        }
        $nickname = $params->string('nickname') ?? $price->nickname;
        $metadata = $params->metadata();
        $lookupKey = $params->string('lookup_key') ?? $price->lookupKey;
        $this->release($this->holder($lookupKey, $price, $params));

        $before = clone $price;
        $this->catalogue->readOptions($price, $params);
        $price->isActive = $active;
        $price->taxBehaviour = $taxBehaviour;
        $price->nickname = $nickname === '' ? null : $nickname;
        $price->lookupKey = $lookupKey === '' ? null : $lookupKey;
        $price->metadata = Metadata::merge($price->metadata, $metadata);
        $this->events->changed('price.updated', $before, $price);

        return new Response(200, $price->toArray($version));
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @param  list<string>  $values
     */
    private static function among(Parameters $params, string $name, array $values): ?string
    {
        $value = $params->string($name);

        return $value === null || in_array($value, $values, true) ? $value : throw StripeError::refusedValue("{$params->name($name)} is one of ".implode(', ', $values).'.', $params->name($name));
    }

    /** @link https://docs.stripe.com/api/prices/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'active', 'created', 'currency', 'lookup_keys', 'product', 'recurring', 'type']);
        $lookupKeys = $params->has('lookup_keys') ? $params->strings('lookup_keys') : null;
        if ($lookupKeys !== null && count($lookupKeys) > self::MOST_LOOKUP_KEYS) {
            throw StripeError::refusedValue('A list takes at most '.self::MOST_LOOKUP_KEYS.' lookup_keys.', 'lookup_keys');
        }
        $product = $params->string('product');
        if ($product !== null) {
            $this->product($product, $request->account());
        }
        $active = $params->has('active') ? $params->boolean('active') : null;
        $currency = $params->string('currency');
        $type = $params->oneOf('type', ['one_time', 'recurring']);
        $created = Lists::range($params, 'created');
        $recurring = $params->nested('recurring', null);
        $recurring->ensureOnly(['interval', 'meter', 'usage_type']);
        $interval = self::among($recurring, 'interval', ['day', 'month', 'week', 'year']);
        $usage = self::among($recurring, 'usage_type', ['licensed', 'metered']);
        $meter = $recurring->notEmpty('meter');
        if ($meter !== null && ! $this->catalogue->hasMeter($meter, $request->account())) {
            throw StripeError::noSuch(404, 'meter', $meter, 'recurring[meter]');
        }

        return Page::of(
            $this->catalogue->prices($request->account()),
            fn (Price $price): bool => ($active ?? $price->isActive) === $price->isActive
                && ($product ?? $price->product) === $price->product
                && ($currency === null || $price->in($currency) !== null) // Also as an option. Checked in Stripe test mode on 2026-12-29.
                && ($type ?? $price->type()) === $price->type()
                && ($interval === null || $interval === ($price->recurring['interval'] ?? null))
                && ($usage === null || ($price->recurring !== null && $price->usageType === $usage))
                && ($meter === null || $price->meter === $meter)
                && Lists::isWithin($created, $price->created)
                && ($lookupKeys === null || in_array($price->lookupKey, $lookupKeys, true)),
            $params,
            $request->path,
            StripeError::noSuchPrice(...),
            $version,
        );
    }

    /** @link https://docs.stripe.com/api/prices/create#create_price-product_data */
    private function newProduct(Parameters $params, RecordedRequest $request): ?Product
    {
        if ($params->has('product') === $params->has('product_data')) {
            throw $params->has('product')
                ? StripeError::refusedValue('A price takes product or product_data, not both.', 'product')
                : StripeError::refusedValue('A price needs a product or product_data.');
        }
        if (! $params->has('product_data')) {
            return null;
        }
        $data = $params->nested('product_data', ['active', 'metadata', 'name', 'tax_code']);
        $product = new Product(Id::make('prod'), $data->notEmpty('name') ?? $data->required('name'), $request->account());
        $product->isActive = $data->has('active') ? $data->boolean('active') : true;
        $product->metadata = Metadata::merge([], $data->map('metadata'));
        $product->taxCode = $data->notEmpty('tax_code') === null ? null : TaxCodes::ensure((string) $data->notEmpty('tax_code'));

        return $product;
    }

    /**
     * The other price that has a lookup key now, when the request may take it over.
     *
     * @link https://docs.stripe.com/products-prices/manage-prices#lookup-keys
     */
    private function holder(?string $lookupKey, Price $price, Parameters $params): ?Price
    {
        if ($lookupKey === null || $lookupKey === '') {
            return null;
        }
        foreach ($this->catalogue->prices($price->account) as $other) {
            if ($other !== $price && $other->lookupKey === $lookupKey) {
                return $params->boolean('transfer_lookup_key')
                    ? $other
                    : throw StripeError::catalogueRule("The price {$other->id} already uses this lookup_key. Send transfer_lookup_key=true to take it over.", 'lookup_key');
            }
        }

        return null;
    }

    private function release(?Price $previous): void
    {
        if ($previous !== null) {
            $before = clone $previous;
            $previous->lookupKey = null;
            $this->events->changed('price.updated', $before, $previous);
        }
    }

    private function product(string $id, ?string $account): Product
    {
        return $this->catalogue->product($id, $account) ?? throw StripeError::noSuchProduct($id, 'product');
    }

    private function find(string $id, RecordedRequest $request): Price
    {
        return $this->catalogue->price($id, $request->account()) ?? throw StripeError::noSuchPrice($id);
    }
}
