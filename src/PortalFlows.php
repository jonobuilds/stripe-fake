<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe looks at before it makes a session of the customer portal for one task. Checked in Stripe test mode on 2026-12-30 and 2026-12-31.
 *
 * @internal
 *
 * @link https://docs.stripe.com/customer-management/portal-deep-links
 */
final readonly class PortalFlows
{
    private const CHANGES = ['subscription_update', 'subscription_update_confirm'];

    private const STATUSES = ['active', 'past_due', 'unpaid', 'paused'];

    public function __construct(private Library $library, private Billing $billing) {}

    /** @param  array<string, mixed>  $given */
    public function ensure(array $given, string $configuration, RecordedRequest $request): void
    {
        $type = Tree::get($given, 'flow_data.type');
        $features = $this->library->record('billing_portal.configuration', $configuration, $request->account())?->map('features') ?? [];
        if ($type === 'payment_method_update' || $type === 'customer_update') {
            self::ensureEnabled($features, $type);
        }
        if (! is_string($type) || ! in_array($type, ['subscription_cancel', 'subscription_pause', ...self::CHANGES], true)) {
            return;
        }
        $id = Tree::get($given, "flow_data.{$type}.subscription");
        if (! is_string($id)) {
            throw StripeError::missingParameter("flow_data[{$type}]");
        }
        $subscription = $this->billing->subscription($id, $request->account());
        $isPause = $type === 'subscription_pause';
        if ($isPause && Tree::get($features, 'subscription_pause.enabled') !== true) {
            throw StripeError::rule('The subscription_pause feature of this configuration is off.');
        }
        $isChange = in_array($type, self::CHANGES, true);
        if ($subscription === null || ($isChange && $subscription->status === 'canceled') || ($isPause && $subscription->customer !== ($given['customer'] ?? null))) {
            throw StripeError::noSuch(400, 'subscription', $id, "flow_data[{$type}][subscription]");
        }
        if ($isPause && $subscription->isClassic()) {
            throw StripeError::billingRule("The subscription {$id} has the classic billing mode, so it cannot be paused in the portal. Migrate it first.");
        }
        if ($isPause) {
            return;
        }
        if ($subscription->customer !== ($given['customer'] ?? null)) {
            throw StripeError::billingRule("The session's customer does not match the subscription's customer.");
        }
        if ($isChange && Tree::get($features, 'subscription_update.enabled') !== true) {
            throw StripeError::billingRule('This subscription cannot be updated because the subscription update feature in the portal configuration is disabled.');
        }
        self::ensureEnabled($features, $isChange ? 'subscription_update' : $type);
        if (! in_array($subscription->status, [...self::STATUSES, 'trialing'], true)) {
            throw StripeError::billingRule('This PortalSession cannot '.($isChange ? 'update' : 'cancel')." subscription `{$id}` with status `{$subscription->status}`. Its status must be in one of `[\"".implode('", "', self::STATUSES).'"]`.');
        }
        if (! $isChange) {
            $this->ensureCanCancel($subscription, Tree::get($given, 'flow_data.subscription_cancel.retention.coupon_offer.coupon'), $request);

            return;
        }
        $why = match (true) {
            count($subscription->items) > 1 => 'it has multiple `items`',
            $subscription->collectionMethod !== 'charge_automatically' => 'its `collection_method` is not `charge_automatically`',
            array_filter($subscription->items, fn (SubscriptionItem $item): bool => $item->isMetered()) !== [] => 'it has a price with `usage_type=metered`',
            default => null,
        };
        if ($why !== null) {
            throw StripeError::billingRule("This PortalSession cannot update subscription `{$id}` because {$why}.");
        }
        if ($type === 'subscription_update_confirm') {
            $this->ensureChange($subscription, Tree::map($given, 'flow_data.subscription_update_confirm'), Tree::map($features, 'subscription_update'), $configuration, $request);
        }
    }

    /** @param  array<array-key, mixed>  $features */
    private static function ensureEnabled(array $features, string $name): void
    {
        if (Tree::get($features, "{$name}.enabled") !== true) {
            throw StripeError::billingRule("The PortalConfiguration's `{$name}` feature is disabled.");
        }
    }

    private function ensureCanCancel(Subscription $subscription, mixed $coupon, RecordedRequest $request): void
    {
        if ($subscription->cancelsAtPeriodEnd) {
            throw StripeError::billingRule("The subscription {$subscription->id} is already set to be canceled at period end.");
        }
        $this->ensureCoupon($coupon, 'flow_data[subscription_cancel][retention][coupon_offer][coupon]', $request);
    }

    private function ensureCoupon(mixed $coupon, string $param, RecordedRequest $request): void
    {
        if (is_string($coupon) && $this->library->record('coupon', $coupon, $request->account()) === null) {
            throw StripeError::noSuch(400, 'coupon', $coupon, $param);
        }
    }

    /**
     * @param  array<array-key, mixed>  $change
     * @param  array<array-key, mixed>  $feature
     */
    private function ensureChange(Subscription $subscription, array $change, array $feature, string $configuration, RecordedRequest $request): void
    {
        $item = $subscription->items[0];
        $id = Tree::get($change, 'items.0.id');
        if ($id !== $item->id) {
            throw StripeError::billingRule('No subscription item with this ID ('.(is_string($id) ? $id : '').') on the subscription.', 'flow_data[subscription_update_confirm][items]');
        }
        $price = Tree::get($change, 'items.0.price') ?? $item->price->id;
        $quantity = Tree::get($change, 'items.0.quantity');
        if ($quantity !== null && (! is_int($quantity) || $quantity < 1)) {
            throw StripeError::rule('This value must be greater than or equal to 1.', 'flow_data[subscription_update_confirm][items][0][quantity]', 'parameter_invalid_integer');
        }
        $isOtherPrice = $price !== $item->price->id;
        $isOtherQuantity = $quantity !== null && $quantity !== $item->quantity;
        if (! $isOtherPrice && ! $isOtherQuantity) {
            throw StripeError::billingRule("Cannot update the subscription `{$subscription->id}` because there are no changes to confirm. Provide a different `price` or `quantity` to update the subscription.");
        }
        foreach (['price' => $isOtherPrice, 'quantity' => $isOtherQuantity] as $what => $isChanged) {
            if ($isChanged && ! in_array($what, Tree::words($feature, 'default_allowed_updates'), true)) {
                throw StripeError::billingRule("The subscription cannot be updated because the PortalConfiguration's `features[subscription_update][default_allowed_updates]` does not include `{$what}`.");
            }
        }
        $products = array_filter(Tree::map($feature, 'products'), is_array(...));
        if ($isOtherPrice && ! in_array($price, array_merge(...array_map(fn (array $product): array => Tree::words($product, 'prices'), array_values($products))), true)) {
            throw StripeError::billingRule("The item `{$item->id}` cannot be updated to price `".(is_string($price) ? $price : '')."` because the configuration `{$configuration}` does not include the price in its `features[subscription_update][products]`.");
        }
        if (! $isOtherPrice) {
            self::ensureQuantity($item->price->product, (int) $quantity, array_column($products, null, 'product')[$item->price->product] ?? null);
        }
        foreach (Tree::map($change, 'discounts') as $place => $discount) {
            $this->ensureCoupon(is_array($discount) ? $discount['coupon'] ?? null : null, "flow_data[subscription_update_confirm][discounts][{$place}][coupon]", $request);
        }
    }

    /** @param  array<array-key, mixed>|null  $product  What the configuration says about it. */
    private static function ensureQuantity(string $id, int $quantity, ?array $product): void
    {
        $most = Tree::get($product ?? [], 'adjustable_quantity.maximum');
        $least = Tree::get($product ?? [], 'adjustable_quantity.minimum') ?? 1;
        $why = match (true) {
            $product === null => "updated in the portal because it is not included in the configuration's `features[subscription_update][products]`.",
            Tree::get($product, 'adjustable_quantity.enabled') === false => 'updated in the portal because its quantity is restricted by the portal configuration.',
            is_int($most) && $quantity > $most => "above {$most} because its maximum quantity is restricted by the portal configuration.",
            is_int($least) && $quantity < $least => "below {$least} because its minimum quantity is restricted by the portal configuration.",
            default => null,
        };
        if ($why !== null) {
            throw StripeError::billingRule("The product `{$id}` cannot have its quantity {$why}".($product === null ? '' : " The portal configuration's quantity restrictions can be updated in the Stripe Dashboard."));
        }
    }
}
