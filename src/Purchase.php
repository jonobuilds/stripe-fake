<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Who buys something, and what it costs. A promotion code can depend on both.
 *
 * @internal
 */
final readonly class Purchase
{
    public function __construct(public string $customer, public ?string $account, public ?string $currency, public ?int $amount, public int $now, public bool $isInCheckout = false) {}

    public static function of(Subscription $subscription): self
    {
        $amount = array_sum(array_map(fn (SubscriptionItem $item): int => $item->costs(), $subscription->items));

        return new self($subscription->customer, $subscription->account, $subscription->currency, $amount, $subscription->now());
    }
}
