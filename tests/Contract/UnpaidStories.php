<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about subscriptions whose first payment is still open. Nobody can change them in a way that costs something. */
final class UnpaidStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'change what was never paid' => self::story(function (Story $story, Subscription $subscription, string $customer) {
                $subscriptions = $story->stripe->subscriptions;
                $item = $subscription->items->data[0]->id;
                $dearer = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 2000]);
                $type = fn (string $type): string|array => Version::isBefore('2026-09-30.endive') ? $type : ['type' => $type];
                foreach ([
                    'price' => ['items' => [['id' => $item, 'price' => $dearer]], 'metadata' => ['refused' => 'with it']],
                    'quantity' => ['items' => [['id' => $item, 'quantity' => 2]]],
                    'another price' => ['items' => [['price' => $dearer]]],
                    'at once' => ['items' => [['id' => $item, 'price' => $dearer]], 'proration_behavior' => 'always_invoice'],
                    'only when it is paid' => ['items' => [['id' => $item, 'price' => $dearer]], 'payment_behavior' => 'pending_if_incomplete'],
                    'the same' => ['items' => [['id' => $item, 'quantity' => 1]]],
                    'bill from now' => ['billing_cycle_anchor' => $type('now')],
                    'bill from now without proration' => ['billing_cycle_anchor' => $type('now'), 'proration_behavior' => 'none'],
                    'bill as before' => ['billing_cycle_anchor' => $type('unchanged')],
                    'trial' => ['trial_end' => time() + 5 * 86400],
                    'trial without proration' => ['trial_end' => time() + 5 * 86400, 'proration_behavior' => 'none'],
                    'no trial' => ['trial_end' => 'now'],
                    'end on a day' => ['cancel_at' => time() + 10 * 86400],
                    'end with its period' => ['cancel_at_period_end' => true],
                    'keep it' => ['cancel_at_period_end' => false],
                    'pause its collection' => ['pause_collection' => ['behavior' => 'void']],
                    'collect again' => ['pause_collection' => ''],
                    'price without proration' => ['items' => [['id' => $item, 'price' => $dearer]], 'proration_behavior' => 'none', 'description' => 'Pro'],
                    'the same price at once' => ['items' => [['id' => $item, 'price' => $dearer]], 'proration_behavior' => 'always_invoice'],
                ] as $name => $change) {
                    $story->tell($name, fn () => $subscriptions->update($subscription->id, $change));
                }
                $story->tell('resume it', fn () => $subscriptions->resume($subscription->id));
                $story->tell('its item', fn () => $story->stripe->subscriptionItems->update($item, ['quantity' => 3]));
                $story->tell('its item without proration', fn () => $story->stripe->subscriptionItems->update($item, ['quantity' => 3, 'proration_behavior' => 'none']));
                $story->tell('a new item', fn () => $story->stripe->subscriptionItems->create(['subscription' => $subscription->id, 'price' => SubscriptionScenarios::price($story->stripe)]));
                PlanStories::look($story, 'open', $subscription->id);
                $card = $story->stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer])->id;
                $story->tell('paid', fn () => $story->stripe->invoices->pay((string) $subscription->latest_invoice, ['payment_method' => $card]));
                PlanStories::look($story, 'paid', $subscription->id);
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
            }, hasClock: true),
            'change what was never paid to a yearly plan' => self::story(function (Story $story, Subscription $subscription) {
                $yearly = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 9000, 'recurring' => ['interval' => 'year']]);
                $change = ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $yearly]]];
                $story->tell('yearly', fn () => $story->stripe->subscriptions->update($subscription->id, $change));
                $story->tell('yearly without proration', fn () => $story->stripe->subscriptions->update($subscription->id, $change + ['proration_behavior' => 'none']));
                PlanStories::look($story, 'after that', $subscription->id);
            }),
            'let every retry fail' => function (Story $story): void {
                $customer = $story->customer(hasClock: true);
                $id = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]])->id;
                $story->chooseCard('pm_card_chargeCustomerFail');
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->failsToRenew());
                PlanStories::look($story, 'failed', $id);
                $story->daysPass(15, $id, function (SubscriptionTimes $times): void { // This account cancels after the last of eight.
                    for ($retry = 1; $retry < 8; $retry++) {
                        $times->retryFails();
                    }
                    $times->stopsRetrying('canceled');
                });
                $story->tell('over', fn () => $story->stripe->subscriptions->retrieve($id)->status);
                $story->tell('invoice', fn () => array_map(fn ($invoice): array => [$invoice->status, $invoice->attempt_count, $invoice->next_payment_attempt], $story->stripe->invoices->all(['customer' => $customer])->data));
            },
            'let a changed subscription expire' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $dearer = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 2000]);
                $subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer]], 'proration_behavior' => 'none']);
                $story->daysPass(1, $subscription->id, fn (SubscriptionTimes $times) => $times->expires());
                PlanStories::look($story, 'expired', $subscription->id);
                $story->tell('metadata', fn () => $subscriptions->update($subscription->id, ['metadata' => ['a' => 'b']]));
                $story->tell('description', fn () => $subscriptions->update($subscription->id, ['description' => 'Pro']));
                $story->tell('items', fn () => $subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]], 'proration_behavior' => 'none']));
                $story->tell('resume it', fn () => $subscriptions->resume($subscription->id));
                $story->tell('cancel it', fn () => $subscriptions->cancel($subscription->id));
                $story->tell('pay for it', fn () => $story->stripe->invoices->pay((string) $subscription->latest_invoice));
            }, hasClock: true),
            'let a subscription expire that was set to end' => self::story(function (Story $story, Subscription $subscription) {
                $story->stripe->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);
                $story->daysPass(1, $subscription->id, fn (SubscriptionTimes $times) => $times->expires());
                PlanStories::look($story, 'expired', $subscription->id);
            }, hasClock: true),
            'cancel what was never paid and set to end' => self::story(function (Story $story, Subscription $subscription) {
                $story->stripe->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);
                $story->tell('canceled', fn () => $story->stripe->subscriptions->cancel($subscription->id));
                PlanStories::look($story, 'after that', $subscription->id);
            }),
            'give up the first invoice' => self::story(function (Story $story, Subscription $subscription) {
                $story->tell('given up', fn () => $story->stripe->invoices->markUncollectible((string) $subscription->latest_invoice));
                PlanStories::look($story, 'after that', $subscription->id);
            }),
            'pay the first invoice in another way' => self::story(function (Story $story, Subscription $subscription) {
                $story->tell('paid', fn () => $story->stripe->invoices->pay((string) $subscription->latest_invoice, ['paid_out_of_band' => true]));
                PlanStories::look($story, 'after that', $subscription->id);
            }),
            'pay the first invoice with a card that is declined' => self::story(function (Story $story, Subscription $subscription, string $customer) {
                $broken = $story->stripe->paymentMethods->attach('pm_card_chargeCustomerFail', ['customer' => $customer])->id;
                $story->tell('declined', fn () => $story->stripe->invoices->pay((string) $subscription->latest_invoice, ['payment_method' => $broken]));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('canceled', fn () => $story->stripe->subscriptions->cancel($subscription->id, ['invoice_now' => true, 'prorate' => true]));
                PlanStories::look($story, 'canceled', $subscription->id);
            }),
        ];
    }

    /** @param  Closure(Story, Subscription, string): void  $next */
    private static function story(Closure $next, bool $hasClock = false): Closure
    {
        return function (Story $story) use ($next, $hasClock): void {
            $customer = $story->customer(null, $hasClock);
            $subscription = $story->tell('created', fn (): Subscription => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]], 'payment_behavior' => 'default_incomplete']));
            $next($story, $subscription, $customer);
        };
    }
}
