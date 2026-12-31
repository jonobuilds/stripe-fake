<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Product
{
    public readonly int $created;

    public int $updated;

    public bool $isActive = true;

    public ?string $description = null;

    /** @var list<string> */
    public array $images = [];

    public ?string $url = null;

    public ?string $unitLabel = null;

    public ?string $taxCode = null;

    public ?string $statementDescriptor = null;

    /** @var list<array{name: string}> */
    public array $marketingFeatures = [];

    /** @var array{height: float, length: float, weight: float, width: float}|null */
    public ?array $packageDimensions = null;

    /** Where a service is, which Stripe Tax can need. */
    public ?string $performanceLocation = null;

    public ?bool $isShippable = null;

    public ?string $defaultPrice = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public function __construct(public readonly string $id, public string $name, public readonly ?string $account, ?int $created = null)
    {
        $this->created = $this->updated = $created ?? Clock::now();
    }

    /**
     * @link https://docs.stripe.com/api/products/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return Specification::only('product', [
            'id' => $this->id,
            'object' => 'product',
            'active' => $this->isActive,
            'created' => $this->created,
            'default_price' => $this->defaultPrice,
            'description' => $this->description,
            'images' => $this->images,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'name' => $this->name,
            'package_dimensions' => $this->packageDimensions,
            'shippable' => $this->isShippable,
            'statement_descriptor' => $this->statementDescriptor,
            'tax_code' => $this->taxCode,
            'unit_label' => $this->unitLabel,
            'updated' => $this->updated,
            'url' => $this->url,
            'features' => $this->marketingFeatures,
            'marketing_features' => $this->marketingFeatures,
            'tax_details' => $this->taxCode === null && $this->performanceLocation === null ? null : ['performance_location' => $this->performanceLocation, 'tax_code' => $this->taxCode],
        ], $version);
    }
}
