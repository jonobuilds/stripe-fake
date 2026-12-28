<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;

/** Stories about tax rates that an application chooses itself. */
final class TaxStories
{
    private const WORK = ['amount' => 1000, 'currency' => 'gbp', 'description' => 'Work'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'tax rates' => function (Story $story): void {
                $stripe = $story->stripe;
                $rate = $story->tell('created', fn () => $stripe->taxRates->create(['display_name' => 'VAT', 'percentage' => 17.5, 'inclusive' => true, 'country' => 'GB', 'jurisdiction' => 'UK', 'description' => 'Tax', 'tax_type' => 'vat', 'metadata' => ['a' => 'b']]));
                $story->tell('found', fn () => $stripe->taxRates->retrieve($rate->id));
                $story->tell('changed', fn () => $stripe->taxRates->update($rate->id, ['display_name' => 'Sales tax', 'description' => '', 'metadata' => ['c' => 'd'], 'active' => false]));
                $story->tell('other percentage', fn () => $stripe->taxRates->update($rate->id, ['percentage' => 5]));
                $story->tell('last one that is not active', fn () => $stripe->taxRates->all(['active' => false, 'inclusive' => true, 'limit' => 1])->data[0]);
                $story->tell('for a new invoice', fn () => $stripe->invoices->create(['customer' => $story->customer(), 'default_tax_rates' => [$rate->id]])->total);
                $story->tell('too much', fn () => $stripe->taxRates->create(['display_name' => 'VAT', 'percentage' => 101, 'inclusive' => true]));
                $story->tell('below zero', fn () => $stripe->taxRates->create(['display_name' => 'VAT', 'percentage' => -1, 'inclusive' => true]));
                $story->tell('without a name', fn () => $stripe->taxRates->create(['percentage' => 10, 'inclusive' => true]));
                $story->tell('five places', fn () => $stripe->taxRates->create(['display_name' => 'stripe-fake contract test', 'percentage' => 1.23456, 'inclusive' => true, 'active' => false]));
                $story->tell('unknown', fn () => $stripe->taxRates->retrieve('txr_doesNotExist'));
            },
            'subscribe with tax' => self::subscribe(['default_tax_rates' => [false]]),
            'subscribe with tax inside the price' => self::subscribe(['default_tax_rates' => [true]]),
            'subscribe with two taxes' => self::subscribe(['default_tax_rates' => [false, true]]),
            'subscribe with tax and a discount' => self::subscribe(['default_tax_rates' => [false]], ['percent_off' => 25]),
            'subscribe with tax inside the price and a discount' => self::subscribe(['default_tax_rates' => [true]], ['percent_off' => 25]),
            'subscribe with tax on an item' => self::subscribe(['item' => [false]]),
            'change the plan with tax inside the price' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'default_tax_rates' => [$story->taxRate(['inclusive' => true])]] + DiscountStories::with($story->coupon(['percent_off' => 10])));
                $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 2000]);
                $story->tell('dearer', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer, 'quantity' => 3]], 'proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'dearer', $subscription->id);
            },
            'change the tax' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $rate = $story->taxRate();
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]]]);
                $story->tell('added', fn () => $stripe->subscriptions->update($subscription->id, ['default_tax_rates' => [$rate]]));
                $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 2000]);
                $story->tell('dearer', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer]], 'proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'dearer', $subscription->id);
                $story->tell('removed', fn () => $stripe->subscriptions->update($subscription->id, ['default_tax_rates' => '']));
                $story->tell('unknown', fn () => $stripe->subscriptions->update($subscription->id, ['default_tax_rates' => ['txr_doesNotExist']]));
            },
            'invoice with tax' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                [$outside, $inside] = [$story->taxRate(['percentage' => 17.5]), $story->taxRate(['inclusive' => true])];
                $story->tell('item', fn () => $stripe->invoiceItems->create(['customer' => $customer, 'tax_rates' => [$inside]] + self::WORK));
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 333] + self::WORK);
                $draft = $story->tell('draft', fn () => $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'default_tax_rates' => [$outside]]));
                $story->tell('without', fn () => $stripe->invoices->update($draft->id, ['default_tax_rates' => '']));
                $story->tell('back, with a discount', fn () => $stripe->invoices->update($draft->id, ['default_tax_rates' => [$outside], 'discounts' => [['coupon' => $story->coupon(['amount_off' => 100, 'currency' => 'gbp'])]]]));
                $story->tell('paid', fn () => $stripe->invoices->pay($draft->id));
            },
        ];
    }

    /**
     * @param  array<string, list<bool>>  $taxes  Whether each rate is part of the price.
     * @param  array<string, mixed>|null  $coupon
     * @return Closure(Story): void
     */
    private static function subscribe(array $taxes, ?array $coupon = null): Closure
    {
        return function (Story $story) use ($taxes, $coupon): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: true);
            $rates = fn (string $where): array => array_map(fn (bool $isInside): string => $story->taxRate(['inclusive' => $isInside, 'percentage' => $isInside ? 20 : 7.25]), $taxes[$where] ?? []);
            $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(array_filter([
                'customer' => $customer,
                'items' => [array_filter(['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 999]), 'tax_rates' => $rates('item')])],
                'default_tax_rates' => $rates('default_tax_rates'),
                ...($coupon === null ? [] : DiscountStories::with($story->coupon($coupon))),
            ])));
            PlanStories::look($story, 'first', $subscription->id);
            $story->periodEnds($subscription->id, fn ($times) => $times->renews());
            PlanStories::look($story, 'renewed', $subscription->id);
        };
    }
}
