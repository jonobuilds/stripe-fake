<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/**
 * Stories about subscriptions that bill some items more often than others.
 *
 * @link https://docs.stripe.com/billing/subscriptions/mixed-interval
 */
final class MixedIntervalStories
{
    private const DAY = 86400;

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        if (Version::isBefore('2025-06-30.basil')) {
            return [];
        }
        $now = Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now'];
        $unchanged = Version::isBefore('2026-09-30.endive') ? 'unchanged' : ['type' => 'unchanged'];

        return [
            ...(Version::isBefore('2026-10-28.endive') ? [] : self::pauses()),
            'mix intervals and renew' => self::story([], function (Story $story, Subscription $subscription): void {
                $story->tell('next', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id]));
                foreach (['a month', 'two months', 'three months'] as $time) {
                    $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                    PlanStories::look($story, "after {$time}", $subscription->id);
                }
            }),
            'mix intervals with a trial' => self::story(['trial_period_days' => 10], function (Story $story, Subscription $subscription): void {
                $story->tell('next', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->trialEnds());
                PlanStories::look($story, 'after the trial', $subscription->id);
            }),
            'mix intervals from another day on' => self::story(['billing_cycle_anchor_config' => ['day_of_month' => 10]], function (Story $story, Subscription $subscription): void {
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'after that day', $subscription->id);
            }),
            'mix intervals from an earlier day on' => self::story(['backdate_start_date' => time() - 40 * self::DAY], function (Story $story, Subscription $subscription): void {
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
            }),
            'mix intervals and change them' => self::story([], function (Story $story, Subscription $subscription, array $prices) use ($now): void {
                $story->daysPass(10, $subscription->id);
                [$monthly, $quarterly] = array_column($subscription->items->data, 'id');
                foreach ([
                    'the monthly one' => ['items' => [['id' => $monthly, 'price' => $prices['monthly, dearer']]]],
                    'the other one' => ['items' => [['id' => $quarterly, 'price' => $prices['quarterly, dearer']]]],
                    'another one' => ['items' => [['price' => $prices['yearly']]]],
                    'another one that does not fit' => ['items' => [['price' => $prices['weekly']]]],
                    'the monthly one to years' => ['items' => [['id' => $monthly, 'price' => $prices['yearly']]]],
                    'the other one to months' => ['items' => [['id' => $quarterly, 'price' => $prices['monthly, dearer']]]],
                    'without the monthly one' => ['items' => [['id' => $monthly, 'deleted' => 'true']]],
                    'without the other one' => ['items' => [['id' => $quarterly, 'deleted' => 'true']]],
                    'paid at once' => ['items' => [['id' => $quarterly, 'price' => $prices['quarterly, dearer']]], 'proration_behavior' => 'always_invoice'],
                    'a new period' => ['billing_cycle_anchor' => $now],
                    'a new period for one that changes' => ['billing_cycle_anchor' => $now, 'items' => [['id' => $quarterly, 'price' => $prices['quarterly, dearer']]]],
                    'cancelled' => ['cancel_now' => 'true'],
                    'a trial' => ['trial_end' => $subscription->start_date + 20 * self::DAY],
                ] as $name => $change) {
                    $story->tell($name, fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], $change));
                }
                $story->tell('another one for good', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['price' => $prices['yearly']]]]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                $story->tell('what recurs', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id, 'preview_mode' => 'recurring']));
                $renewed = $story->stripe->subscriptions->retrieve($subscription->id)->items->data[0]->current_period_start + 5 * self::DAY;
                $story->tell('what that costs', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['proration_date' => $renewed, 'items' => [['id' => $monthly, 'deleted' => 'true']]]));
                $story->tell('without the monthly one for good', fn () => $story->stripe->subscriptions->update($subscription->id, ['proration_date' => $renewed, 'items' => [['id' => $monthly, 'deleted' => true]]]));
            }),
            'mix intervals and start a new period' => self::story([], function (Story $story, Subscription $subscription, array $prices) use ($now): void {
                $story->daysPass(10, $subscription->id);
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['billing_cycle_anchor' => $now, 'proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->daysPass(5, $subscription->id);
                $story->tell('and one item too', fn () => $story->stripe->subscriptions->update($subscription->id, ['billing_cycle_anchor' => $now, 'items' => [['id' => $subscription->items->data[1]->id, 'price' => $prices['quarterly, dearer']]]]));
                PlanStories::look($story, 'after both', $subscription->id);
            }),
            'mix intervals and start a trial' => self::story([], function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['trial_end' => $subscription->start_date + 20 * self::DAY]));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->trialEnds());
                PlanStories::look($story, 'after the trial', $subscription->id);
            }),
            'mix intervals and end with the period' => self::story(['cancel_at_period_end' => 'true'], function (Story $story, Subscription $subscription): void {
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->ends());
                PlanStories::look($story, 'ended', $subscription->id);
            }),
            'mix intervals and end on a day' => self::story(['cancel_at' => time() + 45 * self::DAY], function (Story $story, Subscription $subscription): void {
                $story->tell('next', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->ends());
                PlanStories::look($story, 'ended', $subscription->id);
            }),
            'mix intervals and end later' => self::story([], function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                foreach (['day 45' => $subscription->start_date + 45 * self::DAY, 'day 20' => $subscription->start_date + 20 * self::DAY, 'the first end' => 'min_period_end', 'the last end' => 'max_period_end', 'the last day billed' => 'max_billed_until'] as $name => $time) {
                    if (is_int($time) || ! Version::isBefore('2025-07-30.basil')) {
                        $story->tell($name, fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['cancel_at' => $time]));
                    }
                }
                $story->tell('ends on day 45', fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => $subscription->start_date + 45 * self::DAY]));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('goes on', fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => '']));
                PlanStories::look($story, 'as before', $subscription->id);
                $story->tell('cancelled', fn () => $story->stripe->subscriptions->cancel($subscription->id, ['prorate' => true, 'invoice_now' => true]));
                PlanStories::look($story, 'ended', $subscription->id);
            }),
            'mix intervals and end at once although it was going to end' => self::story([], function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => $subscription->start_date + 45 * self::DAY]);
                $story->tell('cancelled', fn () => $story->stripe->subscriptions->cancel($subscription->id, ['prorate' => true]));
                PlanStories::look($story, 'ended', $subscription->id);
            }),
            'mix intervals and pause after the trial' => self::story(['trial_period_days' => 5, 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']]], function (Story $story, Subscription $subscription) use ($unchanged): void {
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->trialEnds(), hoursLater: 0);
                $story->daysPass(4, $subscription->id);
                $card = $story->stripe->paymentMethods->attach('pm_card_visa', ['customer' => (string) $subscription->customer])->id;
                $story->stripe->customers->update((string) $subscription->customer, ['invoice_settings' => ['default_payment_method' => $card]]);
                $story->tell('goes on', fn () => $story->stripe->subscriptions->resume($subscription->id, ['billing_cycle_anchor' => $unchanged, 'proration_behavior' => 'create_prorations']));
                PlanStories::look($story, 'after that', $subscription->id);
            }, card: null),
            'intervals that fit together' => function (Story $story): void {
                $stripe = $story->stripe;
                $price = fn (string $interval, int $count): string => SubscriptionScenarios::price($stripe, ['recurring' => ['interval' => $interval, 'interval_count' => $count]]);
                foreach ([
                    'a day and three months' => [['day', 1], ['month', 3]], 'a week and 14 days' => [['week', 1], ['day', 14]], 'a day and a week' => [['day', 1], ['week', 1]],
                    'a year, 12 months and a month' => [['year', 1], ['month', 12], ['month', 1]], 'two and six months' => [['month', 2], ['month', 6]],
                    'a week and a month' => [['week', 1], ['month', 1]], 'two and three months' => [['month', 2], ['month', 3]], 'three days and a week' => [['day', 3], ['week', 1]],
                    'five months and a year' => [['month', 5], ['year', 1]], 'thirty days and a month' => [['day', 30], ['month', 1]], 'seven days and a year' => [['day', 7], ['year', 1]],
                ] as $name => $intervals) {
                    $items = array_map(fn (array $one): array => ['price' => $price(...$one)], $intervals);
                    $story->tell($name, fn () => $stripe->subscriptions->create(['customer' => $story->customer(), 'items' => $items, 'billing_mode' => ['type' => 'flexible']]));
                }
                $items = [['price' => $price('month', 1)], ['price' => $price('year', 1)]];
                $story->tell('classic', fn () => $stripe->subscriptions->create(['customer' => $story->customer(), 'items' => $items, 'billing_mode' => ['type' => 'classic']]));
                $lines = array_map(fn (array $item): array => $item + ['quantity' => 1], $items);
                $story->tell('in Checkout', fn () => $stripe->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://example.com', 'line_items' => $lines]));
                $story->tell('in a payment link', fn () => $stripe->paymentLinks->create(['line_items' => $lines]));
            },
            'quote with mixed intervals' => self::ofQuote(),
            'schedule with mixed intervals' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $prices = self::prices($story);
                $schedule = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'billing_mode' => ['type' => 'flexible'], 'phases' => [
                    ['items' => [['price' => $prices['monthly']], ['price' => $prices['quarterly']]], 'duration' => ['interval' => 'month', 'interval_count' => 2]],
                    ['items' => [['price' => $prices['monthly, dearer']], ['price' => $prices['quarterly']]]],
                ]]));
                $id = (string) $schedule->subscription;
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->renews());
                ScheduleStories::look($story, 'renewed', $schedule->id);
                $story->phaseEnds($schedule->id, fn (ScheduleTimes $times) => $times->phaseEnds());
                ScheduleStories::look($story, 'second phase', $schedule->id);
            },
            'schedule without an end with mixed intervals' => function (Story $story): void {
                $prices = self::prices($story);
                foreach (['monthly first' => ['monthly', 'quarterly'], 'quarterly first' => ['quarterly', 'monthly']] as $name => $order) {
                    $items = array_map(fn (string $price): array => ['price' => $prices[$price]], $order);
                    $later = array_map(fn (string $price): array => ['price' => $prices["{$price}, dearer"]], $order);
                    $schedules = $story->stripe->subscriptionSchedules;
                    $mode = ['billing_mode' => ['type' => 'flexible']];
                    $story->tell($name, fn () => $schedules->create(['customer' => $story->customer(), 'start_date' => 'now', 'phases' => [['items' => $items]]] + $mode));
                    $subscription = $story->stripe->subscriptions->create(['customer' => $story->customer(), 'items' => $items] + $mode);
                    $schedule = $story->tell("{$name}, from a subscription", fn () => $schedules->create(['from_subscription' => $subscription->id]));
                    $story->tell("{$name}, with a new phase", fn () => $schedules->update($schedule->id, ['phases' => [['items' => $items, 'start_date' => $schedule->phases[0]->start_date, 'end_date' => $schedule->phases[0]->end_date], ['items' => $later]]]));
                    $trial = $story->stripe->subscriptions->create(['customer' => $story->customer(), 'items' => $items, 'trial_period_days' => 5] + $mode);
                    $story->tell("{$name}, from one with a trial", fn () => $schedules->create(['from_subscription' => $trial->id]));
                }
            },
            ...self::ofTwoPlans(),
            'bill usage every week and a plan every four weeks' => self::ofUsage(4, 1),
            'bill usage every four weeks and a plan every week' => self::ofUsage(1, 4),
            'bill usage and a plan every week' => self::ofUsage(1, 1),
            'bill usage and a plan every week, classic' => self::ofUsage(1, 1, 'classic'),
            'start a trial with usage' => self::ofUsage(1, 1, startsTrial: true),
            'start a trial with usage, classic' => self::ofUsage(1, 1, 'classic', startsTrial: true),
            'start a trial with usage every week and a plan every four weeks' => self::ofUsage(4, 1, startsTrial: true),
            ...self::ofUnpaid(),
            'change one of two plans in a new period' => function (Story $story) use ($now): void {
                $stripe = $story->stripe;
                $prices = self::prices($story);
                $subscription = $stripe->subscriptions->create(['customer' => $story->customer(hasClock: true), 'billing_mode' => ['type' => 'flexible'], 'items' => [['price' => $prices['monthly']], ['price' => $prices['monthly, dearer']]]]);
                $story->daysPass(10, $subscription->id);
                $change = ['billing_cycle_anchor' => $now, 'items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]];
                $story->tell('preview', fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id], $change));
                $story->tell('changed', fn () => $stripe->subscriptions->update($subscription->id, $change));
                PlanStories::look($story, 'after that', $subscription->id);
            },
            'end within a period with something that waits' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'billing_mode' => ['type' => 'flexible'], 'items' => [['price' => self::prices($story)['monthly']]], 'cancel_at' => time() + 45 * self::DAY]);
                $story->daysPass(5, $subscription->id);
                $stripe->invoiceItems->create(['customer' => $customer, 'subscription' => $subscription->id, 'amount' => 700, 'currency' => 'gbp']);
                $story->tell('next', fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
            },
        ];
    }

    /** @return array<string, string> */
    private static function prices(Story $story): array
    {
        $price = fn (int $amount, string $interval, int $count = 1): string => SubscriptionScenarios::price($story->stripe, ['unit_amount' => $amount, 'recurring' => ['interval' => $interval, 'interval_count' => $count]]);

        return ['monthly' => $price(1500, 'month'), 'monthly, dearer' => $price(3000, 'month'), 'quarterly' => $price(10000, 'month', 3), 'quarterly, dearer' => $price(20000, 'month', 3), 'yearly' => $price(50000, 'year'), 'weekly' => $price(300, 'week')];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  Closure(Story, Subscription, array<string, string>): void  $steps
     */
    private static function story(array $params, Closure $steps, ?string $card = 'pm_card_visa'): Closure
    {
        return function (Story $story) use ($params, $steps, $card): void {
            $customer = $story->customer($card, hasClock: true);
            $prices = self::prices($story);
            $subscription = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'billing_mode' => ['type' => 'flexible'], 'items' => [['price' => $prices['monthly']], ['price' => $prices['quarterly']]]] + $params));
            PlanStories::look($story, 'at first', $subscription->id);
            $steps($story, $subscription, $prices);
        };
    }

    /** @return array<string, Closure(Story): void> Every item is billed as often, in both billing modes. */
    private static function ofTwoPlans(): array
    {
        $stories = [];
        foreach (['classic', 'flexible'] as $mode) {
            $start = function (Story $story, array $prices) use ($mode): Subscription {
                $subscription = $story->stripe->subscriptions->create(['customer' => $story->customer(hasClock: true), 'billing_mode' => ['type' => $mode], 'items' => [['price' => $prices['monthly']], ['price' => $prices['monthly, dearer']]]]);
                $story->daysPass(10, $subscription->id);

                return $subscription;
            };
            $change = fn (Subscription $subscription, int $quantity): array => ['items' => array_map(fn (string $id): array => ['id' => $id, 'quantity' => $quantity], array_column($subscription->items->data, 'id'))];
            $stories["change two plans at once, {$mode}"] = function (Story $story) use ($start, $change): void {
                $subscription = $start($story, self::prices($story));
                foreach (['both' => [], 'both and an end' => ['cancel_at' => $subscription->start_date + 20 * self::DAY], 'both and a later end' => ['cancel_at' => $subscription->start_date + 45 * self::DAY], 'both and a trial' => ['trial_end' => $subscription->start_date + 20 * self::DAY]] as $name => $more) {
                    $story->tell($name, fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], $change($subscription, 2) + $more));
                }
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $change($subscription, 2)));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('cancelled', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['cancel_now' => 'true']));
                $story->tell('changed again', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], $change($subscription, 3)));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
            };
            $stories["change, shorten and cancel two plans, {$mode}"] = function (Story $story) use ($start, $change): void {
                $subscription = $start($story, self::prices($story));
                $id = $subscription->id;
                $story->tell('changed and paid', fn () => $story->stripe->subscriptions->update($id, $change($subscription, 2) + ['proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'after that', $id);
                $story->tell('ends earlier', fn () => $story->stripe->subscriptions->update($id, ['cancel_at' => $subscription->start_date + 20 * self::DAY]));
                PlanStories::look($story, 'ends', $id);
                $story->tell('goes on', fn () => $story->stripe->subscriptions->update($id, ['cancel_at' => '']));
                PlanStories::look($story, 'as before', $id);
                $story->tell('cancelled', fn () => $story->stripe->subscriptions->cancel($id, ['prorate' => true, 'invoice_now' => true]));
                PlanStories::look($story, 'ended', $id);
            };
        }

        return $stories;
    }

    /** A subscription that began in the past, because Stripe counts no usage in the future. */
    private static function ofUsage(int $weeksOfPlan, int $weeksOfUsage, string $mode = 'flexible', bool $startsTrial = false): Closure
    {
        return function (Story $story) use ($weeksOfPlan, $weeksOfUsage, $mode, $startsTrial): void {
            $stripe = $story->stripe;
            $clocks = $stripe->testHelpers->testClocks;
            $start = intdiv(time(), 60) * 60 - 33 * self::DAY;
            $clock = $clocks->create(['frozen_time' => $start, 'name' => 'stripe-fake contract test'])->id;
            $story->remove(fn () => $clocks->delete($clock));
            $customer = $stripe->customers->create(['test_clock' => $clock, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa'], 'description' => 'stripe-fake contract test'])->id;
            $story->follow($customer);
            $event = 'stripe_fake_'.bin2hex(random_bytes(4));
            $meter = $stripe->billing->meters->create(['display_name' => 'stripe-fake contract test', 'event_name' => $event, 'default_aggregation' => ['formula' => 'sum']])->id;
            $story->remove(fn () => $stripe->billing->meters->deactivate($meter));
            $plan = SubscriptionScenarios::price($stripe, ['unit_amount' => 4000, 'recurring' => ['interval' => 'week', 'interval_count' => $weeksOfPlan]]);
            $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 6000, 'recurring' => ['interval' => 'week', 'interval_count' => $weeksOfPlan]]);
            $usage = SubscriptionScenarios::price($stripe, ['unit_amount' => 9, 'recurring' => ['interval' => 'week', 'interval_count' => $weeksOfUsage, 'usage_type' => 'metered', 'meter' => $meter]]);
            $go = function (int $days) use ($story, $clocks, $clock, $start): void {
                $clocks->advance($clock, ['frozen_time' => $start + $days * self::DAY + 7200]);
                do {
                    sleep($story->isReal() ? 2 : 0);
                } while ($clocks->retrieve($clock)->status !== 'ready');
            };
            $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $plan], ['price' => $usage]], 'billing_mode' => ['type' => $mode]]));
            PlanStories::look($story, 'at first', $subscription->id);
            $used = 0;
            $use = function (int $day, int $value) use ($story, $stripe, $meter, $event, $customer, $start, $go, &$used): void {
                $go($day + 1);
                $stripe->billing->meterEvents->create(['event_name' => $event, 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $value], 'timestamp' => $start + $day * self::DAY]);
                $used += $value;
                for ($tries = 0; $tries < 90 && $story->isReal() && array_sum(array_column($stripe->billing->meters->allEventSummaries($meter, ['customer' => $customer, 'start_time' => $start, 'end_time' => $start + ($day + 1) * self::DAY])->data, 'aggregated_value')) < $used; $tries++) {
                    sleep(2);
                }
            };
            $use(3, 10);
            $go(8);
            PlanStories::look($story, 'second week', $subscription->id);
            $use(9, 20);
            $licensed = $subscription->items->data[0]->id;
            $now = Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now'];
            foreach ([
                'next' => [],
                'dearer' => ['items' => [['id' => $licensed, 'price' => $dearer]]],
                'a new period' => ['billing_cycle_anchor' => $now],
                'dearer in a new period' => ['billing_cycle_anchor' => $now, 'items' => [['id' => $licensed, 'price' => $dearer]]],
                'a trial' => ['trial_end' => $start + 20 * self::DAY],
                'cancelled' => ['cancel_now' => 'true'],
                'ends soon' => ['cancel_at' => $start + 12 * self::DAY],
                'without the usage' => ['items' => [['id' => $subscription->items->data[1]->id, 'deleted' => 'true']]],
                'without the plan' => ['items' => [['id' => $licensed, 'deleted' => 'true']]],
            ] as $name => $change) {
                $story->tell($name, fn () => PlanStories::preview($stripe, ['subscription' => $subscription->id], $change));
            }
            if ($startsTrial) {
                $story->tell('trial', fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => $start + 20 * self::DAY]));
                PlanStories::look($story, 'in the trial', $subscription->id);
            }
            $use(16, 40);
            if ($startsTrial) {
                $go(20);
                PlanStories::look($story, 'after the trial', $subscription->id);
            }
            $go(29);
            PlanStories::look($story, 'fifth week', $subscription->id);
            $use(30, 80);
            $story->tell('ended', fn () => $stripe->subscriptions->cancel($subscription->id, ['invoice_now' => true, 'prorate' => true]));
            PlanStories::look($story, 'after that', $subscription->id);
        };
    }

    /** @return array<string, Closure(Story): void> A trial for a subscription whose renewal was not paid. */
    private static function ofUnpaid(): array
    {
        $stories = [];
        foreach (['classic', 'flexible'] as $mode) {
            $stories["start a trial after a payment failed, {$mode}"] = function (Story $story) use ($mode): void {
                $stripe = $story->stripe;
                $customer = $story->customer('pm_card_chargeCustomerFail', hasClock: true);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'billing_mode' => ['type' => $mode], 'items' => [['price' => self::prices($story)['monthly']]], 'trial_period_days' => 5]);
                $id = $subscription->id;
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->failsToRenew(), hoursLater: 1);
                PlanStories::look($story, 'not paid', $id);
                $open = (string) $stripe->subscriptions->retrieve($id)->latest_invoice;
                $change = ['trial_end' => $subscription->start_date + 20 * self::DAY];
                $story->tell('preview', fn () => PlanStories::preview($stripe, ['subscription' => $id], $change));
                $story->tell('trial', fn () => $stripe->subscriptions->update($id, $change + ['proration_behavior' => 'none']));
                PlanStories::look($story, 'in the trial', $id);
                $story->chooseCard('pm_card_visa');
                $story->tell('paid', fn () => $stripe->invoices->pay($open));
                PlanStories::look($story, 'after that', $id);
                $story->periodEnds($id, fn (SubscriptionTimes $times) => $times->trialEnds());
                PlanStories::look($story, 'after the trial', $id);
            };
        }

        return $stories;
    }

    /** @return array<string, Closure(Story): void> */
    private static function pauses(): array
    {
        $unchanged = ['billing_cycle_anchor' => ['type' => 'unchanged']];
        $stories = [];
        foreach ([
            'from now' => ['payment_behavior' => 'resume_on_payment_success'],
            'with their days' => $unchanged,
            'with their days, paid at once' => $unchanged + ['proration_behavior' => 'always_invoice', 'payment_behavior' => 'resume_on_payment_success'],
            'without prorations' => ['proration_behavior' => 'none'],
        ] as $name => $how) {
            foreach (['' => 5, ' in a later period' => 40] as $when => $days) {
                $stories["mix intervals, pause and resume {$name}{$when}"] = self::story([], function (Story $story, Subscription $subscription) use ($how, $days): void {
                    $subscriptions = $story->stripe->subscriptions;
                    $story->daysPass(10, $subscription->id);
                    $story->tell('paused', fn () => $subscriptions->pause($subscription->id));
                    PlanStories::look($story, 'after that', $subscription->id);
                    $story->daysPass($days, $subscription->id);
                    $story->tell('goes on', fn () => $subscriptions->resume($subscription->id, $how));
                    PlanStories::look($story, 'then', $subscription->id);
                    $story->tell('next', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id]));
                });
            }
        }
        $stories['mix intervals and pause for the whole periods'] = self::story([], function (Story $story, Subscription $subscription): void {
            $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews(), hoursLater: 1);
            $story->daysPass(5, $subscription->id);
            $story->tell('paused', fn () => $story->stripe->subscriptions->pause($subscription->id, ['bill_for' => ['unused_time_from' => ['type' => 'item_current_period_start']], 'invoicing_behavior' => 'invoice']));
            PlanStories::look($story, 'after that', $subscription->id);
        });
        $stories['pause and resume from a day'] = self::story([], function (Story $story, Subscription $subscription) use ($unchanged): void {
            $subscriptions = $story->stripe->subscriptions;
            $story->daysPass(10, $subscription->id);
            $subscriptions->pause($subscription->id);
            $story->daysPass(8, $subscription->id);
            $story->tell('from the start', fn () => $subscriptions->resume($subscription->id, ['proration_date' => $subscription->start_date + 14 * self::DAY]));
            $story->tell('goes on', fn () => $subscriptions->resume($subscription->id, $unchanged + ['proration_date' => $subscription->start_date + 14 * self::DAY]));
            PlanStories::look($story, 'then', $subscription->id);
        });

        return $stories;
    }

    private static function ofQuote(): Closure
    {
        return function (Story $story): void {
            $quotes = $story->stripe->quotes;
            $prices = self::prices($story);
            foreach (['monthly first' => ['monthly', 'quarterly'], 'quarterly first' => ['quarterly', 'monthly']] as $name => $order) {
                $quote = $story->tell($name, fn () => $quotes->create(['customer' => $story->customer(), 'subscription_data' => ['billing_mode' => ['type' => 'flexible']], 'line_items' => array_map(fn (string $price): array => ['price' => $prices[$price]], $order)]));
                $quotes->finalizeQuote($quote->id);
                $accepted = $story->tell("{$name}, accepted", fn () => $quotes->accept($quote->id));
                PlanStories::look($story, "{$name}, after that", (string) $accepted->subscription);
            }
            $story->tell('intervals that do not fit', fn () => $quotes->create(['customer' => $story->customer(), 'subscription_data' => ['billing_mode' => ['type' => 'flexible']], 'line_items' => [['price' => $prices['weekly']], ['price' => $prices['monthly']]]]));
            $story->tell('classic', fn () => $quotes->create(['customer' => $story->customer(), 'subscription_data' => ['billing_mode' => ['type' => 'classic']], 'line_items' => [['price' => $prices['monthly']], ['price' => $prices['yearly']]]]));
        };
    }
}
