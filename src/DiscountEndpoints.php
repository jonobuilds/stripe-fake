<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use stdClass;

/**
 * Shows and removes the discount of a customer or a subscription.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/discounts
 */
final readonly class DiscountEndpoints implements Endpoints
{
    public function __construct(private Vault $vault, private Billing $billing, private Discounts $discounts, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/customers/{id}/discount' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->ofCustomer($request, $id, $version),
            'DELETE /v1/customers/{id}/discount' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->takeFromCustomer($request, $id, $version),
            'DELETE /v1/subscriptions/{id}/discount' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->takeFromSubscription($request, $id, $version),
        ];
    }

    public function ofCustomer(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $discount = $this->customer($request, $id)->discount ?? throw StripeError::noDiscount($id);

        return new Response(200, $discount->toArray($version));
    }

    /** @link https://docs.stripe.com/api/discounts/delete */
    public function takeFromCustomer(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $customer = $this->customer($request, $id);
        $discount = $customer->discount ?? throw StripeError::noDiscount($id);
        $customer->discount = null;
        $ended = $this->discounts->end($discount, Clock::now());

        return $this->gone($ended, $version);
    }

    /** @link https://docs.stripe.com/api/discounts/subscription_delete */
    public function takeFromSubscription(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $subscription = $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuchSubscription($id);
        if ($subscription->discounts === []) {
            throw StripeError::noDiscount($id);
        }
        $before = clone $subscription;
        $subscription->discounts = [];
        $ended = [];
        foreach ($before->discounts as $discount) {
            $ended[] = $this->discounts->end($discount, $subscription->now());
        }
        // Stripe does not say what changed here. Checked in Stripe test mode on 2026-12-28.
        $this->events->record('customer.subscription.updated', $subscription, new stdClass);

        return $this->gone($ended[0], $version);
    }

    private function gone(Discount $discount, ApiVersion $version): Response
    {
        $discount->isDeleted = true;

        return new Response(200, $discount->toArray($version));
    }

    private function customer(RecordedRequest $request, string $id): Customer
    {
        $customer = $this->vault->customer($id, $request->account());

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id) : $customer;
    }
}
