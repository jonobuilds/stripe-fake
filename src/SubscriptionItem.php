<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final readonly class SubscriptionItem
{
    public string $id;

    public int $created;

    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  list<Debit>  $debits  What was billed for its current period, which a change gives back in part.
     * @param  list<Discount>  $discounts
     * @param  list<Record>  $taxRates
     */
    public function __construct(
        public Price $price,
        public int $quantity,
        public array $metadata,
        ?int $created = null,
        ?string $id = null,
        public array $debits = [],
        public array $discounts = [],
        public array $taxRates = [],
    ) {
        $this->id = $id ?? Id::make('si');
        $this->created = $created ?? time();
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @param  list<Discount>  $discounts
     * @param  list<Record>  $taxRates
     */
    public function changedTo(Price $price, int $quantity, array $metadata, array $discounts, array $taxRates): self
    {
        return new self($price, $quantity, $metadata, $this->created, $this->id, $this->debits, $discounts, $taxRates);
    }

    /** @param  list<Discount>  $discounts */
    public function withDiscounts(array $discounts): self
    {
        return $this->changedTo($this->price, $this->quantity, $this->metadata, $discounts, $this->taxRates);
    }

    /** @param  bool  $isMore  Whether it adds to what was billed before, for a time that this did not cover. */
    public function billedWith(Debit $debit, bool $isMore): self
    {
        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, $isMore ? [...$this->debits, $debit] : [$debit], $this->discounts, $this->taxRates);
    }

    public function billedUntil(int $end): self
    {
        $debits = array_values(array_filter($this->debits, fn (Debit $debit): bool => $debit->period['start'] < $end));

        return new self($this->price, $this->quantity, $this->metadata, $this->created, $this->id, array_map(fn (Debit $debit): Debit => $debit->until($end), $debits), $this->discounts, $this->taxRates);
    }

    public function isMetered(): bool
    {
        return $this->price->isMetered();
    }

    /** For the invoice line of what was used. */
    public function used(int $quantity): self
    {
        return $this->changedTo($this->price, $quantity, $this->metadata, $this->discounts, $this->taxRates);
    }

    public function costs(): int
    {
        return $this->price->total($this->quantity);
    }

    public function costsTheSameAs(self $other): bool
    {
        return $this->price === $other->price && $this->quantity === $other->quantity;
    }

    /**
     * @link https://docs.stripe.com/api/subscription_items/object
     *
     * @return array<string, mixed>
     */
    public function toArray(Subscription $subscription, ApiVersion $version): array
    {
        return [
            'id' => $this->id,
            'object' => 'subscription_item',
            'billing_thresholds' => null,
            'created' => $this->created,
            'metadata' => (object) $this->metadata,
            'price' => $this->price->toArray($version),
            ...($this->isMetered() ? [] : ['quantity' => $this->quantity]),
            'subscription' => $subscription->id,
            'tax_rates' => TaxRates::show($this->taxRates, $version),
            ...($version === ApiVersion::August2023 ? [] : [
                'current_period_end' => $subscription->periodEnd,
                'current_period_start' => $subscription->periodStart,
                'current_trial' => null,
                'discounts' => array_column($this->discounts, 'id'),
            ]),
        ];
    }
}
