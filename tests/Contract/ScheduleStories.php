<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\SubscriptionSchedule;

/** Stories about subscription schedules, which change a subscription as time passes. */
final class ScheduleStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (['release', 'cancel'] as $end) {
            $stories["schedule two phases, then {$end}"] = function (Story $story) use ($end): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create([
                    'customer' => $customer, 'start_date' => 'now', 'end_behavior' => $end, 'metadata' => ['a' => 'b'],
                    'phases' => [self::phase(SubscriptionScenarios::price($stripe)), self::phase(SubscriptionScenarios::price($stripe, ['unit_amount' => 2500]), ['proration_behavior' => 'none', 'metadata' => ['tier' => 'pro']])],
                ]))->id;
                self::look($story, 'first', $id);
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'second', $id);
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'over', $id);
            };
        }

        return $stories + [
            'schedule for later' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $schedule = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => time() + 5 * 86400, 'phases' => [self::phase(SubscriptionScenarios::price($stripe), ['quantity' => 2])]]));
                $story->tell('scheduled', fn () => $stripe->subscriptionSchedules->all(['customer' => $customer, 'scheduled' => true]));
                $story->timeReaches((int) $schedule->phases[0]->start_date + 7200, $schedule->id, fn (ScheduleTimes $times) => $times->starts());
                self::look($story, 'started', $schedule->id);
            },
            'cancel a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $phases = ['customer' => $customer, 'phases' => [self::phase(SubscriptionScenarios::price($stripe))]];
                $later = $stripe->subscriptionSchedules->create($phases + ['start_date' => time() + 5 * 86400])->id;
                $story->tell('before it starts', fn () => $stripe->subscriptionSchedules->cancel($later));
                $story->tell('again', fn () => $stripe->subscriptionSchedules->cancel($later));
                $story->tell('release after that', fn () => $stripe->subscriptionSchedules->release($later));
                $now = $stripe->subscriptionSchedules->create($phases + ['start_date' => 'now'])->id;
                $story->tell('running', fn () => $stripe->subscriptionSchedules->cancel($now));
                self::look($story, 'after that', $now);
            },
            'release a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $phases = ['customer' => $customer, 'phases' => [self::phase(SubscriptionScenarios::price($stripe))], 'end_behavior' => 'cancel'];
                $id = $stripe->subscriptionSchedules->create($phases + ['start_date' => 'now'])->id;
                $subscription = (string) $stripe->subscriptionSchedules->retrieve($id)->subscription;
                $story->tell('with an end', fn () => $stripe->subscriptions->retrieve($subscription));
                $story->tell('released', fn () => $stripe->subscriptionSchedules->release($id));
                $story->tell('subscription', fn () => $stripe->subscriptions->retrieve($subscription));
                $story->tell('changed after that', fn () => $stripe->subscriptionSchedules->update($id, ['metadata' => ['a' => 'b']]));
                $later = $stripe->subscriptionSchedules->create($phases + ['start_date' => time() + 5 * 86400])->id;
                $story->tell('released before it starts', fn () => $stripe->subscriptionSchedules->release($later));
            },
            'schedule from a subscription' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($stripe);
                $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 3000]);
                $coupon = $story->coupon(['percent_off' => 50]);
                $subscription = $stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'metadata' => ['x' => 'y']])->id;
                $schedule = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription]));
                $story->tell('created again', fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription]));
                $first = $schedule->phases[0];
                $discount = Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]];
                $story->tell('changed', fn () => $stripe->subscriptionSchedules->update($schedule->id, ['end_behavior' => 'release', 'phases' => [
                    ['items' => [['price' => $price, 'quantity' => 1]], 'start_date' => $first->start_date, 'end_date' => $first->end_date],
                    self::phase($dearer, ['proration_behavior' => 'none'] + $discount),
                ]]));
                $story->tell('subscription changed itself', fn () => $stripe->subscriptions->update($subscription, ['metadata' => ['own' => 'way']]));
                $story->tell('subscription set to end', fn () => $stripe->subscriptions->update($subscription, ['cancel_at_period_end' => true]));
                $story->phaseEnds($schedule->id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'second', $schedule->id);
            },
            'change the phase that runs' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($stripe);
                $schedule = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [self::phase($price)]]);
                $story->daysPass(10, (string) $schedule->subscription);
                $phase = $schedule->phases[0];
                $story->tell('more of it', fn () => $stripe->subscriptionSchedules->update($schedule->id, ['phases' => [['items' => [['price' => $price, 'quantity' => 3]], 'start_date' => $phase->start_date, 'end_date' => $phase->end_date]]]));
                self::look($story, 'after that', $schedule->id);
                $story->tell('at once', fn () => $stripe->subscriptionSchedules->update($schedule->id, ['proration_behavior' => 'always_invoice', 'phases' => [['items' => [['price' => $price, 'quantity' => 5]], 'start_date' => $phase->start_date, 'end_date' => $phase->end_date]]]));
                self::look($story, 'after that one', $schedule->id);
            },
            'schedule a trial and a fee' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($stripe);
                $once = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [
                    ['items' => [['price' => $price]], 'end_date' => time() + 7 * 86400, 'trial' => true],
                    self::phase($price, ['add_invoice_items' => [['price' => $once]]]),
                ]]))->id;
                self::look($story, 'trial', $id);
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'second', $id);
            },
            'schedule a trial after a month' => self::laterTrial([[]], ['trial' => true, 'duration' => 7]),
            'schedule a trial of a dearer plan' => self::laterTrial([[]], ['trial' => true, 'duration' => 7], amount: 4000),
            'schedule a trial within the month' => self::laterTrial([['duration' => 12]], ['trial' => true, 'duration' => 7]),
            'schedule a trial that ends the plan' => self::laterTrial([[]], ['trial' => true, 'duration' => 7], ends: true),
            'schedule half a trial later' => self::laterTrial([[]], ['part' => 10, 'duration' => 40]),
            'schedule half a trial first' => self::laterTrial([], ['part' => 10, 'duration' => 40]),
            'schedule a trial after a trial' => self::laterTrial([['duration' => 5, 'trial' => true]], ['trial' => true, 'duration' => 7], amount: 4000),
            'schedule a trial and a fee after a trial' => self::laterTrial([['duration' => 5, 'trial' => true]], ['trial' => true, 'duration' => 40, 'fee' => true]),
            'schedule a trial and a fee after a month' => self::laterTrial([[]], ['trial' => true, 'duration' => 14, 'fee' => true], amount: 4000),
            'schedule a trial and a fee within the month' => self::laterTrial([['duration' => 12]], ['trial' => true, 'duration' => 45, 'fee' => true], amount: 4000),
            'schedule a fee within the month' => self::laterTrial([['duration' => 12]], ['duration' => 40, 'fee' => true], amount: 4000),
            'schedule a fee within the month at once' => self::laterTrial([['duration' => 12]], ['duration' => 40, 'fee' => true, 'proration' => 'always_invoice'], amount: 4000),
            'schedule only a fee within the month at once' => self::laterTrial([['duration' => 12]], ['duration' => 40, 'fee' => true, 'proration' => 'always_invoice']),
            'schedule a fee within the month without prorations' => self::laterTrial([['duration' => 12]], ['duration' => 40, 'fee' => true, 'proration' => 'none'], amount: 4000),
            'schedule a fee with years' => self::laterTrial([['duration' => 12]], ['duration' => 400, 'fee' => true, 'interval' => 'year'], amount: 20000, isLast: true),
            'schedule a fee with years after a month' => self::laterTrial([[]], ['duration' => 400, 'fee' => true, 'interval' => 'year'], amount: 20000, isLast: true),
            'change the trial of the phase that runs' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $item = ['items' => [['price' => SubscriptionScenarios::price($stripe)]]];
                $schedule = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [$item + ['end_date' => time() + 30 * 86400]]]);
                $phase = $item + ['start_date' => $schedule->phases[0]->start_date, 'end_date' => $schedule->phases[0]->end_date];
                $story->daysPass(3, (string) $schedule->subscription);
                foreach (['a trial' => ['trial_end' => $phase['start_date'] + 10 * 86400], 'a longer one' => ['trial_end' => $phase['start_date'] + 14 * 86400], 'a shorter one' => ['trial_end' => $phase['start_date'] + 8 * 86400], 'the whole phase' => ['trial' => true], 'none' => []] as $name => $trial) {
                    $story->tell($name, fn () => $stripe->subscriptionSchedules->update($schedule->id, ['phases' => [$phase + $trial]]));
                    self::look($story, "after {$name}", $schedule->id);
                }
            },
            ...(Version::isBefore('2023-10-16') ? [] : [
                'schedule discounts and tax rates of single items' => function (Story $story): void {
                    $stripe = $story->stripe;
                    $customer = $story->customer(hasClock: true);
                    $price = SubscriptionScenarios::price($stripe);
                    $once = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                    $reduced = ['discounts' => [['coupon' => $story->coupon(['percent_off' => 25, 'duration' => 'forever'])]], 'tax_rates' => [$story->taxRate()]];
                    $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [
                        self::phase($price),
                        self::phase($price, ['items' => [['price' => $price, 'metadata' => ['a' => 'b']] + $reduced], 'add_invoice_items' => [['price' => $once] + $reduced]]),
                        self::phase($price),
                    ]]))->id;
                    foreach (['second', 'third'] as $step) {
                        $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                        self::look($story, $step, $id);
                    }
                },
            ]),
            'schedule with settings' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $rate = $story->taxRate();
                $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create([
                    'customer' => $customer, 'start_date' => 'now', 'default_settings' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 9], 'description' => 'Pro'],
                    'phases' => [self::phase(SubscriptionScenarios::price($stripe), ['default_tax_rates' => [$rate], 'description' => 'Phase one'])],
                ]))->id;
                self::look($story, 'first', $id);
                $story->tell('found', fn () => $stripe->subscriptionSchedules->retrieve($id, ['expand' => ['subscription', 'customer']]));
            },
            'schedule a change within the month' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($stripe);
                $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 4000]);
                $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [
                    ['items' => [['price' => $price]], 'end_date' => time() + 12 * 86400],
                    self::phase($dearer, ['description' => 'Dearer', 'metadata' => ['b' => 'c']]),
                ]]))->id;
                self::look($story, 'first', $id);
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'second', $id);
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'over', $id);
            },
            'schedule from months to years' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $yearly = SubscriptionScenarios::price($stripe, ['unit_amount' => 9000, 'recurring' => ['interval' => 'year']]);
                $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [
                    self::phase(SubscriptionScenarios::price($stripe)),
                    ['items' => [['price' => $yearly]]] + (Version::isBefore('2025-07-30.basil') ? ['iterations' => 1] : ['duration' => ['interval' => 'year', 'interval_count' => 1]]),
                ]]))->id;
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'second', $id);
            },
            'schedule a phase of two months' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $id = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'end_behavior' => 'cancel', 'phases' => [
                    Version::isBefore('2025-07-30.basil') ? ['iterations' => 2] + self::phase(SubscriptionScenarios::price($stripe)) : ['duration' => ['interval' => 'month', 'interval_count' => 2]] + self::phase(SubscriptionScenarios::price($stripe)),
                ]]))->id;
                self::look($story, 'first', $id);
                $story->periodEnds((string) $stripe->subscriptionSchedules->retrieve($id)->subscription, fn ($times) => $times->renews());
                self::look($story, 'month two', $id);
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'over', $id);
            },
            'cancel a subscription that has a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $schedule = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [self::phase(SubscriptionScenarios::price($stripe))]]);
                $story->tell('changed price', fn () => $stripe->subscriptions->update((string) $schedule->subscription, ['items' => [['id' => $stripe->subscriptions->retrieve((string) $schedule->subscription)->items->data[0]->id, 'quantity' => 2]]]));
                self::look($story, 'before', $schedule->id);
                $story->tell('canceled', fn () => $stripe->subscriptions->cancel((string) $schedule->subscription));
                self::waitUntilNothingIsCollected($story, (string) $schedule->subscription);
                self::look($story, 'after that', $schedule->id);
            },
            'change a subscription that has a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer(hasClock: true);
                $schedule = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [self::phase(SubscriptionScenarios::price($stripe)), self::phase(SubscriptionScenarios::price($stripe, ['unit_amount' => 3000]))]]);
                $subscription = (string) $schedule->subscription;
                $story->daysPass(5, $subscription);
                $story->tell('quantity', fn () => $stripe->subscriptions->update($subscription, ['items' => [['id' => $stripe->subscriptions->retrieve($subscription)->items->data[0]->id, 'quantity' => 2]], 'description' => 'Own']));
                $story->tell('schedule', fn () => $stripe->subscriptionSchedules->retrieve($schedule->id));
                $story->tell('metadata', fn () => $stripe->subscriptions->update($subscription, ['metadata' => ['a' => 'b']]));
                $story->tell('schedule after that', fn () => $stripe->subscriptionSchedules->retrieve($schedule->id));
                $story->phaseEnds($schedule->id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, 'second', $schedule->id);
            },
            'release a schedule without its end' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $id = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'end_behavior' => 'cancel', 'phases' => [self::phase(SubscriptionScenarios::price($stripe))]])->id;
                $story->tell('released', fn () => $stripe->subscriptionSchedules->release($id, ['preserve_cancel_date' => false]));
                self::look($story, 'after that', $id);
            },
            'cancel a schedule without an invoice' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $id = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [self::phase(SubscriptionScenarios::price($stripe))]])->id;
                $story->tell('canceled', fn () => $stripe->subscriptionSchedules->cancel($id, ['invoice_now' => false, 'prorate' => false]));
                self::waitUntilNothingIsCollected($story, (string) $stripe->subscriptionSchedules->retrieve($id)->subscription);
                self::look($story, 'after that', $id);
            },
            'change some settings of a schedule' => function (Story $story): void {
                $of = $story->stripe->subscriptionSchedules;
                $id = $of->create(['customer' => $story->customer(), 'start_date' => time() + 5 * 86400, 'default_settings' => ['description' => 'Pro'], 'phases' => [self::phase(SubscriptionScenarios::price($story->stripe))]])->id;
                foreach ([
                    'by invoice' => ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 9]],
                    'more days' => ['invoice_settings' => ['days_until_due' => 14]],
                    ...(Version::isBefore('2023-10-16') ? [] : ['issuer' => ['invoice_settings' => ['issuer' => ['type' => 'self']]]]),
                    'another description' => ['description' => 'Team'],
                    ...(Version::isBefore('2026-08-26.dahlia') ? [] : ['footer' => ['invoice_settings' => ['footer' => 'Thanks']], 'days after that' => ['invoice_settings' => ['days_until_due' => 5]]]),
                ] as $step => $settings) {
                    $story->tell($step, fn () => $of->update($id, ['default_settings' => $settings]));
                }
            },
            'change a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = SubscriptionScenarios::price($stripe);
                $dearer = SubscriptionScenarios::price($stripe, ['unit_amount' => 3000]);
                $later = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => time() + 5 * 86400, 'phases' => [self::phase($price)]]);
                $story->tell('before it starts', fn () => $stripe->subscriptionSchedules->update($later->id, ['metadata' => ['a' => 'b'], 'default_settings' => ['description' => 'Pro'], 'end_behavior' => 'cancel']));
                $story->tell('new start', fn () => $stripe->subscriptionSchedules->update($later->id, ['phases' => [self::phase($dearer, ['start_date' => time() + 8 * 86400])]]));
                $story->tell('no start', fn () => $stripe->subscriptionSchedules->update($later->id, ['phases' => [self::phase($dearer)]]));
                $story->tell('starts now', fn () => $stripe->subscriptionSchedules->update($later->id, ['phases' => [self::phase($dearer, ['start_date' => 'now'])]]));
                $now = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [self::phase($price), self::phase($dearer)]]);
                $first = ['items' => [['price' => $price, 'quantity' => 1]], 'start_date' => $now->phases[0]->start_date];
                $story->tell('running without a start', fn () => $stripe->subscriptionSchedules->update($now->id, ['phases' => [self::phase($price)]]));
                $story->tell('running with another start', fn () => $stripe->subscriptionSchedules->update($now->id, ['phases' => [self::phase($price, ['start_date' => time() + 86400])]]));
                $story->tell('one phase less', fn () => $stripe->subscriptionSchedules->update($now->id, ['phases' => [$first + self::phase($price)]]));
                $story->tell('next phase now', fn () => $stripe->subscriptionSchedules->update($now->id, ['proration_behavior' => 'none', 'phases' => [$first + ['end_date' => 'now'], self::phase($dearer, ['proration_behavior' => 'none'])]]));
                self::look($story, 'after that', $now->id);
                $story->tell('ends at once', fn () => $stripe->subscriptionSchedules->update($now->id, ['end_behavior' => 'cancel']));
                self::look($story, 'with an end', $now->id);
            },
            'schedule with mistakes' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = SubscriptionScenarios::price($stripe);
                $phase = self::phase($price);
                foreach ([
                    'no phases' => ['customer' => $customer, 'start_date' => 'now'],
                    'no customer' => ['phases' => [$phase], 'start_date' => 'now'],
                    'no start' => ['customer' => $customer, 'phases' => [$phase]],
                    'unknown customer' => ['customer' => 'cus_doesNotExist', 'phases' => [$phase], 'start_date' => 'now'],
                    'unknown price' => ['customer' => $customer, 'phases' => [self::phase('price_doesNotExist')], 'start_date' => 'now'],
                    'no items' => ['customer' => $customer, 'phases' => [['end_date' => time() + 86400]], 'start_date' => 'now'],
                    'end before start' => ['customer' => $customer, 'phases' => [['items' => [['price' => $price]], 'end_date' => time() - 86400]], 'start_date' => 'now'],
                    'phase without an end' => ['customer' => $customer, 'phases' => [['items' => [['price' => $price]]], $phase], 'start_date' => 'now'],
                    'end behaviour' => ['customer' => $customer, 'phases' => [$phase], 'start_date' => 'now', 'end_behavior' => 'stop'],
                    'both' => ['customer' => $customer, 'from_subscription' => 'sub_doesNotExist'],
                    'unknown subscription' => ['from_subscription' => 'sub_doesNotExist'],
                ] as $name => $params) {
                    $story->tell($name, fn () => $stripe->subscriptionSchedules->create($params));
                }
                $story->tell('last phase without an end', fn () => $stripe->subscriptionSchedules->create(['customer' => $customer, 'phases' => [['items' => [['price' => $price]]]], 'start_date' => 'now']));
                $story->tell('unknown', fn () => $stripe->subscriptionSchedules->retrieve('sub_sched_doesNotExist'));
                $story->tell('unknown to cancel', fn () => $stripe->subscriptionSchedules->cancel('sub_sched_doesNotExist'));
            },
        ];
    }

    /**
     * One month of a plan.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function phase(string $price, array $extra = []): array
    {
        $item = ['price' => $price, 'quantity' => $extra['quantity'] ?? 1];
        unset($extra['quantity']);

        return $extra + ['items' => [$item]] + (Version::isBefore('2025-07-30.basil') ? ['iterations' => 1] : ['duration' => ['interval' => 'month', 'interval_count' => 1]]);
    }

    /**
     * A trial in a phase, which another phase or the end of the plan follows.
     *
     * @param  list<array<string, int|bool>>  $first  The phases before it, of so many days or else a month.
     * @param  array{duration: int, trial?: bool, part?: int, fee?: bool, proration?: string, interval?: string}  $trial  How many days it takes, for how many of them it is a trial, and what else it has.
     * @param  bool  $isLast  Whether the story ends once it has begun.
     */
    private static function laterTrial(array $first, array $trial, int $amount = 1000, bool $ends = false, bool $isLast = false): Closure
    {
        return function (Story $story) use ($first, $trial, $amount, $ends, $isLast): void {
            $customer = $story->customer(hasClock: true);
            $price = SubscriptionScenarios::price($story->stripe);
            $item = ['items' => [['price' => $price]]];
            $start = $story->isReal() ? $story->start : time();
            $phases = [];
            foreach ($first as $phase) {
                $end = isset($phase['duration']) ? $start + $phase['duration'] * 86400 : (int) strtotime('+1 month', $start);
                $phases[] = $item + ['end_date' => $end] + (isset($phase['trial']) ? ['trial' => true] : []);
                $start = $end;
            }
            $item = $amount === 1000 ? $item : ['items' => [['price' => SubscriptionScenarios::price($story->stripe, ['unit_amount' => $amount] + (isset($trial['interval']) ? ['recurring' => ['interval' => $trial['interval']]] : []))]]];
            $end = $start + $trial['duration'] * 86400;
            $fee = isset($trial['fee']) ? ['add_invoice_items' => [['price' => $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'stripe-fake contract test']])->id]]] : [];
            $phases[] = $item + ['end_date' => $end] + $fee
                + (isset($trial['proration']) ? ['proration_behavior' => $trial['proration']] : [])
                + (isset($trial['part']) ? ['trial_end' => $start + $trial['part'] * 86400] : [])
                + (isset($trial['trial']) ? ['trial' => true] : []);
            if (! $ends) {
                $phases[] = $item + ['end_date' => $end + 40 * 86400];
            }
            $id = $story->tell('created', fn () => $story->stripe->subscriptionSchedules->create(['end_behavior' => $ends ? 'cancel' : 'release', 'customer' => $customer, 'start_date' => 'now', 'phases' => $phases]))->id;
            self::look($story, 'first', $id);
            foreach ($first === [] ? ['second'] : ($isLast ? ['trial'] : ['trial', 'after it']) as $step) {
                $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                self::look($story, $step, $id);
            }
        };
    }

    /** The schedule and its subscription. */
    public static function look(Story $story, string $step, string $id): void
    {
        $schedule = $story->tell("{$step}: schedule", fn (): SubscriptionSchedule => $story->stripe->subscriptionSchedules->retrieve($id));
        $subscription = $schedule->subscription ?? $schedule->released_subscription;
        if ($subscription !== null) {
            PlanStories::look($story, $step, (string) $subscription);
        }
    }

    /** Stripe stops a moment after the subscription has ended. */
    private static function waitUntilNothingIsCollected(Story $story, string $subscription): void
    {
        $story->soon(fn () => $story->stripe->invoices->all(['subscription' => $subscription])->data[0], fn ($invoice): bool => $invoice->auto_advance === false);
    }
}
