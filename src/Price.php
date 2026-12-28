<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Price
{
    public readonly string $id;

    public readonly int $created;

    public bool $isActive = true;

    public ?string $nickname = null;

    public ?string $lookupKey = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /**
     * @param  string  $amount  In the smallest unit of the currency, with decimals when it has a fraction of one.
     * @param  array{interval: string, interval_count: int}|null  $recurring  Null for a one-time price.
     */
    public function __construct(
        public readonly string $product,
        public readonly string $currency,
        public readonly string $amount,
        public readonly ?array $recurring,
        public string $taxBehaviour,
        public readonly ?string $account,
    ) {
        $this->id = Id::make('price');
        $this->created = time();
    }

    /** @return 'one_time'|'recurring' */
    public function type(): string
    {
        return $this->recurring === null ? 'one_time' : 'recurring';
    }

    /**
     * @link https://docs.stripe.com/api/prices/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        return [
            'id' => $this->id,
            'object' => 'price',
            'active' => $this->isActive,
            'billing_scheme' => 'per_unit',
            'created' => $this->created,
            'currency' => $this->currency,
            'custom_unit_amount' => null,
            'livemode' => false,
            'lookup_key' => $this->lookupKey,
            'metadata' => (object) $this->metadata,
            'nickname' => $this->nickname,
            'product' => $this->product,
            'recurring' => $this->recurring === null ? null : [...$this->recurring, 'usage_type' => 'licensed', ...$version->ownRecurringFields()],
            'tax_behavior' => $this->taxBehaviour,
            'tiers_mode' => null,
            'transform_quantity' => null,
            'type' => $this->type(),
            // Null when the amount has a fraction of the smallest unit.
            'unit_amount' => str_contains($this->amount, '.') ? null : (int) $this->amount,
            'unit_amount_decimal' => $this->amount,
        ];
    }
}
