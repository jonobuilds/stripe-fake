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

    private const MODELLED = ['active', 'description', 'features', 'images', 'marketing_features', 'metadata', 'name', 'package_dimensions', 'shippable', 'statement_descriptor', 'tax_code', 'tax_details', 'unit_label', 'url'];

    /** @link https://docs.stripe.com/api/products/create "Up to 8 images" */
    private const MOST_IMAGES = 8;

    /** @link https://docs.stripe.com/api/products/create#create_product-marketing_features "up to 15 marketing features" */
    private const MOST_FEATURES = 15;

    private const LONGEST_FEATURE = 80;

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
        $product = $this->make($params, $account);

        if ($params->has('default_price_data')) {
            $data = $params->nested('default_price_data', [...Catalogue::PRICE_DATA, 'metadata']);
            $price = $this->catalogue->newPrice($data, $product->id, $account);
            $price->metadata = $data->isEmpty('metadata') ? throw StripeError::emptyParameter($data->name('metadata')) : Metadata::merge([], $data->map('metadata'));
            $product->defaultPrice = $price->id;
            $this->catalogue->add($price);
            $this->events->record('price.created', $price);
        }
        $this->add($product);

        return new Response(200, $product->toArray($version));
    }

    /** @link https://docs.stripe.com/api/products/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /**
     * A new product that is not saved yet, also when a request for a price or a line describes it. Checked in Stripe test mode on 2026-12-31.
     *
     * @param  Parameters  $data  With parameters of a product only.
     */
    public function make(Parameters $data, ?string $account): Product
    {
        $id = $data->notEmpty('id');
        if ($id !== null && $this->catalogue->product($id, $account) !== null) {
            throw StripeError::productExists();
        }
        foreach (['description', 'unit_label', 'url'] as $name) {
            $data->notEmpty($name);
        }
        $product = new Product($id ?? Id::make('prod'), $data->notEmpty('name') ?? $data->required('name'), $account);
        $this->change($product, $data);

        return $product;
    }

    public function add(Product $product): void
    {
        $this->catalogue->forgetDeleted($product->id, $product->account);
        $this->catalogue->add($product);
        $this->events->record('product.created', $product);
    }

    /** @link https://docs.stripe.com/api/products/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [...self::MODELLED, 'default_price']);
        $product = $this->find($id, $request);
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
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'active', 'created', 'ids', 'shippable', 'url']);
        $ids = $params->has('ids') ? $params->strings('ids') : null;
        foreach (['starting_after', 'ending_before'] as $name) {
            if ($ids !== null && $params->has($name)) {
                throw StripeError::refusedValue("A list takes ids or {$name}, not both.", 'ids');
            }
        }
        $active = $params->has('active') ? $params->boolean('active') : null;
        $shippable = $params->has('shippable') ? $params->boolean('shippable') : null;
        $url = $params->notEmpty('url');
        $created = Lists::range($params, 'created');

        return Page::of(
            $this->catalogue->products($request->account()),
            fn (Product $product): bool => ($active ?? $product->isActive) === $product->isActive && ($shippable === null || $product->isShippable === $shippable) && ($url === null || $product->url === $url) && Lists::isWithin($created, $product->created) && ($ids === null || in_array($product->id, $ids, true)),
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
        [$taxCode, $location] = $this->taxDetails($product, $params);
        $features = $this->features($product, $params);
        $dimensions = $this->dimensions($product, $params);

        [$product->taxCode, $product->performanceLocation, $product->marketingFeatures, $product->packageDimensions] = [$taxCode, $location, $features, $dimensions];
        $product->name = $name;
        $product->description = $description === '' ? null : $description;
        $product->url = $url; // Stripe test mode keeps an empty one as it is, checked on 2026-12-28.
        $product->unitLabel = $unitLabel === '' ? null : $unitLabel;
        $product->statementDescriptor = $descriptor === '' ? null : $descriptor;
        $product->images = $images;
        $product->isActive = $active;
        $product->isShippable = $shippable;
        $product->metadata = Metadata::merge($product->metadata, $metadata);
    }

    /**
     * The newer tax_details has the same tax code. The rules were checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/products/create#create_product-tax_details
     *
     * @return array{string|null, string|null} The tax code and the place.
     */
    private function taxDetails(Product $product, Parameters $params): array
    {
        if ($params->has('tax_code') && $params->has('tax_details')) {
            throw StripeError::refusedValue('A product takes tax_code or tax_details, not both.', $params->name('tax_code'));
        }
        if ($params->has('tax_code')) {
            return $params->isEmpty('tax_code') ? [null, null] : [TaxCodes::ensure((string) $params->string('tax_code'), $params->name('tax_code')), $product->performanceLocation];
        }
        if (! $params->has('tax_details') || $params->isEmpty('tax_details')) {
            return $params->has('tax_details') ? [null, null] : [$product->taxCode, $product->performanceLocation];
        }
        $given = $params->nested('tax_details', ['performance_location', 'tax_code']);
        $read = fn (string $name, ?string $current): ?string => ! $given->has($name) ? $current : ($given->isEmpty($name) ? null : $given->string($name));
        $code = $read('tax_code', $product->taxCode);
        $location = $read('performance_location', $product->performanceLocation);
        if ($location !== null && $code === null) {
            throw StripeError::refusedValue('A performance_location needs a tax_code.');
        }

        return [$code === null || $code === $product->taxCode ? $code : TaxCodes::ensure($code, $given->name('tax_code')), $location];
    }

    /**
     * What a pricing table shows. Older API versions call them features. Checked in Stripe test mode on 2026-12-30.
     *
     * @return list<array{name: string}>
     */
    private function features(Product $product, Parameters $params): array
    {
        $name = $params->has('features') ? 'features' : 'marketing_features';
        if (! $params->has($name)) {
            return $product->marketingFeatures;
        }
        $given = $params->isEmpty($name) ? [] : $params->each($name, ['name']);
        if (count($given) > self::MOST_FEATURES) {
            throw StripeError::refusedValue('A product has at most '.self::MOST_FEATURES." {$name}.", $name);
        }

        return array_map(function (Parameters $feature): array {
            $feature->required('name');

            return ['name' => InvoiceDetails::text($feature, 'name', self::LONGEST_FEATURE)];
        }, $given);
    }

    /**
     * In inches and ounces, with two decimal places at most. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array{height: float, length: float, weight: float, width: float}|null
     */
    private function dimensions(Product $product, Parameters $params): ?array
    {
        if (! $params->has('package_dimensions') || $params->isEmpty('package_dimensions')) {
            return $params->has('package_dimensions') ? null : $product->packageDimensions;
        }
        $given = $params->nested('package_dimensions', ['height', 'length', 'weight', 'width']);
        $read = fn (string $name): float => match (preg_match('/^-?[0-9]{1,12}(\.[0-9]{1,2})?$/', $given->required($name))) {
            1 => (float) $given->string($name),
            default => throw StripeError::refusedValue("{$given->name($name)} is a number with two decimal places at most.", $given->name($name)),
        };

        return ['height' => $read('height'), 'length' => $read('length'), 'weight' => $read('weight'), 'width' => $read('width')];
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
        if ($descriptor === null || $descriptor === '') {
            return $descriptor;
        }
        if (mb_strlen($descriptor) > 22 || preg_match('/[<>]/', $descriptor) === 1) {
            throw StripeError::refusedValue('statement_descriptor takes at most 22 characters, without < or >.', $params->name('statement_descriptor'));
        }
        // Checked in Stripe test mode on 2026-12-31.
        if (preg_match('/[A-Za-z]/', $descriptor) !== 1) {
            throw StripeError::refusedValue('statement_descriptor needs at least one Latin letter.', $params->name('statement_descriptor'));
        }
        if (preg_match('/[\\\\"\'*]/', $descriptor, $match) === 1) {
            throw StripeError::refusedValue("statement_descriptor cannot have {$match[0]}.", $params->name('statement_descriptor'));
        }
        if (preg_match('/^[\x20-\x7E]+$/', $descriptor) !== 1) {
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
