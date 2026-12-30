<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/**
 * Stories about the days on which a subscription begins, is billed and ends, and about changes that wait for a payment.
 *
 * @link https://docs.stripe.com/billing/subscriptions/billing-cycle
 */
final class SubscriptionDayStories
{
    private const DAY = 86400;

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (Version::isBefore('2025-06-30.basil') ? ['classic' => []] : ['classic' => ['billing_mode' => ['type' => 'classic']], 'flexible' => ['billing_mode' => ['type' => 'flexible']]] as $mode => $setting) {
            foreach ([...self::trials(), ...self::waiting()] as $name => [$given, $then]) {
                $stories["{$name}, {$mode}"] = function (Story $story) use ($given, $then, $setting): void {
                    $customer = $story->customer(hasClock: true);
                    $subscription = $story->tell('subscription', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 1500])]]] + $given + $setting));
                    PlanStories::look($story, 'begun', $subscription->id);
                    $then($story, $subscription);
                };
            }
            $stories["preview the end of a new subscription, {$mode}"] = self::ofNew($setting);
            $stories["preview an end now with more, {$mode}"] = self::ofEnd($setting);
            $stories["choose a billing day that does not fit, {$mode}"] = self::ofDays($setting);
            foreach (['same' => 1500, 'dearer' => 3000] as $price => $amount) {
                foreach (['create_prorations', 'none', 'always_invoice'] as $proration) {
                    $stories["restart the billing period in a phase, {$price}, {$proration}, {$mode}"] = self::ofPhase($setting, $amount, $proration);
                }
            }
            $stories["restart the billing period in a phase that begins with one, {$mode}"] = self::ofPhase($setting, 3000, 'create_prorations', days: null);
            $stories["restart the billing period in every phase, {$mode}"] = self::ofPhase($setting, 3000, 'create_prorations', isDefault: true);
        }

        return $stories;
    }

    /** @return array<string, array{array<string, mixed>, Closure(Story, Subscription): mixed}> */
    private static function trials(): array
    {
        $stories = [];
        foreach ([
            'begin a trial some days ago' => ['backdate_start_date' => time() - 5 * self::DAY, 'trial_end' => time() + 10 * self::DAY],
            'begin a trial of some days earlier' => ['backdate_start_date' => time() - 5 * self::DAY, 'trial_period_days' => 10],
            'begin a trial before the billing day' => ['billing_cycle_anchor' => time() + 20 * self::DAY, 'trial_end' => time() + 10 * self::DAY],
            'begin a trial until the billing day' => ['billing_cycle_anchor' => time() + 10 * self::DAY, 'trial_end' => time() + 10 * self::DAY],
            ...(Version::isBefore('2023-10-16') ? [] : ['begin a trial before a day of the month' => ['billing_cycle_anchor_config' => ['day_of_month' => (int) gmdate('j', time() + 15 * self::DAY)], 'trial_period_days' => 5, 'proration_behavior' => 'none']]),
        ] as $name => $given) {
            $stories[$name] = [$given, function (Story $story, Subscription $subscription): void {
                $story->tell('next', fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->trialEnds());
                PlanStories::look($story, 'after the trial', $subscription->id);
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
            }];
        }

        return $stories;
    }

    /** @return array<string, array{array<string, mixed>, Closure(Story, Subscription): mixed}> */
    private static function waiting(): array
    {
        $stories = [];
        foreach ([
            'its end' => ['cancel_at_period_end' => true],
            'metadata' => ['metadata' => ['tier' => 'pro']],
            ...(Version::isBefore('2023-10-16') ? [] : ['a discount' => ['discounts' => true]]),
            'the end of a trial' => ['trial_end' => 'now'],
            'a later trial' => ['trial_end' => time() + 20 * self::DAY],
        ] as $name => $change) {
            $stories["change a plan and {$name} once it is paid"] = [$name === 'the end of a trial' ? ['trial_period_days' => 20] : [], function (Story $story, Subscription $subscription) use ($change): void {
                if (isset($change['discounts'])) {
                    $change['discounts'] = [['coupon' => $story->stripe->coupons->create(['percent_off' => 10, 'duration' => 'forever'])->id]];
                }
                $story->daysPass(5, $subscription->id);
                $story->chooseCard('pm_card_chargeCustomerFail');
                $change += ['payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice', 'items' => [['id' => $subscription->items->data[0]->id, 'price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 3000])]]];
                $changed = $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $change));
                PlanStories::look($story, 'after the change', $subscription->id);
                if ($changed->pending_update !== null) {
                    $story->chooseCard('pm_card_visa');
                    $story->tell('paid', fn () => $story->stripe->invoices->pay((string) $changed->latest_invoice));
                    PlanStories::look($story, 'after that', $subscription->id);
                }
            }];
        }
        $stories['change what cannot wait for a payment'] = [[], function (Story $story, Subscription $subscription): void {
            foreach (['cancel_at' => time() + 10 * self::DAY, 'description' => 'Pro', 'off_session' => true, 'collection_method' => 'charge_automatically', 'default_tax_rates' => ''] as $name => $value) {
                $story->tell($name, fn () => $story->stripe->subscriptions->update($subscription->id, [$name => $value, 'payment_behavior' => 'pending_if_incomplete', 'items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]]));
            }
        }];

        return $stories;
    }

    /** @param  array<string, mixed>  $setting */
    private static function ofNew(array $setting): Closure
    {
        return function (Story $story) use ($setting): void {
            $customer = $story->customer(hasClock: true);
            $isFlexible = $setting !== [] && $setting !== ['billing_mode' => ['type' => 'classic']];
            $monthly = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 1500]);
            $lists = ['one' => [['price' => $monthly]]] + ($isFlexible ? ['two' => [['price' => $monthly], ['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 10000, 'recurring' => ['interval' => 'month', 'interval_count' => 3]])]]] : []);
            $periods = Version::isBefore('2025-07-30.basil') ? [] : ['the first end' => ['cancel_at' => 'min_period_end'], 'the last end' => ['cancel_at' => 'max_period_end']];
            foreach ([
                'now' => ['cancel_now' => 'true'],
                'with its period' => ['cancel_at_period_end' => 'true'],
                'not with its period' => ['cancel_at_period_end' => 'false'],
                'day 10' => ['cancel_at' => time() + 10 * self::DAY],
                'day 45' => ['cancel_at' => time() + 45 * self::DAY],
                'yesterday' => ['cancel_at' => time() - self::DAY],
                'day 10 without prorations' => ['cancel_at' => time() + 10 * self::DAY, 'proration_behavior' => 'none'],
                'day 10 after a trial' => ['cancel_at' => time() + 10 * self::DAY, 'trial_end' => time() + 5 * self::DAY],
                'day 5 in a trial' => ['cancel_at' => time() + 5 * self::DAY, 'trial_end' => time() + 10 * self::DAY],
                'with its trial' => ['cancel_at_period_end' => 'true', 'trial_end' => time() + 10 * self::DAY],
                'both' => ['cancel_at_period_end' => 'true', 'cancel_at' => time() + 10 * self::DAY],
                'prorated from day 3' => ['proration_date' => time() + 3 * self::DAY],
                ...$periods,
            ] as $name => $end) {
                foreach ($lists as $list => $items) {
                    if (! Version::isBefore('2025-03-31.basil')) {
                        $end += $setting;
                    }
                    $story->tell("{$list}, {$name}", fn () => PlanStories::preview($story->stripe, ['customer' => $customer], $end + ['items' => $items]));
                }
            }
        };
    }

    /** @param  array<string, mixed>  $setting */
    private static function ofEnd(array $setting): Closure
    {
        return function (Story $story) use ($setting): void {
            $customer = $story->customer(hasClock: true);
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 1500])]]] + $setting);
            $story->daysPass(10, $subscription->id);
            $anchor = fn (string $type): string|array => Version::isBefore('2026-09-30.endive') ? $type : ['type' => $type];
            foreach ([
                'nothing more' => [],
                'an earlier day' => ['proration_date' => $subscription->start_date + 5 * self::DAY],
                'a day after the period' => ['proration_date' => $subscription->start_date + 50 * self::DAY],
                'a new period' => ['billing_cycle_anchor' => $anchor('now')],
                'the same period' => ['billing_cycle_anchor' => $anchor('unchanged')],
                'another end' => ['cancel_at' => $subscription->start_date + 20 * self::DAY],
                'the end of the period' => ['cancel_at_period_end' => 'true'],
                'not the end of the period' => ['cancel_at_period_end' => 'false'],
                'a trial' => ['trial_end' => $subscription->start_date + 20 * self::DAY],
                'no trial' => ['trial_end' => 'now'],
                'another quantity' => ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 2]]],
                'no proration' => ['proration_behavior' => 'none'],
                'an invoice at once' => ['proration_behavior' => 'always_invoice'],
            ] as $name => $more) {
                $story->tell($name, fn () => PlanStories::preview($story->stripe, ['subscription' => $subscription->id], ['cancel_now' => 'true'] + $more));
            }
        };
    }

    /** @param  array<string, mixed>  $setting */
    private static function ofDays(array $setting): Closure
    {
        return function (Story $story) use ($setting): void {
            $day = (int) gmdate('j', time() + 15 * self::DAY);
            $month = (int) gmdate('n', time() + 75 * self::DAY);
            $prices = array_map(fn (array $recurring): string => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 10000, 'recurring' => $recurring]), [
                'week' => ['interval' => 'week'],
                'day' => ['interval' => 'day'],
                'month' => ['interval' => 'month'],
                'quarter' => ['interval' => 'month', 'interval_count' => 3],
                'year' => ['interval' => 'year'],
            ]);
            foreach ($prices as $name => $price) {
                foreach (['a day' => ['day_of_month' => $day], 'a day of a month' => ['day_of_month' => $day, 'month' => $month]] as $when => $config) {
                    $customer = $story->customer();
                    $given = ['customer' => $customer, 'items' => [['price' => $price]], 'billing_cycle_anchor_config' => $config];
                    $subscription = $story->tell("{$name}, {$when}", fn () => $story->stripe->subscriptions->create($given + $setting));
                    if ($subscription instanceof Subscription) {
                        PlanStories::look($story, "{$name}, {$when}, begun", $subscription->id);
                    }
                }
            }
            $story->tell('a trial after the billing day', fn () => $story->stripe->subscriptions->create(['customer' => $story->customer(), 'items' => [['price' => $prices['month']]], 'billing_cycle_anchor' => time() + 5 * self::DAY, 'trial_end' => time() + 10 * self::DAY] + $setting));
        };
    }

    /**
     * @param  array<string, mixed>  $setting
     * @param  int|null  $days  After how many days the phase begins. With the second period when null.
     * @param  bool  $isDefault  Whether it is a setting of the schedule.
     */
    private static function ofPhase(array $setting, int $amount, string $proration, ?int $days = 10, bool $isDefault = false): Closure
    {
        return function (Story $story) use ($setting, $amount, $proration, $days, $isDefault): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: true);
            $monthly = SubscriptionScenarios::price($stripe, ['unit_amount' => 1500]);
            $first = $days === null ? ScheduleStories::phase($monthly) : ['items' => [['price' => $monthly, 'quantity' => 1]], 'end_date' => time() + $days * self::DAY];
            $second = ScheduleStories::phase($amount === 1500 ? $monthly : SubscriptionScenarios::price($stripe, ['unit_amount' => $amount]), ['proration_behavior' => $proration] + ($isDefault ? [] : ['billing_cycle_anchor' => 'phase_start']));
            $more = ($isDefault ? ['default_settings' => ['billing_cycle_anchor' => 'phase_start']] : []) + $setting;
            $story->tell('trial in it', fn () => $stripe->subscriptionSchedules->create(['customer' => $story->customer(), 'start_date' => 'now', 'phases' => [$second + ['trial' => true]]] + $more));
            $schedule = $story->tell('schedule', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [$first, $second]] + $more));
            $id = (string) $schedule->subscription;
            PlanStories::look($story, 'first phase', $id);
            $story->tell('preview', fn () => PlanStories::preview($stripe, ['subscription' => $id]));
            $story->phaseEnds($schedule->id, fn (ScheduleTimes $times) => $times->phaseEnds());
            PlanStories::look($story, 'second phase', $id);
            $story->tell('schedule then', fn () => $stripe->subscriptionSchedules->retrieve($schedule->id));
        };
    }
}
