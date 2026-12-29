<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The product endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final readonly class Products implements Endpoints
{
    private const CREATE = 'POST /v1/products';

    private const UPDATE = 'POST /v1/products/{id}';

    private const LIST = 'GET /v1/products';

    private const MODELLED = ['active', 'description', 'images', 'metadata', 'name', 'shippable', 'statement_descriptor', 'tax_code', 'unit_label', 'url'];

    /** @link https://docs.stripe.com/api/products/create "Up to 8 images" */
    private const MOST_IMAGES = 8;

    public function __construct(private Catalogue $catalogue, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/products' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'POST /v1/products' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/products/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/products/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'DELETE /v1/products/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->delete($request, $id),
        ];
    }

    /** @link https://docs.stripe.com/api/products/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [...self::MODELLED, 'default_price_data', 'id']);
        $account = $request->account();
        $id = $params->string('id');
        if ($id === '' || ($id !== null && $this->catalogue->wasDeleted($id, $account))) {
            throw $params->unsupported($id === '' ? 'an empty id' : 'the id of a product that was deleted');
        }
        if ($id !== null && $this->catalogue->product($id, $account) !== null) {
            throw StripeError::productExists();
        }
        foreach (['statement_descriptor', 'unit_label', 'url'] as $name) {
            if ($params->isEmpty($name)) {
                throw $params->unsupported("an empty {$name}");
            }
        }
        $params->notEmpty('description');
        $product = new Product($id ?? Id::make('prod'), $params->notEmpty('name') ?? $params->required('name'), $account);
        $this->change($product, $params);

        if ($params->has('default_price_data')) {
            $price = $this->catalogue->newPrice($params->nested('default_price_data', Catalogue::PRICE_DATA), $product->id, $account);
            $product->defaultPrice = $price->id;
            $this->catalogue->add($price);
            $this->events->record('price.created', $price);
        }
        $this->catalogue->add($product);
        $this->events->record('product.created', $product);

        return new Response(200, $product->toArray($version));
    }

    /** @link https://docs.stripe.com/api/products/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/products/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [...self::MODELLED, 'default_price']);
        $product = $this->find($id, $request);
        if ($params->isEmpty('statement_descriptor')) {
            throw $params->unsupported('an empty statement_descriptor');
        }
        $defaultPrice = $this->defaultPrice($product, $params);

        $before = clone $product;
        $this->change($product, $params);
        $product->defaultPrice = $defaultPrice;
        if ($product != $before) {
            $product->updated = Clock::now();
        }
        $this->events->changed('product.updated', $before, $product);

        return new Response(200, $product->toArray($version));
    }

    /** @link https://docs.stripe.com/api/products/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'active', 'ids']);
        $ids = $params->has('ids') ? $params->strings('ids') : null;
        foreach (['starting_after', 'ending_before'] as $name) {
            if ($ids !== null && $params->has($name)) {
                throw StripeError::refusedValue("A list takes ids or {$name}, not both.", 'ids');
            }
        }
        $active = $params->has('active') ? $params->boolean('active') : null;

        return Page::of(
            $this->catalogue->products($request->account()),
            fn (Product $product): bool => ($active ?? $product->isActive) === $product->isActive && ($ids === null || in_array($product->id, $ids, true)),
            $params,
            $request->path,
            StripeError::noSuchProduct(...),
            $version,
        );
    }

    /** @link https://docs.stripe.com/api/products/delete "Deleting a product is only possible if it has no prices associated with it." */
    public function delete(RecordedRequest $request, string $id): Response
    {
        Parameters::refuseAll($request);
        $product = $this->find($id, $request);
        foreach ($this->catalogue->prices($product->account) as $price) {
            if ($price->product === $product->id) {
                throw StripeError::catalogueRule('This product cannot be deleted because it has prices. Set active to false instead.');
            }
        }
        $product->isActive = false; // Checked in the event of Stripe test mode on 2026-12-28.
        $this->catalogue->delete($product);
        $this->events->record('product.deleted', $product);

        return new Response(200, ['id' => $product->id, 'object' => 'product', 'deleted' => true]);
    }

    /** Everything is read before anything changes, so that a refused update leaves the product as it was. */
    private function change(Product $product, Parameters $params): void
    {
        $name = $params->notEmpty('name') ?? $product->name;
        $description = $params->string('description') ?? $product->description;
        $url = $params->string('url') ?? $product->url;
        $unitLabel = $this->unitLabel($params) ?? $product->unitLabel;
        $descriptor = $this->statementDescriptor($params) ?? $product->statementDescriptor;
        $images = match (true) {
            $params->isEmpty('images') => [],
            $params->has('images') => $params->strings('images'),
            default => $product->images,
        };
        if (count($images) > self::MOST_IMAGES) {
            throw StripeError::refusedValue('A product can have at most '.self::MOST_IMAGES.' images.', 'images');
        }
        $active = $params->has('active') ? $params->boolean('active') : $product->isActive;
        $shippable = $params->has('shippable') ? $params->boolean('shippable') : $product->isShippable;
        $metadata = $params->metadata();
        $taxCode = $params->has('tax_code') ? ($params->isEmpty('tax_code') ? null : TaxCodes::ensure((string) $params->string('tax_code'))) : $product->taxCode;

        $product->taxCode = $taxCode;
        $product->name = $name;
        $product->description = $description === '' ? null : $description;
        $product->url = $url; // Stripe test mode keeps an empty one as it is, checked on 2026-12-28.
        $product->unitLabel = $unitLabel === '' ? null : $unitLabel;
        $product->statementDescriptor = $descriptor;
        $product->images = $images;
        $product->isActive = $active;
        $product->isShippable = $shippable;
        $product->metadata = Metadata::merge($product->metadata, $metadata);
    }

    private function unitLabel(Parameters $params): ?string
    {
        $label = $params->string('unit_label');

        return $label !== null && mb_strlen($label) > 12 ? throw StripeError::refusedValue('unit_label takes at most 12 characters.', $params->name('unit_label')) : $label;
    }

    /** @link https://docs.stripe.com/api/products/create#create_product-statement_descriptor */
    private function statementDescriptor(Parameters $params): ?string
    {
        $descriptor = $params->string('statement_descriptor');
        if ($descriptor === null) {
            return null;
        }
        if (mb_strlen($descriptor) > 22 || preg_match('/[<>]/', $descriptor) === 1) {
            throw StripeError::refusedValue('statement_descriptor takes at most 22 characters, without < or >.', $params->name('statement_descriptor'));
        }
        if (preg_match('/^(?=.*[A-Za-z])[\x20-\x7E]+$/', $descriptor) !== 1 || preg_match('/[\\\\"\'*]/', $descriptor) === 1) {
            throw $params->unsupported("the statement_descriptor '{$descriptor}'");
        }

        return $descriptor;
    }

    /** @link https://docs.stripe.com/api/products/update#update_product-default_price */
    private function defaultPrice(Product $product, Parameters $params): ?string
    {
        $id = $params->string('default_price');
        if ($id === null || $id === '') {
            return $id === null ? $product->defaultPrice : null;
        }
        $price = $this->catalogue->price($id, $product->account) ?? throw StripeError::noSuchPrice($id, 'default_price');
        if ($price->product !== $product->id) {
            throw StripeError::catalogueRule("The price {$id} belongs to another product.");
        }
        if (! $price->isActive) {
            throw StripeError::catalogueRule("The price {$id} is archived. Set its active to true first.");
        }

        return $id;
    }

    private function find(string $id, RecordedRequest $request): Product
    {
        return $this->catalogue->product($id, $request->account()) ?? throw StripeError::noSuchProduct($id);
    }
}
