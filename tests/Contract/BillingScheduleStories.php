<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about subscriptions that are billed ahead. */
final class BillingScheduleStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return Version::isBefore('2026-05-27') ? [] : [
            'what a billing schedule takes' => function (Story $story): void {
                $price = EarlyInvoiceStories::price($story, 1000);
                $customer = $story->customer();
                $months = self::months(2);
                $new = fn (array $schedules, array $more = []) => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'billing_schedules' => $schedules] + $more);
                foreach ([
                    'without an end' => [['key' => 'a']], 'without a type' => [['bill_until' => ['duration' => ['interval' => 'month']]]], 'without a duration' => [['bill_until' => ['type' => 'duration']]],
                    'in the past' => [['bill_until' => ['type' => 'timestamp', 'timestamp' => $story->start - 86400]]], 'too soon' => [['bill_until' => ['type' => 'timestamp', 'timestamp' => $story->start + 86400]]],
                    'an unknown price' => [$months + ['applies_to' => [['type' => 'price', 'price' => 'price_doesNotExist']]]], 'one key twice' => [$months + ['key' => 'a', 'applies_to' => [['type' => 'price', 'price' => $price]]], self::months(3) + ['key' => 'a']],
                    'one price twice' => [$months + ['applies_to' => [['type' => 'price', 'price' => $price]]], self::months(3) + ['applies_to' => [['type' => 'price', 'price' => $price]]]],
                ] as $what => $schedules) {
                    $story->tell($what, fn () => $new($schedules));
                }
                $story->tell('the classic billing mode', fn () => $new([$months], ['billing_mode' => ['type' => 'classic']]));
            },
            'bill two months ahead' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => EarlyInvoiceStories::price($story, 1000)], ['price' => EarlyInvoiceStories::price($story, 500)]], 'billing_schedules' => [self::months(2)]]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->tell('what comes', fn () => $stripe->invoices->createPreview(['subscription' => $subscription->id]));
                $story->periodEnds($subscription->id, fn ($its) => $its->renews());
                $story->tell('the second month', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->periodEnds($subscription->id, fn ($its) => $its->renews());
                $now = $story->tell('the third month', fn () => $stripe->subscriptions->retrieve($subscription->id));
                $story->tell('the next invoice', fn () => $stripe->invoices->retrieve($now->latest_invoice));
            },
            'bill until a day in a later period' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                [$price, $other] = [EarlyInvoiceStories::price($story, 1000), EarlyInvoiceStories::price($story, 500)];
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $other], ['price' => $price]], 'billing_schedules' => [['applies_to' => [['type' => 'price', 'price' => $price]], 'key' => 'mine', 'bill_until' => ['type' => 'timestamp', 'timestamp' => $story->start + 40 * 86400]]]]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->periodEnds($subscription->id, fn ($its) => $its->renews());
                $now = $stripe->subscriptions->retrieve($subscription->id);
                $story->tell('the next invoice', fn () => $stripe->invoices->retrieve($now->latest_invoice));
            },
            'start and stop billing ahead' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => EarlyInvoiceStories::price($story, 1000)]]])->id;
                $update = fn (array $params) => $stripe->subscriptions->update($subscription, $params);
                $waiting = fn () => $stripe->invoiceItems->all(['customer' => $customer, 'pending' => true]);
                $story->daysPass(10, $subscription);
                $story->tell('ahead', fn () => $update(['billing_schedules' => [self::months(3)]]));
                $story->tell('what waits', $waiting);
                $story->tell('shorter', fn () => $update(['billing_schedules' => [self::months(2)]]));
                $story->tell('what waits then', $waiting);
                $story->tell('no longer', fn () => $update(['billing_schedules' => '']));
                $story->tell('what waits now', $waiting);
                $billed = $story->tell('at once', fn () => $update(['billing_schedules' => [self::months(2)], 'proration_behavior' => 'always_invoice']));
                $story->tell('the invoice', fn () => $stripe->invoices->retrieve($billed->latest_invoice));
            },
            'change what is billed ahead' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => EarlyInvoiceStories::price($story, 1000)]], 'billing_schedules' => [self::months(2)]]);
                $item = $subscription->items->data[0]->id;
                $update = fn (array $params) => $stripe->subscriptions->update($subscription->id, $params);
                $waiting = fn () => $stripe->invoiceItems->all(['customer' => $customer, 'pending' => true]);
                $story->daysPass(10, $subscription->id);
                $story->tell('two of them', fn () => $update(['items' => [['id' => $item, 'quantity' => 2]]]));
                $story->tell('what waits', $waiting);
                $story->tell('another item', fn () => $update(['items' => [['price' => EarlyInvoiceStories::price($story, 500)]], 'proration_behavior' => 'always_invoice']));
                $story->tell('set to end', fn () => $update(['cancel_at_period_end' => true]));
                $story->tell('what waits then', $waiting);
                $story->tell('ended', fn () => $stripe->subscriptions->cancel($subscription->id, ['prorate' => true]));
                $story->tell('what waits at the end', $waiting);
            },
            'bill ahead without a charge for the time' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => EarlyInvoiceStories::price($story, 1000)]]])->id;
                $story->daysPass(10, $subscription);
                $story->tell('ahead', fn () => $stripe->subscriptions->update($subscription, ['billing_schedules' => [self::months(2)], 'proration_behavior' => 'none']));
                $story->periodEnds($subscription, fn ($its) => $its->renews());
                $story->tell('the second month', fn () => $stripe->subscriptions->retrieve($subscription));
            },
            'bill ahead from a trial' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $story->tell('new', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => EarlyInvoiceStories::price($story, 1000)]], 'trial_period_days' => 10, 'billing_schedules' => [self::months(2)]]));
                $story->tell('its invoice', fn () => $stripe->invoices->retrieve($subscription->latest_invoice));
                $story->periodEnds($subscription->id, fn ($its) => $its->trialEnds());
                $story->tell('after the trial', fn () => $stripe->subscriptions->retrieve($subscription->id));
            },
        ];
    }

    /** @return array<string, mixed> */
    private static function months(int $count): array
    {
        return ['bill_until' => ['type' => 'duration', 'duration' => ['interval' => 'month', 'interval_count' => $count]]];
    }
}
