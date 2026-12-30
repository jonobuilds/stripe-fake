<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/** Stories about changes that meet something else: an end, a trial, a schedule, usage, or what waits for the next invoice. */
final class ChangeStories
{
    private const DAY = 24 * 60 * 60;

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (ModeStories::hasModes() ? ['classic', 'flexible'] : [''] as $mode) {
            $extra = $mode === '' ? [] : ['billing_mode' => ['type' => $mode]];
            foreach (self::inEveryMode() as $name => [$more, $then]) {
                $stories[$mode === '' ? $name : "{$name} ({$mode})"] = self::story($more + $extra, $then);
            }
            $stories['start with an end before the trial'.($mode === '' ? '' : " ({$mode})")] = function (Story $story) use ($extra): void {
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($story->stripe);
                $id = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'trial_end' => time() + 20 * self::DAY, 'cancel_at' => time() + 10 * self::DAY] + $extra))->id;
                PlanStories::look($story, 'after', $id);
            };
            if (Version::has('Billing\Meter')) {
                $stories['change a price with a meter'.($mode === '' ? '' : " ({$mode})")] = self::meter($extra);
            }
        }

        return $stories + (Version::isBefore('2025-03-31.basil') ? ['change a price with usage records' => self::records()] : ['schedule a price with a meter' => self::meterInSchedule()]);
    }

    /** @return array<string, array{array<string, mixed>, Closure(Story, Subscription): mixed}> */
    private static function inEveryMode(): array
    {
        $trial = ['trial_period_days' => 20];
        $waits = ['payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice'];
        $dearer = fn (Story $story, Subscription $subscription, array $price = ['unit_amount' => 3000]): array => ['items' => [['id' => $subscription->items->data[0]->id, 'price' => SubscriptionScenarios::price($story->stripe, $price)]]];

        return [
            'change a plan that ends on a day' => [[], function (Story $story, Subscription $subscription) use ($dearer): void {
                self::endsOnDay15($story, $subscription);
                $story->tell('now', fn () => self::previewed($story, $subscription, ['cancel_now' => true]));
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $dearer($story, $subscription)));
                PlanStories::look($story, 'after the change', $subscription->id);
            }],
            'start a trial in a plan that ends on a day' => [[], function (Story $story, Subscription $subscription): void {
                self::endsOnDay15($story, $subscription);
                $story->tell('in a trial', fn () => $story->stripe->subscriptions->update($subscription->id, ['trial_end' => $subscription->created + 12 * self::DAY]));
                PlanStories::look($story, 'after', $subscription->id);
            }],
            'cancel a plan that ends on a day' => [[], function (Story $story, Subscription $subscription): void {
                self::endsOnDay15($story, $subscription);
                $story->tell('cancelled', fn () => $story->stripe->subscriptions->cancel($subscription->id, ['prorate' => true]));
                PlanStories::look($story, 'after', $subscription->id);
            }],
            'go on with a plan that would end on a day' => [[], function (Story $story, Subscription $subscription): void {
                self::endsOnDay15($story, $subscription);
                $story->daysPass(1, $subscription->id);
                $story->tell('goes on', fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => '']));
                PlanStories::look($story, 'after', $subscription->id);
                $story->tell('now', fn () => self::previewed($story, $subscription, ['cancel_now' => true]));
            }],
            'change to weeks within a month' => [[], function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                $weekly = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 300, 'recurring' => ['interval' => 'week']]);
                $change = ['items' => [['id' => $subscription->items->data[0]->id, 'price' => $weekly]]];
                $story->tell('preview', fn () => self::previewed($story, $subscription, $change));
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $change));
                PlanStories::look($story, 'after', $subscription->id);
            }],
            'start a new period with something that waits' => [[], self::withFee(fn (): array => ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now']])],
            'start a new period with something that waits since yesterday' => [[], self::withFee(fn (): array => ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now']], daysLater: 1)],
            'change to years with something that waits' => [[], self::withFee(fn (Story $story, Subscription $subscription): array => $dearer($story, $subscription, ['unit_amount' => 9000, 'recurring' => ['interval' => 'year']]))],
            'pay a change at once with something that waits' => [[], self::withFee(fn (Story $story, Subscription $subscription): array => $dearer($story, $subscription) + ['proration_behavior' => 'always_invoice'])],
            'pay a change first with something that waits' => [[], self::withFee(fn (Story $story, Subscription $subscription): array => $dearer($story, $subscription) + $waits)],
            'pay a new period first with something that waits' => [[], self::withFee(fn (Story $story, Subscription $subscription): array => ['billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now']] + $dearer($story, $subscription) + $waits)],
            'end a trial with something that waits' => [$trial, self::withFee(fn (): array => ['trial_end' => 'now'])],
            'end a plan before its trial' => [$trial, function (Story $story, Subscription $subscription): void {
                foreach (['day 12' => 12, 'day 15' => 15] as $name => $day) {
                    $story->tell($name, fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => $subscription->created + $day * self::DAY]));
                    PlanStories::look($story, "after {$name}", $subscription->id);
                }
                $story->tell('goes on', fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => '']));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('next', fn () => self::previewed($story, $subscription));
                foreach (['trial over', 'renewed'] as $step) {
                    $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $step === 'renewed' ? $times->renews() : $times->trialEnds());
                    PlanStories::look($story, $step, $subscription->id);
                }
            }],
            'start a trial in a schedule' => [[], function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                $schedule = $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->id])->id;
                $moved = ['later' => 40, 'in a trial' => 15];
                foreach ($moved as $name => $day) {
                    $story->tell($name, fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => $subscription->created + $day * self::DAY]));
                }
                $story->tell('schedule', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
                $story->daysPass(2, $subscription->id);
                $story->tell('moved', fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => $subscription->created + 18 * self::DAY - 3600])); // The fake goes on an hour later.
                $story->tell('schedule after that', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
                $story->daysPass(8, $subscription->id, function (SubscriptionTimes $times): void {
                    $times->trialEnds();
                    $times->daysPass(2);
                });
                $story->tell('metadata', fn () => $stripe->subscriptions->update($subscription->id, ['metadata' => ['a' => 'b']]));
                $story->tell('schedule after the trial', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
                PlanStories::look($story, 'after the trial', $subscription->id);
                $story->phaseEnds($schedule, fn (ScheduleTimes $times) => $times->phaseEnds());
                $story->tell('schedule at the end', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
                PlanStories::look($story, 'at the end', $subscription->id);
            }],
            'schedule from a subscription in a trial' => [$trial, function (Story $story, Subscription $subscription): void {
                $stripe = $story->stripe;
                $schedule = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->id]))->id;
                $story->daysPass(1, $subscription->id);
                $story->tell('ended', fn () => $stripe->subscriptions->update($subscription->id, ['trial_end' => 'now']));
                $story->tell('schedule', fn () => $stripe->subscriptionSchedules->retrieve($schedule));
                PlanStories::look($story, 'after', $subscription->id);
            }],
        ];
    }

    /** @param  array<string, mixed>  $change */
    private static function previewed(Story $story, Subscription $subscription, array $change = []): mixed
    {
        return PlanStories::preview($story->stripe, ['subscription' => $subscription->id], $change);
    }

    private static function endsOnDay15(Story $story, Subscription $subscription): void
    {
        $story->tell('ends on day 15', fn () => $story->stripe->subscriptions->update($subscription->id, ['cancel_at' => $subscription->created + 15 * self::DAY]));
    }

    /**
     * A change of a subscription for which a fee waits.
     *
     * @param  Closure(Story, Subscription): array<string, mixed>  $change
     */
    private static function withFee(Closure $change, int $daysLater = 0): Closure
    {
        return function (Story $story, Subscription $subscription) use ($change, $daysLater): void {
            $now = $subscription->created + 10 * self::DAY;
            $story->stripe->invoiceItems->create(['customer' => (string) $subscription->customer, 'subscription' => $subscription->id, 'amount' => 300, 'currency' => 'gbp', 'description' => 'Fee', 'period' => ['start' => $now, 'end' => $now]]);
            if ($daysLater > 0) {
                $story->daysPass($daysLater, $subscription->id);
            }
            $params = $change($story, $subscription);
            if (! isset($params['payment_behavior'])) {
                $story->tell('preview', fn () => self::previewed($story, $subscription, $params));
            }
            $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, $params));
            PlanStories::look($story, 'after', $subscription->id);
        };
    }

    /** @param  array<string, mixed>  $extra */
    private static function meter(array $extra): Closure
    {
        return function (Story $story) use ($extra): void {
            $stripe = $story->stripe;
            $customer = $story->customer();
            [$event, $prices] = self::pricesOfMeter($story);
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $prices[0]]]] + $extra);
            $item = $subscription->items->data[0]->id;
            $isUsed = fn (int $amount): Closure => fn ($preview): bool => array_sum(array_column($preview->lines->data, 'amount')) === $amount;
            $use = function (int $value, int $amount) use ($story, $stripe, $event, $customer, $subscription, $isUsed): void {
                $stripe->billing->meterEvents->create(['event_name' => $event, 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $value]]);
                for ($tries = 0; $tries < 6; $tries++) { // Stripe can take a minute for the first event of a meter.
                    $story->soon(fn () => self::previewed($story, $subscription), $isUsed($amount));
                }
            };
            $nextMinute = fn (): int => $story->isReal() ? sleep(62 - (int) date('s')) : 0;
            $use(10, 90);
            $story->tell('before', fn () => self::previewed($story, $subscription));
            $change = fn (string $price): array => ['items' => [['id' => $item, 'price' => $price]]];
            $nextMinute(); // Stripe counts the whole minute of a change for the new price.
            $story->tell('preview', fn () => self::previewed($story, $subscription, $change($prices[1])));
            $story->tell('changed', fn () => $stripe->subscriptions->update($subscription->id, $change($prices[1])));
            PlanStories::look($story, 'after the change', $subscription->id);
            $story->tell('next', fn () => self::previewed($story, $subscription));
            $isFlexible = ($subscription->billing_mode->type ?? 'classic') === 'flexible';
            $use(3, $isFlexible ? 150 : 60);
            $story->tell('used again', fn () => array_map(fn ($line): array => [$line->amount, $line->quantity], self::previewed($story, $subscription)->lines->data));
            $nextMinute();
            $story->tell('without prorations', fn () => $stripe->subscriptions->update($subscription->id, $change($prices[0]) + ['proration_behavior' => 'none']));
            $story->tell('next after that', fn () => array_map(fn ($line): array => [$line->amount, $line->quantity], self::previewed($story, $subscription)->lines->data));
            $story->tell('not by usage', fn () => $stripe->subscriptions->update($subscription->id, $change(SubscriptionScenarios::price($stripe))));
        };
    }

    /** Usage records, which newer API versions do not have. */
    private static function records(): Closure
    {
        return function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer();
            $metered = fn (int $amount): string => SubscriptionScenarios::price($stripe, ['unit_amount' => $amount, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered']]);
            $fixed = SubscriptionScenarios::price($stripe);
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $fixed], ['price' => $metered(9)]]]);
            [$licensed, $item] = array_column($subscription->items->data, 'id');
            $take = ['items' => [['id' => $item, 'deleted' => true]]];
            $story->tell('take away without usage', fn () => $stripe->subscriptions->update($subscription->id, $take));
            $stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 10, 'timestamp' => time()]);
            $story->tell('take away', fn () => $stripe->subscriptions->update($subscription->id, $take));
            $story->tell('take the item away', fn () => $stripe->subscriptionItems->delete($item));
            $story->tell('changed', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => $metered(20)]]]));
            $story->soon(fn () => self::previewed($story, $subscription), fn ($preview): bool => $preview->total === 1200);
            $story->tell('next', fn () => self::previewed($story, $subscription));
            $story->tell('not by usage', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 500])]]]));
            $story->tell('by usage', fn () => $stripe->subscriptions->update($subscription->id, ['items' => [['id' => $licensed, 'price' => $metered(5)]]]));
            $story->tell('take away and clear', fn () => $stripe->subscriptionItems->delete($item, ['clear_usage' => true]));
            $phase = fn (array $more): array => ['customer' => $customer, 'start_date' => 'now', 'phases' => [['items' => [['price' => $metered(9)] + $more], 'iterations' => 1]]];
            $story->tell('in a schedule', fn () => $stripe->subscriptionSchedules->create($phase([])));
            $story->tell('in a schedule with a quantity', fn () => $stripe->subscriptionSchedules->create($phase(['quantity' => 1])));
        };
    }

    private static function meterInSchedule(): Closure
    {
        return function (Story $story): void {
            $stripe = $story->stripe;
            $customer = $story->customer();
            [, $prices] = self::pricesOfMeter($story);
            $phase = fn (array $more): array => ['customer' => $customer, 'start_date' => 'now', 'phases' => [['items' => [['price' => $prices[0]] + $more], 'end_date' => time() + 31 * self::DAY]]];
            $schedule = $story->tell('created', fn () => $stripe->subscriptionSchedules->create($phase([])));
            $story->tell('changed', fn () => $stripe->subscriptionSchedules->update($schedule->id, ['phases' => [['items' => [['price' => $prices[0]]], 'start_date' => $schedule->phases[0]->start_date, 'end_date' => $schedule->phases[0]->end_date, 'metadata' => ['a' => 'b']]]]));
            $story->tell('with a quantity', fn () => $stripe->subscriptionSchedules->create($phase(['quantity' => 1])));
            $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $prices[1]]]]);
            $story->tell('of a subscription', fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription->id]));
        };
    }

    /** @return array{string, list<string>} The name of its event, and two prices that cost 9p and 20p a unit. */
    private static function pricesOfMeter(Story $story): array
    {
        $event = 'stripe_fake_'.bin2hex(random_bytes(4));
        $meter = $story->stripe->billing->meters->create(['display_name' => 'stripe-fake contract test', 'event_name' => $event, 'default_aggregation' => ['formula' => 'sum']])->id;
        $story->remove(fn () => $story->stripe->billing->meters->deactivate($meter));

        return [$event, array_map(fn (int $amount): string => SubscriptionScenarios::price($story->stripe, ['unit_amount' => $amount, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter]]), [9, 20])];
    }

    /**
     * A subscription of which ten days have gone by.
     *
     * @param  array<string, mixed>  $extra
     * @param  Closure(Story, Subscription): mixed  $then
     * @return Closure(Story): void
     */
    private static function story(array $extra, Closure $then): Closure
    {
        return function (Story $story) use ($extra, $then): void {
            $customer = $story->customer(hasClock: true);
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]] + $extra);
            $story->daysPass(10, $subscription->id);
            $then($story, $subscription);
        };
    }
}
