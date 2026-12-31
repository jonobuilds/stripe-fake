<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The SubscriptionItem endpoints. They change a subscription in the same way as an update of it.
 *
 * @internal
 */
final readonly class SubscriptionItems implements Endpoints
{
    private const CREATE = 'POST /v1/subscription_items';

    private const UPDATE = 'POST /v1/subscription_items/{item}';

    private const DELETE = 'DELETE /v1/subscription_items/{item}';

    private const LIST = 'GET /v1/subscription_items';

    private const OPTIONS = ['off_session', 'payment_behavior', 'proration_behavior', 'proration_date'];

    public function __construct(private Billing $billing, private PlanReader $reader, private PlanChanges $changes, private Discounts $discounts) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/subscription_items' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'POST /v1/subscription_items' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/subscription_items/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/subscription_items/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'DELETE /v1/subscription_items/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->delete($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/subscription_items/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, ['billing_thresholds', 'current_trial', 'discounts', 'metadata', 'payment_behavior', 'price', 'price_data', 'proration_behavior', 'proration_date', 'quantity', 'subscription', 'tax_rates']);
        $subscription = $this->subscription($params->required('subscription'), $request);
        $item = $this->reader->added($subscription, $params);
        $isLost = $this->change($subscription, [...$subscription->items, $item], $params, $version);

        return $this->show($subscription, $item->id, $version, $isLost);
    }

    /** @link https://docs.stripe.com/api/subscription_items/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return $this->show($this->subscriptionOf($id, $request), $id, $version);
    }

    /** @link https://docs.stripe.com/api/subscription_items/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, ['billing_thresholds', 'current_trial', 'discounts', 'metadata', 'price', 'price_data', 'quantity', 'tax_rates', ...self::OPTIONS]);
        $subscription = $this->subscriptionOf($id, $request);
        $items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->id === $id ? $this->reader->changed($item, $subscription, $params) : $item, $subscription->items);
        $isLost = $this->change($subscription, $items, $params, $version);

        return $this->show($subscription, $id, $version, $isLost);
    }

    /** @link https://docs.stripe.com/api/subscription_items/delete */
    public function delete(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::DELETE, ['clear_usage', 'payment_behavior', 'proration_behavior', 'proration_date']);
        $subscription = $this->subscriptionOf($id, $request);
        if ($params->boolean('clear_usage')) {
            $this->reader->clearUsage($subscription, $id);
        } else {
            $this->reader->ensureCleared($subscription, $id);
        }
        $items = array_values(array_filter($subscription->items, fn (SubscriptionItem $item): bool => $item->id !== $id));
        $isLost = $this->change($subscription, $items, $params, $version);

        return new Response(200, ['id' => $id, 'object' => 'subscription_item', 'deleted' => true], isLost: $isLost);
    }

    /** @link https://docs.stripe.com/api/subscription_items/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'subscription']);
        $subscription = $this->subscription($params->required('subscription'), $request);

        return Page::inOrder(
            array_column($subscription->items, null, 'id'),
            fn (): bool => true,
            fn (SubscriptionItem $item): array => $item->toArray($subscription, $version),
            $params,
            $request->path,
            fn (string $id): StripeError => StripeError::noSuchSubscriptionItem($id),
        );
    }

    /** @param  list<SubscriptionItem>  $items */
    private function change(Subscription $subscription, array $items, Parameters $params, ApiVersion $version): bool
    {
        if ($subscription->hasEnded()) {
            throw StripeError::subscriptionHasEnded();
        }
        $plan = $this->reader->withOptions($subscription, $items, $params, $version);

        $this->changes->ensurePossible(clone $subscription, $subscription->ends(), $plan, $params, $version);

        $after = clone $subscription;
        $after->items = $plan->items;
        $after->ownDiscounts();
        $this->discounts->replace([], $after->allDiscounts(), $subscription->now());

        return $this->changes->apply($subscription, clone $subscription, $plan, $params, $version);
    }

    private function show(Subscription $subscription, string $id, ApiVersion $version, bool $isLost = false): Response
    {
        $item = array_column($subscription->items, null, 'id')[$id] ?? null;
        $isWaiting = $item === null && $subscription->goal !== null; // A new one that the customer has not paid. Checked in Stripe test mode on 2026-12-31.
        $item ??= array_column($subscription->goal->items ?? [], null, 'id')[$id];

        return new Response(200, $item->toArray($isWaiting ? $subscription->goal : $subscription, $version), isLost: $isLost);
    }

    private function subscription(string $id, RecordedRequest $request): Subscription
    {
        return $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuchSubscription($id, 'subscription');
    }

    private function subscriptionOf(string $item, RecordedRequest $request): Subscription
    {
        return $this->billing->subscriptionWith($item, $request->account()) ?? throw StripeError::noSuchSubscriptionItem($item);
    }
}
