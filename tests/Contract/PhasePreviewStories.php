<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about the next invoice of a subscription with a schedule, whose next phase can change it first. */
final class PhasePreviewStories
{
    private const DAY = 86400;

    private const YEARLY = ['unit_amount' => 9000, 'recurring' => ['interval' => 'year']];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'preview a change that waits' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $customer = (string) $story->stripe->subscriptions->retrieve($subscription)->customer;
                $story->tell('one phase', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 1000], 'quantity' => 2, 'proration_behavior' => 'none']]);
                $story->tell('by schedule', fn () => self::preview($story, ['schedule' => $schedule]));
                $story->tell('by subscription', fn () => self::preview($story, ['subscription' => $subscription]));
                $story->tell('with the customer', fn () => self::preview($story, ['schedule' => $schedule, 'customer' => $customer]));
                $story->tell('with the subscription', fn () => self::preview($story, ['schedule' => $schedule, 'subscription' => $subscription]));
                $story->tell('with a change', fn () => self::preview($story, ['schedule' => $schedule], ['cancel_now' => 'true']));
                $story->tell('with a currency', fn () => self::preview($story, ['schedule' => $schedule, 'currency' => 'gbp']));
                $story->tell('unknown', fn () => self::preview($story, ['schedule' => 'sub_sched_unknown']));
                $story->tell('empty', fn () => self::preview($story, ['schedule' => '']));
                $story->stripe->invoiceItems->create(['customer' => $customer, 'amount' => 700, 'currency' => 'gbp']);
                $story->tell('with what waits', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 1000]] + self::reduced($story->coupon(['percent_off' => 50])) + ['add_invoice_items' => [['price' => self::fee($story)]]]]);
                $story->tell('with a fee and a coupon', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 1000]]], ['end_behavior' => 'cancel']);
                $story->tell('before the last period', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([], ['end_behavior' => 'cancel']);
                $story->tell('at the end', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([]); // Otherwise the release changes the time of the cancellation, unless it is in the same second.
                $story->tell('released', fn () => $story->stripe->subscriptionSchedules->release($schedule));
                $story->tell('after that', fn () => self::preview($story, ['schedule' => $schedule]));
            }),
            'preview phases within a period' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                foreach (['create_prorations', 'always_invoice', 'none'] as $proration) {
                    $plan([['price' => ['unit_amount' => 2000], 'proration_behavior' => $proration]], firstDays: 10);
                    $story->tell($proration, fn () => self::preview($story, ['schedule' => $schedule]));
                }
                $plan([['price' => ['unit_amount' => 2000], 'days' => 5], ['price' => ['unit_amount' => 1000]]], firstDays: 10);
                $story->tell('two of them', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 3000]] + self::reduced($story->coupon(['percent_off' => 50, 'duration' => 'forever']))], firstDays: 10);
                $story->tell('only a coupon', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 2000]] + self::reduced($story->coupon(['percent_off' => 50, 'duration' => 'forever']))], firstDays: 10);
                $story->tell('another price and a coupon', fn () => self::preview($story, ['schedule' => $schedule]));
            }),
            'preview a phase with another interval' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $plan([['price' => self::YEARLY, 'days' => 400]]);
                $story->tell('with the period', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => self::YEARLY, 'days' => 400]], firstDays: 10);
                $story->tell('within it', fn () => self::preview($story, ['schedule' => $schedule]));
            }),
            'preview a change before the next phase' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $plan([['price' => ['unit_amount' => 1000], 'proration_behavior' => 'none']]);
                $item = $story->stripe->subscriptions->retrieve($subscription)->items->data[0]->id;
                $price = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 2000]);
                $by = ['subscription' => $subscription];
                $story->tell('quantity', fn () => self::preview($story, $by, ['items' => [['id' => $item, 'quantity' => 3]]]));
                $story->tell('price', fn () => self::preview($story, $by, ['items' => [['id' => $item, 'price' => $price]]]));
                $story->tell('price, paid now', fn () => self::preview($story, $by, ['items' => [['id' => $item, 'price' => $price]], 'proration_behavior' => 'always_invoice']));
                $coupon = self::reduced($story->coupon(['percent_off' => 50, 'duration' => 'forever']));
                $story->tell('a coupon', fn () => self::preview($story, $by + $coupon));
                $story->tell('a coupon by schedule', fn () => self::preview($story, ['schedule' => $schedule] + $coupon));
                $plan([]);
                $story->tell('a coupon without another phase', fn () => self::preview($story, ['schedule' => $schedule] + $coupon));
            }),
            'preview a phase with a trial' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $plan([['price' => ['unit_amount' => 2000], 'trial' => true]]);
                $story->tell('with the period', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 2000], 'trial' => true]], firstDays: 10);
                $story->tell('within it', fn () => self::preview($story, ['schedule' => $schedule]));
            }),
            'preview a phase with a fee' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $fee = ['add_invoice_items' => [['price' => self::fee($story)]]];
                foreach (['create_prorations', 'always_invoice', 'none'] as $proration) {
                    $plan([['price' => ['unit_amount' => 2000], 'proration_behavior' => $proration] + $fee], firstDays: 10);
                    $story->tell($proration, fn () => self::preview($story, ['schedule' => $schedule]));
                }
                $plan([['price' => ['unit_amount' => 3000], 'proration_behavior' => 'always_invoice'] + $fee], firstDays: 10);
                $story->tell('only the fee', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => self::YEARLY, 'days' => 400] + $fee], firstDays: 10);
                $story->tell('another interval', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => self::YEARLY, 'days' => 400] + $fee]);
                $story->tell('another interval with the period', fn () => self::preview($story, ['schedule' => $schedule]));
            }),
            'preview a phase with a trial and a fee' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $phase = ['price' => ['unit_amount' => 2000], 'trial' => true, 'add_invoice_items' => [['price' => self::fee($story)]]];
                $plan([$phase]);
                $story->tell('with the period', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([$phase], firstDays: 10);
                $story->tell('within it', fn () => self::preview($story, ['schedule' => $schedule]));
            }),
            'preview a trial after a trial' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $end = $story->stripe->subscriptionSchedules->retrieve($schedule)->phases[0]->end_date;
                $plan([['price' => ['unit_amount' => 1000], 'trial' => true, 'days' => 7]], first: ['trial_end' => $end]);
                $story->tell('without a fee', fn () => self::preview($story, ['schedule' => $schedule]));
                $plan([['price' => ['unit_amount' => 1000], 'trial' => true, 'days' => 7, 'add_invoice_items' => [['price' => self::fee($story)]]]], first: ['trial_end' => $end]);
                $story->tell('with a fee', fn () => self::preview($story, ['schedule' => $schedule]));
            }, ['trial_period_days' => 14]),
            'preview the phase after a trial' => self::story(function (Story $story, string $subscription, string $schedule, Closure $plan): void {
                $story->tell('the same price', fn () => self::preview($story, ['schedule' => $schedule]));
                $end = $story->stripe->subscriptionSchedules->retrieve($schedule)->phases[0]->end_date;
                $plan([['price' => ['unit_amount' => 1000]]], first: ['trial_end' => $end]);
                $story->tell('another price', fn () => self::preview($story, ['schedule' => $schedule]));
            }, ['trial_period_days' => 14]),
            'preview a schedule for later' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $later = fn (array $extra): string => $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => time() + 5 * self::DAY, 'phases' => [
                    $extra + ['items' => [['price' => SubscriptionScenarios::price($stripe), 'quantity' => 2]], 'end_date' => time() + 50 * self::DAY],
                ]])->id;
                $plain = $later([]);
                $story->tell('plain', fn () => self::preview($story, ['schedule' => $plain]));
                $withFee = $later(['add_invoice_items' => [['price' => self::fee($story)]]] + self::reduced($story->coupon(['percent_off' => 25])));
                $story->tell('with a fee and a coupon', fn () => self::preview($story, ['schedule' => $withFee]));
                $trial = $later(['trial_end' => time() + 12 * self::DAY]);
                $story->tell('with a trial', fn () => self::preview($story, ['schedule' => $trial]));
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 700, 'currency' => 'gbp']);
                $story->tell('with what waits', fn () => self::preview($story, ['schedule' => $withFee]));
                $story->tell('again', fn () => self::preview($story, ['schedule' => $withFee]));
                $stripe->subscriptionSchedules->cancel($plain);
                $story->tell('canceled', fn () => self::preview($story, ['schedule' => $plain]));
            },
        ];
    }

    /**
     * A subscription for 3000 a month with a schedule.
     *
     * @param  Closure(Story, string, string, Closure): void  $steps  Given the subscription, the schedule, and what plans its next phases.
     * @param  array<string, mixed>  $extra
     * @return Closure(Story): void
     */
    private static function story(Closure $steps, array $extra = []): Closure
    {
        return function (Story $story) use ($steps, $extra): void {
            $stripe = $story->stripe;
            $price = SubscriptionScenarios::price($stripe, ['unit_amount' => 3000]);
            $subscription = $stripe->subscriptions->create(['customer' => $story->customer(), 'items' => [['price' => $price]]] + $extra)->id;
            $schedule = $stripe->subscriptionSchedules->create(['from_subscription' => $subscription]);
            $begun = $schedule->phases[0];
            $plan = function (array $next, array $settings = [], ?int $firstDays = null, array $first = []) use ($stripe, $schedule, $begun, $price): void {
                $start = $firstDays === null ? $begun->end_date : $begun->start_date + $firstDays * self::DAY;
                $phases = [$first + ['items' => [['price' => $price]], 'start_date' => $begun->start_date, 'end_date' => $start]];
                foreach ($next as $phase) {
                    $start += ($phase['days'] ?? 40) * self::DAY;
                    $phases[] = array_diff_key($phase, ['days' => 1, 'price' => 1, 'quantity' => 1])
                        + ['items' => [['price' => SubscriptionScenarios::price($stripe, $phase['price']), 'quantity' => $phase['quantity'] ?? 1]], 'end_date' => $start];
                }
                $stripe->subscriptionSchedules->update($schedule->id, $settings + ['end_behavior' => 'release', 'phases' => $phases]);
            };
            $steps($story, $subscription, $schedule->id, $plan);
        };
    }

    private static function fee(Story $story): string
    {
        return $story->stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 444, 'product_data' => ['name' => CatalogueScenarios::NAME]])->id;
    }

    /** @return array<string, mixed> */
    private static function reduced(string $coupon): array
    {
        return Version::isBefore('2025-03-31.basil') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $change
     */
    private static function preview(Story $story, array $params, array $change = []): mixed
    {
        return PlanStories::preview($story->stripe, $params, $change);
    }
}
