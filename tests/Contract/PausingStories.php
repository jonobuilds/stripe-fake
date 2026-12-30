<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;
use Stripe\SubscriptionSchedule;

/** Stories about subscriptions that the application pauses, at once or with a schedule. */
final class PausingStories
{
    private const DAY = 86400;

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return Version::isBefore('2026-09-30.endive') ? [] : [...self::atOnce(), ...self::scheduled(), ...self::unpaid()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function atOnce(): array
    {
        $none = ['bill_for' => ['unused_time_from' => ['type' => 'none']]];

        return [
            'pause at once and resume' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $story->tell('paused', fn () => $subscriptions->pause($subscription->id));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('paused again', fn () => $subscriptions->pause($subscription->id));
                $story->tell('to end', fn () => $subscriptions->update($subscription->id, ['cancel_at_period_end' => true]));
                $story->daysPass(5, $subscription->id);
                $story->tell('goes on', fn () => $subscriptions->resume($subscription->id, ['payment_behavior' => 'resume_on_payment_success']));
                PlanStories::look($story, 'after five days', $subscription->id);
                $story->tell('goes on again', fn () => $subscriptions->resume($subscription->id));
                $story->daysPass(5, $subscription->id);
                $story->tell('paused for the whole period', fn () => $subscriptions->pause($subscription->id, ['bill_for' => ['unused_time_from' => ['type' => 'item_current_period_start']], 'invoicing_behavior' => 'invoice']));
                PlanStories::look($story, 'with an invoice', $subscription->id);
                $story->tell('goes on for nothing', fn () => $subscriptions->resume($subscription->id));
                PlanStories::look($story, 'from the balance', $subscription->id);
            }),
            'pause without a credit' => self::story(function (Story $story, Subscription $subscription) use ($none) {
                $subscriptions = $story->stripe->subscriptions;
                $story->tell('paused', fn () => $subscriptions->pause($subscription->id, $none));
                $story->daysPass(5, $subscription->id);
                $story->tell('goes on', fn () => $subscriptions->resume($subscription->id, ['payment_behavior' => 'resume_on_payment_success']));
                PlanStories::look($story, 'after five days', $subscription->id);
                $story->tell('paused again', fn () => $subscriptions->pause($subscription->id, $none));
                $story->daysPass(5, $subscription->id);
                $story->tell('with the same days', fn () => $subscriptions->resume($subscription->id, ['billing_cycle_anchor' => ['type' => 'unchanged']]));
                PlanStories::look($story, 'after ten days', $subscription->id);
                $story->tell('paused once more', fn () => $subscriptions->pause($subscription->id));
                $story->daysPass(3, $subscription->id);
                $story->tell('without prorations', fn () => $subscriptions->resume($subscription->id, ['proration_behavior' => 'none']));
                PlanStories::look($story, 'after thirteen days', $subscription->id);
            }),
            'resume with the days that it had' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $subscriptions->pause($subscription->id);
                $story->daysPass(5, $subscription->id);
                $story->tell('at once', fn () => $subscriptions->resume($subscription->id, ['billing_cycle_anchor' => ['type' => 'unchanged'], 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'resume_on_payment_success']));
                PlanStories::look($story, 'after five days', $subscription->id);
                $subscriptions->pause($subscription->id);
                $story->daysPass(40, $subscription->id);
                $story->tell('in a later period', fn () => $subscriptions->resume($subscription->id, ['billing_cycle_anchor' => ['type' => 'unchanged']]));
                PlanStories::look($story, 'after forty days', $subscription->id);
            }),
            'change a paused subscription' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $subscriptions->pause($subscription->id);
                $story->tell('three of them', fn () => $subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]]));
                $story->daysPass(5, $subscription->id);
                $story->tell('goes on', fn () => $subscriptions->resume($subscription->id, ['payment_behavior' => 'resume_on_payment_success']));
                PlanStories::look($story, 'after five days', $subscription->id);
                $subscriptions->pause($subscription->id);
                $story->tell('canceled', fn () => $subscriptions->cancel($subscription->id, ['prorate' => true, 'invoice_now' => true]));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function scheduled(): array
    {
        $month = ['type' => 'duration', 'duration' => ['interval' => 'month', 'interval_count' => 1]];

        return [
            'schedule a pause of a month' => self::story(function (Story $story, Subscription $subscription) use ($month) {
                $schedules = $story->stripe->subscriptionSchedules;
                $end = (int) $subscription->items->data[0]->current_period_end;
                $id = self::schedule($story, $subscription, ['pause' => ['pause_at' => self::at($end)], 'resume' => ['resume_at' => $month]])->id;
                self::preview($story, 'before it', $id);
                $story->timeReaches($end + 7200, $id, fn (ScheduleTimes $times) => $times->pauses());
                ScheduleStories::look($story, 'paused', $id);
                self::preview($story, 'in it', $id);
                $story->tell('resume it directly', fn () => $story->stripe->subscriptions->resume($subscription->id));
                $story->timeReaches((int) $schedules->retrieve($id)->pause_schedules[0]->resume?->resume_at + 7200, $id, fn (ScheduleTimes $times) => $times->resumes());
                ScheduleStories::look($story, 'goes on', $id);
            }),
            'schedule a pause without an end' => self::story(function (Story $story, Subscription $subscription) {
                $end = (int) $subscription->items->data[0]->current_period_end;
                $id = self::schedule($story, $subscription, ['pause' => ['pause_at' => self::at($end)]])->id;
                self::preview($story, 'before it', $id);
                $story->timeReaches($end + 3600, $id, fn (ScheduleTimes $times) => $times->pauses());
                ScheduleStories::look($story, 'paused', $id);
                self::preview($story, 'in it', $id);
                $story->tell('goes on', fn () => $story->stripe->subscriptions->resume($subscription->id, ['payment_behavior' => 'resume_on_payment_success']));
            }),
            'schedule a pause within the month' => self::story(function (Story $story, Subscription $subscription) {
                $schedules = $story->stripe->subscriptionSchedules;
                $start = $story->isReal() ? $story->start : time();
                $id = self::schedule($story, $subscription, ['pause' => ['pause_at' => self::at($start + 12 * self::DAY), 'settings' => ['invoicing_behavior' => 'invoice']], 'resume' => ['resume_at' => self::at($start + 15 * self::DAY)]])->id;
                $key = $schedules->retrieve($id)->pause_schedules[0]->key;
                $story->tell('later', fn () => $schedules->update($id, ['pause_schedules' => [['key' => $key, 'pause' => ['settings' => ['invoicing_behavior' => 'pending_invoice_item']], 'resume' => ['resume_at' => self::at($start + 16 * self::DAY), 'settings' => ['payment_behavior' => 'resume_on_payment_attempt']]]]]));
                $story->timeReaches($start + 12 * self::DAY + 3600, $id, fn (ScheduleTimes $times) => $times->pauses());
                ScheduleStories::look($story, 'paused', $id);
                $story->tell('changed', fn () => $schedules->update($id, ['pause_schedules' => [['key' => $key, 'pause' => ['pause_at' => ['type' => 'now']]]]]));
                $story->tell('goes on now', fn () => $schedules->update($id, ['pause_schedules' => [['key' => $key, 'resume' => ['resume_at' => ['type' => 'now'], 'settings' => ['payment_behavior' => 'resume_on_payment_success']]]]]));
                ScheduleStories::look($story, 'after that', $id);
                $story->tell('again', fn () => $schedules->update($id, ['pause_schedules' => [['key' => $key, 'resume' => ['resume_at' => ['type' => 'now']]]]]));
                $story->tell('cleared', fn () => $schedules->update($id, ['pause_schedules' => '']));
            }),
            'pause with a schedule at once' => self::story(function (Story $story, Subscription $subscription) use ($month) {
                $schedules = $story->stripe->subscriptionSchedules;
                $id = self::schedule($story, $subscription, ['key' => 'summer', 'pause' => ['pause_at' => ['type' => 'now'], 'settings' => ['invoicing_behavior' => 'invoice']], 'resume' => ['resume_at' => $month]])->id;
                ScheduleStories::look($story, 'paused', $id);
                $story->tell('stays paused', fn () => $schedules->update($id, ['pause_schedules' => [['key' => 'summer', 'resume' => '']]]));
                self::preview($story, 'without an end', $id);
                $story->tell('released', fn () => $schedules->release($id));
                PlanStories::look($story, 'after that', $subscription->id);
                $story->tell('scheduled without a day', fn () => $schedules->create(['from_subscription' => $subscription->id, 'pause_schedules' => [['key' => 'late']]]));
                $id = self::schedule($story, $subscription, ['resume' => ['resume_at' => self::at(($story->isReal() ? $story->start : time()) + 20 * self::DAY)]], 'scheduled')->id;
                $story->timeReaches(($story->isReal() ? $story->start : time()) + 20 * self::DAY + 7200, $id, fn (ScheduleTimes $times) => $times->resumes());
                ScheduleStories::look($story, 'goes on', $id);
            }),
            'pause while the phases go on' => function (Story $story) {
                $customer = $story->customer(hasClock: true);
                $schedules = $story->stripe->subscriptionSchedules;
                $start = $story->isReal() ? $story->start : time();
                $phase = fn (int $amount, int $days): array => ['items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => $amount])]], 'end_date' => $start + $days * self::DAY];
                $schedule = $story->tell('created', fn () => $schedules->create(['customer' => $customer, 'start_date' => 'now', 'end_behavior' => 'cancel', 'phases' => [$phase(2000, 20), $phase(3000, 60)],
                    'pause_schedules' => [['pause' => ['pause_at' => self::at($start + 10 * self::DAY)], 'resume' => ['resume_at' => self::at($start + 20 * self::DAY)]]]]));
                $story->timeReaches($start + 10 * self::DAY + 3600, $schedule->id, fn (ScheduleTimes $times) => $times->pauses());
                ScheduleStories::look($story, 'paused', $schedule->id);
                self::preview($story, 'in it', $schedule->id);
                $story->timeReaches($start + 20 * self::DAY + 7200, $schedule->id, fn (ScheduleTimes $times) => $times->resumes());
                ScheduleStories::look($story, 'goes on', $schedule->id);
                $story->tell('without an end', fn () => $schedules->update($schedule->id, ['pause_schedules' => [['pause' => ['pause_at' => self::at($start + 25 * self::DAY)]]]]));
                $story->timeReaches($start + 60 * self::DAY + 7200, $schedule->id, fn (ScheduleTimes $times) => $times->phaseEnds());
                ScheduleStories::look($story, 'over', $schedule->id);
            },
            'schedule a pause with mistakes' => self::story(function (Story $story, Subscription $subscription) {
                $schedules = $story->stripe->subscriptionSchedules;
                $now = $story->stripe->customers->retrieve((string) $subscription->customer, ['expand' => ['test_clock']])->test_clock->frozen_time ?? time() + 10 * self::DAY;
                $later = ['pause_at' => self::at($now + 5 * self::DAY)];
                foreach ([
                    'no day' => [['pause' => ['settings' => ['type' => 'subscription']]]],
                    'in the past' => [['pause' => ['pause_at' => self::at($now - self::DAY)]]],
                    'no timestamp' => [['pause' => ['pause_at' => ['type' => 'timestamp']]]],
                    'resume before it' => [['pause' => $later, 'resume' => ['resume_at' => ['type' => 'now']]]],
                    'resume without a duration' => [['pause' => $later, 'resume' => ['resume_at' => ['type' => 'duration']]]],
                    'too late' => [['pause' => ['pause_at' => self::at($now + 21 * 366 * self::DAY)]]],
                    'two' => [['pause' => $later], ['pause' => $later]],
                    'unknown anchor' => [['pause' => $later, 'resume' => ['resume_at' => self::at($now + 9 * self::DAY), 'settings' => ['billing_cycle_anchor' => 'now']]]],
                ] as $name => $entries) {
                    $story->tell($name, fn () => $schedules->create(['from_subscription' => $subscription->id, 'pause_schedules' => $entries]));
                }
                $id = self::schedule($story, $subscription, ['pause' => $later])->id;
                $story->tell('after the last phase', fn () => $schedules->update($id, ['pause_schedules' => [['pause' => ['pause_at' => self::at($now + 90 * self::DAY)]]]]));
                $story->tell('pause it directly', fn () => $story->stripe->subscriptions->pause($subscription->id));
                $story->tell('ends then', fn () => $schedules->update($id, ['end_behavior' => 'cancel', 'pause_schedules' => '']));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function unpaid(): array
    {
        $entry = fn (int $start, string $behaviour): array => ['pause' => ['pause_at' => self::at($start + 12 * self::DAY)], 'resume' => ['resume_at' => self::at($start + 15 * self::DAY), 'settings' => ['payment_behavior' => $behaviour]]];
        $begins = function (Story $story, Subscription $subscription, string $behaviour, ?string $card) use ($entry): string {
            $start = $story->isReal() ? $story->start : time();
            $id = self::schedule($story, $subscription, $entry($start, $behaviour))->id;
            $story->timeReaches($start + 12 * self::DAY + 3600, $id, fn (ScheduleTimes $times) => $times->pauses());
            $old = $story->stripe->customers->retrieve((string) $subscription->customer)->invoice_settings->default_payment_method;
            if ($card !== null) {
                $story->chooseCard($card);
            } else {
                $story->stripe->paymentMethods->detach((string) $old);
            }
            $story->stripe->subscriptionSchedules->update($id, ['phases' => [['items' => [['price' => $subscription->items->data[0]->price->id]], 'start_date' => $story->stripe->subscriptionSchedules->retrieve($id)->phases[0]->start_date, 'end_date' => $start + 60 * self::DAY]]]);
            $story->timeReaches($start + 15 * self::DAY + 3600, $id, fn (ScheduleTimes $times) => $times->resumes());

            return $id;
        };

        return [
            'resume with a schedule and a declined card' => self::story(function (Story $story, Subscription $subscription) use ($begins) {
                $id = $begins($story, $subscription, 'resume_on_payment_success', 'pm_card_chargeCustomerFail');
                ScheduleStories::look($story, 'waits', $id);
                $story->tell('changed', fn () => $story->stripe->subscriptionSchedules->update($id, ['pause_schedules' => '']));
                $story->chooseCard('pm_card_visa');
                $story->tell('paid', fn () => $story->stripe->invoices->pay((string) $story->stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                ScheduleStories::look($story, 'goes on', $id);
            }),
            'resume with a schedule and no card' => self::story(function (Story $story, Subscription $subscription) use ($begins) {
                ScheduleStories::look($story, 'stays paused', $begins($story, $subscription, 'resume_on_payment_success', null));
            }),
            'resume and void the invoice' => self::story(function (Story $story, Subscription $subscription) use ($begins) {
                $id = $begins($story, $subscription, 'resume_on_payment_attempt', 'pm_card_visa');
                ScheduleStories::look($story, 'waits', $id);
                $story->tell('void', fn () => $story->stripe->invoices->voidInvoice((string) $story->stripe->subscriptions->retrieve($subscription->id)->latest_invoice));
                PlanStories::look($story, 'stays paused', $subscription->id);
            }),
            'resume at once and fail to pay' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $subscriptions->pause($subscription->id);
                $story->daysPass(5, $subscription->id);
                $story->chooseCard('pm_card_chargeCustomerFail');
                $story->tell('waits', fn () => $subscriptions->resume($subscription->id));
                PlanStories::look($story, 'after five days', $subscription->id);
                $story->tell('tried again', fn () => $subscriptions->resume($subscription->id));
                $story->tell('declined', fn () => $story->stripe->invoices->pay((string) $subscriptions->retrieve($subscription->id)->latest_invoice));
                PlanStories::look($story, 'goes on past due', $subscription->id);
            }),
            'resume at once with a declined card, authentication or none' => self::story(function (Story $story, Subscription $subscription) {
                $subscriptions = $story->stripe->subscriptions;
                $success = ['payment_behavior' => 'resume_on_payment_success'];
                $old = $story->stripe->customers->retrieve((string) $subscription->customer)->invoice_settings->default_payment_method;
                $subscriptions->pause($subscription->id);
                $story->daysPass(5, $subscription->id);
                $story->stripe->paymentMethods->detach((string) $old);
                $story->tell('no card', fn () => $subscriptions->resume($subscription->id, $success));
                $story->chooseCard('pm_card_authenticationRequired');
                $story->tell('needs authentication', fn () => $subscriptions->resume($subscription->id, $success));
                PlanStories::look($story, 'needs authentication', $subscription->id);
                $story->chooseCard('pm_card_chargeCustomerFail');
                $story->tell('declined', fn () => $subscriptions->resume($subscription->id, $success));
                PlanStories::look($story, 'declined', $subscription->id);
                $story->tell('uncollectible', fn () => $story->stripe->invoices->markUncollectible((string) $subscriptions->retrieve($subscription->id)->latest_invoice));
                PlanStories::look($story, 'goes on', $subscription->id);
            }),
        ];
    }

    /** @return array{type: string, timestamp: int} */
    private static function at(int $time): array
    {
        return ['type' => 'timestamp', 'timestamp' => $time];
    }

    /** @param  array<string, mixed>  $entry */
    private static function schedule(Story $story, Subscription $subscription, array $entry, string $step = 'scheduled'): SubscriptionSchedule
    {
        return $story->tell($step, fn () => $story->stripe->subscriptionSchedules->create(['from_subscription' => $subscription->id, 'pause_schedules' => [$entry]]));
    }

    private static function preview(Story $story, string $step, string $schedule): void
    {
        $story->tell("{$step}: preview", fn () => $story->stripe->invoices->createPreview(['schedule' => $schedule]));
    }

    /** @param  Closure(Story, Subscription): void  $then */
    private static function story(Closure $then): Closure
    {
        return function (Story $story) use ($then): void {
            $customer = $story->customer(hasClock: true);
            $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => 2000])]]]);
            $story->daysPass(10, $subscription->id);
            $then($story, $subscription);
        };
    }
}
