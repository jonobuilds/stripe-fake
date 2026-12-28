<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Examples;

// #region code
use Stripe\StripeClient;

final readonly class PlanChange
{
    public function __construct(private StripeClient $stripe) {}

    /** What the customer would pay today, to show before they agree. */
    public function costToday(string $subscriptionId, string $priceId): int
    {
        return $this->stripe->invoices->createPreview([
            'subscription' => $subscriptionId,
            'subscription_details' => [
                'items' => [['id' => $this->item($subscriptionId), 'price' => $priceId]],
                'proration_behavior' => 'always_invoice',
            ],
        ])->amount_due;
    }

    /** Changes the plan at once, and charges the difference for the rest of the month. */
    public function upgrade(string $subscriptionId, string $priceId): bool
    {
        $subscription = $this->stripe->subscriptions->update($subscriptionId, [
            'items' => [['id' => $this->item($subscriptionId), 'price' => $priceId]],
            'proration_behavior' => 'always_invoice',
            'payment_behavior' => 'pending_if_incomplete',
        ]);

        // When the payment fails, Stripe keeps the old plan and remembers the change.
        return $subscription->pending_update === null;
    }

    private function item(string $subscriptionId): string
    {
        return $this->stripe->subscriptions->retrieve($subscriptionId)->items->data[0]->id;
    }
}
// #endregion code
