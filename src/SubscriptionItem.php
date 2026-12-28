<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final readonly class SubscriptionItem
{
    public string $id;

    /** @param  array<array-key, mixed>  $metadata */
    public function __construct(public Price $price, public int $quantity, public array $metadata)
    {
        $this->id = Id::make('si');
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
            'created' => $subscription->created,
            'metadata' => (object) $this->metadata,
            'price' => $this->price->toArray($version),
            'quantity' => $this->quantity,
            'subscription' => $subscription->id,
            'tax_rates' => [],
            ...($version === ApiVersion::August2023 ? [] : [
                'current_period_end' => $subscription->periodEnd,
                'current_period_start' => $subscription->periodStart,
                'current_trial' => null,
                'discounts' => [],
            ]),
        ];
    }
}
