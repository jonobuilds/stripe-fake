<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about both billing modes, and about what Laravel Cashier sends. */
final class ModeStories
{
    private const DAY = 24 * 60 * 60;

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (self::modes() as $name => $mode) {
            foreach (self::inEveryMode() as $story => [$extra, $then]) {
                $stories["{$story}{$name}"] = self::story($mode + $extra, $then);
            }
        }

        foreach (self::modes() as $name => $mode) {
            $stories["start a second trial{$name}"] = self::secondTrial($mode);
        }

        foreach (Version::has('Billing\Meter') ? self::modes() : [] as $name => $mode) {
            $stories["take a metered price away{$name}"] = self::metered($mode);
        }

        foreach (self::hasModes() ? ['classic', 'included', 'itemized'] : [] as $shown) {
            $stories["change the plan with several discounts ({$shown})"] = self::discounts($shown);
        }

        return $stories + (self::hasModes() ? self::ofModes() : []);
    }

    /**
     * How prorations show the discounts of an item and those of the whole subscription.
     *
     * @return Closure(Story): void
     */
    private static function discounts(string $shown): Closure
    {
        return function (Story $story) use ($shown): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: true);
            [$cheap, $dear] = array_map(fn (int $amount): string => SubscriptionScenarios::price($stripe, ['unit_amount' => $amount]), [1999, 4999]);
            $subscription = $story->tell('created', fn () => $stripe->subscriptions->create([
                'billing_mode' => $shown === 'classic' ? ['type' => $shown] : ['type' => 'flexible', 'flexible' => ['proration_discounts' => $shown]], 'customer' => $customer, 'default_tax_rates' => [$story->taxRate()],
                'items' => [['price' => $cheap, 'discounts' => [['coupon' => $story->coupon(['amount_off' => 333, 'currency' => 'gbp', 'duration' => 'forever'])]]]],
                'discounts' => [['coupon' => $story->coupon(['percent_off' => 33.3, 'duration' => 'forever'])], ['coupon' => $story->coupon(['amount_off' => 101, 'currency' => 'gbp', 'duration' => 'once'])]],
            ]));
            $story->daysPass(10, $subscription->id);
            $items = fn (string $price, int $quantity): array => ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $price, 'quantity' => $quantity]]];
            $story->tell('preview', fn () => $stripe->invoices->createPreview(['subscription' => $subscription->id, 'subscription_details' => $items($dear, 1)]));
            $story->tell('dearer', fn () => $stripe->subscriptions->update($subscription->id, $items($dear, 1)));
            PlanStories::look($story, 'after that', $subscription->id);
            $story->daysPass(3, $subscription->id);
            $story->tell('more', fn () => $stripe->subscriptions->update($subscription->id, $items($dear, 2) + ['proration_behavior' => 'always_invoice']));
            PlanStories::look($story, 'after more', $subscription->id);
            $story->daysPass(3, $subscription->id);
            $story->tell('cheaper', fn () => $stripe->subscriptions->update($subscription->id, $items($cheap, 1)));
            PlanStories::look($story, 'after less', $subscription->id);
            if ($shown !== 'classic') { // At a renewal with discounts of both kinds, that mode also has Stripe say that the one became the other.
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews(), hoursLater: 1);
                PlanStories::look($story, 'after a month', $subscription->id);
            }
            $story->daysPass(5, $subscription->id);
            $story->tell('ended', fn () => $stripe->subscriptions->cancel($subscription->id, ['prorate' => true, 'invoice_now' => true]));
            PlanStories::look($story, 'after the end', $subscription->id);
        };
    }

    /** Whether a request can say which billing mode it wants. */
    public static function hasModes(): bool
    {
        return ! Version::isBefore('2025-06-30.basil');
    }

    /** @return array<string, array<string, mixed>> What asks for each billing mode, by the end of the name of a story. */
    private static function modes(): array
    {
        return self::hasModes() ? [' (classic)' => self::mode('classic'), ' (flexible)' => self::mode('flexible')] : ['' => []];
    }

    /** @return array<string, mixed> */
    private static function mode(string $type): array
    {
        return ['billing_mode' => ['type' => $type]];
    }

    /** @return array<string, array{array<string, mixed>, Closure(Story, Subscription, string): mixed}> */
    private static function inEveryMode(): array
    {
        $trial = fn (array $extra): array => [[], function (Story $story, Subscription $subscription) use ($extra): void {
            $params = ['trial_end' => self::now($subscription) + 5 * self::DAY] + $extra;
            $story->tell('in a trial', fn () => $story->stripe->subscriptions->update($subscription->id, $params));
            PlanStories::look($story, 'after', $subscription->id);
        }];

        return [
            'change the quantity of a subscription itself' => [[], function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                $story->tell('three', fn () => $stripe->subscriptions->update($subscription->id, ['quantity' => 3]));
                PlanStories::look($story, 'after three', $subscription->id);
                $story->tell('five and paid', fn () => $stripe->subscriptions->update($subscription->id, ['quantity' => 5, 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete']));
                PlanStories::look($story, 'after five', $subscription->id);
                foreach (['none' => ['quantity' => 0, 'proration_behavior' => 'none'], 'negative' => ['quantity' => -1], 'a word' => ['quantity' => 'many'], 'nothing' => ['quantity' => ''], 'with items' => ['quantity' => 2, 'items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]]] as $name => $params) {
                    $story->tell($name, fn () => $stripe->subscriptions->update($subscription->id, $params));
                }
                $price = SubscriptionScenarios::price($stripe, ['unit_amount' => 500]);
                $stripe->subscriptionItems->create(['subscription' => $subscription->id, 'price' => $price]);
                $story->tell('with several items', fn () => $stripe->subscriptions->update($subscription->id, ['quantity' => 2]));
            }],
            'preview the end of a plan' => [[], function (Story $story, Subscription $subscription): void {
                $change = ['items' => [['id' => $subscription->items->data[0]->id, 'price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 2000])]]];
                $end = self::now($subscription) + 10 * self::DAY;
                $now = ['proration_behavior' => 'always_invoice'];
                foreach ([
                    'with the period' => ['cancel_at_period_end' => true],
                    'not with the period' => ['cancel_at_period_end' => false],
                    'changed and not with the period' => ['cancel_at_period_end' => false, 'trial_end' => 'now', 'proration_behavior' => 'create_prorations'] + $change,
                    'changed and with the period' => ['cancel_at_period_end' => true] + $change,
                    'changed, paid now and with the period' => ['cancel_at_period_end' => true] + $change + $now,
                    'on a day' => ['cancel_at' => $end],
                    'on a day and paid now' => ['cancel_at' => $end] + $now,
                    'on a day without prorations' => ['cancel_at' => $end, 'proration_behavior' => 'none'],
                    'in the next period' => ['cancel_at' => $end + 20 * self::DAY],
                    'now' => ['cancel_now' => true],
                    'not now' => ['cancel_now' => false],
                    'now with prorations' => ['cancel_now' => true, 'proration_behavior' => 'create_prorations'],
                    'now and paid now' => ['cancel_now' => true] + $now,
                    'now without prorations' => ['cancel_now' => true, 'proration_behavior' => 'none'],
                    'now with a change' => ['cancel_now' => true] + $change,
                    'both' => ['cancel_at' => $end, 'cancel_at_period_end' => true],
                    'too late' => ['cancel_at' => $end - 15 * self::DAY],
                ] as $name => $details) {
                    $story->tell($name, fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], $details));
                }
                self::fee($story, $subscription);
                $story->tell('now with something that waits', function () use ($story, $subscription): array {
                    $amounts = array_column(PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['cancel_now' => true, 'proration_behavior' => 'create_prorations'])->lines->data, 'amount');
                    sort($amounts); // Both were made at the same moment, so Stripe shows them in any order.

                    return $amounts;
                });
                $story->tell('with the period and something that waits', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['cancel_at_period_end' => true]));
                $story->stripe->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);
                $story->tell('one that would end', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['cancel_at_period_end' => false]));
            }],
            'start a trial in a paid period' => $trial([]),
            'start a trial and pay at once' => $trial(['proration_behavior' => 'always_invoice']),
            'start a trial without prorations' => $trial(['proration_behavior' => 'none']),
            'start a trial with another plan' => [[], function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                self::fee($story, $subscription);
                $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]]);
                $price = SubscriptionScenarios::price($stripe, ['unit_amount' => 2000]);
                $story->daysPass(1, $subscription->id); // What was made at one moment has no order.
                $story->tell('in a trial', fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => self::now($subscription) + 5 * self::DAY, 'items' => [['id' => $subscription->items->data[0]->id, 'price' => $price, 'quantity' => 1]]]));
                PlanStories::look($story, 'after', $subscription->id);
            }],
            'start a trial, then let it end' => [[], function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                $end = self::now($subscription) + 5 * self::DAY;
                $story->tell('preview', fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id], ['trial_end' => $end]));
                $stripe->subscriptions->update($subscription->id, ['trial_end' => $end]);
                $story->tell('next', fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id]));
                $story->periodEnds($subscription->id, fn ($times) => $times->trialEnds());
                PlanStories::look($story, 'after the trial', $subscription->id);
            }],
            // Laravel Cashier sends trial_end=now whenever there is no trial.
            'upgrade without a trial that waits for its payment' => [[], function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                $story->chooseCard('pm_card_chargeCustomerFail');
                $price = SubscriptionScenarios::price($stripe, ['unit_amount' => 3000]);
                $story->tell('declined', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $price]], 'payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice', 'trial_end' => 'now']));
                PlanStories::look($story, 'after it was declined', $subscription->id);
                $story->chooseCard('pm_card_visa');
                $story->tell('paid', fn () => $stripe->invoices->pay((string) $stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                PlanStories::look($story, 'after it was paid', $subscription->id);
            }],
            'start a trial and end it at once' => [[], function (Story $story, Subscription $subscription): void {
                $story->stripe->subscriptions->update($subscription->id, ['trial_end' => self::now($subscription) + 5 * self::DAY]);
                $story->tell('ended', fn () => $story->stripe->subscriptions->update($subscription->id, ['trial_end' => 'now']));
                PlanStories::look($story, 'after', $subscription->id);
            }],
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function ofModes(): array
    {
        return [
            'migrate to the flexible billing mode' => self::story(self::mode('classic'), function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                $item = $subscription->items->data[0]->id;
                $flexible = self::mode('flexible');
                $prices = array_map(fn (int $amount): string => SubscriptionScenarios::price($stripe, ['unit_amount' => $amount]), [2000, 500]);
                $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => $prices[0]]]]);
                foreach (['without a mode' => [], 'to the classic one' => self::mode('classic')] as $name => $params) {
                    $story->tell($name, fn () => $stripe->subscriptions->migrate($subscription->id, $params));
                }
                $story->tell('one that is not there', fn () => $stripe->subscriptions->migrate('sub_doesNotExist', $flexible));
                $story->tell('migrated', fn () => $stripe->subscriptions->migrate($subscription->id, $flexible));
                PlanStories::look($story, 'after', $subscription->id);
                $story->tell('again', fn () => $stripe->subscriptions->migrate($subscription->id, $flexible));
                $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => $prices[1]]]]);
                PlanStories::look($story, 'after a change', $subscription->id);
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                PlanStories::look($story, 'after the renewal', $subscription->id);
            }),
            ...(Version::isBefore('2025-09-30.clover') ? [] : ['migrate to itemized discounts' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $coupon = $story->coupon(['percent_off' => 33.3, 'duration' => 'forever']);
                $subscription = $stripe->subscriptions->create(self::mode('flexible') + ['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 1999])]], 'discounts' => [['coupon' => $coupon]]]);
                $story->daysPass(10, $subscription->id);
                $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 4999]);
                $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer]]]);
                $to = fn (string $shown): Closure => fn () => $stripe->subscriptions->migrate($subscription->id, ['billing_mode' => ['type' => 'flexible', 'flexible' => ['proration_discounts' => $shown]]]);
                $story->tell('itemized', $to('itemized'));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('again', $to('itemized'));
                $story->tell('without saying how', fn () => $stripe->subscriptions->migrate($subscription->id, self::mode('flexible')));
                $story->tell('back', $to('included'));
                $story->tell('more', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]], 'proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'after more', $subscription->id);
            }]),
            'migrate a subscription that has a schedule' => self::story(self::mode('classic'), function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                foreach (['classic', 'flexible'] as $type) {
                    $story->tell("schedule with a mode: {$type}", fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->id] + self::mode($type)));
                }
                $schedule = $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->id]);
                $modes = fn (): array => ['subscription' => $stripe->subscriptions->retrieve($subscription->id)->billing_mode->type, 'schedule' => $stripe->subscriptionSchedules->retrieve($schedule->id)->billing_mode->type];
                $story->tell('with a schedule', $modes);
                $story->tell('migrated', fn () => $stripe->subscriptions->migrate($subscription->id, self::mode('flexible')));
                $story->tell('both migrated', $modes);
            }),
            'read a preview again' => self::story(self::mode('classic'), function (Story $story, Subscription $subscription): void {
                $invoices = $story->stripe->invoices;
                $change = ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]], 'proration_date' => self::now($subscription)];
                $made = PlanStories::preview($story->stripe, ['subscription' => $subscription->id], $change);
                $story->stripe->subscriptions->update($subscription->id, ['metadata' => ['size' => 'large']]);
                $story->tell('read again', fn () => $invoices->retrieve((string) $made->id));
                $story->tell('with its payments', fn () => $invoices->retrieve((string) $made->id, ['expand' => ['payments', 'discounts']]));
                $story->tell('its lines', fn () => $invoices->allLines((string) $made->id));
                foreach (['update', 'finalizeInvoice', 'pay', 'sendInvoice', 'voidInvoice', 'markUncollectible', 'delete', 'retrieve', 'allLines'] as $call) {
                    $story->tell($call, fn () => $invoices->$call((string) $made->id));
                }
            }),
            'mistakes in a billing mode' => self::story([], function (Story $story, Subscription $subscription, string $customer): void {
                $stripe = $story->stripe;
                $price = SubscriptionScenarios::price($stripe);
                foreach (['a word' => 'classic', 'nothing' => '', 'no type' => ['foo' => 'bar'], 'another type' => ['type' => 'modern'], 'an empty type' => ['type' => '']] as $name => $mode) {
                    $story->tell($name, fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'billing_mode' => $mode]));
                }
                $story->tell('in an update', fn () => $stripe->subscriptions->update($subscription->id, self::mode('flexible')));
                $usual = Version::isBefore('2025-09-30.clover') ? 'classic' : 'flexible';
                foreach (['classic', 'flexible'] as $type) {
                    $how = $type === $usual ? 'same' : 'other';
                    $story->tell("in a preview, the {$how}", fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id], self::mode($type)));
                    $story->tell("in a preview of a new one, the {$how}", fn () => PlanStories::preview($stripe, ['customer' => $customer], ['items' => [['price' => $price]]] + self::mode($type)));
                }
            }),
        ];
    }

    /**
     * @param  array<string, mixed>  $mode
     * @return Closure(Story): void
     */
    private static function metered(array $mode): Closure
    {
        return function (Story $story) use ($mode): void {
            $stripe = $story->stripe;
            $customer = $story->customer();
            $event = 'stripe_fake_'.bin2hex(random_bytes(4));
            $meter = $stripe->billing->meters->create(['display_name' => 'stripe-fake contract test', 'event_name' => $event, 'default_aggregation' => ['formula' => 'sum']])->id;
            $story->remove(fn () => $stripe->billing->meters->deactivate($meter));
            $prices = array_map(fn (int $amount): string => SubscriptionScenarios::price($stripe, ['unit_amount' => $amount, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter]]), [5, 7, 9]);
            $fixed = SubscriptionScenarios::price($stripe);
            $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $fixed], ...array_map(fn (string $price): array => ['price' => $price], $prices)]] + $mode));
            $items = array_column($subscription->items->data, 'id');
            $stripe->billing->meterEvents->create(['event_name' => $event, 'payload' => ['stripe_customer_id' => $customer, 'value' => '10']]);
            $used = fn (): int => array_sum(array_map(fn ($line): int => $line->amount, PlanStories::preview($stripe, ['subscription' => $subscription->id])->lines->data));
            $story->soon($used, fn (int $sum): bool => $sum > 1000);
            $story->soon($used, fn (int $sum): bool => $sum > 1000); // Stripe can take 45 seconds for the first event of a meter.
            $story->soon($used, fn (int $sum): bool => $sum > 1000);
            $story->tell('next', fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id]));
            $story->tell('clear a price without usage', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $items[0], 'clear_usage' => true]]]));
            $story->tell('clear and keep', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $items[1], 'clear_usage' => true]]]));
            $story->tell('take away and clear', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $items[1], 'deleted' => true, 'clear_usage' => true]]]));
            PlanStories::look($story, 'after the first', $subscription->id);
            $story->tell('take the item away and clear', fn () => $stripe->subscriptionItems->delete($items[2], ['clear_usage' => true]));
            PlanStories::look($story, 'after the second', $subscription->id);
            $story->tell('take away', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $items[3], 'deleted' => true]]]));
            PlanStories::look($story, 'after the third', $subscription->id);
        };
    }

    /**
     * @param  array<string, mixed>  $mode
     * @return Closure(Story): void
     */
    private static function secondTrial(array $mode): Closure
    {
        return function (Story $story) use ($mode): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: true);
            $firstEnd = $stripe->customers->retrieve($customer)->created + 5 * self::DAY - 3600; // The fake goes on an hour later.
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($stripe)]], 'trial_end' => $firstEnd] + $mode);
            $story->daysPass(10, $subscription->id, function ($times): void {
                $times->trialEnds();
                $times->daysPass(5);
            });
            foreach (['in a trial' => 5, 'moved' => 8] as $name => $days) {
                $story->tell($name, fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => self::now($subscription) + $days * self::DAY]));
                PlanStories::look($story, "after {$name}", $subscription->id);
            }
        };
    }

    /** Something that waits for the next invoice. */
    private static function fee(Story $story, Subscription $subscription): void
    {
        $now = self::now($subscription);
        $story->stripe->invoiceItems->create(['customer' => (string) $subscription->customer, 'amount' => 300, 'currency' => 'gbp', 'period' => ['start' => $now, 'end' => $now]]);
    }

    private static function now(Subscription $subscription): int
    {
        return $subscription->created + 10 * self::DAY;
    }

    /**
     * A subscription of which ten days have gone by.
     *
     * @param  array<string, mixed>  $extra
     * @param  Closure(Story, Subscription, string): mixed  $then
     * @return Closure(Story): void
     */
    private static function story(array $extra, Closure $then): Closure
    {
        return function (Story $story) use ($extra, $then): void {
            $customer = $story->customer(hasClock: true);
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]] + $extra);
            $story->daysPass(10, $subscription->id);
            $then($story, $subscription, $customer);
        };
    }
}
